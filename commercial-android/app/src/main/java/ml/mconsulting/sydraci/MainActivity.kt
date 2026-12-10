package ml.mconsulting.sydraci

import android.Manifest
import android.app.Activity
import android.app.AlertDialog
import android.content.Intent
import android.content.pm.PackageInstaller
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
import android.widget.Button
import android.widget.EditText
import android.widget.FrameLayout
import android.widget.ImageView
import android.widget.LinearLayout
import android.widget.ProgressBar
import android.widget.ScrollView
import android.widget.TextView
import android.widget.Toast
import org.json.JSONObject
import android.content.res.ColorStateList
import android.graphics.drawable.RippleDrawable
import ml.mconsulting.sydraci.Charte.BLEU
import ml.mconsulting.sydraci.Charte.BLEU_CLAIR
import ml.mconsulting.sydraci.Charte.BRUN
import ml.mconsulting.sydraci.Charte.DESACTIVE
import ml.mconsulting.sydraci.Charte.ORANGE_FONCE
import ml.mconsulting.sydraci.Charte.SEPARATEUR
import ml.mconsulting.sydraci.Charte.TOUCHE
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
 *   Première fois : numéro de téléphone → code reçu par SMS → code PIN choisi (deux fois).
 *   Ensuite : Code PIN → Accueil (Envoi UV / Retour / Versement / Mes demandes)
 *   → Formulaire → Récapitulatif → Résultat (référence de la demande, SMS envoyé à la tête de pont par la caisse).
 */
class MainActivity : Activity() {

    // Ordre important : tout ce qui suit ACCUEIL demande une session (verrouillage après 5 minutes)
    private enum class Ecran { NUMERO, CODE_SMS, CHOIX_PIN, CONFIRMATION_PIN, PIN, ACCUEIL, FORMULAIRE, CONFIRMATION, RESULTAT, HISTORIQUE, REPORTING, PARAMETRES, MISE_A_JOUR }

    private lateinit var reglages: Reglages
    private var ecran = Ecran.NUMERO
    private var occupe = false

    // Clavier (numéro, code SMS, code PIN)
    private var saisie = StringBuilder()
    private var longueurSaisie = 4
    private var saisieVisible = false
    private var cases: List<TextView> = emptyList()
    private var messageClavier: TextView? = null
    private var boutonValider: Button? = null
    private var auComplet: (String) -> Unit = {}

    // Activation en cours (rien n'est enregistré avant la réponse de la caisse)
    private var actTelephone = ""
    private var actCode = ""
    private var actPin = ""

    // Formulaire en cours (gardé si le commercial part choisir un contact)
    private var typeForm = "achat"
    private var champNumero: EditText? = null


    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        reglages = Reglages(this)
        window.statusBarColor = MARINE
        demarrer()
    }

    override fun onStop() {
        super.onStop()
        reglages.arrierePlanDepuis = System.currentTimeMillis()
    }

    override fun onRestart() {
        super.onRestart()
        // Téléphone posé plus de 5 minutes : on redemande le code PIN
        val depuis = reglages.arrierePlanDepuis
        if (ecran >= Ecran.ACCUEIL && depuis > 0 && System.currentTimeMillis() - depuis > VERROU_MS) {
            afficherPin()
        }
    }

    @Deprecated("Navigation retour simple, sans AndroidX")
    override fun onBackPressed() {
        if (menuOuvert) { fermerMenu(); return }
        when (ecran) {
            Ecran.FORMULAIRE, Ecran.CONFIRMATION, Ecran.RESULTAT, Ecran.HISTORIQUE,
            Ecran.REPORTING, Ecran.PARAMETRES, Ecran.MISE_A_JOUR -> retour()
            Ecran.CODE_SMS -> afficherNumero()
            Ecran.CHOIX_PIN -> afficherCodeSms()
            Ecran.CONFIRMATION_PIN -> afficherChoixPin()
            else -> @Suppress("DEPRECATION") super.onBackPressed()
        }
    }

    /** Retour de l'installateur d'Android (menu « Mise à jour »). */
    override fun onNewIntent(intent: Intent?) {
        super.onNewIntent(intent)
        if (intent?.action == MiseAJour.ACTION_RESULTAT) resultatInstallation(intent)
    }

    private fun demarrer() {
        if (reglages.estActive) afficherPin() else afficherNumero()
    }

    // ------------------------------------------------------------------ Activation : numéro → code SMS → code PIN

    private fun afficherNumero(message: String? = null) {
        ecran = Ecran.NUMERO
        clavier(
            titre = "Bienvenue sur SYDRACI",
            consigne = "Tapez votre numéro privé (pas le numéro CI) : vous allez recevoir un code par SMS.",
            longueur = 8, visible = true, message = message,
            depart = actTelephone.ifEmpty { reglages.telephone },
            validation = "Recevoir le code par SMS",
        ) { numero -> demanderCode(numero) }
    }

    private fun demanderCode(numero: String) {
        occupe = true
        messageClavier?.text = "Envoi du code…"
        enFond({ Api.activation(reglages, numero) }) { rep ->
            occupe = false
            if (rep.ok) {
                actTelephone = numero
                actCode = ""
                actPin = ""
                afficherCodeSms(rep.json?.optString("message"))
            } else if (ecran == Ecran.CODE_SMS) {
                messageClavier?.text = rep.message
            } else {
                afficherNumero(rep.message)
            }
        }
    }

    private fun afficherCodeSms(message: String? = null) {
        ecran = Ecran.CODE_SMS
        clavier(
            titre = "Code reçu par SMS",
            consigne = "Tapez les 6 chiffres envoyés au " + Numeros.affiche(actTelephone) + ".",
            longueur = 6, visible = true, message = message,
            liens = listOf(
                "Renvoyer le code" to { if (!occupe) demanderCode(actTelephone) },
                "Changer de numéro" to { afficherNumero() },
            ),
        ) { code ->
            actCode = code
            if (actPin.isNotEmpty()) activer() else afficherChoixPin()
        }
    }

    private fun afficherChoixPin(message: String? = null) {
        ecran = Ecran.CHOIX_PIN
        actPin = ""
        clavier(
            titre = "Choisissez votre code PIN",
            consigne = "4 chiffres, que vous seul connaissez. Il sera demandé à chaque ouverture.",
            longueur = 4, visible = false, message = message,
        ) { pin ->
            if (pinTropSimple(pin)) afficherChoixPin("Code trop simple (1234, 0000…) : choisissez-en un autre.")
            else afficherConfirmationPin(pin)
        }
    }

    private fun afficherConfirmationPin(choisi: String) {
        ecran = Ecran.CONFIRMATION_PIN
        clavier(
            titre = "Retapez votre code PIN",
            consigne = "Pour être sûr de ne pas vous tromper.",
            longueur = 4, visible = false,
        ) { pin ->
            if (pin != choisi) {
                afficherChoixPin("Les deux codes sont différents : recommencez.")
            } else {
                actPin = pin
                activer()
            }
        }
    }

    private fun activer() {
        occupe = true
        messageClavier?.text = "Activation…"
        enFond({ Api.confirmerActivation(reglages, actTelephone, actCode, actPin) }) { rep ->
            occupe = false
            val json = rep.json
            if (rep.ok && json != null) {
                reglages.jeton = json.optString("jeton")
                reglages.telephone = actTelephone
                reglages.session = json.optString("session")
                reglages.sessionExpire = System.currentTimeMillis() + SESSION_MS
                reglages.arrierePlanDepuis = 0
                Api.appliquerProfil(reglages, json)
                actCode = ""
                actPin = ""
                Toast.makeText(this, "Téléphone activé. Retenez bien votre code PIN.", Toast.LENGTH_LONG).show()
                afficherAccueil()
                envoyerFile(silencieux = true)
                return@enFond
            }
            when (rep.code) {
                "pin_simple" -> afficherChoixPin(rep.message)
                "code_faux", "code_expire" -> { actCode = ""; afficherCodeSms(rep.message) }
                else -> if (rep.reseau) afficherCodeSms(rep.message) else afficherNumero(rep.message)
            }
        }
    }

    /** Même règle que la caisse : pas 4 chiffres identiques, ni 1234 / 4321. */
    private fun pinTropSimple(pin: String): Boolean =
        pin.toSet().size == 1 || pin == "1234" || pin == "4321"

    // ------------------------------------------------------------------ Code PIN (chaque ouverture)

    private fun afficherPin(message: String? = null) {
        ecran = Ecran.PIN
        clavier(
            titre = "Bonjour " + reglages.commercial,
            consigne = null,
            longueur = 4, visible = false, message = message,
            liens = listOf("Code oublié ?" to {
                AlertDialog.Builder(this)
                    .setTitle("Code PIN oublié")
                    .setMessage("Appelez votre tête de pont : elle réinitialise votre accès, puis vous recevez un nouveau code par SMS et choisissez un nouveau code PIN.")
                    .setPositiveButton("OK", null)
                    .show()
                Unit
            }),
        ) { pin -> verifierPin(pin) }
    }

    private fun verifierPin(pin: String) {
        occupe = true
        messageClavier?.text = "Vérification…"
        enFond({ Api.connexion(reglages, pin) }) { rep ->
            occupe = false
            if (rep.ok && rep.json != null) {
                reglages.session = rep.json.optString("session")
                reglages.sessionExpire = System.currentTimeMillis() + SESSION_MS
                Api.appliquerProfil(reglages, rep.json)
                reglages.arrierePlanDepuis = 0
                afficherAccueil()
                envoyerFile(silencieux = true)
            } else if (rep.statut == 401) {
                // Accès réinitialisé par la tête de pont, ou téléphone remplacé : nouvelle activation par SMS
                reglages.desactiver()
                afficherNumero(rep.message)
            } else {
                viderSaisie()
                messageClavier?.text = rep.message
            }
        }
    }

    // ------------------------------------------------------------------ Clavier commun (fond bleu, gros chiffres)

    private fun clavier(
        titre: String,
        consigne: String?,
        longueur: Int,
        visible: Boolean,
        message: String? = null,
        sousTitre: String? = null,
        depart: String = "",
        validation: String? = null,
        liens: List<Pair<String, () -> Unit>> = emptyList(),
        fin: (String) -> Unit,
    ) {
        saisie = StringBuilder(depart.filter { it.isDigit() }.take(longueur))
        longueurSaisie = longueur
        saisieVisible = visible
        auComplet = fin
        // Maquette : fond marine, logo dans un cartouche blanc, titre, points, message, clavier rond
        val racine = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER_HORIZONTAL
            setBackgroundColor(MARINE)
            setPadding(dp(20), dp(34), dp(20), dp(24))
        }
        window.statusBarColor = MARINE
        racine.addView(FrameLayout(this).apply {
            background = Charte.arrondi(this@MainActivity, Color.WHITE, 18)
            setPadding(dp(16), dp(10), dp(16), dp(10))
            addView(logo(if (consigne == null) 120 else 84))
        })
        racine.addView(Charte.texte(this, titre.trim(), 22f, Color.WHITE).apply { typeface = Charte.TITRE; gravity = Gravity.CENTER; setPadding(0, dp(20), 0, 0) })
        if (sousTitre != null) racine.addView(Charte.texte(this, sousTitre, 14f, BLEU_CLAIR).apply { gravity = Gravity.CENTER })
        if (consigne != null) racine.addView(Charte.texte(this, consigne, 15f, BLEU_CLAIR).apply { gravity = Gravity.CENTER; setPadding(0, dp(8), 0, 0) })

        // Cases : points pour un code secret, chiffres pour un numéro ou le code SMS
        val ligne = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER; setPadding(0, dp(22), 0, dp(8)) }
        val large = !visible
        cases = (0 until longueur).map { i ->
            TextView(this).apply {
                gravity = Gravity.CENTER
                textSize = 22f
                setTypeface(typeface, Typeface.BOLD)
                setTextColor(Color.WHITE)
                val taille = if (large) dp(18) else dp(32)
                layoutParams = LinearLayout.LayoutParams(taille, if (large) dp(18) else dp(44)).apply {
                    val marge = if (large) dp(9) else dp(3)
                    setMargins(if (visible && longueur == 8 && i % 2 == 0 && i > 0) dp(9) else marge, 0, marge, 0)
                }
            }.also { ligne.addView(it) }
        }
        racine.addView(ligne)
        messageClavier = Charte.texte(this, message ?: "", 14f, Color.parseColor("#FFC27A"), true).apply {
            gravity = Gravity.CENTER
            setPadding(0, dp(6), 0, dp(10))
            minHeight = dp(36)
        }
        racine.addView(messageClavier)

        val touches = listOf("1", "2", "3", "4", "5", "6", "7", "8", "9", "", "0", "⌫")
        touches.chunked(3).forEach { rangee ->
            val r = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER }
            rangee.forEach { t ->
                r.addView(Button(this).apply {
                    text = t
                    textSize = if (t == "⌫") 22f else 26f
                    typeface = Charte.TITRE
                    setTextColor(Color.WHITE)
                    isAllCaps = false
                    stateListAnimator = null
                    // Chiffres : ronds bleus ; effacer : sans fond (maquette)
                    background = if (t.isEmpty() || t == "⌫") null
                        else RippleDrawable(ColorStateList.valueOf(Color.parseColor("#40FFFFFF")), Charte.arrondi(this@MainActivity, TOUCHE, 39), null)
                    contentDescription = if (t == "⌫") "Effacer un chiffre" else t
                    setPadding(0, 0, 0, 0)
                    layoutParams = LinearLayout.LayoutParams(dp(78), dp(78)).apply { setMargins(dp(11), dp(7), dp(11), dp(7)) }
                    isEnabled = t.isNotEmpty()
                    setOnClickListener { touche(t) }
                })
            }
            racine.addView(r)
        }
        boutonValider = validation?.let { libelle ->
            Charte.bouton(this, libelle, ORANGE).apply { setOnClickListener { valider() } }.also { racine.addView(it) }
        }
        racine.addView(View(this).apply { layoutParams = LinearLayout.LayoutParams(1, 0, 1f) })
        liens.forEach { (libelle, action) ->
            racine.addView(Charte.texte(this, libelle, 14f, BLEU_CLAIR, true).apply {
                gravity = Gravity.CENTER
                paintFlags = paintFlags or android.graphics.Paint.UNDERLINE_TEXT_FLAG
                setPadding(dp(12), dp(12), dp(12), dp(4))
                setOnClickListener { action() }
            })
        }
        dessinerCases()
        setContentView(ScrollView(this).apply {
            isFillViewport = true
            setBackgroundColor(MARINE)
            addView(racine, FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT))
        })
    }

    private fun dessinerCases() {
        cases.forEachIndexed { i, v ->
            if (saisieVisible) {
                v.text = if (i < saisie.length) saisie[i].toString() else ""
                v.background = Charte.arrondi(this, if (i == saisie.length) Color.parseColor("#33FFFFFF") else TOUCHE, 8)
            } else {
                v.text = ""
                v.background = Charte.arrondi(this, if (i < saisie.length) ORANGE else Color.parseColor("#40FFFFFF"), 9)
            }
        }
        boutonValider?.let { it.isEnabled = saisie.length == longueurSaisie; it.alpha = if (it.isEnabled) 1f else 0.5f }
    }

    private fun viderSaisie() {
        saisie = StringBuilder()
        dessinerCases()
    }

    private fun touche(t: String) {
        if (occupe) return
        if (t == "⌫") {
            if (saisie.isNotEmpty()) saisie.deleteCharAt(saisie.length - 1)
        } else if (saisie.length < longueurSaisie) {
            saisie.append(t)
        }
        dessinerCases()
        // Codes : validés dès le dernier chiffre ; numéro : bouton « Recevoir le code »
        if (saisie.length == longueurSaisie && boutonValider == null) valider()
    }

    private fun valider() {
        if (occupe || saisie.length != longueurSaisie) return
        val valeur = saisie.toString()
        if (boutonValider == null && !saisieVisible) viderSaisie()
        auComplet(valeur)
    }

    // ------------------------------------------------------------------ Accueil : deux gros boutons, rien d'autre

    private fun afficherAccueil() {
        ecran = Ecran.ACCUEIL
        val (racine, contenu) = page(reglages.commercial.ifBlank { "SYDRACI" })
        contenu.setPadding(dp(18), dp(20), dp(18), dp(20))

        val enAttente = FileDemandes.toutes(this)
        if (enAttente.isNotEmpty()) {
            val enErreur = enAttente.count { it.erreur.isNotEmpty() }
            contenu.addView(bandeau(
                if (enErreur > 0) "$enErreur demande(s) refusée(s) : touchez pour voir"
                else "${enAttente.size} demande(s) en attente de réseau : elles partiront toutes seules",
                if (enErreur > 0) ROUGE else BRUN,
            ).apply {
                (layoutParams as LinearLayout.LayoutParams).apply { topMargin = 0; bottomMargin = dp(16) }
                setOnClickListener { afficherHistorique() }
            })
        }

        contenu.addView(grosBouton("ENVOI UV", Icone.Sorte.HAUT, ORANGE, 0) { afficherFormulaire("achat") })
        contenu.addView(grosBouton("RETOUR", Icone.Sorte.BAS, MARINE, 14) { afficherFormulaire("retrait") })
        contenu.addView(grosBouton("VERSEMENT", Icone.Sorte.BILLET, VERT, 14) { afficherFormulaire("versement") })
        val mesDemandes = Charte.bouton(this, "Mes demandes du jour", Color.WHITE, MARINE, BORDURE).apply {
            minHeight = dp(56)
            (layoutParams as LinearLayout.LayoutParams).topMargin = dp(20)
            setOnClickListener { afficherHistorique() }
        }
        contenu.addView(mesDemandes)

        // Nouvelle version publiée dans la caisse : bandeau vers le menu « Mise à jour » (vérifié une fois par ouverture)
        val bandeauMaj = bandeau("", BLEU).apply {
            visibility = View.GONE
            (layoutParams as LinearLayout.LayoutParams).apply { topMargin = 0; bottomMargin = dp(16) }
            setOnClickListener { afficherMiseAJour() }
        }
        contenu.addView(bandeauMaj, 0)
        fun montrerMaj() {
            val v = versionDispo ?: return
            if (!v.plusRecente) return
            bandeauMaj.text = "Nouvelle version ${v.nom} disponible : touchez pour mettre à jour"
            bandeauMaj.visibility = View.VISIBLE
        }
        montrerMaj()
        setContentView(avecMenu(racine))
        if (!versionVerifiee) {
            versionVerifiee = true
            enFond({ Api.version(reglages) }) { rep ->
                versionDispo = MiseAJour.Version.depuis(rep.json)
                if (ecran == Ecran.ACCUEIL) montrerMaj()
            }
        }

        // Nombre de demandes du jour (caisse + file d'attente du téléphone)
        enFond({ Api.demandes(reglages, Numeros.aujourdhui()) }) { rep ->
            val liste = rep.json?.optJSONArray("demandes")
            if (ecran == Ecran.ACCUEIL && rep.ok && liste != null) {
                mesDemandes.text = "Mes demandes du jour (" + (liste.length() + FileDemandes.taille(this)) + ")"
            }
        }
    }

    private fun grosBouton(titre: String, fleche: Icone.Sorte, couleur: Int, margeHaut: Int, action: () -> Unit): View =
        LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            gravity = Gravity.CENTER
            background = RippleDrawable(ColorStateList.valueOf(Color.parseColor("#33FFFFFF")), Charte.arrondi(this@MainActivity, couleur, 22), null)
            layoutParams = LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(118)).apply { topMargin = dp(margeHaut) }
            isClickable = true
            contentDescription = titre
            setOnClickListener { action() }
            addView(Icone(this@MainActivity, fleche, Color.WHITE, 2.6f).apply {
                layoutParams = LinearLayout.LayoutParams(dp(44), dp(44)).apply { rightMargin = dp(16) }
            })
            addView(Charte.texte(this@MainActivity, titre, 28f, Color.WHITE).apply { typeface = Charte.TITRE })
        }

    // ------------------------------------------------------------------ Formulaire : numéro, montant, Envoyer

    // Saisie gardée quand on revient de l'écran de confirmation (« Corriger »)
    private var formNumero = ""
    private var formMontant = ""
    private var nomChoisi = ""
    private var contactsOuverts = false
    private var contactsCharges: List<Contact> = emptyList()
    private var zoneContacts: LinearLayout? = null

    private fun afficherFormulaire(type: String, reprise: Boolean = false) {
        ecran = Ecran.FORMULAIRE
        typeForm = type
        if (!reprise) { formNumero = ""; formMontant = ""; nomChoisi = "" }
        contactsOuverts = false
        val versement = type == "versement"
        val accent = accent(type)
        val (racine, contenu) = page(DemandeLocale.libelle(type), accent)
        contenu.setPadding(dp(18), dp(20), dp(18), dp(20))

        if (versement) {
            contenu.addView(Charte.texte(this, "Espèces que vous remettez à votre tête de pont. Elle confirmera la réception dans la caisse.", 15f, GRIS)
                .apply { setPadding(0, 0, 0, dp(4)) })
        }
        val blocPdv = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; visibility = if (versement) View.GONE else View.VISIBLE }
        contenu.addView(blocPdv)
        blocPdv.addView(etiquette("NUMÉRO DU PDV", 0))
        val ligne = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        val numero = champ("8 chiffres", InputType.TYPE_CLASS_PHONE).apply {
            layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f)
            setText(formNumero)
        }
        champNumero = numero
        ligne.addView(numero)
        ligne.addView(Button(this).apply {
            text = "Contacts"
            isAllCaps = false
            textSize = 15f
            setTypeface(typeface, Typeface.BOLD)
            setTextColor(BLEU)
            stateListAnimator = null
            background = Charte.arrondi(this@MainActivity, Color.WHITE, 12, BORDURE)
            layoutParams = LinearLayout.LayoutParams(ViewGroup.LayoutParams.WRAP_CONTENT, ViewGroup.LayoutParams.MATCH_PARENT).apply { leftMargin = dp(8) }
            setPadding(dp(14), 0, dp(14), 0)
            setOnClickListener { basculerContacts() }
        })
        blocPdv.addView(ligne)
        val nomPdv = Charte.texte(this, "", 14f, GRIS).apply { setPadding(0, dp(8), 0, 0); minHeight = dp(28) }
        blocPdv.addView(nomPdv)
        val zone = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            background = Charte.arrondi(this@MainActivity, Color.WHITE, 12, BORDURE)
            visibility = View.GONE
            layoutParams = LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT).apply { topMargin = dp(8) }
        }
        zoneContacts = zone
        blocPdv.addView(zone)

        contenu.addView(etiquette("MONTANT (FCFA)", if (versement) 10 else 18))
        val montant = champ("Ex. 1500000", InputType.TYPE_CLASS_NUMBER).apply { setText(formMontant) }
        contenu.addView(montant)
        val apercu = Charte.texte(this, "", 16f, accent, true).apply { setPadding(0, dp(8), 0, 0); minHeight = dp(30) }
        contenu.addView(apercu)

        val envoyer = Charte.bouton(this, "Envoyer", accent).apply {
            textSize = 19f
            typeface = Charte.TITRE
            minHeight = dp(60)
            (layoutParams as LinearLayout.LayoutParams).topMargin = dp(18)
            setOnClickListener { if (formulaireValide()) afficherConfirmation() }
        }
        contenu.addView(envoyer)

        fun maj() {
            val n = Numeros.numero8(formNumero)
            val numOk = Numeros.estValide(n)
            numero.background = Charte.cadre(this, when {
                numOk -> VERT
                n.length >= 8 -> ROUGE
                else -> BORDURE
            })
            nomPdv.text = if (numOk) nomPourNumero(n) else ""
            val m = formMontant.filter { it.isDigit() }.toLongOrNull()
            apercu.text = if (m == null || m == 0L) "" else Numeros.montant(m)
            val ok = formulaireValide()
            envoyer.isEnabled = ok
            envoyer.background = Charte.arrondi(this, if (ok) accent else DESACTIVE, 14)
            if (contactsOuverts) remplirContacts()
        }
        numero.addTextChangedListener(apres { t -> if (t != formNumero) { formNumero = t; nomChoisi = "" }; maj() })
        montant.addTextChangedListener(apres { t -> formMontant = t; maj() })
        maj()
        setContentView(racine)
        if (versement) montant.requestFocus() else if (formNumero.isEmpty()) numero.requestFocus()
    }

    private fun accent(type: String) = when (type) { "achat" -> ORANGE; "versement" -> VERT; else -> MARINE }

    private fun formulaireValide(): Boolean {
        val m = formMontant.filter { it.isDigit() }.toLongOrNull() ?: 0L
        return (typeForm == "versement" || Numeros.estValide(Numeros.numero8(formNumero))) && m in 100..100_000_000L
    }

    private fun apres(action: (String) -> Unit) = object : TextWatcher {
        override fun beforeTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {}
        override fun onTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {}
        override fun afterTextChanged(s: Editable?) = action(s.toString())
    }

    /** Nom du PDV : celui choisi dans les contacts, sinon celui du portefeuille. */
    private fun nomPourNumero(n: String): String =
        nomChoisi.takeIf { it.isNotBlank() } ?: reglages.portefeuille().firstOrNull { it.numero == n }?.nom ?: ""

    // ------------------------------------------------------------------ Confirmation

    private fun afficherConfirmation() {
        ecran = Ecran.CONFIRMATION
        val versement = typeForm == "versement"
        val accent = accent(typeForm)
        val numero = if (versement) "" else Numeros.numero8(formNumero)
        val montant = formMontant.filter { it.isDigit() }.toLong()
        val nom = if (versement) "" else nomPourNumero(numero)
        val petit = montant <= reglages.petitMontantMax
        val portefeuille = reglages.portefeuille()
        val horsPortefeuille = !versement && portefeuille.isNotEmpty() && portefeuille.none { it.numero == numero }

        val (racine, contenu) = page(DemandeLocale.libelle(typeForm), accent)
        contenu.setPadding(dp(18), dp(22), dp(18), dp(22))
        contenu.addView(Charte.texte(this, "Envoyer cette demande ?", 21f, TEXTE, true))
        contenu.addView(LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            background = Charte.arrondi(this@MainActivity, Color.WHITE, 16, BORDURE)
            setPadding(dp(20), dp(20), dp(20), dp(20))
            layoutParams = LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT).apply { topMargin = dp(14) }
            addView(Charte.texte(this@MainActivity, DemandeLocale.libelle(typeForm), 14f, accent, true))
            addView(Charte.texte(this@MainActivity, Numeros.montant(montant), 34f, TEXTE).apply { typeface = Charte.TITRE; setPadding(0, dp(8), 0, dp(8)) })
            if (versement) addView(Charte.texte(this@MainActivity, "Espèces remises à la tête de pont", 16f))
            else addView(Charte.texte(this@MainActivity, "", 16f).apply {
                text = android.text.SpannableStringBuilder("PDV ").apply {
                    val debut = length
                    append(Numeros.affiche(numero))
                    setSpan(android.text.style.StyleSpan(Typeface.BOLD), debut, length, 0)
                    if (nom.isNotBlank()) append(" ").append(nom)
                }
            })
        })
        if (petit) contenu.addView(alerte("Montant très petit : ce n'est pas des milliers ?"))
        if (horsPortefeuille) contenu.addView(alerte("Ce PDV n'est pas dans votre portefeuille."))
        contenu.addView(View(this).apply { layoutParams = LinearLayout.LayoutParams(1, 0, 1f) })

        val boutons = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            layoutParams = LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT).apply { topMargin = dp(14) }
        }
        boutons.addView(Charte.bouton(this, "Corriger", Color.WHITE, TEXTE, BORDURE).apply {
            minHeight = dp(60)
            layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f)
            setOnClickListener { afficherFormulaire(typeForm, reprise = true) }
        })
        boutons.addView(Charte.bouton(this, "Envoyer", accent).apply {
            minHeight = dp(60)
            textSize = 18f
            typeface = Charte.TITRE
            layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 2f).apply { leftMargin = dp(10) }
            setOnClickListener {
                isEnabled = false // pas de double envoi
                val d = DemandeLocale.nouvelle(typeForm, numero, nom, montant, petit)
                FileDemandes.ajouter(this@MainActivity, d)
                envoyerNouvelle(d)
            }
        })
        contenu.addView(boutons)
        setContentView(racine)
    }

    private fun alerte(texte: String): TextView = Charte.texte(this, texte, 14.5f, BRUN, true).apply {
        background = Charte.arrondi(this@MainActivity, JAUNE_FOND, 12)
        setPadding(dp(14), dp(12), dp(14), dp(12))
        layoutParams = LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT).apply { topMargin = dp(14) }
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
        contenu.setPadding(dp(24), dp(60), dp(24), dp(24))
        contenu.gravity = Gravity.CENTER_HORIZONTAL
        val (sorte, couleur, titre) = when {
            reference != null -> Triple(Icone.Sorte.OK, VERT, "Envoyée")
            erreur != null -> Triple(Icone.Sorte.REFUS, ROUGE, "Refusée")
            else -> Triple(Icone.Sorte.ATTENTE, ORANGE, "En attente de réseau")
        }
        contenu.addView(Icone(this, sorte, couleur, 2f).apply { layoutParams = LinearLayout.LayoutParams(dp(96), dp(96)); contentDescription = titre })
        contenu.addView(Charte.texte(this, titre, 28f, TEXTE).apply { typeface = Charte.TITRE; gravity = Gravity.CENTER; setPadding(0, dp(12), 0, 0) })
        contenu.addView(Charte.texte(this, d.libelleType + " · " + Numeros.montant(d.montant) + (if (d.pdvNumero.isNotEmpty()) "\nPDV " + Numeros.affiche(d.pdvNumero) else ""), 17f, TEXTE).apply {
            gravity = Gravity.CENTER
            setPadding(0, dp(12), 0, 0)
        })
        val detail = when {
            reference != null -> "Réf. $reference · SMS envoyé à la tête de pont"
            erreur != null -> erreur
            else -> "Elle partira toute seule au retour du réseau. Ne la refaites pas."
        }
        contenu.addView(Charte.texte(this, detail, 14f, if (erreur != null) ROUGE else GRIS).apply { gravity = Gravity.CENTER; setPadding(0, dp(12), 0, 0) })
        contenu.addView(View(this).apply { layoutParams = LinearLayout.LayoutParams(1, 0, 1f) })
        contenu.addView(Charte.bouton(this, "Terminé", MARINE).apply {
            minHeight = dp(60)
            textSize = 18f
            typeface = Charte.TITRE
            setOnClickListener { afficherAccueil() }
        })
        setContentView(racine)
    }

    // ------------------------------------------------------------------ Mes demandes du jour

    /** Jour affiché dans « Mes demandes » (flèches ‹ › pour les jours précédents). */
    private var jourHistorique = ""

    private fun afficherHistorique(jour: String = Numeros.aujourdhui()) {
        ecran = Ecran.HISTORIQUE
        jourHistorique = jour
        val jourIso = jour
        val aujourdhui = jourIso == Numeros.aujourdhui()
        val (racine, contenu) = page("Mes demandes")
        contenu.setPadding(dp(18), dp(6), dp(18), dp(16))

        // Choix du jour : ‹ jour précédent · libellé · jour suivant ›
        contenu.addView(LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            gravity = Gravity.CENTER_VERTICAL
            setPadding(0, dp(6), 0, dp(4))
            fun fleche(t: String, actif: Boolean, description: String, action: () -> Unit) = TextView(this@MainActivity).apply {
                text = t
                textSize = 26f
                gravity = Gravity.CENTER
                setTextColor(if (actif) MARINE else DESACTIVE)
                contentDescription = description
                layoutParams = LinearLayout.LayoutParams(dp(52), dp(48))
                if (actif) setOnClickListener { action() }
            }
            addView(fleche("‹", true, "Jour précédent") { afficherHistorique(Numeros.decaler(jourIso, -1)) })
            addView(Charte.texte(this@MainActivity, Numeros.libelleJour(jourIso), 17f, TEXTE, true).apply {
                gravity = Gravity.CENTER
                layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f)
            })
            addView(fleche("›", !aujourdhui, "Jour suivant") { afficherHistorique(Numeros.decaler(jourIso, 1)) })
        })

        val locales = if (aujourdhui) FileDemandes.toutes(this) else emptyList()
        if (locales.isNotEmpty()) {
            contenu.addView(etiquette("PAS ENCORE ARRIVÉES À LA CAISSE", 10))
            locales.forEach { d -> contenu.addView(carteLocale(d)) }
            contenu.addView(Charte.bouton(this, "Renvoyer maintenant", ORANGE).apply { setOnClickListener { envoyerFile(silencieux = false) } })
        }

        val zone = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        zone.addView(ProgressBar(this).apply { setPadding(0, dp(20), 0, 0) })
        contenu.addView(zone)
        setContentView(racine)

        enFond({ Api.demandes(reglages, jourIso) }) { rep ->
            if (ecran != Ecran.HISTORIQUE || jourHistorique != jourIso) return@enFond
            zone.removeAllViews()
            if (rep.sessionExpiree) { reglages.fermerSession(); afficherPin(rep.message); return@enFond }
            if (!rep.ok) { zone.addView(bandeau(rep.message, ROUGE)); return@enFond }
            val liste = rep.json?.optJSONArray("demandes")
            if (liste == null || liste.length() == 0) {
                zone.addView(Charte.texte(this, if (aujourdhui) "Aucune demande aujourd'hui." else "Aucune demande ce jour-là.", 16f, GRIS).apply { gravity = Gravity.CENTER; setPadding(0, dp(30), 0, 0) })
                return@enFond
            }
            var achats = 0L
            var retraits = 0L
            var versements = 0L
            for (i in 0 until liste.length()) {
                val o = liste.getJSONObject(i)
                if (o.optString("statut") != "rejetee") {
                    when (o.optString("type")) {
                        "achat" -> achats += o.optLong("montant")
                        "versement" -> versements += o.optLong("montant")
                        else -> retraits += o.optLong("montant")
                    }
                }
            }
            zone.addView(Charte.carte(this).apply {
                addView(ligneInfo("Envois UV", Numeros.montant(achats), ORANGE_FONCE))
                addView(ligneInfo("Retours", Numeros.montant(retraits), MARINE))
                addView(ligneInfo("Versements", Numeros.montant(versements), VERT))
            })
            for (i in 0 until liste.length()) zone.addView(carteServeur(liste.getJSONObject(i)))
        }
    }

    private fun couleurMontant(type: String) = when (type) { "achat" -> ORANGE_FONCE; "versement" -> VERT; else -> MARINE }

    private fun carteServeur(o: JSONObject): View = Charte.carte(this).apply {
        val type = o.optString("type")
        val haut = LinearLayout(this@MainActivity).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL }
        haut.addView(Charte.texte(this@MainActivity, Numeros.montant(o.optLong("montant")), 18f, couleurMontant(type), true)
            .apply { layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f) })
        val statut = o.optString("statut")
        val (couleur, fond, libelle) = when (statut) {
            "validee" -> Triple(VERT, Color.parseColor("#E3F3EA"), "Validée")
            "rejetee" -> Triple(ROUGE, Color.parseColor("#FDECEC"), "Rejetée")
            else -> Triple(BRUN, JAUNE_FOND, "En attente")
        }
        haut.addView(Charte.pastille(this@MainActivity, o.optString("statut_libelle").takeIf { it.isNotBlank() && it != "null" } ?: libelle, couleur, fond))
        addView(haut)
        val nom = o.optString("nom_contact").takeIf { it.isNotBlank() && it != "null" }
        addView(Charte.texte(this@MainActivity,
            DemandeLocale.libelle(type) + " · " + o.optString("heure") + o.optString("pdv_numero").let { if (it.isBlank() || it == "null") "" else " · " + Numeros.affiche(it) } + (if (nom != null) " · $nom" else ""),
            14f, GRIS).apply { setPadding(0, dp(4), 0, 0) })
        val motif = o.optString("motif_rejet").takeIf { it.isNotBlank() && it != "null" }
        if (statut == "rejetee" && motif != null) addView(Charte.texte(this@MainActivity, "Motif : $motif", 13f, ROUGE).apply { setPadding(0, dp(4), 0, 0) })
        controleOrange(o)?.let { (texte, couleur) -> addView(Charte.texte(this@MainActivity, texte, 13f, couleur, true).apply { setPadding(0, dp(4), 0, 0) }) }
    }

    /** Résultat du contrôle avec le relevé Orange (null tant que le relevé du jour n'est pas importé). */
    private fun controleOrange(o: JSONObject): Pair<String, Int>? {
        val operateur = if (o.isNull("montant_operateur")) null else o.optLong("montant_operateur")
        return when (o.optString("controle_statut")) {
            "conforme" -> "Orange : conforme au relevé" to VERT
            "ecart" -> ("Orange : écart, " + (operateur?.let { Numeros.montant(it) } ?: "?") + " au relevé") to ROUGE
            "absente" -> "Orange : absente du relevé" to ROUGE
            else -> null
        }
    }

    private fun carteLocale(d: DemandeLocale): View = Charte.carte(this).apply {
        background = Charte.arrondi(this@MainActivity, if (d.erreur.isNotEmpty()) Color.parseColor("#FDECEC") else JAUNE_FOND, 14, BORDURE)
        addView(Charte.texte(this@MainActivity, Numeros.montant(d.montant), 18f, couleurMontant(d.type), true))
        addView(Charte.texte(this@MainActivity, d.libelleType + " · " + Numeros.heure(d.creeLe) + (if (d.pdvNumero.isNotEmpty()) " · " + Numeros.affiche(d.pdvNumero) else ""), 14f, GRIS))
        addView(Charte.texte(this@MainActivity, d.erreur.ifEmpty { "En attente de réseau" }, 13f, if (d.erreur.isNotEmpty()) ROUGE else BRUN))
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
                        .setPositiveButton("Supprimer") { _, _ -> FileDemandes.retirer(this@MainActivity, d.clientId); afficherHistorique(jourHistorique) }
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
                Ecran.HISTORIQUE -> afficherHistorique(jourHistorique)
                else -> {}
            }
        }
    }

    // ------------------------------------------------------------------ Menu latéral

    private var menuOuvert = false
    private var voileMenu: View? = null
    private var panneauMenu: View? = null

    /** Ajoute le menu latéral (caché) par-dessus la page : voile sombre + panneau glissant depuis la gauche. */
    private fun avecMenu(page: View): View {
        val cadre = FrameLayout(this)
        cadre.addView(page, FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT))
        val voile = View(this).apply {
            setBackgroundColor(Color.parseColor("#99000000"))
            visibility = View.GONE
            contentDescription = "Fermer le menu"
            setOnClickListener { fermerMenu() }
        }
        cadre.addView(voile, FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT))
        val largeur = minOf(dp(300), (resources.displayMetrics.widthPixels * 0.82f).toInt())
        val panneau = panneauMenu(largeur).apply { visibility = View.GONE }
        cadre.addView(panneau, FrameLayout.LayoutParams(largeur, ViewGroup.LayoutParams.MATCH_PARENT, Gravity.START))
        voileMenu = voile
        panneauMenu = panneau
        menuOuvert = false
        return cadre
    }

    private fun panneauMenu(largeur: Int): View {
        val p = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setBackgroundColor(Color.WHITE)
            isClickable = true // les touches ne traversent pas vers la page
            elevation = dp(12).toFloat()
        }
        // En-tête marine : logo, nom du commercial, tête de pont
        p.addView(LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setBackgroundColor(MARINE)
            setPadding(dp(20), dp(28), dp(20), dp(20))
            addView(FrameLayout(this@MainActivity).apply {
                background = Charte.arrondi(this@MainActivity, Color.WHITE, 12)
                setPadding(dp(10), dp(6), dp(10), dp(6))
                layoutParams = LinearLayout.LayoutParams(ViewGroup.LayoutParams.WRAP_CONTENT, ViewGroup.LayoutParams.WRAP_CONTENT)
                addView(logo(48))
            })
            addView(Charte.texte(this@MainActivity, reglages.commercial.ifBlank { "SYDRACI" }, 19f, Color.WHITE).apply {
                typeface = Charte.TITRE
                setPadding(0, dp(14), 0, 0)
            })
            val sous = listOfNotNull(
                reglages.numero.takeIf { it.isNotBlank() }?.let { "CI " + Numeros.affiche(it) },
                reglages.teteDePont.takeIf { it.isNotBlank() },
            ).joinToString(" · ")
            if (sous.isNotEmpty()) addView(Charte.texte(this@MainActivity, sous, 14f, BLEU_CLAIR))
        })

        val maj = versionDispo?.takeIf { it.plusRecente }
        p.addView(elementMenu("📋", "Mes demandes", null) { afficherHistorique() })
        p.addView(elementMenu("📊", "Reporting Orange", null) { afficherReporting() })
        p.addView(elementMenu("⚙️", "Paramètres", null) { afficherParametres() })
        p.addView(elementMenu("⬇️", "Mise à jour", maj?.let { "Nouvelle : " + it.nom }) { afficherMiseAJour() })

        p.addView(View(this).apply { layoutParams = LinearLayout.LayoutParams(1, 0, 1f) })
        p.addView(View(this).apply {
            setBackgroundColor(SEPARATEUR)
            layoutParams = LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(1))
        })
        p.addView(elementMenu("🔒", "Verrouiller", null) { verrouiller() })
        p.addView(Charte.texte(this, "Version " + BuildConfig.VERSION_NAME, 13f, GRIS).apply { setPadding(dp(20), dp(4), dp(20), dp(18)) })
        return ScrollView(this).apply {
            isFillViewport = true
            setBackgroundColor(Color.WHITE)
            elevation = dp(12).toFloat()
            addView(p, FrameLayout.LayoutParams(largeur, ViewGroup.LayoutParams.MATCH_PARENT))
        }
    }

    private fun elementMenu(icone: String, titre: String, pastille: String?, action: () -> Unit): View =
        LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            gravity = Gravity.CENTER_VERTICAL
            minimumHeight = dp(56)
            setPadding(dp(20), dp(8), dp(16), dp(8))
            isClickable = true
            contentDescription = titre
            background = RippleDrawable(ColorStateList.valueOf(Color.parseColor("#1A022C7B")), null, Charte.arrondi(this@MainActivity, Color.WHITE, 0))
            addView(Charte.texte(this@MainActivity, icone, 20f).apply { layoutParams = LinearLayout.LayoutParams(dp(40), ViewGroup.LayoutParams.WRAP_CONTENT) })
            addView(Charte.texte(this@MainActivity, titre, 17f, TEXTE, true).apply { layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f) })
            if (pastille != null) addView(Charte.pastille(this@MainActivity, pastille, Color.WHITE, ORANGE))
            setOnClickListener { fermerMenu(action) }
        }

    private fun ouvrirMenu() {
        val panneau = panneauMenu ?: return
        val voile = voileMenu ?: return
        if (menuOuvert) return
        menuOuvert = true
        voile.alpha = 0f
        voile.visibility = View.VISIBLE
        panneau.visibility = View.VISIBLE
        panneau.translationX = -(panneau.layoutParams.width.toFloat())
        panneau.animate().translationX(0f).setDuration(220).start()
        voile.animate().alpha(1f).setDuration(220).start()
    }

    /** Ferme le menu puis lance [ensuite] (changement d'écran après l'animation). */
    private fun fermerMenu(ensuite: (() -> Unit)? = null) {
        val panneau = panneauMenu
        val voile = voileMenu
        menuOuvert = false
        if (panneau == null || voile == null || panneau.visibility != View.VISIBLE) { ensuite?.invoke(); return }
        voile.animate().alpha(0f).setDuration(180).start()
        panneau.animate().translationX(-(panneau.layoutParams.width.toFloat())).setDuration(180).withEndAction {
            panneau.visibility = View.GONE
            voile.visibility = View.GONE
            ensuite?.invoke()
        }.start()
    }

    private fun verrouiller() {
        enFond({ Api.deconnexion(reglages) }) { }
        reglages.fermerSession()
        afficherPin()
    }

    // ------------------------------------------------------------------ Reporting Orange

    private enum class Periode(val libelle: String) { JOUR("Aujourd'hui"), SEMAINE("7 jours"), MOIS("Ce mois"), MOIS_PASSE("Mois dernier") }

    private var periodeReporting = Periode.MOIS

    private fun afficherReporting(periode: Periode = periodeReporting) {
        ecran = Ecran.REPORTING
        periodeReporting = periode
        val (racine, contenu) = page("Reporting Orange", ORANGE)
        contenu.setPadding(dp(18), dp(12), dp(18), dp(20))

        val aujourdhui = Numeros.aujourdhui()
        val (du, au) = when (periode) {
            Periode.JOUR -> aujourdhui to aujourdhui
            Periode.SEMAINE -> Numeros.decaler(aujourdhui, -6) to aujourdhui
            Periode.MOIS -> Numeros.debutMois(aujourdhui) to aujourdhui
            Periode.MOIS_PASSE -> Numeros.debutMois(aujourdhui, -1) to Numeros.decaler(Numeros.debutMois(aujourdhui), -1)
        }

        // Choix de la période : quatre pastilles
        contenu.addView(LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            Periode.values().forEachIndexed { i, p ->
                val choisi = p == periode
                addView(TextView(this@MainActivity).apply {
                    text = p.libelle
                    textSize = 13f
                    gravity = Gravity.CENTER
                    setTypeface(typeface, Typeface.BOLD)
                    setTextColor(if (choisi) Color.WHITE else TEXTE)
                    background = Charte.arrondi(this@MainActivity, if (choisi) ORANGE else Color.WHITE, 20, if (choisi) null else BORDURE)
                    minHeight = dp(40)
                    layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f).apply { if (i > 0) leftMargin = dp(6) }
                    setOnClickListener { if (!choisi) afficherReporting(p) }
                })
            }
        })
        contenu.addView(Charte.texte(this, "Vos envois UV et retours comparés au relevé Orange Money importé par l'administrateur (en général le lendemain).", 13f, GRIS)
            .apply { setPadding(0, dp(10), 0, 0) })

        val zone = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        zone.addView(ProgressBar(this).apply { setPadding(0, dp(24), 0, 0) })
        contenu.addView(zone)
        setContentView(racine)

        enFond({ Api.reporting(reglages, du, au) }) { rep ->
            if (ecran != Ecran.REPORTING || periodeReporting != periode) return@enFond
            zone.removeAllViews()
            if (rep.sessionExpiree) { reglages.fermerSession(); afficherPin(rep.message); return@enFond }
            val json = rep.json
            if (!rep.ok || json == null) {
                zone.addView(bandeau(rep.message, ROUGE))
                zone.addView(Charte.bouton(this, "Réessayer", MARINE).apply { setOnClickListener { afficherReporting(periode) } })
                return@enFond
            }
            remplirReporting(zone, json)
        }
    }

    private fun remplirReporting(zone: LinearLayout, json: JSONObject) {
        val types = json.optJSONObject("types") ?: JSONObject()
        val controle = json.optJSONObject("controle") ?: JSONObject()
        val total = listOf("achat", "retrait", "versement").sumOf { types.optJSONObject(it)?.optInt("nombre") ?: 0 }
        if (total == 0) {
            zone.addView(Charte.texte(this, "Aucune demande sur cette période.", 16f, GRIS).apply { gravity = Gravity.CENTER; setPadding(0, dp(30), 0, 0) })
            return
        }

        // Contrôle Orange : conformes, écarts, absentes, pas encore contrôlées
        zone.addView(etiquette("CONTRÔLE ORANGE MONEY", 14))
        zone.addView(Charte.carte(this).apply {
            (layoutParams as LinearLayout.LayoutParams).topMargin = 0
            addView(ligneInfo("Conformes au relevé", controle.optInt("conforme").toString(), VERT))
            addView(ligneInfo("Écarts de montant", controle.optInt("ecart").toString(), if (controle.optInt("ecart") > 0) ROUGE else TEXTE))
            addView(ligneInfo("Absentes du relevé", controle.optInt("absente").toString(), if (controle.optInt("absente") > 0) ROUGE else TEXTE))
            addView(ligneInfo("Pas encore contrôlées", controle.optInt("non_controle").toString(), GRIS))
        })

        // Totaux de la période (demandes non rejetées)
        zone.addView(etiquette("TOTAUX DE LA PÉRIODE", 16))
        zone.addView(Charte.carte(this).apply {
            (layoutParams as LinearLayout.LayoutParams).topMargin = 0
            listOf(Triple("achat", "Envois UV", ORANGE_FONCE), Triple("retrait", "Retours", MARINE), Triple("versement", "Versements", VERT)).forEach { (cle, libelle, couleur) ->
                val t = types.optJSONObject(cle) ?: return@forEach
                addView(ligneInfo("$libelle (${t.optInt("nombre")})", Numeros.montant(t.optLong("montant")), couleur))
                val details = listOfNotNull(
                    t.optInt("en_attente").takeIf { it > 0 }?.let { "$it en attente" },
                    t.optInt("rejetees").takeIf { it > 0 }?.let { "$it rejetée(s)" },
                ).joinToString(" · ")
                if (details.isNotEmpty()) addView(Charte.texte(this@MainActivity, details, 12.5f, GRIS).apply { setPadding(0, 0, 0, dp(4)) })
            }
        })

        // Anomalies à vérifier avec la tête de pont
        val anomalies = json.optJSONArray("anomalies")
        if (anomalies != null && anomalies.length() > 0) {
            zone.addView(etiquette("À VÉRIFIER AVEC VOTRE TÊTE DE PONT", 16))
            for (i in 0 until anomalies.length()) {
                val o = anomalies.getJSONObject(i)
                zone.addView(Charte.carte(this).apply {
                    background = Charte.arrondi(this@MainActivity, Color.parseColor("#FDECEC"), 14, BORDURE)
                    addView(Charte.texte(this@MainActivity, Numeros.montant(o.optLong("montant")), 18f, couleurMontant(o.optString("type")), true))
                    addView(Charte.texte(this@MainActivity,
                        DemandeLocale.libelle(o.optString("type")) + " · " + Numeros.libelleJour(o.optString("journee")) + " " + o.optString("heure") +
                            o.optString("pdv_numero").let { if (it.isBlank() || it == "null") "" else " · " + Numeros.affiche(it) },
                        14f, GRIS))
                    controleOrange(o)?.let { (texte, couleur) -> addView(Charte.texte(this@MainActivity, texte, 13f, couleur, true).apply { setPadding(0, dp(4), 0, 0) }) }
                    addView(Charte.texte(this@MainActivity, "Réf. " + o.optString("reference"), 12.5f, GRIS))
                })
            }
        }

        // Jour par jour : touche un jour pour voir ses demandes
        val jours = json.optJSONArray("jours")
        if (jours != null && jours.length() > 0) {
            zone.addView(etiquette("JOUR PAR JOUR", 16))
            for (i in 0 until jours.length()) {
                val j = jours.getJSONObject(i)
                val date = j.optString("date")
                zone.addView(Charte.carte(this).apply {
                    isClickable = true
                    setOnClickListener { afficherHistorique(date) }
                    addView(LinearLayout(this@MainActivity).apply {
                        orientation = LinearLayout.HORIZONTAL
                        gravity = Gravity.CENTER_VERTICAL
                        addView(Charte.texte(this@MainActivity, Numeros.libelleJour(date), 16f, TEXTE, true).apply { layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f) })
                        val (txt, coul, fond) = when {
                            j.optInt("anomalies") > 0 -> Triple("${j.optInt("anomalies")} anomalie(s)", ROUGE, Color.parseColor("#FDECEC"))
                            j.optInt("non_controlees") > 0 -> Triple("Non contrôlé", BRUN, JAUNE_FOND)
                            j.optInt("conformes") > 0 -> Triple("Conforme", VERT, Color.parseColor("#E3F3EA"))
                            else -> Triple("", GRIS, Color.TRANSPARENT)
                        }
                        if (txt.isNotEmpty()) addView(Charte.pastille(this@MainActivity, txt, coul, fond))
                    })
                    listOf(Triple("achat", "Envois UV", ORANGE_FONCE), Triple("retrait", "Retours", MARINE), Triple("versement", "Versements", VERT)).forEach { (cle, libelle, couleur) ->
                        val m = j.optLong(cle)
                        if (m > 0) addView(ligneInfo(libelle, Numeros.montant(m), couleur))
                    }
                })
            }
        }
    }

    // ------------------------------------------------------------------ Paramètres

    private fun afficherParametres() {
        ecran = Ecran.PARAMETRES
        val (racine, contenu) = page("Paramètres")
        contenu.setPadding(dp(18), dp(8), dp(18), dp(20))

        contenu.addView(etiquette("MON COMPTE", 10))
        val compte = Charte.carte(this).apply { (layoutParams as LinearLayout.LayoutParams).topMargin = 0 }
        fun remplirCompte() {
            compte.removeAllViews()
            compte.addView(ligneInfo("Commercial", reglages.commercial.ifBlank { "—" }))
            compte.addView(ligneInfo("Numéro CI", reglages.numero.takeIf { it.isNotBlank() }?.let { Numeros.affiche(it) } ?: "—"))
            compte.addView(ligneInfo("Téléphone de connexion", reglages.telephone.takeIf { it.isNotBlank() }?.let { Numeros.affiche(it) } ?: "—"))
            compte.addView(ligneInfo("Tête de pont", reglages.teteDePont.ifBlank { "—" }))
            compte.addView(ligneInfo("PDV du portefeuille", reglages.portefeuille().size.toString()))
        }
        remplirCompte()
        contenu.addView(compte)

        contenu.addView(Charte.bouton(this, "Actualiser mon compte et mon portefeuille", Color.WHITE, MARINE, BORDURE).apply {
            setOnClickListener {
                isEnabled = false
                enFond({ Api.moi(reglages) }) { rep ->
                    isEnabled = true
                    if (ecran != Ecran.PARAMETRES) return@enFond
                    val json = rep.json
                    when {
                        rep.sessionExpiree -> { reglages.fermerSession(); afficherPin(rep.message) }
                        rep.ok && json != null -> {
                            Api.appliquerProfil(reglages, json)
                            remplirCompte()
                            Toast.makeText(this@MainActivity, "Compte à jour.", Toast.LENGTH_SHORT).show()
                        }
                        else -> Toast.makeText(this@MainActivity, rep.message, Toast.LENGTH_LONG).show()
                    }
                }
            }
        })

        contenu.addView(etiquette("SÉCURITÉ", 18))
        contenu.addView(Charte.texte(this, "Le code PIN est demandé à chaque ouverture et après 5 minutes sans utilisation. Pour changer de code PIN ou de téléphone, votre tête de pont réinitialise votre accès : vous recevez un nouveau code par SMS.", 14f, GRIS))
        contenu.addView(Charte.bouton(this, "Verrouiller maintenant", MARINE).apply { setOnClickListener { verrouiller() } })

        contenu.addView(etiquette("APPLICATION", 18))
        contenu.addView(Charte.carte(this).apply {
            (layoutParams as LinearLayout.LayoutParams).topMargin = 0
            addView(ligneInfo("Version", BuildConfig.VERSION_NAME + " (" + BuildConfig.VERSION_CODE + ")"))
            addView(ligneInfo("Caisse", Uri.parse(reglages.url).host ?: reglages.url))
            val enAttente = FileDemandes.taille(this@MainActivity)
            addView(ligneInfo("Demandes en attente de réseau", enAttente.toString(), if (enAttente > 0) BRUN else TEXTE))
        })
        contenu.addView(Charte.bouton(this, "Rechercher une mise à jour", Color.WHITE, MARINE, BORDURE).apply { setOnClickListener { afficherMiseAJour() } })
        setContentView(racine)
    }

    // ------------------------------------------------------------------ Mise à jour de l'application

    private var versionVerifiee = false
    private var versionDispo: MiseAJour.Version? = null
    private var apkPret: java.io.File? = null
    private var sessionInstallation = -1
    private var etatMaj: TextView? = null

    private fun afficherMiseAJour() {
        ecran = Ecran.MISE_A_JOUR
        val (racine, contenu) = page("Mise à jour")
        contenu.setPadding(dp(18), dp(20), dp(18), dp(20))
        contenu.addView(Charte.carte(this).apply {
            (layoutParams as LinearLayout.LayoutParams).topMargin = 0
            addView(ligneInfo("Version installée", BuildConfig.VERSION_NAME))
        })
        val zone = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        zone.addView(ProgressBar(this).apply { setPadding(0, dp(24), 0, 0) })
        contenu.addView(zone)
        setContentView(racine)

        enFond({ Api.version(reglages) }) { rep ->
            if (ecran != Ecran.MISE_A_JOUR) return@enFond
            zone.removeAllViews()
            val v = MiseAJour.Version.depuis(rep.json)
            versionVerifiee = true
            if (v == null) {
                zone.addView(bandeau(if (rep.ok) "Réponse de la caisse incomplète : réessayez plus tard." else rep.message, ROUGE))
                zone.addView(Charte.bouton(this, "Réessayer", MARINE).apply { setOnClickListener { afficherMiseAJour() } })
                return@enFond
            }
            versionDispo = v
            if (!v.plusRecente) {
                zone.addView(Icone(this, Icone.Sorte.OK, VERT, 2f).apply {
                    layoutParams = LinearLayout.LayoutParams(dp(72), dp(72)).apply { gravity = Gravity.CENTER_HORIZONTAL; topMargin = dp(28) }
                })
                zone.addView(Charte.texte(this, "Votre application est à jour.", 18f, TEXTE, true).apply { gravity = Gravity.CENTER; setPadding(0, dp(12), 0, 0) })
                zone.addView(Charte.texte(this, "Dernière version publiée : " + v.nom, 14f, GRIS).apply { gravity = Gravity.CENTER })
                MiseAJour.nettoyer(this)
                return@enFond
            }
            zone.addView(Charte.carte(this).apply {
                background = Charte.arrondi(this@MainActivity, Color.parseColor("#EAF1FB"), 14, BORDURE)
                addView(Charte.texte(this@MainActivity, "Nouvelle version " + v.nom, 20f, MARINE).apply { typeface = Charte.TITRE })
                addView(Charte.texte(this@MainActivity, "Taille : " + String.format(java.util.Locale.FRANCE, "%.1f", v.taille / 1_048_576.0) + " Mo", 14f, GRIS))
                if (v.notes.isNotBlank()) addView(Charte.texte(this@MainActivity, v.notes, 14f, TEXTE).apply { setPadding(0, dp(8), 0, 0) })
            })
            zone.addView(Charte.texte(this, "Vos demandes et votre code PIN sont conservés. Android vous demandera de confirmer l'installation.", 13.5f, GRIS)
                .apply { setPadding(0, dp(10), 0, 0) })
            val barre = ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal).apply {
                max = 100
                visibility = View.GONE
                layoutParams = LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(14)).apply { topMargin = dp(16) }
            }
            zone.addView(barre)
            val etat = Charte.texte(this, "", 14.5f, TEXTE, true).apply { setPadding(0, dp(8), 0, 0) }
            etatMaj = etat
            zone.addView(etat)
            val bouton = Charte.bouton(this, if (apkPret?.exists() == true) "Installer" else "Télécharger et installer", ORANGE).apply {
                minHeight = dp(60)
                textSize = 18f
                typeface = Charte.TITRE
            }
            bouton.setOnClickListener { lancerMiseAJour(v, bouton, barre, etat) }
            zone.addView(bouton)
        }
    }

    private fun lancerMiseAJour(v: MiseAJour.Version, bouton: Button, barre: ProgressBar, etat: TextView) {
        val pret = apkPret
        if (pret != null && pret.exists()) { installerApk(pret, etat); return }
        bouton.isEnabled = false
        bouton.alpha = 0.5f
        barre.visibility = View.VISIBLE
        barre.progress = 0
        etat.setTextColor(TEXTE)
        etat.text = "Téléchargement… 0 %"
        enFond({
            MiseAJour.telecharger(applicationContext, v) { pct ->
                runOnUiThread { barre.progress = pct; etat.text = "Téléchargement… $pct %" }
            }
        }) { t ->
            bouton.isEnabled = true
            bouton.alpha = 1f
            val f = t.fichier
            if (f == null) {
                barre.visibility = View.GONE
                etat.setTextColor(ROUGE)
                etat.text = t.erreur
                bouton.text = "Réessayer"
                return@enFond
            }
            apkPret = f
            barre.progress = 100
            bouton.text = "Installer"
            installerApk(f, etat)
        }
    }

    private fun installerApk(apk: java.io.File, etat: TextView) {
        if (!MiseAJour.installationAutorisee(this)) {
            etat.setTextColor(BRUN)
            etat.text = "Autorisez SYDRACI à installer la mise à jour, puis revenez et touchez « Installer »."
            AlertDialog.Builder(this)
                .setTitle("Autorisation nécessaire")
                .setMessage("Android demande d'autoriser SYDRACI à installer sa mise à jour (une seule fois). Activez « Autoriser cette source », puis revenez dans l'application.")
                .setPositiveButton("Ouvrir les réglages") { _, _ -> MiseAJour.ouvrirAutorisation(this) }
                .setNegativeButton("Annuler", null)
                .show()
            return
        }
        etat.setTextColor(TEXTE)
        etat.text = "Préparation de l'installation…"
        try {
            sessionInstallation = MiseAJour.installer(this, apk)
        } catch (e: Exception) {
            etat.setTextColor(ROUGE)
            etat.text = "Installation impossible (" + e.javaClass.simpleName + ") : réessayez ou appelez votre tête de pont."
        }
    }

    /** Réponse de l'installateur d'Android : écran de confirmation à afficher, succès ou échec. */
    private fun resultatInstallation(intent: Intent) {
        val id = intent.getIntExtra(PackageInstaller.EXTRA_SESSION_ID, -1)
        if (id == -1 || id != sessionInstallation) return
        val statut = intent.getIntExtra(PackageInstaller.EXTRA_STATUS, PackageInstaller.STATUS_FAILURE)
        if (statut == PackageInstaller.STATUS_PENDING_USER_ACTION) {
            val confirmation = if (Build.VERSION.SDK_INT >= 33) intent.getParcelableExtra(Intent.EXTRA_INTENT, Intent::class.java)
                else @Suppress("DEPRECATION") intent.getParcelableExtra(Intent.EXTRA_INTENT)
            if (confirmation != null && MiseAJour.sessionAMoi(this, id)) startActivity(confirmation)
            return
        }
        val message = when (statut) {
            PackageInstaller.STATUS_SUCCESS -> { MiseAJour.nettoyer(this); apkPret = null; "Mise à jour installée." }
            PackageInstaller.STATUS_FAILURE_ABORTED -> "Installation annulée. Touchez « Installer » pour recommencer."
            PackageInstaller.STATUS_FAILURE_STORAGE -> "Pas assez de place sur le téléphone : libérez de l'espace puis réessayez."
            PackageInstaller.STATUS_FAILURE_BLOCKED -> "Installation bloquée par le téléphone (Play Protect ?) : touchez « Plus de détails › Installer quand même », ou appelez votre tête de pont."
            PackageInstaller.STATUS_FAILURE_CONFLICT, PackageInstaller.STATUS_FAILURE_INCOMPATIBLE ->
                "Cette version ne peut pas remplacer l'application installée : appelez votre tête de pont."
            else -> "Installation impossible : " + (intent.getStringExtra(PackageInstaller.EXTRA_STATUS_MESSAGE) ?: "erreur inconnue") + "."
        }
        if (statut != PackageInstaller.STATUS_SUCCESS && statut != PackageInstaller.STATUS_FAILURE_ABORTED) {
            // Fichier peut-être en cause : il sera téléchargé à nouveau
            if (statut != PackageInstaller.STATUS_FAILURE_BLOCKED) { MiseAJour.nettoyer(this); apkPret = null }
        }
        val etat = etatMaj
        if (ecran == Ecran.MISE_A_JOUR && etat != null) {
            etat.setTextColor(if (statut == PackageInstaller.STATUS_SUCCESS) VERT else ROUGE)
            etat.text = message
        } else {
            Toast.makeText(this, message, Toast.LENGTH_LONG).show()
        }
    }

    // ------------------------------------------------------------------ Contacts : liste sous le numéro (portefeuille + répertoire)

    /** « Contacts » ouvre ou ferme la liste sous le champ ; ★ = PDV de mon portefeuille. Taper des chiffres filtre la liste. */
    private fun basculerContacts() {
        contactsOuverts = !contactsOuverts
        if (!contactsOuverts) { zoneContacts?.visibility = View.GONE; return }
        contactsCharges = reglages.portefeuille()
        if (Repertoire.autorise(this)) chargerRepertoire()
        else if (contactsCharges.isEmpty()) demanderRepertoire()
        remplirContacts()
    }

    private fun chargerRepertoire() {
        enFond({ Repertoire.lire(applicationContext) }) { contacts ->
            contactsCharges = fusionner(contacts)
            if (ecran == Ecran.FORMULAIRE && contactsOuverts) remplirContacts()
        }
    }

    private fun remplirContacts() {
        val zone = zoneContacts ?: return
        zone.removeAllViews()
        zone.visibility = View.VISIBLE
        val portefeuille = reglages.portefeuille().map { it.numero }.toSet()
        val chiffres = formNumero.filter { it.isDigit() }.let { if (it.startsWith("00223")) it.drop(5) else it }
        val choix = contactsCharges.filter { chiffres.isEmpty() || it.numero.contains(chiffres) }
        choix.take(40).forEachIndexed { i, c ->
            if (i > 0) zone.addView(View(this).apply {
                setBackgroundColor(SEPARATEUR)
                layoutParams = LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(1))
            })
            zone.addView(LinearLayout(this).apply {
                orientation = LinearLayout.VERTICAL
                minimumHeight = dp(48)
                setPadding(dp(14), dp(10), dp(14), dp(10))
                isClickable = true
                background = RippleDrawable(ColorStateList.valueOf(Color.parseColor("#14022C7B")), null, Charte.arrondi(this@MainActivity, Color.WHITE, 12))
                addView(Charte.texte(this@MainActivity, (if (c.numero in portefeuille) "★ " else "") + c.nom, 15f, TEXTE, true))
                addView(Charte.texte(this@MainActivity, Numeros.affiche(c.numero), 15f, GRIS))
                setOnClickListener {
                    nomChoisi = if (c.nom != c.numero) c.nom else ""
                    contactsOuverts = false
                    zone.visibility = View.GONE
                    champNumero?.setText(c.numero)
                    champNumero?.setSelection(c.numero.length)
                }
            })
        }
        if (choix.isEmpty()) {
            zone.addView(Charte.texte(this, if (contactsCharges.isEmpty()) "Aucun contact." else "Aucun contact pour ce numéro.", 15f, GRIS)
                .apply { setPadding(dp(14), dp(12), dp(14), dp(12)) })
        }
        if (!Repertoire.autorise(this)) {
            zone.addView(Charte.texte(this, "+ Ajouter le répertoire du téléphone", 15f, BLEU, true).apply {
                setPadding(dp(14), dp(12), dp(14), dp(12))
                setOnClickListener { demanderRepertoire() }
            })
        }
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
            if (ecran == Ecran.FORMULAIRE) {
                contactsOuverts = true
                remplirContacts()
                chargerRepertoire()
            }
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

    // ------------------------------------------------------------------ Outils d'interface

    /** Page de la maquette : barre de titre (logo et « Verrouiller » à l'accueil, flèche retour ailleurs) et contenu défilant. */
    private fun page(titre: String?, couleur: Int = MARINE): Pair<View, LinearLayout> {
        val racine = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setBackgroundColor(FOND) }
        window.statusBarColor = if (titre != null) couleur else MARINE
        if (titre != null) {
            val barre = LinearLayout(this).apply {
                orientation = LinearLayout.HORIZONTAL
                gravity = Gravity.CENTER_VERTICAL
                setBackgroundColor(couleur)
                setPadding(dp(16), dp(14), dp(16), dp(14))
            }
            if (ecran == Ecran.ACCUEIL) {
                // Menu latéral : Mes demandes, Reporting Orange, Paramètres, Mise à jour
                barre.addView(TextView(this).apply {
                    text = "☰"
                    textSize = 26f
                    gravity = Gravity.CENTER
                    setTextColor(Color.WHITE)
                    contentDescription = "Ouvrir le menu"
                    layoutParams = LinearLayout.LayoutParams(dp(44), dp(44)).apply { rightMargin = dp(8) }
                    setOnClickListener { ouvrirMenu() }
                })
                barre.addView(FrameLayout(this).apply {
                    background = Charte.arrondi(this@MainActivity, Color.WHITE, 10)
                    setPadding(dp(3), dp(3), dp(3), dp(3))
                    layoutParams = LinearLayout.LayoutParams(dp(40), dp(40))
                    addView(ImageView(this@MainActivity).apply {
                        setImageResource(R.drawable.logo_sydraci)
                        scaleType = ImageView.ScaleType.FIT_CENTER
                        contentDescription = "SYDRACI Distribution"
                    })
                })
            } else {
                barre.addView(TextView(this).apply {
                    text = "←"
                    textSize = 24f
                    gravity = Gravity.CENTER
                    setTextColor(Color.WHITE)
                    contentDescription = "Retour"
                    layoutParams = LinearLayout.LayoutParams(dp(44), dp(44))
                    setOnClickListener { retour() }
                })
            }
            barre.addView(Charte.texte(this, titre, 19f, Color.WHITE).apply {
                typeface = Charte.TITRE
                setPadding(dp(12), 0, 0, 0)
                setSingleLine(true)
                ellipsize = android.text.TextUtils.TruncateAt.END
                layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f)
            })
            if (ecran == Ecran.ACCUEIL) {
                // Verrouiller : ferme la session, le code PIN sera redemandé
                barre.addView(TextView(this).apply {
                    text = "Verrouiller"
                    textSize = 14f
                    gravity = Gravity.CENTER
                    setTextColor(Color.WHITE)
                    background = Charte.arrondi(this@MainActivity, Color.parseColor("#33FFFFFF"), 18)
                    setPadding(dp(14), 0, dp(14), 0)
                    minHeight = dp(40)
                    setOnClickListener {
                        enFond({ Api.deconnexion(reglages) }) { }
                        reglages.fermerSession()
                        afficherPin()
                    }
                })
            }
            racine.addView(barre)
        }
        val contenu = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(dp(18), dp(20), dp(18), dp(20))
        }
        racine.addView(ScrollView(this).apply {
            isFillViewport = true
            layoutParams = LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, 0, 1f)
            addView(contenu, FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT))
        })
        return racine to contenu
    }

    /** Flèche retour de la barre et touche Retour du téléphone. */
    private fun retour() {
        when (ecran) {
            Ecran.CONFIRMATION -> afficherFormulaire(typeForm, reprise = true)
            else -> afficherAccueil()
        }
    }

    private fun etiquette(t: String, margeHautDp: Int): TextView = Charte.texte(this, t, 13f, GRIS, true).apply {
        setPadding(0, dp(margeHautDp), 0, dp(8))
    }

    private fun champ(indice: String, type: Int): EditText = Charte.champ(this, indice, type).apply {
        textSize = 24f
        background = Charte.cadre(this@MainActivity, BORDURE)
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
        private const val DEMANDE_CONTACTS = 12
        private const val VERROU_MS = 5 * 60 * 1000L
        private const val SESSION_MS = 12 * 3600 * 1000L - 5 * 60 * 1000L
    }
}
