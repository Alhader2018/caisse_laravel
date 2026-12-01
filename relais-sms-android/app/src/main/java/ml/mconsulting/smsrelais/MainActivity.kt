package ml.mconsulting.smsrelais

import android.Manifest
import android.app.Activity
import android.content.Intent
import android.content.pm.PackageManager
import android.graphics.Color
import android.graphics.Typeface
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.os.PowerManager
import android.provider.Settings
import android.text.InputType
import android.view.View
import android.widget.Button
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import android.widget.Toast
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

/** Écran unique : réglages du relais, état de la file d'attente et envoi d'un SMS de test. */
class MainActivity : Activity() {

    private lateinit var reglages: Reglages
    private lateinit var champUrl: EditText
    private lateinit var champJeton: EditText
    private lateinit var champExpediteurs: EditText
    private lateinit var champAppareil: EditText
    private lateinit var etat: TextView
    private val principal = Handler(Looper.getMainLooper())

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        reglages = Reglages(this)

        val marge = dp(16)
        val colonne = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(marge, marge, marge, marge)
        }

        etat = TextView(this).apply { textSize = 15f; setPadding(0, 0, 0, dp(12)) }
        colonne.addView(etat)

        // Configuration normale : fichier téléchargé dans la caisse (Paramètres › Relais SMS)
        bouton(colonne, "Importer un fichier de configuration") { choisirFichier() }

        // Saisie manuelle, repliée par défaut
        val manuel = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; visibility = View.GONE }
        val basculer = Button(this).apply { text = "Saisie manuelle des réglages ▼" }
        basculer.setOnClickListener {
            val visible = manuel.visibility == View.VISIBLE
            manuel.visibility = if (visible) View.GONE else View.VISIBLE
            basculer.text = if (visible) "Saisie manuelle des réglages ▼" else "Saisie manuelle des réglages ▲"
        }
        colonne.addView(basculer)
        colonne.addView(manuel)
        champUrl = champ(manuel, "Adresse de la caisse (https://…/api/sms-relais)", InputType.TYPE_TEXT_VARIATION_URI)
        champJeton = champ(manuel, "Jeton du téléphone", InputType.TYPE_TEXT_VARIATION_PASSWORD)
        champExpediteurs = champ(manuel, "Expéditeurs autorisés (un par ligne ; vide = tous) — mis à jour par la caisse", InputType.TYPE_TEXT_FLAG_MULTI_LINE).apply {
            minLines = 2
        }
        champAppareil = champ(manuel, "Nom de cet appareil", InputType.TYPE_CLASS_TEXT)
        bouton(manuel, "Enregistrer") { enregistrer() }
        remplirChamps()

        bouton(colonne, "Envoyer un SMS de test à la caisse") {
            if (reglages.estConfigure || enregistrer()) {
                FileAttente.ajouter(this, "TEST-RELAIS", "Test du relais SMS depuis " + reglages.appareil, Envoi.iso8601(System.currentTimeMillis()))
                envoyerMaintenant()
            }
        }
        bouton(colonne, "Renvoyer la file d'attente maintenant") { envoyerMaintenant() }
        bouton(colonne, "Renvoyer des SMS déjà reçus (heures ou date précise)") { rattraper() }
        bouton(colonne, "Ne pas mettre l'application en veille (batterie)") {
            try {
                startActivity(Intent(Settings.ACTION_IGNORE_BATTERY_OPTIMIZATION_SETTINGS))
            } catch (e: Exception) {
                Toast.makeText(this, "Réglage indisponible sur ce téléphone.", Toast.LENGTH_LONG).show()
            }
        }

        setContentView(ScrollView(this).apply { addView(colonne) })
        demanderPermission()
        // Signal de vie + filet de sécurité toutes les 15 min (survit aux redémarrages)
        Envoi.planifierSignal(applicationContext)
        // Fichier de configuration ouvert directement avec l'application (WhatsApp, gestionnaire de fichiers…)
        if (savedInstanceState == null) traiterIntent(intent)
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        traiterIntent(intent)
    }

    override fun onResume() {
        super.onResume()
        afficherEtat()
    }

    private fun traiterIntent(intent: Intent?) {
        if (intent?.action == Intent.ACTION_VIEW) intent.data?.let { importer(it) }
    }

    private fun choisirFichier() {
        val choix = Intent(Intent.ACTION_OPEN_DOCUMENT).apply {
            addCategory(Intent.CATEGORY_OPENABLE)
            type = "*/*"
            // Selon l'application qui l'a reçu, le fichier .json peut avoir l'un de ces types
            putExtra(Intent.EXTRA_MIME_TYPES, arrayOf("application/json", "text/plain", "application/octet-stream", "text/x-json"))
        }
        try {
            @Suppress("DEPRECATION")
            startActivityForResult(choix, CHOIX_FICHIER)
        } catch (e: Exception) {
            Toast.makeText(this, "Aucun gestionnaire de fichiers disponible.", Toast.LENGTH_LONG).show()
        }
    }

    @Deprecated("API Activity")
    override fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        @Suppress("DEPRECATION")
        super.onActivityResult(requestCode, resultCode, data)
        if (requestCode == CHOIX_FICHIER && resultCode == RESULT_OK) data?.data?.let { importer(it) }
    }

    private fun importer(uri: android.net.Uri) {
        try {
            val message = Configuration.importer(this, uri)
            remplirChamps()
            Toast.makeText(this, "$message Supprimez le fichier reçu : il contient la clé du téléphone.", Toast.LENGTH_LONG).show()
            envoyerMaintenant() // signal de vie immédiat : la caisse voit le téléphone « en ligne »
        } catch (e: Configuration.Invalide) {
            Toast.makeText(this, e.message, Toast.LENGTH_LONG).show()
        }
    }

    /** Renvoi des SMS déjà reçus (dernières heures ou date précise) : relit la boîte de réception (permission « Lire les SMS »). */
    private fun rattraper() {
        if (!reglages.estConfigure) {
            Toast.makeText(this, "Importez d'abord le fichier de configuration.", Toast.LENGTH_LONG).show()
            return
        }
        if (checkSelfPermission(Manifest.permission.READ_SMS) != PackageManager.PERMISSION_GRANTED) {
            requestPermissions(arrayOf(Manifest.permission.READ_SMS), PERMISSION_LECTURE)
            return
        }
        choisirDuree()
    }

    private fun choisirDuree() {
        val heures = intArrayOf(1, 3, 6, 12, 24)
        val libelles = (heures.map { if (it == 1) "La dernière heure" else "Les $it dernières heures" } + "Une date précise (journée entière)…").toTypedArray()
        android.app.AlertDialog.Builder(this)
            .setTitle("Envoyer à la caisse les SMS reçus pendant…")
            .setItems(libelles) { _, i ->
                if (i < heures.size) lancerRattrapage("des " + heures[i] + " dernière(s) heure(s)") { Rattrapage.mettreEnFile(applicationContext, heures[i]) }
                else choisirDate()
            }
            .setNegativeButton("Annuler", null)
            .show()
    }

    /** Calendrier : la journée choisie (00:00 à 23:59) est relue dans la boîte de réception et envoyée à la caisse. */
    private fun choisirDate() {
        val aujourdhui = java.util.Calendar.getInstance()
        android.app.DatePickerDialog(this, { _, annee, mois, jour ->
            val libelle = String.format(Locale.FRANCE, "du %02d/%02d/%04d", jour, mois + 1, annee)
            android.app.AlertDialog.Builder(this)
                .setTitle("Envoyer les SMS $libelle ?")
                .setMessage("Tous les SMS de cette journée (expéditeurs autorisés) sont relus dans le téléphone et envoyés à la caisse. " +
                    "Ceux qu'elle a déjà reçus ne seront pas dupliqués.")
                .setPositiveButton("Envoyer") { _, _ -> lancerRattrapage(libelle) { Rattrapage.mettreEnFileJour(applicationContext, annee, mois, jour) } }
                .setNegativeButton("Annuler", null)
                .show()
        }, aujourdhui.get(java.util.Calendar.YEAR), aujourdhui.get(java.util.Calendar.MONTH), aujourdhui.get(java.util.Calendar.DAY_OF_MONTH)).apply {
            datePicker.maxDate = aujourdhui.timeInMillis   // pas de date future
            setTitle("Date des SMS à envoyer")
        }.show()
    }

    private fun lancerRattrapage(periode: String, lecture: () -> Rattrapage.Bilan) {
        etat.text = "Lecture des SMS $periode…"
        Thread {
            val message = try {
                val b = lecture()
                if (b.trouves == 0) "Aucun SMS reçu $periode dans ce téléphone."
                else "${b.trouves} SMS trouvé(s) $periode : ${b.ajoutes} envoyé(s) à la caisse" +
                    (if (b.dejaEnFile > 0) ", ${b.dejaEnFile} déjà en attente d'envoi" else "") +
                    (if (b.ignores > 0) ", ${b.ignores} ignoré(s) (expéditeur non autorisé)" else "") +
                    (if (b.fileePleine > 0) ". ⚠ ${b.fileePleine} non ajouté(s) : file d'attente pleine, relancez une fois la file envoyée" else "") +
                    ". Ceux déjà reçus par la caisse ne seront pas dupliqués."
            } catch (e: Exception) {
                "Lecture des SMS impossible (" + e.javaClass.simpleName + ")."
            }
            principal.post {
                Toast.makeText(this, message, Toast.LENGTH_LONG).show()
                envoyerMaintenant()
            }
        }.start()
    }

    private fun remplirChamps() {
        champUrl.setText(reglages.url)
        champJeton.setText(reglages.jeton)
        champExpediteurs.setText(reglages.expediteursTexte)
        champAppareil.setText(reglages.appareil)
    }

    companion object {
        private const val CHOIX_FICHIER = 2
        private const val PERMISSION_LECTURE = 3
    }

    private fun enregistrer(): Boolean {
        val url = champUrl.text.toString().trim()
        if (!url.startsWith("https://")) {
            Toast.makeText(this, "L'adresse doit commencer par https://", Toast.LENGTH_LONG).show()
            return false
        }
        if (champJeton.text.toString().isBlank()) {
            Toast.makeText(this, "Le jeton est obligatoire.", Toast.LENGTH_LONG).show()
            return false
        }
        reglages.url = url
        reglages.jeton = champJeton.text.toString()
        reglages.expediteursTexte = champExpediteurs.text.toString()
        reglages.appareil = champAppareil.text.toString()
        Toast.makeText(this, "Réglages enregistrés.", Toast.LENGTH_SHORT).show()
        afficherEtat()
        return true
    }

    private fun envoyerMaintenant() {
        etat.text = "Envoi en cours…"
        Thread {
            try {
                Envoi.signalDeVie(applicationContext)
                Envoi.viderFile(applicationContext, System.currentTimeMillis() + 60_000L)
            } catch (e: Exception) {
                // l'état affiché indique l'erreur ; les tâches planifiées réessaieront
            }
            principal.post { remplirChamps(); afficherEtat() }
        }.start()
    }

    private fun afficherEtat() {
        val permission = checkSelfPermission(Manifest.permission.RECEIVE_SMS) == PackageManager.PERMISSION_GRANTED
        val enVeille = !(getSystemService(POWER_SERVICE) as PowerManager).isIgnoringBatteryOptimizations(packageName)
        val dernier = reglages.dernierEnvoiReussi
        val format = SimpleDateFormat("dd/MM/yyyy HH:mm:ss", Locale.FRANCE)
        val lignes = mutableListOf<String>()
        lignes += if (permission) "✔ Réception des SMS autorisée" else "✖ Réception des SMS NON autorisée"
        lignes += if (reglages.estConfigure) "✔ Relais configuré : « " + reglages.appareil + " »" + (if (reglages.teteDePont.isNotEmpty()) " · " + reglages.teteDePont else "") else "✖ Relais non configuré : importez le fichier de configuration"
        lignes += "SMS en attente d'envoi : " + FileAttente.taille(this)
        val enEchec = FileAttente.enEchec(this)
        if (enEchec > 0) lignes += "⚠ $enEchec SMS refusé(s) plusieurs fois par la caisse (les autres SMS passent quand même)"
        lignes += "Dernier envoi réussi : " + (if (dernier > 0) format.format(Date(dernier)) else "jamais")
        val contact = reglages.dernierContact
        lignes += "Dernier contact avec la caisse : " + (if (contact > 0) format.format(Date(contact)) else "jamais")
        // Diagnostic de réception : l'application a-t-elle vu passer des SMS, et les a-t-elle transmis ?
        if (reglages.smsCaptes == 0) {
            lignes += "⚠ Aucun SMS capté depuis l'installation : envoyez un SMS à ce téléphone pour vérifier la réception."
        } else {
            lignes += "Dernier SMS capté : " + reglages.dernierCapteExpediteur + " le " + format.format(Date(reglages.dernierCapteHeure)) +
                (if (reglages.dernierCapteTransmis) " → transmis à la caisse" else " → IGNORÉ (expéditeur non autorisé)")
            lignes += "SMS captés : " + reglages.smsCaptes + " dont " + reglages.smsIgnores + " ignoré(s) par le filtre"
        }
        val acceptes = reglages.expediteursTexte.lines().map { it.trim() }.filter { it.isNotEmpty() }
        lignes += if (acceptes.isEmpty()) "Expéditeurs acceptés : tous les SMS" else {
            // Liste envoyée par la caisse : numéros PDV, commerciaux, têtes de pont (+ noms comme OrangeMoney)
            val noms = acceptes.filter { e -> e.any { it.isLetter() } }
            "Expéditeurs acceptés : " + (acceptes.size - noms.size) + " numéro(s)" +
                (if (noms.isNotEmpty()) " + " + noms.take(5).joinToString(", ") else "")
        }
        val ignores = reglages.ignores()
        if (ignores.isNotEmpty()) {
            lignes += "⚠ Expéditeurs ignorés : " + ignores.take(6).joinToString(", ") { it.expediteur + " (" + it.nombre + ")" } +
                " — à autoriser dans la caisse (Paramètres › Relais SMS) si ce sont des SMS Mobile Money"
        }
        if (reglages.derniereErreur.isNotEmpty()) lignes += "⚠ " + reglages.derniereErreur
        if (enVeille) lignes += "⚠ Optimisation de batterie active : le relais peut être retardé."
        etat.text = lignes.joinToString("\n")
        etat.setTextColor(if (permission && reglages.estConfigure && reglages.derniereErreur.isEmpty()) Color.rgb(34, 135, 34) else Color.rgb(205, 60, 20))
    }

    private fun demanderPermission() {
        if (checkSelfPermission(Manifest.permission.RECEIVE_SMS) != PackageManager.PERMISSION_GRANTED) {
            requestPermissions(arrayOf(Manifest.permission.RECEIVE_SMS), 1)
        }
    }

    override fun onRequestPermissionsResult(requestCode: Int, permissions: Array<out String>, grantResults: IntArray) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        afficherEtat()
        if (requestCode == PERMISSION_LECTURE) {
            if (grantResults.isNotEmpty() && grantResults[0] == PackageManager.PERMISSION_GRANTED) choisirDuree()
            else Toast.makeText(this, "Sans la permission « Lire les SMS », impossible de relire les SMS déjà reçus.", Toast.LENGTH_LONG).show()
        }
    }

    private fun champ(parent: LinearLayout, libelle: String, type: Int): EditText {
        parent.addView(TextView(this).apply {
            text = libelle
            setTypeface(typeface, Typeface.BOLD)
            setPadding(0, dp(8), 0, 0)
        })
        val champ = EditText(this).apply { inputType = InputType.TYPE_CLASS_TEXT or type; isSingleLine = type != InputType.TYPE_TEXT_FLAG_MULTI_LINE }
        parent.addView(champ)
        return champ
    }

    private fun bouton(parent: LinearLayout, libelle: String, action: (View) -> Unit) {
        parent.addView(Button(this).apply { text = libelle; setOnClickListener(action) })
    }

    private fun dp(v: Int): Int = (v * resources.displayMetrics.density).toInt()
}
