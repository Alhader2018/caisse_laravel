package ml.mconsulting.sydraci

import android.Manifest
import android.app.Activity
import android.app.AlertDialog
import android.content.Intent
import android.graphics.Color
import android.graphics.Typeface
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import android.text.Editable
import android.text.InputType
import android.text.TextWatcher
import android.view.Gravity
import android.view.View
import android.view.ViewGroup
import android.widget.ArrayAdapter
import android.widget.Button
import android.widget.EditText
import android.widget.FrameLayout
import android.widget.ImageView
import android.widget.LinearLayout
import android.widget.ListView
import android.widget.ProgressBar
import android.widget.ScrollView
import android.widget.TextView
import android.widget.Toast
import org.json.JSONObject
import java.util.Locale
import ml.mconsulting.sydraci.Charte.BLEU
import ml.mconsulting.sydraci.Charte.BORDURE
import ml.mconsulting.sydraci.Charte.FOND
import ml.mconsulting.sydraci.Charte.GRIS
import ml.mconsulting.sydraci.Charte.JAUNE_FOND
import ml.mconsulting.sydraci.Charte.MARINE
import ml.mconsulting.sydraci.Charte.ORANGE
import ml.mconsulting.sydraci.Charte.ROUGE
import ml.mconsulting.sydraci.Charte.TEXTE
import ml.mconsulting.sydraci.Charte.VERT

/**
 * Application SYDRACI des commerciaux : une seule activité, écrans construits en code (pas de XML).
 *
 *   Configuration (fichier .json) → Code PIN → Accueil (Achat UV / Retrait / Mes demandes)
 *   → Formulaire → Récapitulatif → Résultat (référence de la demande, SMS envoyé à la tête de pont par la caisse).
 */
class MainActivity : Activity() {

    private enum class Ecran { CONFIGURATION, PIN, ACCUEIL, FORMULAIRE, RESULTAT, HISTORIQUE }

    private lateinit var reglages: Reglages
    private var ecran = Ecran.CONFIGURATION
    private var occupe = false

    // Écran PIN
    private var pinSaisi = StringBuilder()
    private var points: List<View> = emptyList()
    private var messagePin: TextView? = null

    // Formulaire en cours (gardé si le commercial part choisir un contact)
    private var typeForm = "achat"
    private var champNumero: EditText? = null


    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        reglages = Reglages(this)
        window.statusBarColor = MARINE
        if (!traiterFichier(intent)) demarrer()
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        traiterFichier(intent)
    }

    override fun onStop() {
        super.onStop()
        reglages.arrierePlanDepuis = System.currentTimeMillis()
    }

    override fun onRestart() {
        super.onRestart()
        // Téléphone posé plus de 5 minutes : on redemande le code PIN
        val depuis = reglages.arrierePlanDepuis
        if (ecran != Ecran.CONFIGURATION && ecran != Ecran.PIN && depuis > 0 &&
            System.currentTimeMillis() - depuis > VERROU_MS
        ) {
            afficherPin()
        }
    }

    @Deprecated("Navigation retour simple, sans AndroidX")
    override fun onBackPressed() {
        when (ecran) {
            Ecran.FORMULAIRE, Ecran.RESULTAT, Ecran.HISTORIQUE -> afficherAccueil()
            else -> @Suppress("DEPRECATION") super.onBackPressed()
        }
    }

    private fun demarrer() {
        when {
            !reglages.estConfigure -> afficherConfiguration(null)
            else -> afficherPin()
        }
    }

    // ------------------------------------------------------------------ Configuration

    /** Fichier .json ouvert avec l'application (WhatsApp, e-mail, gestionnaire de fichiers). */
    private fun traiterFichier(intent: Intent?): Boolean {
        val uri = intent?.data ?: return false
        if (intent.action != Intent.ACTION_VIEW) return false
        importer(uri)
        return true
    }

    private fun importer(uri: Uri) {
        try {
            val message = Configuration.importer(this, uri)
            Toast.makeText(this, message, Toast.LENGTH_LONG).show()
            afficherPin()
        } catch (e: Configuration.Invalide) {
            afficherConfiguration(e.message)
        }
    }

    private fun afficherConfiguration(erreur: String?) {
        ecran = Ecran.CONFIGURATION
        val (racine, contenu) = page(null)
        contenu.gravity = Gravity.CENTER_HORIZONTAL
        contenu.addView(logo(140))
        contenu.addView(Charte.texte(this, "Bienvenue sur SYDRACI", 22f, MARINE, true).apply { gravity = Gravity.CENTER; setPadding(0, dp(16), 0, dp(8)) })
        contenu.addView(Charte.texte(this,
            "Pour relier ce téléphone à la caisse, votre tête de pont vous envoie un fichier de configuration " +
                "(Paramètres › App commerciaux). Ouvrez-le avec SYDRACI, ou importez-le ici.", 15f, GRIS).apply { gravity = Gravity.CENTER })
        if (erreur != null) contenu.addView(bandeau(erreur, ROUGE))
        contenu.addView(Charte.bouton(this, "Importer le fichier de configuration", ORANGE).apply {
            setOnClickListener {
                val i = Intent(Intent.ACTION_OPEN_DOCUMENT).apply {
                    addCategory(Intent.CATEGORY_OPENABLE)
                    type = "*/*"
                    putExtra(Intent.EXTRA_MIME_TYPES, arrayOf("application/json", "text/plain", "application/octet-stream"))
                }
                startActivityForResult(i, CHOIX_FICHIER)
            }
        })
        if (reglages.estConfigure) {
            contenu.addView(Charte.bouton(this, "Annuler", Color.WHITE, MARINE, BORDURE).apply { setOnClickListener { afficherPin() } })
        }
        setContentView(racine)
    }

    @Deprecated("startActivityForResult suffit : aucune dépendance AndroidX")
    override fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        @Suppress("DEPRECATION")
        super.onActivityResult(requestCode, resultCode, data)
        if (requestCode == CHOIX_FICHIER && resultCode == RESULT_OK) data?.data?.let { importer(it) }
    }

    // ------------------------------------------------------------------ Code PIN

    private fun afficherPin(message: String? = null) {
        ecran = Ecran.PIN
        pinSaisi = StringBuilder()
        val racine = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER_HORIZONTAL
            setBackgroundColor(MARINE)
            setPadding(dp(24), dp(36), dp(24), dp(20))
        }
        racine.addView(FrameLayout(this).apply {
            background = Charte.arrondi(this@MainActivity, Color.WHITE, 18)
            setPadding(dp(14), dp(10), dp(14), dp(10))
            addView(logo(110))
        })
        racine.addView(Charte.texte(this, "Bonjour " + reglages.commercial.ifBlank { "" }, 20f, Color.WHITE, true).apply { setPadding(0, dp(18), 0, 0) })
        if (reglages.teteDePont.isNotBlank()) {
            racine.addView(Charte.texte(this, "Tête de pont : " + reglages.teteDePont, 14f, Color.parseColor("#B9C8E6")))
        }
        racine.addView(Charte.texte(this, "Entrez votre code PIN", 15f, Color.WHITE).apply { setPadding(0, dp(18), 0, dp(10)) })

        val ligne = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER }
        points = (0 until 4).map {
            View(this).apply {
                layoutParams = LinearLayout.LayoutParams(dp(18), dp(18)).apply { setMargins(dp(10), 0, dp(10), 0) }
            }.also { ligne.addView(it) }
        }
        racine.addView(ligne)
        messagePin = Charte.texte(this, message ?: "", 14f, Color.parseColor("#FFC27A"), true).apply {
            gravity = Gravity.CENTER
            setPadding(0, dp(12), 0, dp(6))
            minHeight = dp(44)
        }
        racine.addView(messagePin)

        val touches = listOf("1", "2", "3", "4", "5", "6", "7", "8", "9", "", "0", "⌫")
        val clavier = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        touches.chunked(3).forEach { rangee ->
            val r = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER }
            rangee.forEach { t ->
                val b = Button(this).apply {
                    text = t
                    textSize = 26f
                    setTextColor(Color.WHITE)
                    isAllCaps = false
                    stateListAnimator = null
                    background = if (t.isEmpty()) null else Charte.arrondi(this@MainActivity, Color.parseColor("#1A4290"), 40)
                    layoutParams = LinearLayout.LayoutParams(dp(78), dp(78)).apply { setMargins(dp(12), dp(8), dp(12), dp(8)) }
                    isEnabled = t.isNotEmpty()
                    setOnClickListener { touchePin(t) }
                }
                r.addView(b)
            }
            clavier.addView(r)
        }
        racine.addView(clavier)
        dessinerPoints()
        setContentView(ScrollView(this).apply { isFillViewport = true; setBackgroundColor(MARINE); addView(racine) })
    }

    private fun dessinerPoints() {
        points.forEachIndexed { i, v ->
            v.background = Charte.arrondi(this, if (i < pinSaisi.length) ORANGE else Color.parseColor("#33FFFFFF"), 9)
        }
    }

    private fun touchePin(t: String) {
        if (occupe) return
        if (t == "⌫") {
            if (pinSaisi.isNotEmpty()) pinSaisi.deleteCharAt(pinSaisi.length - 1)
        } else if (pinSaisi.length < 4) {
            pinSaisi.append(t)
        }
        dessinerPoints()
        if (pinSaisi.length == 4) verifierPin(pinSaisi.toString())
    }

    private fun verifierPin(pin: String) {
        occupe = true
        messagePin?.text = "Vérification…"
        enFond({ Api.connexion(reglages, pin) }) { rep ->
            occupe = false
            if (rep.ok && rep.json != null) {
                reglages.session = rep.json.optString("session")
                reglages.sessionExpire = System.currentTimeMillis() + SESSION_MS
                Api.appliquerProfil(reglages, rep.json)
                reglages.arrierePlanDepuis = 0
                afficherAccueil()
                envoyerFile(silencieux = true)
            } else {
                pinSaisi = StringBuilder()
                dessinerPoints()
                messagePin?.text = rep.message
                if (rep.statut == 401) {
                    // Jeton remplacé ou accès retiré : un nouveau fichier est nécessaire
                    afficherConfiguration(rep.message)
                }
            }
        }
    }

    // ------------------------------------------------------------------ Accueil : deux gros boutons, rien d'autre

    private fun afficherAccueil() {
        ecran = Ecran.ACCUEIL
        val (racine, contenu) = page(reglages.commercial.ifBlank { "SYDRACI" }, verrou = true)

        val enAttente = FileDemandes.toutes(this)
        if (enAttente.isNotEmpty()) {
            val enErreur = enAttente.count { it.erreur.isNotEmpty() }
            contenu.addView(bandeau(
                if (enErreur > 0) "$enErreur demande(s) refusée(s) : touchez pour voir"
                else "${enAttente.size} demande(s) en attente de réseau : elles partiront toutes seules",
                if (enErreur > 0) ROUGE else ORANGE,
            ).apply { setOnClickListener { afficherHistorique() } })
        }

        contenu.addView(grosBouton("ACHAT UV", "↑", ORANGE) { afficherFormulaire("achat") })
        contenu.addView(grosBouton("RETRAIT", "↓", MARINE) { afficherFormulaire("retrait") })
        contenu.addView(Charte.bouton(this, "Mes demandes du jour", Color.WHITE, MARINE, BORDURE).apply {
            (layoutParams as LinearLayout.LayoutParams).topMargin = dp(20)
            setOnClickListener { afficherHistorique() }
        })
        setContentView(racine)
    }

    private fun grosBouton(titre: String, fleche: String, couleur: Int, action: () -> Unit): View =
        LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            gravity = Gravity.CENTER
            background = Charte.arrondi(this@MainActivity, couleur, 22)
            layoutParams = LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(150)).apply { topMargin = dp(16) }
            isClickable = true
            contentDescription = titre
            setOnClickListener { action() }
            addView(Charte.texte(this@MainActivity, fleche, 44f, Color.WHITE, true).apply { setPadding(0, 0, dp(16), 0) })
            addView(Charte.texte(this@MainActivity, titre, 28f, Color.WHITE, true))
        }

    // ------------------------------------------------------------------ Formulaire : numéro, montant, Envoyer

    private var nomChoisi = ""

    private fun afficherFormulaire(type: String) {
        ecran = Ecran.FORMULAIRE
        typeForm = type
        nomChoisi = ""
        val achat = type == "achat"
        val couleur = if (achat) ORANGE else MARINE
        val (racine, contenu) = page(if (achat) "Achat UV" else "Retrait", couleur)

        contenu.addView(Charte.etiquette(this, "NUMÉRO DU PDV"))
        val ligne = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL }
        val numero = Charte.champ(this, "8 chiffres", InputType.TYPE_CLASS_PHONE).apply {
            textSize = 24f
            layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f)
        }
        champNumero = numero
        ligne.addView(numero)
        ligne.addView(Button(this).apply {
            text = "Contacts"
            isAllCaps = false
            textSize = 15f
            setTextColor(BLEU)
            stateListAnimator = null
            background = Charte.arrondi(this@MainActivity, Color.WHITE, 10, BORDURE)
            layoutParams = LinearLayout.LayoutParams(ViewGroup.LayoutParams.WRAP_CONTENT, dp(56)).apply { leftMargin = dp(8) }
            setPadding(dp(14), 0, dp(14), 0)
            setOnClickListener { choisirContact() }
        })
        contenu.addView(ligne)
        val nomPdv = Charte.texte(this, "", 14f, GRIS).apply { setPadding(dp(4), dp(6), 0, 0) }
        contenu.addView(nomPdv)
        etiquetteNom = nomPdv

        contenu.addView(Charte.etiquette(this, "MONTANT (FCFA)"))
        val montant = Charte.champ(this, "Ex. 1500000", InputType.TYPE_CLASS_NUMBER).apply { textSize = 24f }
        contenu.addView(montant)
        val apercu = Charte.texte(this, "", 16f, couleur, true).apply { setPadding(dp(4), dp(6), 0, 0) }
        contenu.addView(apercu)
        montant.addTextChangedListener(object : TextWatcher {
            override fun beforeTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {}
            override fun onTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {}
            override fun afterTextChanged(s: Editable?) {
                val v = s.toString().filter { it.isDigit() }.toLongOrNull()
                apercu.text = if (v == null) "" else Numeros.montant(v)
            }
        })

        contenu.addView(Charte.bouton(this, "Envoyer", couleur).apply {
            textSize = 19f
            minHeight = dp(60)
            (layoutParams as LinearLayout.LayoutParams).topMargin = dp(28)
            setOnClickListener {
                val n = Numeros.numero8(numero.text.toString())
                val m = montant.text.toString().filter { it.isDigit() }.toLongOrNull()
                when {
                    !Numeros.estValide(n) -> numero.error = "Numéro invalide : 8 chiffres commençant par 5, 6, 7, 8 ou 9."
                    m == null || m < 100 -> montant.error = "Indiquez le montant."
                    m > 100_000_000L -> montant.error = "Montant trop grand (100 millions au plus)."
                    else -> confirmer(n, nomPourNumero(n), m)
                }
            }
        })
        setContentView(racine)
        numero.requestFocus()
    }

    private var etiquetteNom: TextView? = null

    /** Nom du PDV : celui choisi dans les contacts, sinon celui du portefeuille. */
    private fun nomPourNumero(n: String): String =
        nomChoisi.takeIf { it.isNotBlank() } ?: reglages.portefeuille().firstOrNull { it.numero == n }?.nom ?: ""

    /** Une seule confirmation, avec l'alerte « milliers ? » si le montant est très petit. */
    private fun confirmer(numero: String, nom: String, montant: Long) {
        val petit = montant <= reglages.petitMontantMax
        val horsPortefeuille = reglages.portefeuille().isNotEmpty() && reglages.portefeuille().none { it.numero == numero }
        val msg = StringBuilder()
            .append(if (typeForm == "achat") "ACHAT UV" else "RETRAIT").append("\n\n")
            .append(Numeros.montant(montant)).append("\n")
            .append("PDV ").append(Numeros.affiche(numero)).append(if (nom.isNotBlank()) "\n$nom" else "")
        if (petit) msg.append("\n\n⚠ Montant très petit : ce n'est pas des milliers ?")
        if (horsPortefeuille) msg.append("\n\n⚠ Ce PDV n'est pas dans votre portefeuille.")
        AlertDialog.Builder(this)
            .setTitle("Envoyer cette demande ?")
            .setMessage(msg.toString())
            .setPositiveButton(if (petit) "Oui, " + Numeros.montant(montant) else "Envoyer") { _, _ ->
                val d = DemandeLocale.nouvelle(typeForm, numero, nom, montant, petit)
                FileDemandes.ajouter(this, d)
                envoyerNouvelle(d)
            }
            .setNegativeButton("Corriger", null)
            .show()
    }

    private fun envoyerNouvelle(d: DemandeLocale) {
        val attente = attente("Envoi…")
        enFond({ Envoi.viderFile(applicationContext) }) { res ->
            attente.dismiss()
            val encore = FileDemandes.toutes(this).firstOrNull { it.clientId == d.clientId }
            when {
                encore == null -> afficherResultat(d, res.acceptees.lastOrNull(), null)
                encore.erreur.isNotEmpty() -> afficherResultat(d, null, encore.erreur)
                res.bilan == Envoi.Bilan.SESSION -> {
                    Toast.makeText(this, "Demande gardée : elle partira après votre code PIN.", Toast.LENGTH_LONG).show()
                    afficherPin(res.message)
                }
                else -> afficherResultat(d, null, null)
            }
        }
    }

    // ------------------------------------------------------------------ Résultat

    /** [reference] non nulle = acceptée ; [erreur] = refusée par la caisse ; sinon en attente de réseau. */
    private fun afficherResultat(d: DemandeLocale, reference: String?, erreur: String?) {
        ecran = Ecran.RESULTAT
        val (racine, contenu) = page(null)
        contenu.gravity = Gravity.CENTER_HORIZONTAL
        val (symbole, couleur, titre) = when {
            reference != null -> Triple("✓", VERT, "Envoyée")
            erreur != null -> Triple("✕", ROUGE, "Refusée")
            else -> Triple("⏳", ORANGE, "En attente de réseau")
        }
        contenu.addView(Charte.espace(this, 40))
        contenu.addView(Charte.texte(this, symbole, 72f, couleur, true).apply { gravity = Gravity.CENTER })
        contenu.addView(Charte.texte(this, titre, 26f, TEXTE, true).apply { gravity = Gravity.CENTER })
        contenu.addView(Charte.texte(this, d.libelleType + " · " + Numeros.montant(d.montant) + "\nPDV " + Numeros.affiche(d.pdvNumero), 17f, TEXTE).apply {
            gravity = Gravity.CENTER
            setPadding(0, dp(14), 0, 0)
        })
        val detail = when {
            reference != null -> "Réf. $reference · SMS envoyé à la tête de pont"
            erreur != null -> erreur
            else -> "Elle partira toute seule au retour du réseau. Ne la refaites pas."
        }
        contenu.addView(Charte.texte(this, detail, 14f, if (erreur != null) ROUGE else GRIS).apply { gravity = Gravity.CENTER; setPadding(0, dp(10), 0, 0) })
        contenu.addView(Charte.espace(this, 30))
        contenu.addView(Charte.bouton(this, "Terminé", MARINE).apply { minHeight = dp(60); setOnClickListener { afficherAccueil() } })
        setContentView(racine)
    }

    // ------------------------------------------------------------------ Mes demandes du jour

    private fun afficherHistorique() {
        ecran = Ecran.HISTORIQUE
        val (racine, contenu) = page("Mes demandes du jour")
        val jourIso = Numeros.aujourdhui()

        val locales = FileDemandes.toutes(this)
        if (locales.isNotEmpty()) {
            contenu.addView(Charte.etiquette(this, "PAS ENCORE ARRIVÉES À LA CAISSE"))
            locales.forEach { d -> contenu.addView(carteLocale(d)) }
            contenu.addView(Charte.bouton(this, "Renvoyer maintenant", ORANGE).apply { setOnClickListener { envoyerFile(silencieux = false) } })
        }

        val zone = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        zone.addView(ProgressBar(this))
        contenu.addView(zone)
        setContentView(racine)

        enFond({ Api.demandes(reglages, jourIso) }) { rep ->
            if (ecran != Ecran.HISTORIQUE) return@enFond
            zone.removeAllViews()
            if (rep.sessionExpiree) { reglages.fermerSession(); afficherPin(rep.message); return@enFond }
            if (!rep.ok) { zone.addView(bandeau(rep.message, ROUGE)); return@enFond }
            val liste = rep.json?.optJSONArray("demandes")
            if (liste == null || liste.length() == 0) {
                zone.addView(Charte.texte(this, "Aucune demande aujourd'hui.", 16f, GRIS).apply { gravity = Gravity.CENTER; setPadding(0, dp(30), 0, 0) })
                return@enFond
            }
            var achats = 0L
            var retraits = 0L
            for (i in 0 until liste.length()) {
                val o = liste.getJSONObject(i)
                if (o.optString("statut") != "rejetee") {
                    if (o.optString("type") == "achat") achats += o.optLong("montant") else retraits += o.optLong("montant")
                }
            }
            zone.addView(Charte.carte(this).apply {
                addView(ligneInfo("Achats UV", Numeros.montant(achats), ORANGE))
                addView(ligneInfo("Retraits", Numeros.montant(retraits), MARINE))
            })
            for (i in 0 until liste.length()) zone.addView(carteServeur(liste.getJSONObject(i)))
        }
    }

    private fun carteServeur(o: JSONObject): View = Charte.carte(this).apply {
        val achat = o.optString("type") == "achat"
        val haut = LinearLayout(this@MainActivity).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL }
        haut.addView(Charte.texte(this@MainActivity, Numeros.montant(o.optLong("montant")), 18f, if (achat) ORANGE else MARINE, true)
            .apply { layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f) })
        val statut = o.optString("statut")
        haut.addView(Charte.pastille(this@MainActivity, o.optString("statut_libelle", statut),
            when (statut) { "validee" -> VERT; "rejetee" -> ROUGE; else -> ORANGE }))
        addView(haut)
        val nom = o.optString("nom_contact").takeIf { it.isNotBlank() && it != "null" }
        addView(Charte.texte(this@MainActivity,
            (if (achat) "Achat UV" else "Retrait") + " · " + o.optString("heure") + " · " + Numeros.affiche(o.optString("pdv_numero")) + (if (nom != null) " · $nom" else ""),
            14f, GRIS).apply { setPadding(0, dp(4), 0, 0) })
        val motif = o.optString("motif_rejet").takeIf { it.isNotBlank() && it != "null" }
        if (statut == "rejetee" && motif != null) addView(Charte.texte(this@MainActivity, "Motif : $motif", 13f, ROUGE))
    }

    private fun carteLocale(d: DemandeLocale): View = Charte.carte(this).apply {
        background = Charte.arrondi(this@MainActivity, if (d.erreur.isNotEmpty()) Color.parseColor("#FDECEC") else JAUNE_FOND, 14, BORDURE)
        addView(Charte.texte(this@MainActivity, Numeros.montant(d.montant), 18f, if (d.type == "achat") ORANGE else MARINE, true))
        addView(Charte.texte(this@MainActivity, d.libelleType + " · " + Numeros.heure(d.creeLe) + " · " + Numeros.affiche(d.pdvNumero), 14f, GRIS))
        addView(Charte.texte(this@MainActivity, d.erreur.ifEmpty { "En attente de réseau" }, 13f, if (d.erreur.isNotEmpty()) ROUGE else GRIS))
        if (d.erreur.isNotEmpty()) {
            addView(TextView(this@MainActivity).apply {
                text = "Supprimer"
                textSize = 15f
                setTextColor(ROUGE)
                setTypeface(typeface, Typeface.BOLD)
                setPadding(0, dp(10), 0, dp(4))
                setOnClickListener {
                    AlertDialog.Builder(this@MainActivity)
                        .setMessage("Supprimer cette demande ? Elle n'est pas dans la caisse.")
                        .setPositiveButton("Supprimer") { _, _ -> FileDemandes.retirer(this@MainActivity, d.clientId); afficherHistorique() }
                        .setNegativeButton("Annuler", null)
                        .show()
                }
            })
        }
    }

    private fun envoyerFile(silencieux: Boolean) {
        if (FileDemandes.aEnvoyer(this).isEmpty()) {
            if (!silencieux) afficherHistorique()
            return
        }
        enFond({ Envoi.viderFile(applicationContext) }) { res ->
            if (res.acceptees.isNotEmpty()) {
                Toast.makeText(this, "${res.acceptees.size} demande(s) en attente envoyée(s).", Toast.LENGTH_LONG).show()
            } else if (!silencieux && res.message.isNotEmpty()) {
                Toast.makeText(this, res.message, Toast.LENGTH_LONG).show()
            }
            if (res.bilan == Envoi.Bilan.SESSION && ecran != Ecran.PIN) afficherPin(res.message)
            else when (ecran) {
                Ecran.ACCUEIL -> afficherAccueil()
                Ecran.HISTORIQUE -> afficherHistorique()
                else -> {}
            }
        }
    }

    // ------------------------------------------------------------------ Contacts : portefeuille + répertoire (si autorisé)

    /** Un seul bouton « Contacts » : le portefeuille, plus le répertoire du téléphone si le commercial l'autorise. */
    private fun choisirContact() {
        if (Repertoire.autorise(this)) {
            enFond({ Repertoire.lire(applicationContext) }) { contacts -> afficherListe(fusionner(contacts), proposerRepertoire = false) }
            return
        }
        val portefeuille = reglages.portefeuille()
        if (portefeuille.isEmpty()) demanderRepertoire() else afficherListe(portefeuille, proposerRepertoire = true)
    }

    private fun fusionner(contacts: List<Contact>): List<Contact> {
        val p = reglages.portefeuille()
        val vus = p.map { it.numero }.toSet()
        return p + contacts.filter { it.numero !in vus }
    }

    private fun demanderRepertoire() {
        if (Build.VERSION.SDK_INT >= 23) requestPermissions(arrayOf(Manifest.permission.READ_CONTACTS), DEMANDE_CONTACTS)
    }

    override fun onRequestPermissionsResult(requestCode: Int, permissions: Array<out String>, grantResults: IntArray) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        if (requestCode != DEMANDE_CONTACTS) return
        if (Repertoire.autorise(this)) {
            choisirContact()
        } else if (Build.VERSION.SDK_INT >= 23 && !shouldShowRequestPermissionRationale(Manifest.permission.READ_CONTACTS)) {
            AlertDialog.Builder(this)
                .setMessage("Accès aux contacts refusé. Tapez le numéro, ou autorisez l'accès dans les réglages du téléphone.")
                .setPositiveButton("Réglages") { _, _ ->
                    startActivity(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", packageName, null)))
                }
                .setNegativeButton("Fermer", null)
                .show()
        } else {
            Toast.makeText(this, "Accès refusé : tapez le numéro.", Toast.LENGTH_LONG).show()
        }
    }

    /** Liste avec recherche ; ★ = PDV de mon portefeuille. Le choix remplit le numéro (et le nom du PDV). */
    private fun afficherListe(contacts: List<Contact>, proposerRepertoire: Boolean) {
        if (contacts.isEmpty()) {
            Toast.makeText(this, "Aucun numéro malien dans vos contacts : tapez le numéro.", Toast.LENGTH_LONG).show()
            return
        }
        val portefeuille = reglages.portefeuille().map { it.numero }.toSet()
        val boite = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setPadding(dp(16), dp(8), dp(16), 0) }
        val recherche = Charte.champ(this, "Rechercher un nom ou un numéro")
        boite.addView(recherche)
        val liste = ListView(this).apply { layoutParams = LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(380)) }
        boite.addView(liste)
        var affiches = contacts
        fun libelle(c: Contact) = (if (c.numero in portefeuille) "★ " else "") + c.nom + "\n" + Numeros.affiche(c.numero)
        fun remplir() { liste.adapter = ArrayAdapter(this, android.R.layout.simple_list_item_1, affiches.map { libelle(it) }) }
        remplir()
        val b = AlertDialog.Builder(this).setTitle("Choisir le PDV").setView(boite).setNegativeButton("Fermer", null)
        if (proposerRepertoire) b.setNeutralButton("Mon répertoire") { _, _ -> demanderRepertoire() }
        val dialogue = b.create()
        recherche.addTextChangedListener(object : TextWatcher {
            override fun beforeTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {}
            override fun onTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {}
            override fun afterTextChanged(s: Editable?) {
                val q = s.toString().trim().lowercase(Locale.FRANCE)
                val chiffres = q.filter { it.isDigit() }
                affiches = if (q.isEmpty()) contacts else contacts.filter {
                    it.nom.lowercase(Locale.FRANCE).contains(q) || (chiffres.isNotEmpty() && it.numero.contains(chiffres))
                }
                remplir()
            }
        })
        liste.setOnItemClickListener { _, _, position, _ ->
            val c = affiches[position]
            champNumero?.setText(Numeros.affiche(c.numero))
            champNumero?.error = null
            nomChoisi = if (c.nom != c.numero) c.nom else ""
            etiquetteNom?.text = nomChoisi
            dialogue.dismiss()
        }
        dialogue.show()
    }

    // ------------------------------------------------------------------ Outils d'interface

    /** Page avec bandeau de titre (logo + titre) et contenu défilant. */
    private fun page(titre: String?, couleur: Int = MARINE, verrou: Boolean = false): Pair<View, LinearLayout> {
        val racine = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setBackgroundColor(FOND) }
        if (titre != null) {
            window.statusBarColor = couleur
            val barre = LinearLayout(this).apply {
                orientation = LinearLayout.HORIZONTAL
                gravity = Gravity.CENTER_VERTICAL
                setBackgroundColor(couleur)
                setPadding(dp(12), dp(12), dp(16), dp(12))
            }
            if (ecran != Ecran.ACCUEIL) {
                barre.addView(TextView(this).apply {
                    text = "←"
                    textSize = 22f
                    setTextColor(Color.WHITE)
                    setPadding(dp(4), 0, dp(14), 0)
                    setOnClickListener { afficherAccueil() }
                })
            }
            barre.addView(FrameLayout(this).apply {
                background = Charte.arrondi(this@MainActivity, Color.WHITE, 8)
                setPadding(dp(4), dp(2), dp(4), dp(2))
                addView(logo(34))
            })
            barre.addView(Charte.texte(this, titre, 19f, Color.WHITE, true).apply {
                setPadding(dp(12), 0, 0, 0)
                layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f)
            })
            if (verrou) {
                // Verrouiller : ferme la session, le code PIN sera redemandé
                barre.addView(TextView(this).apply {
                    text = "Verrouiller"
                    textSize = 14f
                    setTextColor(Color.WHITE)
                    background = Charte.arrondi(this@MainActivity, Color.parseColor("#33FFFFFF"), 18)
                    setPadding(dp(14), dp(8), dp(14), dp(8))
                    setOnClickListener {
                        enFond({ Api.deconnexion(reglages) }) { }
                        reglages.fermerSession()
                        afficherPin()
                    }
                })
            }
            racine.addView(barre)
        } else {
            window.statusBarColor = MARINE
        }
        val contenu = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(dp(16), dp(16), dp(16), dp(24))
        }
        racine.addView(ScrollView(this).apply {
            isFillViewport = true
            layoutParams = LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, 0, 1f)
            addView(contenu)
        })
        return racine to contenu
    }

    private fun logo(hauteurDp: Int): ImageView = ImageView(this).apply {
        setImageResource(R.drawable.logo_sydraci)
        adjustViewBounds = true
        layoutParams = FrameLayout.LayoutParams(ViewGroup.LayoutParams.WRAP_CONTENT, dp(hauteurDp)).apply { gravity = Gravity.CENTER }
        contentDescription = "SYDRACI Distribution"
    }

    private fun bandeau(texte: String, couleur: Int): TextView = Charte.texte(this, texte, 14f, couleur, true).apply {
        background = Charte.arrondi(this@MainActivity, Color.argb(28, Color.red(couleur), Color.green(couleur), Color.blue(couleur)), 10)
        setPadding(dp(12), dp(10), dp(12), dp(10))
        layoutParams = LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT).apply { topMargin = dp(12) }
    }

    private fun ligneInfo(cle: String, valeur: String, couleur: Int = TEXTE): View = LinearLayout(this).apply {
        orientation = LinearLayout.HORIZONTAL
        setPadding(0, dp(4), 0, dp(4))
        addView(Charte.texte(this@MainActivity, cle, 14f, GRIS).apply { layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f) })
        addView(Charte.texte(this@MainActivity, valeur, 15f, couleur, true).apply { gravity = Gravity.END })
    }

    private fun attente(message: String): AlertDialog =
        AlertDialog.Builder(this)
            .setView(LinearLayout(this).apply {
                orientation = LinearLayout.HORIZONTAL
                gravity = Gravity.CENTER_VERTICAL
                setPadding(dp(24), dp(20), dp(24), dp(20))
                addView(ProgressBar(this@MainActivity))
                addView(Charte.texte(this@MainActivity, message, 16f).apply { setPadding(dp(16), 0, 0, 0) })
            })
            .setCancelable(false)
            .show()

    /** Travail réseau hors du fil principal, résultat appliqué sur l'interface (si l'activité vit encore). */
    private fun <T> enFond(travail: () -> T, ensuite: (T) -> Unit) {
        Thread {
            val r = travail()
            runOnUiThread { if (!isFinishing && !isDestroyed) ensuite(r) }
        }.start()
    }

    private fun dp(v: Int): Int = Charte.dp(this, v)

    companion object {
        private const val CHOIX_FICHIER = 11
        private const val DEMANDE_CONTACTS = 12
        private const val VERROU_MS = 5 * 60 * 1000L
        private const val SESSION_MS = 12 * 3600 * 1000L - 5 * 60 * 1000L
    }
}
