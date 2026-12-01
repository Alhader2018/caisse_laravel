package ml.mconsulting.smsrelais

import android.content.Context
import android.provider.Telephony
import java.util.Calendar

/**
 * Rattrapage : relit la boîte de réception du téléphone et met en file les SMS des expéditeurs autorisés
 * reçus sur une période — les dernières heures, ou une date précise (journée complète, de 00:00 à 23:59).
 * Sert pour les SMS arrivés avant la configuration, pendant une panne, ou écartés par un filtre mal réglé.
 * Nécessite la permission READ_SMS. La caisse écarte ceux qu'elle a déjà reçus (même texte à 2 minutes près).
 */
object Rattrapage {

    /**
     * @param trouves SMS de la période dans la boîte de réception
     * @param ajoutes mis en file pour la caisse
     * @param ignores expéditeur non autorisé (ou SMS vide)
     * @param dejaEnFile déjà en attente d'envoi
     * @param fileePleine non ajoutés faute de place (relancer une fois la file envoyée)
     */
    data class Bilan(val trouves: Int, val ajoutes: Int, val ignores: Int, val dejaEnFile: Int = 0, val fileePleine: Int = 0)

    /** SMS reçus pendant les [heures] dernières heures. */
    fun mettreEnFile(context: Context, heures: Int): Bilan {
        val fin = System.currentTimeMillis()
        return mettreEnFile(context, fin - heures * 3600_000L, fin)
    }

    /** SMS reçus le jour donné (mois de 0 à 11, comme Calendar), de 00:00:00 à 23:59:59 heure du téléphone. */
    fun mettreEnFileJour(context: Context, annee: Int, mois: Int, jour: Int): Bilan {
        val debut = Calendar.getInstance().apply {
            clear()
            set(annee, mois, jour, 0, 0, 0)
        }
        val fin = (debut.clone() as Calendar).apply { add(Calendar.DAY_OF_MONTH, 1) }
        return mettreEnFile(context, debut.timeInMillis, fin.timeInMillis)
    }

    /** SMS arrivés sur le téléphone entre [debutMillis] (inclus) et [finMillis] (exclu). */
    fun mettreEnFile(context: Context, debutMillis: Long, finMillis: Long): Bilan {
        val reglages = Reglages(context)
        val aEnvoyer = ArrayList<FileAttente.Sms>()
        var trouves = 0
        var ignores = 0

        val colonnes = arrayOf(
            Telephony.Sms._ID, Telephony.Sms.ADDRESS, Telephony.Sms.BODY, Telephony.Sms.DATE, Telephony.Sms.DATE_SENT,
        )
        context.contentResolver.query(
            Telephony.Sms.Inbox.CONTENT_URI, colonnes,
            Telephony.Sms.DATE + " >= ? AND " + Telephony.Sms.DATE + " < ?", arrayOf(debutMillis.toString(), finMillis.toString()),
            Telephony.Sms.DATE + " ASC",
        )?.use { c ->
            val iId = c.getColumnIndexOrThrow(Telephony.Sms._ID)
            val iAdresse = c.getColumnIndexOrThrow(Telephony.Sms.ADDRESS)
            val iTexte = c.getColumnIndexOrThrow(Telephony.Sms.BODY)
            val iDate = c.getColumnIndexOrThrow(Telephony.Sms.DATE)
            val iEnvoi = c.getColumnIndexOrThrow(Telephony.Sms.DATE_SENT)
            while (c.moveToNext()) {
                trouves++
                val expediteur = (c.getString(iAdresse) ?: "").trim()
                val texte = c.getString(iTexte) ?: ""
                if (expediteur.isEmpty() || texte.isEmpty() || !reglages.expediteurAutorise(expediteur)) {
                    ignores++
                    continue
                }
                // Heure d'émission (comme à la réception en direct), sinon heure d'arrivée sur le téléphone
                val heure = c.getLong(iEnvoi).takeIf { it > 0 } ?: c.getLong(iDate)
                aEnvoyer.add(
                    FileAttente.Sms(
                        id = "inbox-" + c.getLong(iId),
                        expediteur = expediteur,
                        message = texte,
                        recuLe = Envoi.iso8601(heure),
                        ajouteLe = System.currentTimeMillis(),
                        tentatives = 0,
                        rattrapage = true,
                    )
                )
            }
        }
        if (aEnvoyer.isEmpty()) return Bilan(trouves, 0, ignores)
        val dejaEnFile = FileAttente.tous(context).map { it.id }.toHashSet().let { ids -> aEnvoyer.count { it.id in ids } }
        val ajoutes = FileAttente.ajouterRattrapage(context, aEnvoyer)
        return Bilan(trouves, ajoutes, ignores, dejaEnFile, (aEnvoyer.size - dejaEnFile - ajoutes).coerceAtLeast(0))
    }
}
