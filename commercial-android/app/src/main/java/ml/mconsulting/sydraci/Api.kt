package ml.mconsulting.sydraci

import android.os.Build
import org.json.JSONObject
import java.io.IOException
import java.net.HttpURLConnection
import java.net.URL

/**
 * Appels à l'API de la caisse Laravel (/api/commercial/...). À appeler hors du fil principal.
 * Les messages d'erreur renvoyés par la caisse sont en français et s'affichent tels quels.
 */
object Api {
    private const val DELAI_MS = 15_000

    class Reponse(val statut: Int, val json: JSONObject?, val erreurReseau: String?) {
        val ok: Boolean get() = statut in 200..299 && json?.optBoolean("ok") == true
        val reseau: Boolean get() = erreurReseau != null
        val sessionExpiree: Boolean get() = statut == 401
        val code: String get() = json?.optString("code") ?: ""

        /** Message à montrer au commercial. */
        val message: String get() {
            val erreurCaisse = json?.optString("error")?.takeIf { it.isNotBlank() }
            return when {
            erreurReseau != null -> erreurReseau
            erreurCaisse != null -> erreurCaisse
            statut == 429 -> "Trop de demandes en même temps : patientez une minute."
            statut >= 500 -> "La caisse a rencontré une erreur ($statut). Réessayez dans un instant."
            else -> "Réponse inattendue de la caisse ($statut)."
            }
        }
    }

    /** Activation, étape 1 : la caisse envoie un code à 6 chiffres par SMS à ce numéro. */
    fun activation(r: Reglages, telephone: String): Reponse =
        appel(r, "POST", "/activation", null, JSONObject().put("telephone", telephone))

    /** Activation, étape 2 : code SMS + code PIN choisi → jeton du téléphone et session. */
    fun confirmerActivation(r: Reglages, telephone: String, code: String, pin: String): Reponse =
        appel(r, "POST", "/activation/confirmer", null,
            JSONObject().put("telephone", telephone).put("code", code).put("pin", pin).put("appareil", nomAppareil()))

    fun connexion(r: Reglages, pin: String): Reponse =
        appel(r, "POST", "/connexion", r.jeton, JSONObject().put("pin", pin).put("appareil", nomAppareil()))

    fun moi(r: Reglages): Reponse = appel(r, "GET", "/moi", r.session, null)

    fun deconnexion(r: Reglages): Reponse = appel(r, "POST", "/deconnexion", r.session, JSONObject())

    fun demandes(r: Reglages, date: String): Reponse = appel(r, "GET", "/demandes?date=$date", r.session, null)

    fun envoyerDemande(r: Reglages, d: DemandeLocale): Reponse = appel(r, "POST", "/demandes", r.session, d.pourApi())

    /** Reporting Orange : totaux de la période et contrôle des demandes avec le relevé de l'opérateur. */
    fun reporting(r: Reglages, du: String, au: String): Reponse = appel(r, "GET", "/reporting?du=$du&au=$au", r.session, null)

    /** Dernière version publiée dans la caisse (sans session). */
    fun version(r: Reglages): Reponse = appel(r, "GET", "/version", null, null)

    /** Applique le profil renvoyé par /connexion ou /moi (nom, tête de pont, portefeuille à jour). */
    fun appliquerProfil(r: Reglages, json: JSONObject) {
        json.optJSONObject("commercial")?.let { c ->
            c.optString("nom").takeIf { it.isNotBlank() && it != "null" }?.let { r.commercial = it }
            c.optString("numero").takeIf { it.isNotBlank() && it != "null" }?.let { r.numero = it }
        }
        json.optJSONObject("tete_de_pont")?.optString("nom")?.takeIf { it.isNotBlank() && it != "null" }?.let { r.teteDePont = it }
        json.optJSONArray("portefeuille")?.let { r.portefeuilleJson = it.toString() }
        if (json.has("petit_montant_max")) r.petitMontantMax = json.optLong("petit_montant_max", 25_000L)
    }

    private fun nomAppareil(): String = (Build.MANUFACTURER + " " + Build.MODEL).trim().take(100)

    private fun appel(r: Reglages, methode: String, chemin: String, bearer: String?, corps: JSONObject?): Reponse {
        if (bearer != null && !r.estActive) return Reponse(401, null, "Application à activer avec votre numéro de téléphone.")
        var cnx: HttpURLConnection? = null
        return try {
            cnx = (URL(r.url + chemin).openConnection() as HttpURLConnection).apply {
                requestMethod = methode
                connectTimeout = DELAI_MS
                readTimeout = DELAI_MS
                instanceFollowRedirects = false
                setRequestProperty("Accept", "application/json")
                if (bearer != null) setRequestProperty("Authorization", "Bearer $bearer")
                setRequestProperty("User-Agent", "SydraciCommercial/" + BuildConfig.VERSION_NAME)
                if (corps != null) {
                    doOutput = true
                    setRequestProperty("Content-Type", "application/json; charset=utf-8")
                }
            }
            if (corps != null) cnx.outputStream.use { it.write(corps.toString().toByteArray(Charsets.UTF_8)) }
            val statut = cnx.responseCode
            val flux = if (statut >= 400) cnx.errorStream else cnx.inputStream
            val texte = flux?.use { String(it.readBytes(), Charsets.UTF_8) } ?: ""
            val json = try { JSONObject(texte) } catch (e: Exception) { null }
            if (json == null && statut in 300..399) {
                Reponse(statut, null, "Adresse de la caisse incorrecte (redirection) : mettez l’application à jour.")
            } else {
                Reponse(statut, json, null)
            }
        } catch (e: IOException) {
            Reponse(0, null, "Pas de connexion à la caisse : vérifiez internet. La demande partira dès le retour du réseau.")
        } catch (e: Exception) {
            Reponse(0, null, "Erreur de communication (" + e.javaClass.simpleName + ").")
        } finally {
            cnx?.disconnect()
        }
    }
}

