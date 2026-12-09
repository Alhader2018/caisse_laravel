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
    val FOND = Color.parseColor("#F4F6FA")
    val TEXTE = Color.parseColor("#1B2540")
    val GRIS = Color.parseColor("#6B7690")
    val BORDURE = Color.parseColor("#D9DEE8")
    val VERT = Color.parseColor("#1E8E4F")
    val ROUGE = Color.parseColor("#C62828")
    val JAUNE_FOND = Color.parseColor("#FFF4E5")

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
            background = RippleDrawable(ColorStateList.valueOf(Color.parseColor("#33000000")), arrondi(c, fond, 12, bordure), null)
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
        background = arrondi(c, Color.WHITE, 10, BORDURE)
        setPadding(dp(c, 14), dp(c, 12), dp(c, 14), dp(c, 12))
        setSingleLine(true)
    }

    fun carte(c: Context): LinearLayout = LinearLayout(c).apply {
        orientation = LinearLayout.VERTICAL
        background = arrondi(c, Color.WHITE, 14, BORDURE)
        setPadding(dp(c, 16), dp(c, 14), dp(c, 16), dp(c, 14))
        layoutParams = LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT)
            .apply { topMargin = dp(c, 12) }
    }

    /** Pastille de statut (« En attente », « Validée », « Rejetée »). */
    fun pastille(c: Context, t: String, couleur: Int): TextView = TextView(c).apply {
        text = t
        textSize = 12f
        setTextColor(couleur)
        setTypeface(typeface, Typeface.BOLD)
        background = arrondi(c, Color.argb(30, Color.red(couleur), Color.green(couleur), Color.blue(couleur)), 20)
        setPadding(dp(c, 10), dp(c, 3), dp(c, 10), dp(c, 3))
        gravity = Gravity.CENTER
    }

    fun espace(c: Context, hauteurDp: Int): View = View(c).apply {
        layoutParams = LinearLayout.LayoutParams(1, dp(c, hauteurDp))
    }
}
