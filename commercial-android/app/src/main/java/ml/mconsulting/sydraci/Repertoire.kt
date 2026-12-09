package ml.mconsulting.sydraci

import android.Manifest
import android.content.Context
import android.content.pm.PackageManager
import android.os.Build
import android.provider.ContactsContract

/**
 * Lecture du répertoire du commercial, uniquement s'il a donné l'autorisation (READ_CONTACTS).
 * Seuls les numéros maliens valides (8 chiffres, +223 retiré) sont proposés. Rien n'est envoyé à la caisse
 * en dehors du numéro et du nom du PDV choisi pour une demande.
 */
object Repertoire {
    fun autorise(c: Context): Boolean =
        Build.VERSION.SDK_INT < 23 || c.checkSelfPermission(Manifest.permission.READ_CONTACTS) == PackageManager.PERMISSION_GRANTED

    /** À appeler hors du fil principal (un gros répertoire peut prendre une seconde). */
    fun lire(c: Context): List<Contact> {
        if (!autorise(c)) return emptyList()
        val vus = HashSet<String>()
        val liste = ArrayList<Contact>()
        val colonnes = arrayOf(
            ContactsContract.CommonDataKinds.Phone.DISPLAY_NAME,
            ContactsContract.CommonDataKinds.Phone.NUMBER,
        )
        try {
            c.contentResolver.query(
                ContactsContract.CommonDataKinds.Phone.CONTENT_URI, colonnes, null, null,
                ContactsContract.CommonDataKinds.Phone.DISPLAY_NAME + " COLLATE LOCALIZED ASC",
            )?.use { cur ->
                while (cur.moveToNext()) {
                    val nom = cur.getString(0) ?: ""
                    val numero = Numeros.numero8(cur.getString(1) ?: "")
                    if (Numeros.estValide(numero) && vus.add(numero)) liste.add(Contact(nom.ifBlank { numero }, numero))
                }
            }
        } catch (e: SecurityException) {
            return emptyList()
        }
        return liste
    }
}
