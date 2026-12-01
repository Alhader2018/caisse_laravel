<?php

namespace App\Support;

/**
 * Petit générateur de classeur Excel (.xlsx, une feuille) sans dépendance : ZipArchive + XML.
 * Colonnes typées : 'texte' (jamais converti par Excel : numéros de téléphone gardés tels quels),
 * 'date' (vraie date Excel, triable et filtrable), 'nombre' ; ligne d'en-tête en gras, figée, avec filtres.
 */
class XlsxWriter
{
    /** @var list<array{titre:string, type:string, largeur:int}> */
    private array $colonnes = [];

    private string $lignes = '';

    private int $nbLignes = 1;

    public function __construct(private string $feuille = 'Feuille1') {}

    public static function disponible(): bool
    {
        return class_exists(\ZipArchive::class);
    }

    public function colonne(string $titre, string $type = 'texte', int $largeur = 15): static
    {
        $this->colonnes[] = ['titre' => $titre, 'type' => $type, 'largeur' => $largeur];
        return $this;
    }

    public function ligne(array $valeurs): static
    {
        $this->nbLignes++;
        $r = $this->nbLignes;
        $xml = '<row r="' . $r . '">';
        foreach (array_values($valeurs) as $i => $v) {
            if ($v === null || $v === '') {
                continue;
            }
            $ref = self::lettre($i) . $r;
            $type = $this->colonnes[$i]['type'] ?? 'texte';
            if ($type === 'date' && $v instanceof \DateTimeInterface) {
                // Numéro de série Excel (jours depuis le 30/12/1899), heure en fraction de jour
                $serie = ($v->getTimestamp() + $v->getOffset()) / 86400 + 25569;
                $xml .= '<c r="' . $ref . '" s="2"><v>' . round($serie, 8) . '</v></c>';
            } elseif ($type === 'nombre' && is_numeric($v)) {
                $xml .= '<c r="' . $ref . '" s="3"><v>' . (0 + $v) . '</v></c>';
            } else {
                $style = $type === 'long' ? ' s="4"' : '';
                $xml .= '<c r="' . $ref . '" t="inlineStr"' . $style . '><is><t xml:space="preserve">' . self::xml((string) $v) . '</t></is></c>';
            }
        }
        $this->lignes .= $xml . '</row>';
        return $this;
    }

    /** Écrit le classeur dans un fichier temporaire et renvoie son chemin. */
    public function enregistrer(): string
    {
        $chemin = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new \ZipArchive();
        $zip->open($chemin, \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="' . self::xml(mb_substr(strtr($this->feuille, ['/' => '-', '\\' => '-', '?' => '', '*' => '', '[' => '(', ']' => ')', ':' => '-']), 0, 31)) . '" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>');
        // Styles : 0 normal, 1 en-tête gras sur fond gris, 2 date + heure, 3 nombre « 1 000 », 4 texte long renvoyé à la ligne
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="dd/mm/yyyy hh:mm:ss"/></numFmts>'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFE5E7EB"/><bgColor indexed="64"/></patternFill></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="5">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyAlignment="1"><alignment vertical="top"/></xf>'
            . '<xf numFmtId="3" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment wrapText="1" vertical="top"/></xf>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>');

        $nbCol = max(1, count($this->colonnes));
        $derniere = self::lettre($nbCol - 1);
        $cols = '';
        $entete = '<row r="1">';
        foreach ($this->colonnes as $i => $c) {
            $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $c['largeur'] . '" customWidth="1"/>';
            $entete .= '<c r="' . self::lettre($i) . '1" t="inlineStr" s="1"><is><t>' . self::xml($c['titre']) . '</t></is></c>';
        }
        $entete .= '</row>';
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<dimension ref="A1:' . $derniere . $this->nbLignes . '"/>'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<cols>' . $cols . '</cols>'
            . '<sheetData>' . $entete . $this->lignes . '</sheetData>'
            . '<autoFilter ref="A1:' . $derniere . $this->nbLignes . '"/>'
            . '</worksheet>');
        $zip->close();

        return $chemin;
    }

    private static function lettre(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26) . $s;
        }
        return $s;
    }

    /** Échappe le texte et retire les caractères interdits en XML (caractères de contrôle d'un SMS). */
    private static function xml(string $s): string
    {
        $s = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s) ?? '';
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
