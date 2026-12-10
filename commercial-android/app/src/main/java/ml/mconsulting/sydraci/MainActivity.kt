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

    private enum class Ecran { NUMERO, CODE_SMS, CHOIX_PIN, CONFIRMATION_PIN, PIN, ACCUEIL, FORMULAIRE, CONFIRMATION, RESULTAT, HISTORIQUE }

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
        when (ecran) {
            Ecran.FORMULAIRE, Ecran.CONFIRMATION, Ecran.RESULTAT, Ecran.HISTORIQUE -> retour()
            Ecran.CODE_SMS -> afficherNumero()
            Ecran.CHOIX_PIN -> afficherCodeSms()
            Ecran.CONFIRMATION_PIN -> afficherChoixPin()
            else -> @Suppress("DEPRECATION") super.onBackPressed()
        }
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
        setContentView(racine)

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

    private fun afficherHistorique() {
        ecran = Ecran.HISTORIQUE
        val (racine, contenu) = page("Mes demandes du jour")
        contenu.setPadding(dp(18), dp(6), dp(18), dp(16))
        val jourIso = Numeros.aujourdhui()

        val locales = FileDemandes.toutes(this)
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
