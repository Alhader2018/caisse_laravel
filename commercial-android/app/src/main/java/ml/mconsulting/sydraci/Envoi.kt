package ml.mconsulting.sydraci

import android.app.job.JobInfo
import android.app.job.JobScheduler
import android.content.ComponentName
import android.content.Context
import java.util.concurrent.locks.ReentrantLock

/**
 * Envoi de la file des demandes vers la caisse (POST /api/commercial/demandes).
 *  - demande acceptée (201) ou déjà reçue (200, doublon) → retirée de la file ;
 *  - refus propre à la demande (422) → gardée avec le message, le commercial la corrige ou la supprime ;
 *  - pas de réseau, caisse indisponible → on s'arrête, la tâche planifiée réessaiera au retour du réseau ;
 *  - session expirée (401) → on attend que le commercial entre son code PIN.
 */
object Envoi {
    const val JOB_RENVOI = 5101
    private val verrou = ReentrantLock()

    enum class Bilan { TOUT_ENVOYE, RESEAU, SESSION, RESTE }

    class Resultat(val bilan: Bilan, val acceptees: List<String>, val message: String)

    /** À appeler hors du fil principal. Retourne les références acceptées (ex. « A0912-0003 »). */
    fun viderFile(context: Context): Resultat {
        verrou.lock()
        try {
            val r = Reglages(context)
            val acceptees = ArrayList<String>()
            if (!r.sessionValide) return Resultat(Bilan.SESSION, acceptees, "Entrez votre code PIN pour envoyer les demandes en attente.")
            for (d in FileDemandes.aEnvoyer(context)) {
                val rep = Api.envoyerDemande(r, d)
                when {
                    rep.ok -> {
                        FileDemandes.retirer(context, d.clientId)
                        rep.json?.optJSONObject("demande")?.optString("reference")?.let { acceptees.add(it) }
                    }
                    rep.sessionExpiree -> {
                        r.fermerSession()
                        planifier(context)
                        return Resultat(Bilan.SESSION, acceptees, rep.message)
                    }
                    rep.statut == 422 -> FileDemandes.marquerErreur(context, d.clientId, rep.message)
                    else -> {
                        r.derniereErreur = rep.message
                        planifier(context)
                        return Resultat(Bilan.RESEAU, acceptees, rep.message)
                    }
                }
            }
            r.derniereErreur = ""
            val reste = FileDemandes.taille(context)
            return if (reste == 0) Resultat(Bilan.TOUT_ENVOYE, acceptees, "")
            else Resultat(Bilan.RESTE, acceptees, "$reste demande(s) refusée(s) par la caisse : voir « Mes demandes ».")
        } finally {
            verrou.unlock()
        }
    }

    /** Renvoi automatique dès que le réseau est disponible (survit au redémarrage du téléphone). */
    fun planifier(context: Context) {
        if (FileDemandes.aEnvoyer(context).isEmpty()) return
        val js = context.getSystemService(Context.JOB_SCHEDULER_SERVICE) as JobScheduler
        if (js.allPendingJobs.any { it.id == JOB_RENVOI }) return
        val info = JobInfo.Builder(JOB_RENVOI, ComponentName(context, EnvoiJobService::class.java))
            .setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY)
            .setBackoffCriteria(30_000L, JobInfo.BACKOFF_POLICY_EXPONENTIAL)
            .setPersisted(true)
            .build()
        js.schedule(info)
    }
}
