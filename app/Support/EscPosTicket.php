<?php

namespace App\Support;

use App\Models\Operation;
use App\Models\TeteDePont;

/**
 * Ticket de caisse au format ESC/POS (commandes natives des imprimantes ticket).
 * Envoyé tel quel à l'imprimante par l'agent « Caisse UV Print » installé sur le poste de caisse :
 * pas de fenêtre d'impression, coupe du papier et ouverture du tiroir-caisse possibles.
 *
 * Même contenu que la version HTML (resources/views/operations/ticket.blade.php).
 */
class EscPosTicket
{
    private const ESC = "\x1B";
    private const GS = "\x1D";

    private string $buf = '';

    public function __construct(public readonly int $cols = 48) {}

    /** Nombre d'exemplaires imprimés à chaque ticket (réglage de la tête de pont, 1 à 3). */
    public static function copies(?TeteDePont $tdp): int
    {
        return max(1, min(3, (int) ($tdp?->ticket_copies ?: 1)));
    }

    public static function forOperation(Operation $op, ?TeteDePont $tdp, bool $essai = false): string
    {
        $total = self::copies($tdp);
        $out = '';
        for ($num = 1; $num <= $total; $num++) {
            $out .= self::one($op, $tdp, $essai, $num, $total);
        }
        if ($tdp?->ticket_tiroir) {
            $out .= self::ESC . "p\x00\x19\xFA";     // impulsion d'ouverture du tiroir-caisse (broche 2), une seule fois
        }
        return $out;
    }

    private static function one(Operation $op, ?TeteDePont $tdp, bool $essai, int $num, int $total): string
    {
        $t = new self(in_array((int) $tdp?->ticket_largeur, [32, 42, 48], true) ? (int) $tdp->ticket_largeur : 48);
        $statut = ['validee' => 'VALIDÉE', 'en_attente' => 'EN ATTENTE', 'annulee' => 'ANNULÉE'][$op->statut] ?? mb_strtoupper((string) $op->statut);
        $valide = $op->validated_at ?? $op->updated_at ?? now();

        $mp = $tdp ? $tdp->ticketMiseEnPage() : TeteDePont::TICKET_MISE_EN_PAGE;
        $t->raw(self::ESC . '@');           // initialisation (texte imprimé en ASCII pur : voir encode())

        $t->align('c');
        // Logo de la société en image noir et blanc (576 points de large en 80 mm, 384 en 58 mm)
        if ($mp['logo']) {
            $logo = Societe::logoEscPos($t->cols <= 32 ? 384 : 576, (int) $mp['logo_taille']);
            if ($logo !== '') {
                $t->raw($logo)->feed(1);
            }
        }
        if ($mp['nom_societe'] && Societe::nom() !== '') {
            $t->bold(true)->wrap(mb_strtoupper(Societe::nom()))->bold(false);
        }
        if ($mp['nom_tdp']) {
            $t->bold(true)->size(2, 2)->wrap(mb_strtoupper($tdp?->nom ?? 'Caisse UV'))->size(1, 1)->bold(false);
        }
        $sub = trim(($tdp?->code ?? '') . ($tdp?->numero ? ' · N° ' . fpdv($tdp->numero) : ''));
        if ($mp['code_numero'] && $sub !== '') {
            $t->wrap($sub);
        }
        foreach (array_filter(array_map('trim', preg_split('/\R/', (string) $mp['entete']))) as $ligne) {
            $t->wrap($ligne);
        }

        // Libellé de l'opération en titre, bien visible, pour retrouver et classer le ticket
        $t->rule('=')->bold(true)->size(1, 2)->wrap(mb_strtoupper(self::titre($op)))->size(1, 1)->bold(false)
          ->line($essai ? "TICKET D'ESSAI" : 'Ticket de validation')->rule('=');

        $t->align('l')
          ->row('N° opération', $essai ? '-' : str_pad((string) $op->id, 6, '0', STR_PAD_LEFT))
          ->row('Journée', (string) $op->journee?->format('d/m/Y'))
          ->row('Heure saisie', $op->heure ?: '-')
          ->row('Validée le', $valide->format('d/m/Y H:i'))
          ->rule('-');

        if ($op->pdv_numero) {
            $t->row('PDV', fpdv($op->pdv_numero));
            if ($mp['responsable'] && $op->pdv?->responsable) {
                $t->row('Responsable', $op->pdv->responsable);
            }
        } else {
            $t->row('Compte', $op->compte_libelle ?: '-');
        }
        $t->row('Règlement', $op->reglementLabel());
        if ($mp['reference'] && $op->reference_op) {
            $t->row('Réf. opérateur', $op->reference_op);
        }
        $t->rule('-');

        $grand = $mp['montant'] !== 'normal';
        $t->align('c')->line('MONTANT')->bold(true)->size($grand ? 2 : 1, $grand ? 2 : 1)->line(fcfa($op->montant))->size(1, 1)
          ->line('[ ' . $statut . ' ]')->bold(false);
        if ($op->statut === 'annulee' && $op->motif_annulation) {
            $t->wrap('Motif : ' . $op->motif_annulation);
        }
        $t->align('l')->rule('-');

        if ($mp['operateurs'] && $op->createdBy) {
            $t->row('Saisi par', $op->createdBy->nom);
        }
        if ($mp['operateurs'] && $op->validatedBy) {
            $t->row('Validé par', $op->validatedBy->nom);
        }
        if ($mp['commentaire'] && $op->commentaire) {
            $t->wrap($op->commentaire);
        }

        $t->feed(1)->align('c');
        if ($tdp?->ticket_pied) {
            $t->bold(true)->wrap($tdp->ticket_pied)->bold(false);
        }
        if ($mp['date_impression']) {
            $t->wrap('Caisse UV · imprimé le ' . now()->format('d/m/Y H:i'));
        }
        if ($total > 1) {
            $t->line('Exemplaire ' . $num . '/' . $total);
        }

        $t->feed(4)->raw(self::GS . "V\x42\x00");   // avance puis coupe partielle

        return $t->buf;
    }

    /** Libellé complet de l'opération, ex. « Achat (payé en espèces) » : titre du ticket et nom du document d'impression. */
    public static function titre(Operation $op): string
    {
        return $op->fullLabel();
    }

    /* ---------- Briques de mise en page ---------- */

    private function raw(string $bytes): static
    {
        $this->buf .= $bytes;
        return $this;
    }

    private function align(string $a): static
    {
        return $this->raw(self::ESC . 'a' . chr(['l' => 0, 'c' => 1, 'r' => 2][$a]));
    }

    private function bold(bool $on): static
    {
        return $this->raw(self::ESC . 'E' . chr($on ? 1 : 0));
    }

    private int $wide = 1;

    private function size(int $w, int $h): static
    {
        $this->wide = $w;
        return $this->raw(self::GS . '!' . chr((($w - 1) << 4) | ($h - 1)));
    }

    private function feed(int $n): static
    {
        return $this->raw(str_repeat("\n", $n));
    }

    private function line(string $text): static
    {
        return $this->raw(self::encode($text) . "\n");
    }

    /** Texte long coupé aux mots selon la largeur du papier (et de la police). */
    private function wrap(string $text): static
    {
        $width = intdiv($this->cols, $this->wide);
        foreach (self::wrapText(self::clean($text), $width) as $l) {
            $this->line($l);
        }
        return $this;
    }

    private function rule(string $ch): static
    {
        return $this->line(str_repeat($ch, $this->cols));
    }

    /** « Libellé ........ valeur » : la valeur passe à la ligne suivante si elle est trop longue. */
    private function row(string $label, string $value): static
    {
        $label = self::clean($label);
        $value = self::clean($value);
        $space = $this->cols - mb_strlen($label) - mb_strlen($value);
        if ($space >= 1) {
            return $this->line($label . str_repeat(' ', $space) . $value);
        }
        $this->line($label);
        foreach (self::wrapText($value, $this->cols) as $l) {
            $this->line(str_pad('', $this->cols - mb_strlen($l)) . $l);
        }
        return $this;
    }

    /** @return string[] */
    private static function wrapText(string $text, int $width): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $text) as $para) {
            $cur = '';
            foreach (preg_split('/\s+/u', trim($para)) as $word) {
                while (mb_strlen($word) > $width) {           // mot plus long que la ligne
                    if ($cur !== '') { $out[] = $cur; $cur = ''; }
                    $out[] = mb_substr($word, 0, $width);
                    $word = mb_substr($word, $width);
                }
                if ($cur === '') {
                    $cur = $word;
                } elseif (mb_strlen($cur) + 1 + mb_strlen($word) <= $width) {
                    $cur .= ' ' . $word;
                } else {
                    $out[] = $cur;
                    $cur = $word;
                }
            }
            $out[] = $cur;
        }
        return $out;
    }

    /**
     * Texte ramené à l'ASCII pur (accents retirés : « Validée » → « Validee »).
     * Le jeu de caractères accentués diffère d'un modèle d'imprimante ticket à l'autre
     * (et la plupart des modèles génériques n'en suivent aucun) : l'ASCII s'imprime partout.
     */
    private static function clean(string $s): string
    {
        $s = strtr($s, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a', 'å' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ì' => 'i',
            'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'ò' => 'o', 'õ' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u',
            'ç' => 'c', 'ÿ' => 'y', 'ñ' => 'n', 'œ' => 'oe', 'æ' => 'ae',
            'À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'Á' => 'A', 'Ã' => 'A', 'Å' => 'A',
            'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'Î' => 'I', 'Ï' => 'I', 'Í' => 'I', 'Ì' => 'I',
            'Ô' => 'O', 'Ö' => 'O', 'Ó' => 'O', 'Ò' => 'O', 'Õ' => 'O', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U', 'Ú' => 'U',
            'Ç' => 'C', 'Ÿ' => 'Y', 'Ñ' => 'N', 'Œ' => 'OE', 'Æ' => 'AE',
            '°' => 'o', '·' => '-', '•' => '-', '«' => '"', '»' => '"', '²' => '2', '×' => 'x',
            "\u{202F}" => ' ', "\u{00A0}" => ' ', '−' => '-', '—' => '-', '–' => '-',
            '’' => "'", '‘' => "'", '“' => '"', '”' => '"', '…' => '...', '€' => 'EUR', "\t" => ' ',
        ]);
        // Aucun caractère de contrôle venu d'une saisie ne doit atteindre l'imprimante (sauf retour à la ligne),
        // et tout autre caractère non ASCII restant devient « ? »
        $s = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $s) ?? '';
        return preg_replace('/[^\x0A\x20-\x7E]/u', '?', $s) ?? '';
    }

    private static function encode(string $s): string
    {
        return self::clean($s);
    }
}
