package ml.mconsulting.smsrelais

import android.content.Context
import org.json.JSONArray
import org.json.JSONObject
import java.util.UUID

/**
 * File d'attente locale des SMS à envoyer (JSON dans SharedPreferences).
 * Un SMS n'en sort qu'une fois accepté par la caisse : rien n'est perdu si le réseau est coupé.
 * Un SMS qui échoue est repoussé en fin de file : il ne bloque jamais les suivants.
 */
object FileAttente {
    private const val PREFS = "file_attente"
    private const val CLE = "sms"
    private const val MAX = 3000 // au-delà, les plus anciens sont abandonnés (SMS reçus en direct)
    const val AGE_MAX_MILLIS = 7L * 24 * 3600 * 1000 // un SMS jamais accepté en 7 jours est abandonné

    private val verrou = Any()

    data class Sms(
        val id: String,
        val expediteur: String,
        val message: String,
        val recuLe: String,
        val ajouteLe: Long,
        val tentatives: Int,
        /** SMS relu dans la boîte de réception (« Envoyer les SMS des dernières heures » ou « d'une date précise »). */
        val rattrapage: Boolean = false,
    ) {
        fun json(): JSONObject = JSONObject()
            .put("id", id).put("expediteur", expediteur).put("message", message).put("recu_le", recuLe)
            .put("ajoute_le", ajouteLe).put("tentatives", tentatives).put("rattrapage", rattrapage)
    }

    private fun prefs(context: Context) =
        context.applicationContext.getSharedPreferences(PREFS, Context.MODE_PRIVATE)

    private fun lire(context: Context): MutableList<Sms> {
        val brut = prefs(context).getString(CLE, "[]") ?: "[]"
        val tableau = try { JSONArray(brut) } catch (e: Exception) { JSONArray() }
        val maintenant = System.currentTimeMillis()
        val liste = ArrayList<Sms>(tableau.length())
        for (i in 0 until tableau.length()) {
            val o = tableau.optJSONObject(i) ?: continue
            liste.add(
                Sms(
                    id = o.optString("id").ifEmpty { UUID.randomUUID().toString() },
                    expediteur = o.optString("expediteur"),
                    message = o.optString("message"),
                    recuLe = o.optString("recu_le"),
                    ajouteLe = o.optLong("ajoute_le", maintenant),
                    tentatives = o.optInt("tentatives", 0),
                    rattrapage = o.optBoolean("rattrapage", false),
                )
            )
        }
        return liste
    }

    private fun ecrire(context: Context, liste: List<Sms>) {
        val tableau = JSONArray()
        liste.forEach { tableau.put(it.json()) }
        // commit() (synchrone) : la file doit être sur le disque avant la fin du récepteur
        prefs(context).edit().putString(CLE, tableau.toString()).commit()
    }

    fun ajouter(context: Context, expediteur: String, message: String, recuLe: String) {
        synchronized(verrou) {
            val liste = lire(context)
            liste.add(Sms(UUID.randomUUID().toString(), expediteur, message, recuLe, System.currentTimeMillis(), 0))
            while (liste.size > MAX) liste.removeAt(0)
            ecrire(context, liste)
        }
    }

    /**
     * Ajoute des SMS relus dans la boîte de réception, avec un identifiant stable (« inbox-<n° du SMS> ») :
     * un SMS déjà en file n'est pas ajouté deux fois. Retourne le nombre de SMS réellement ajoutés.
     */
    /**
     * Ajoute les SMS relus, sans jamais faire sortir de la file ceux qui attendent déjà (SMS reçus en direct) :
     * s'il n'y a plus de place, les SMS relus en trop ne sont pas ajoutés (le bilan l'indique, on relance plus tard).
     * @return nombre de SMS ajoutés
     */
    fun ajouterRattrapage(context: Context, smsList: List<Sms>): Int = synchronized(verrou) {
        val liste = lire(context)
        val presents = liste.map { it.id }.toHashSet()
        val place = (MAX - liste.size).coerceAtLeast(0)
        val nouveaux = smsList.filter { presents.add(it.id) }.take(place)
        if (nouveaux.isEmpty()) return@synchronized 0
        liste.addAll(nouveaux)
        ecrire(context, liste)
        nouveaux.size
    }

    fun tous(context: Context): List<Sms> = synchronized(verrou) { lire(context) }

    fun retirer(context: Context, id: String) {
        synchronized(verrou) { ecrire(context, lire(context).filterNot { it.id == id }) }
    }

    /** Échec propre à ce SMS : il passe en fin de file (tentative comptée) pour laisser partir les autres. */
    fun repousser(context: Context, id: String) {
        synchronized(verrou) {
            val liste = lire(context)
            val i = liste.indexOfFirst { it.id == id }
            if (i < 0) return
            val sms = liste.removeAt(i)
            liste.add(sms.copy(tentatives = sms.tentatives + 1))
            ecrire(context, liste)
        }
    }

    /** Abandonne les SMS restés plus de 7 jours sans être acceptés ; retourne leur nombre. */
    fun purgerAnciens(context: Context): Int = synchronized(verrou) {
        val limite = System.currentTimeMillis() - AGE_MAX_MILLIS
        val liste = lire(context)
        val gardes = liste.filter { it.ajouteLe >= limite }
        if (gardes.size != liste.size) ecrire(context, gardes)
        liste.size - gardes.size
    }

    fun taille(context: Context): Int = tous(context).size

    /** SMS qui ont déjà échoué au moins 3 fois (affiché à l'écran pour alerter). */
    fun enEchec(context: Context): Int = tous(context).count { it.tentatives >= 3 }
}
