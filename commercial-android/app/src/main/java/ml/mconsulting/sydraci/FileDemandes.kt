package ml.mconsulting.sydraci

import android.content.Context
import org.json.JSONArray
import org.json.JSONObject
import java.util.UUID

/**
 * Demande saisie sur le téléphone. [clientId] (UUID) rend l'envoi idempotent :
 * renvoyée après une coupure réseau, la caisse reconnaît la demande et n'en crée pas une deuxième.
 */
data class DemandeLocale(
    val clientId: String,
    val type: String,            // "achat" | "retrait" | "versement" (sans PDV)
    val pdvNumero: String,
    val nomContact: String,
    val montant: Long,
    val creeLe: Long,
    val petitMontantConfirme: Boolean,
    val erreur: String = "",     // refus définitif de la caisse (ne repart plus sans action du commercial)
) {
    val libelleType: String get() = libelle(type)

    fun pourApi(): JSONObject = JSONObject()
        .put("type", type)
        .put("pdv_numero", pdvNumero)
        .put("nom_contact", nomContact)
        .put("montant", montant)
        .put("client_id", clientId)
        .put("cree_le", Numeros.iso8601(creeLe))
        .put("petit_montant_confirme", petitMontantConfirme)

    fun versJson(): JSONObject = pourApi().put("cree_le_ms", creeLe).put("erreur", erreur)

    companion object {
        fun libelle(type: String) = when (type) { "achat" -> "Envoi UV"; "versement" -> "Versement"; else -> "Retour" }

        fun nouvelle(type: String, pdv: String, nom: String, montant: Long, petitConfirme: Boolean) =
            DemandeLocale(UUID.randomUUID().toString(), type, pdv, nom, montant, System.currentTimeMillis(), petitConfirme)

        fun depuisJson(o: JSONObject) = DemandeLocale(
            clientId = o.optString("client_id"),
            type = o.optString("type"),
            pdvNumero = o.optString("pdv_numero"),
            nomContact = o.optString("nom_contact"),
            montant = o.optLong("montant"),
            creeLe = o.optLong("cree_le_ms", System.currentTimeMillis()),
            petitMontantConfirme = o.optBoolean("petit_montant_confirme"),
            erreur = o.optString("erreur"),
        )
    }
}

/** File des demandes pas encore acceptées par la caisse (hors connexion, session expirée…). */
object FileDemandes {
    private const val CLE = "file"

    private fun prefs(c: Context) = c.applicationContext.getSharedPreferences("sydraci_file", Context.MODE_PRIVATE)

    @Synchronized
    fun toutes(c: Context): List<DemandeLocale> {
        val t = try { JSONArray(prefs(c).getString(CLE, "[]")) } catch (e: Exception) { JSONArray() }
        return (0 until t.length()).mapNotNull { t.optJSONObject(it)?.let(DemandeLocale::depuisJson) }
    }

    @Synchronized
    private fun enregistrer(c: Context, liste: List<DemandeLocale>) {
        val t = JSONArray()
        liste.forEach { t.put(it.versJson()) }
        prefs(c).edit().putString(CLE, t.toString()).apply()
    }

    @Synchronized
    fun ajouter(c: Context, d: DemandeLocale) = enregistrer(c, toutes(c).filter { it.clientId != d.clientId } + d)

    @Synchronized
    fun retirer(c: Context, clientId: String) = enregistrer(c, toutes(c).filter { it.clientId != clientId })

    @Synchronized
    fun marquerErreur(c: Context, clientId: String, erreur: String) =
        enregistrer(c, toutes(c).map { if (it.clientId == clientId) it.copy(erreur = erreur) else it })

    fun aEnvoyer(c: Context): List<DemandeLocale> = toutes(c).filter { it.erreur.isEmpty() }

    fun taille(c: Context): Int = toutes(c).size
}
