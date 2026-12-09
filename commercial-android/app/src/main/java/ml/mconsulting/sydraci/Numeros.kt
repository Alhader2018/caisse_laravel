package ml.mconsulting.sydraci

import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.TimeZone

/** Numéros maliens et montants, mêmes règles que la caisse Laravel. */
object Numeros {
    private val NUMERO_MALI = Regex("^[5-9]\\d{7}$")

    /** « +223 94 95 22 21 », « 0022394952221 », « 94 95 22 21 » → « 94952221 ». */
    fun numero8(brut: String): String {
        var d = brut.filter { it.isDigit() }
        if (d.startsWith("00223")) d = d.substring(5)
        else if (d.length == 11 && d.startsWith("223")) d = d.substring(3)
        return d
    }

    fun estValide(numero: String): Boolean = NUMERO_MALI.matches(numero)

    /** « 94952221 » → « 94 95 22 21 ». */
    fun affiche(numero: String): String =
        if (numero.length == 8) numero.chunked(2).joinToString(" ") else numero

    /** 1500000 → « 1 500 000 F ». */
    fun montant(f: Long): String {
        val s = f.toString()
        val signe = if (s.startsWith("-")) "-" else ""
        val chiffres = s.removePrefix("-")
        return signe + chiffres.reversed().chunked(3).joinToString(" ").reversed() + " F"
    }

    /** Date ISO 8601 en UTC, ex. 2026-12-09T09:55:12Z (le serveur la ramène à l'heure de Bamako). */
    fun iso8601(millis: Long): String {
        val f = SimpleDateFormat("yyyy-MM-dd'T'HH:mm:ss'Z'", Locale.US)
        f.timeZone = TimeZone.getTimeZone("UTC")
        return f.format(Date(millis))
    }

    fun aujourdhui(): String = SimpleDateFormat("yyyy-MM-dd", Locale.US).format(Date())

    fun heure(millis: Long): String = SimpleDateFormat("dd/MM HH:mm", Locale.FRANCE).format(Date(millis))
}
