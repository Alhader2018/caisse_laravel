package ml.mconsulting.sydraci

import android.app.job.JobParameters
import android.app.job.JobService

/** Tâche planifiée : renvoie la file des demandes au retour du réseau. */
class EnvoiJobService : JobService() {
    @Volatile private var fil: Thread? = null

    override fun onStartJob(params: JobParameters): Boolean {
        fil = Thread {
            val res = Envoi.viderFile(applicationContext)
            // Réseau encore instable : nouvel essai avec attente progressive. Session expirée : on attend le PIN.
            jobFinished(params, res.bilan == Envoi.Bilan.RESEAU)
        }.also { it.start() }
        return true
    }

    override fun onStopJob(params: JobParameters): Boolean {
        fil?.interrupt()
        return true
    }
}
