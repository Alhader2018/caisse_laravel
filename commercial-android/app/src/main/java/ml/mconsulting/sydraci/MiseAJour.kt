package ml.mconsulting.sydraci

import android.app.Activity
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageInstaller
import android.net.Uri
import android.os.Build
import android.provider.Settings
import org.json.JSONObject
import java.io.File
import java.io.IOException
import java.net.HttpURLConnection
import java.net.URL
import java.security.MessageDigest

/**
 * Menu « Mise à jour » : la caisse publie la dernière version (GET /api/commercial/version),
 * le téléphone télécharge l'APK, vérifie son empreinte SHA-256 puis le confie à l'installateur d'Android
 * (PackageInstaller, sans bibliothèque). Android demande la confirmation au commercial et n'accepte
 * l'APK que s'il est signé avec la même clé que l'application installée.
 */
object MiseAJour {
    const val ACTION_RESULTAT = "ml.mconsulting.sydraci.RESULTAT_INSTALLATION"
    private const val TAILLE_MAX = 60L * 1024 * 1024

    class Version(val code: Int, val nom: String, val notes: String, val taille: Long, val sha256: String, val url: String) {
        val plusRecente: Boolean get() = code > BuildConfig.VERSION_CODE

        companion object {
            fun depuis(json: JSONObject?): Version? {
                if (json == null || !json.optBoolean("ok")) return null
                val url = json.optString("url")
                val sha = json.optString("sha256").lowercase()
                if (!url.startsWith("https://") || !Regex("^[0-9a-f]{64}$").matches(sha)) return null
                return Version(
                    json.optInt("version_code"), json.optString("version_name"),
                    json.optString("notes").takeIf { it != "null" } ?: "",
                    json.optLong("taille"), sha, url,
                )
            }
        }
    }

    /** Résultat d'un téléchargement : le fichier vérifié, ou un message d'erreur en français. */
    class Telechargement(val fichier: File?, val erreur: String?)

    private fun fichier(c: Context): File = File(File(c.cacheDir, "maj").apply { mkdirs() }, "SydraciCommercial.apk")

    /** Télécharge l'APK (hors du fil principal) ; [progression] reçoit le pourcentage (0 à 100). */
    fun telecharger(c: Context, v: Version, progression: (Int) -> Unit): Telechargement {
        val cible = fichier(c)
        cible.delete()
        var cnx: HttpURLConnection? = null
        return try {
            cnx = (URL(v.url).openConnection() as HttpURLConnection).apply {
                connectTimeout = 15_000
                readTimeout = 30_000
                setRequestProperty("User-Agent", "SydraciCommercial/" + BuildConfig.VERSION_NAME)
            }
            if (cnx.responseCode != 200) return Telechargement(null, "La caisse n'a pas fourni l'application (erreur ${cnx.responseCode}). Réessayez plus tard.")
            val total = cnx.contentLengthLong.takeIf { it > 0 } ?: v.taille
            if (total > TAILLE_MAX) return Telechargement(null, "Fichier de mise à jour trop gros : appelez votre tête de pont.")
            val empreinte = MessageDigest.getInstance("SHA-256")
            var lu = 0L
            var dernier = -1
            cnx.inputStream.use { entree ->
                cible.outputStream().use { sortie ->
                    val tampon = ByteArray(16 * 1024)
                    while (true) {
                        val n = entree.read(tampon)
                        if (n < 0) break
                        lu += n
                        if (lu > TAILLE_MAX) throw IOException("trop gros")
                        sortie.write(tampon, 0, n)
                        empreinte.update(tampon, 0, n)
                        val pct = if (total > 0) (lu * 100 / total).toInt().coerceIn(0, 100) else 0
                        if (pct != dernier) { dernier = pct; progression(pct) }
                    }
                }
            }
            val sha = empreinte.digest().joinToString("") { "%02x".format(it) }
            if (sha != v.sha256) {
                cible.delete()
                Telechargement(null, "Fichier abîmé pendant le téléchargement (empreinte différente) : réessayez.")
            } else {
                Telechargement(cible, null)
            }
        } catch (e: IOException) {
            cible.delete()
            Telechargement(null, "Téléchargement interrompu : vérifiez internet et réessayez.")
        } catch (e: Exception) {
            cible.delete()
            Telechargement(null, "Erreur pendant le téléchargement (" + e.javaClass.simpleName + ").")
        } finally {
            cnx?.disconnect()
        }
    }

    /** Android 8 et plus : le commercial doit autoriser SYDRACI à installer des applications (une seule fois). */
    fun installationAutorisee(c: Context): Boolean =
        Build.VERSION.SDK_INT < 26 || c.packageManager.canRequestPackageInstalls()

    fun ouvrirAutorisation(a: Activity) {
        if (Build.VERSION.SDK_INT >= 26) {
            a.startActivity(Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES, Uri.parse("package:" + a.packageName)))
        }
    }

    /**
     * Confie l'APK vérifié à l'installateur d'Android. Le résultat revient à MainActivity (action [ACTION_RESULTAT]) :
     * Android y joint l'écran de confirmation à afficher au commercial. Rend l'identifiant de la session d'installation.
     */
    fun installer(a: Activity, apk: File): Int {
        val installateur = a.packageManager.packageInstaller
        val params = PackageInstaller.SessionParams(PackageInstaller.SessionParams.MODE_FULL_INSTALL).apply {
            setAppPackageName(a.packageName)
            setSize(apk.length())
        }
        val id = installateur.createSession(params)
        try {
            installateur.openSession(id).use { session ->
                session.openWrite("SydraciCommercial.apk", 0, apk.length()).use { sortie ->
                    apk.inputStream().use { it.copyTo(sortie) }
                    session.fsync(sortie)
                }
                val retour = Intent(a, MainActivity::class.java).setAction(ACTION_RESULTAT).setPackage(a.packageName)
                val drapeaux = PendingIntent.FLAG_UPDATE_CURRENT or (if (Build.VERSION.SDK_INT >= 31) PendingIntent.FLAG_MUTABLE else 0)
                session.commit(PendingIntent.getActivity(a, id, retour, drapeaux).intentSender)
            }
        } catch (e: Exception) {
            installateur.abandonSession(id)
            throw e
        }
        return id
    }

    /** Session d'installation ouverte par cette application (protège contre une fausse demande envoyée par une autre application). */
    fun sessionAMoi(c: Context, id: Int): Boolean =
        c.packageManager.packageInstaller.mySessions.any { it.sessionId == id }

    fun nettoyer(c: Context) {
        fichier(c).delete()
    }
}
