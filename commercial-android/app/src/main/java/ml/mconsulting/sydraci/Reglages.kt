package ml.mconsulting.sydraci

import android.content.Context
import org.json.JSONArray

/**
 * Réglages persistants de l'application (SharedPreferences privées).
 * Le jeton du téléphone est reçu à l'activation (numéro + code SMS + PIN choisi) ; la session (12 h) est ouverte par le code PIN.
 * Le code PIN lui-même n'est jamais enregistré sur le téléphone.
 */
class Reglages(context: Context) {
    private val prefs = context.applicationContext.getSharedPreferences("sydraci", Context.MODE_PRIVATE)

    /** Adresse de l'API de la caisse (fixe ; gardée en réglage pour un éventuel changement de serveur). */
    var url: String
        get() = prefs.getString("url", null)?.takeIf { it.startsWith("https://") } ?: URL_CAISSE
        set(v) = prefs.edit().putString("url", v.trim().trimEnd('/')).apply()

    /** Numéro du commercial, qui reçoit le code d'activation par SMS. */
    var telephone: String
        get() = prefs.getString("telephone", "") ?: ""
        set(v) = prefs.edit().putString("telephone", v).apply()

    var jeton: String
        get() = prefs.getString("jeton", "") ?: ""
        set(v) = prefs.edit().putString("jeton", v.trim()).apply()

    var commercial: String
        get() = prefs.getString("commercial", "") ?: ""
        set(v) = prefs.edit().putString("commercial", v).apply()

    var numero: String
        get() = prefs.getString("numero", "") ?: ""
        set(v) = prefs.edit().putString("numero", v).apply()

    var teteDePont: String
        get() = prefs.getString("tete_de_pont", "") ?: ""
        set(v) = prefs.edit().putString("tete_de_pont", v).apply()

    var session: String
        get() = prefs.getString("session", "") ?: ""
        set(v) = prefs.edit().putString("session", v).apply()

    /** Fin de la session en millisecondes (horloge du téléphone, indicative : le serveur fait foi). */
    var sessionExpire: Long
        get() = prefs.getLong("session_expire", 0L)
        set(v) = prefs.edit().putLong("session_expire", v).apply()

    var petitMontantMax: Long
        get() = prefs.getLong("petit_montant_max", 25_000L)
        set(v) = prefs.edit().putLong("petit_montant_max", v).apply()

    /** Portefeuille du commercial : [{"numero":"94952221","nom":"Boutique Awa"}, …]. */
    var portefeuilleJson: String
        get() = prefs.getString("portefeuille", "[]") ?: "[]"
        set(v) = prefs.edit().putString("portefeuille", v).apply()

    var derniereErreur: String
        get() = prefs.getString("derniere_erreur", "") ?: ""
        set(v) = prefs.edit().putString("derniere_erreur", v).apply()

    /** Moment où l'application est passée en arrière-plan (verrouillage par PIN après 5 minutes). */
    var arrierePlanDepuis: Long
        get() = prefs.getLong("arriere_plan", 0L)
        set(v) = prefs.edit().putLong("arriere_plan", v).apply()

    /** Téléphone activé : il a reçu son jeton après le code SMS. */
    val estActive: Boolean get() = jeton.length >= 32

    /** Activation à refaire (réinitialisation par la tête de pont, accès retiré) : on oublie le jeton et la session. */
    fun desactiver() {
        prefs.edit().remove("jeton").remove("session").remove("session_expire").apply()
    }

    val sessionValide: Boolean get() = session.isNotEmpty() && System.currentTimeMillis() < sessionExpire

    fun fermerSession() {
        prefs.edit().remove("session").remove("session_expire").apply()
    }

    fun portefeuille(): List<Contact> {
        val tableau = try { JSONArray(portefeuilleJson) } catch (e: Exception) { JSONArray() }
        return (0 until tableau.length()).mapNotNull { i ->
            val o = tableau.optJSONObject(i) ?: return@mapNotNull null
            val n = o.optString("numero")
            if (n.isEmpty()) null else Contact(o.optString("nom").ifBlank { "PDV $n" }, n)
        }
    }
}

const val URL_CAISSE = "https://caisse.sydraci.ml/api/commercial"

/** Un numéro de PDV (portefeuille ou répertoire du téléphone). */
data class Contact(val nom: String, val numero: String)
