package ml.mconsulting.sydraci

import android.content.Context
import android.net.Uri
import org.json.JSONObject

/**
 * Import du fichier de configuration téléchargé dans la caisse (Paramètres › App commerciaux) :
 * { "type": "sydraci-commercial-config", "version": 1, "url": "https://…/api/commercial",
 *   "jeton": "…", "commercial": "…", "numero": "…", "tete_de_pont": "…" }
 */
object Configuration {
    private const val TAILLE_MAX = 64 * 1024

    class Invalide(message: String) : Exception(message)

    fun importer(context: Context, uri: Uri): String {
        val texte = try {
            context.contentResolver.openInputStream(uri)?.use { flux ->
                val octets = flux.readBytes()
                if (octets.size > TAILLE_MAX) throw Invalide("Fichier trop volumineux : ce n'est pas un fichier de configuration SYDRACI.")
                String(octets, Charsets.UTF_8)
            } ?: throw Invalide("Impossible d'ouvrir le fichier.")
        } catch (e: Invalide) {
            throw e
        } catch (e: Exception) {
            throw Invalide("Impossible de lire le fichier (" + e.javaClass.simpleName + ").")
        }
        return appliquer(context, texte)
    }

    fun appliquer(context: Context, texte: String): String {
        val json = try {
            JSONObject(texte.trimStart(Char(0xFEFF)).trim())
        } catch (e: Exception) {
            throw Invalide("Ce fichier n'est pas un fichier de configuration SYDRACI.")
        }
        if (json.optString("type") != "sydraci-commercial-config") {
            throw Invalide("Ce fichier n'est pas un fichier de configuration SYDRACI (fichier « Relais SMS » ?).")
        }
        val url = json.optString("url").trim()
        val jeton = json.optString("jeton").trim()
        if (!url.startsWith("https://")) throw Invalide("Adresse de la caisse invalide dans le fichier (https:// obligatoire).")
        if (jeton.length < 32) throw Invalide("Jeton absent ou invalide dans le fichier.")

        val reglages = Reglages(context)
        // Nouveau téléphone ou nouveau fichier : l'ancienne session ne vaut plus rien
        reglages.fermerSession()
        reglages.url = url
        reglages.jeton = jeton
        reglages.commercial = json.optString("commercial")
        reglages.numero = json.optString("numero")
        reglages.teteDePont = json.optString("tete_de_pont")
        reglages.portefeuilleJson = "[]"
        reglages.derniereErreur = ""
        return "Configuration importée pour " + reglages.commercial.ifBlank { "ce téléphone" } +
            (if (reglages.teteDePont.isNotEmpty()) " (tête de pont " + reglages.teteDePont + ")" else "") +
            ". Entrez maintenant votre code PIN."
    }
}
