package ml.mconsulting.sydraci

import android.content.Context
import android.content.res.ColorStateList
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.graphics.drawable.RippleDrawable
import android.text.InputType
import android.view.Gravity
import android.view.View
import android.widget.Button
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.TextView

/** Charte graphique SYDRACI Distribution : bleu marine, bleu, orange. */
object Charte {
    val MARINE = Color.parseColor("#022C7B")
    val BLEU = Color.parseColor("#0156A7")
    val ORANGE = Color.parseColor("#F47D03")
    val FOND = Color.parseColor("#F3F6FB")
    val TEXTE = Color.parseColor("#0F1B33")
    val GRIS = Color.parseColor("#6B7690")
    val BORDURE = Color.parseColor("#D9DEE8")
    val VERT = Color.parseColor("#1E8E4F")
    val ROUGE = Color.parseColor("#C62828")
    val JAUNE_FOND = Color.parseColor("#FFF4E5")
    val BRUN = Color.parseColor("#8A4B00")          // texte sur fond jaune (alerte, « En attente »)
    val ORANGE_FONCE = Color.parseColor("#B35300")  // montants des achats UV (lisible sur blanc)
    val BLEU_CLAIR = Color.parseColor("#B9C8E6")    // textes secondaires sur fond marine
    val TOUCHE = Color.parseColor("#1A4290")        // touches du clavier
    val DESACTIVE = Color.parseColor("#9AA7BA")
    val SEPARATEUR = Color.parseColor("#EEF1F6")

    /** Titres (Montserrat 800 dans la maquette) : police système la plus grasse disponible. */
    val TITRE: Typeface = Typeface.create("sans-serif", Typeface.BOLD)

    fun dp(c: Context, v: Int): Int = (v * c.resources.displayMetrics.density + 0.5f).toInt()

    fun arrondi(c: Context, couleur: Int, rayonDp: Int = 12, bordure: Int? = null): GradientDrawable =
        GradientDrawable().apply {
            setColor(couleur)
            cornerRadius = dp(c, rayonDp).toFloat()
            if (bordure != null) setStroke(dp(c, 1), bordure)
        }

    fun bouton(c: Context, texte: String, fond: Int, couleurTexte: Int = Color.WHITE, bordure: Int? = null): Button =
        Button(c).apply {
            text = texte
            isAllCaps = false
            textSize = 16f
            setTypeface(typeface, Typeface.BOLD)
            setTextColor(couleurTexte)
            background = RippleDrawable(ColorStateList.valueOf(Color.parseColor("#33000000")), arrondi(c, fond, 14, bordure), null)
            minHeight = dp(c, 52)
            stateListAnimator = null
            layoutParams = LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT)
                .apply { topMargin = dp(c, 10) }
        }

    fun texte(c: Context, t: String, taille: Float = 15f, couleur: Int = TEXTE, gras: Boolean = false): TextView =
        TextView(c).apply {
            text = t
            textSize = taille
            setTextColor(couleur)
            if (gras) setTypeface(typeface, Typeface.BOLD)
        }

    fun etiquette(c: Context, t: String): TextView = texte(c, t, 13f, GRIS, true).apply {
        setPadding(0, dp(c, 14), 0, dp(c, 4))
    }

    fun champ(c: Context, indice: String, type: Int = InputType.TYPE_CLASS_TEXT): EditText = EditText(c).apply {
        hint = indice
        inputType = type
        textSize = 18f
        setTextColor(TEXTE)
        setHintTextColor(Color.parseColor("#9AA3B8"))
        background = cadre(c, BORDURE)
        setPadding(dp(c, 14), dp(c, 12), dp(c, 14), dp(c, 12))
        setSingleLine(true)
    }

    /** Champ de saisie de la maquette : fond blanc, bordure de 2 dp (verte si juste, rouge si faux). */
    fun cadre(c: Context, bordure: Int): GradientDrawable = GradientDrawable().apply {
        setColor(Color.WHITE)
        cornerRadius = dp(c, 12).toFloat()
        setStroke(dp(c, 2), bordure)
    }

    fun carte(c: Context): LinearLayout = LinearLayout(c).apply {
        orientation = LinearLayout.VERTICAL
        background = arrondi(c, Color.WHITE, 14, BORDURE)
        setPadding(dp(c, 16), dp(c, 12), dp(c, 16), dp(c, 12))
        layoutParams = LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT)
            .apply { topMargin = dp(c, 10) }
    }

    /** Pastille de statut (« En attente », « Validée », « Rejetée »), couleurs de la maquette. */
    fun pastille(c: Context, t: String, couleur: Int, fond: Int): TextView = TextView(c).apply {
        text = t
        textSize = 12f
        setTextColor(couleur)
        setTypeface(typeface, Typeface.BOLD)
        background = arrondi(c, fond, 20)
        setPadding(dp(c, 10), dp(c, 3), dp(c, 10), dp(c, 3))
        gravity = Gravity.CENTER
    }

    fun espace(c: Context, hauteurDp: Int): View = View(c).apply {
        layoutParams = LinearLayout.LayoutParams(1, dp(c, hauteurDp))
    }
}
