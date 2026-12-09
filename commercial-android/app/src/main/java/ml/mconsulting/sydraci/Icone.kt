package ml.mconsulting.sydraci

import android.content.Context
import android.graphics.Canvas
import android.graphics.Paint
import android.graphics.Path
import android.view.View

/** Icônes de la maquette (traits arrondis sur une grille 24 × 24), dessinées sans ressource. */
class Icone(context: Context, private val sorte: Sorte, couleur: Int, private val epaisseur: Float) : View(context) {

    enum class Sorte { HAUT, BAS, OK, REFUS, ATTENTE }

    private val pinceau = Paint(Paint.ANTI_ALIAS_FLAG).apply {
        style = Paint.Style.STROKE
        strokeCap = Paint.Cap.ROUND
        strokeJoin = Paint.Join.ROUND
        color = couleur
    }

    override fun onDraw(canvas: Canvas) {
        super.onDraw(canvas)
        val k = minOf(width, height) / 24f
        canvas.save()
        canvas.translate((width - 24 * k) / 2, (height - 24 * k) / 2)
        canvas.scale(k, k)
        pinceau.strokeWidth = epaisseur
        val p = Path()
        when (sorte) {
            Sorte.HAUT -> { p.moveTo(12f, 19f); p.lineTo(12f, 5f); p.moveTo(5f, 12f); p.lineTo(12f, 5f); p.lineTo(19f, 12f) }
            Sorte.BAS -> { p.moveTo(12f, 5f); p.lineTo(12f, 19f); p.moveTo(5f, 12f); p.lineTo(12f, 19f); p.lineTo(19f, 12f) }
            Sorte.OK -> { canvas.drawCircle(12f, 12f, 10f, pinceau); p.moveTo(7.5f, 12.5f); p.lineTo(10.5f, 15.5f); p.lineTo(16.5f, 9f) }
            Sorte.REFUS -> { canvas.drawCircle(12f, 12f, 10f, pinceau); p.moveTo(8.5f, 8.5f); p.lineTo(15.5f, 15.5f); p.moveTo(15.5f, 8.5f); p.lineTo(8.5f, 15.5f) }
            Sorte.ATTENTE -> { canvas.drawCircle(12f, 12f, 10f, pinceau); p.moveTo(12f, 7f); p.lineTo(12f, 12f); p.lineTo(15f, 14f) }
        }
        canvas.drawPath(p, pinceau)
        canvas.restore()
    }
}
