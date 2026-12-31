<?php

declare(strict_types=1);

/**
 * Schreibt eine kleine Excel-Datei (.xlsx) ohne Zusatzmodule: die ZIP-Datei wird unkomprimiert selbst erzeugt,
 * damit nichts von der PHP-Ausstattung des Symcon-Servers abhängt.
 *
 * Zellen: Text, null (leer) oder [Wert, Stil]. Stile siehe Konstanten.
 */
class RauchmelderXlsx
{
    public const TEXT = 0;
    public const HEAD = 1;
    public const DATETIME = 2;  // Wert = Unix-Zeit
    public const DATE = 3;      // Wert = Unix-Zeit
    public const GOOD = 4;
    public const BAD = 5;
    public const TITLE = 6;

    private array $sheets = [];

    /**
     * @param array $rows   Titelzeile, Leerzeile, Kopfzeile (Zeile 3), dann Daten
     * @param array $widths Spaltenbreiten in Zeichen
     * @param int   $fixed  Anzahl der links fixierten Spalten
     */
    public function AddSheet(string $name, array $rows, array $widths, int $fixed): void
    {
        $xml = '';
        foreach ($rows as $r => $cells) {
            $xml .= '<row r="' . ($r + 1) . '">';
            foreach ($cells as $c => $cell) {
                $xml .= $this->Cell(self::Column($c) . ($r + 1), $cell);
            }
            $xml .= '</row>';
        }
        $cols = '';
        foreach ($widths as $i => $w) {
            $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $w . '" customWidth="1"/>';
        }
        $filter = 'A3:' . self::Column(count($widths) - 1) . max(3, count($rows));
        $split = $fixed > 0 ? 'xSplit="' . $fixed . '" ' : '';
        $pane = $fixed > 0 ? 'bottomRight' : 'bottomLeft';
        $this->sheets[] = [$name, $filter, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            . '<sheetViews><sheetView workbookViewId="0"><pane ' . $split . 'ySplit="3" topLeftCell="' . self::Column($fixed) . '4" activePane="' . $pane . '" state="frozen"/><selection pane="' . $pane . '"/></sheetView></sheetViews>'
            . '<cols>' . $cols . '</cols><sheetData>' . $xml . '</sheetData><autoFilter ref="' . $filter . '"/>'
            . '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/><pageSetup paperSize="9" orientation="landscape" fitToHeight="0"/></worksheet>'];
    }

    public function Build(): string
    {
        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $types = $sheets = $rels = $names = '';
        $files = [];
        foreach ($this->sheets as $i => [$name, $filter, $xml]) {
            $n = $i + 1;
            $files['xl/worksheets/sheet' . $n . '.xml'] = $xml;
            $types .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $sheets .= '<sheet name="' . self::Escape($name) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            $rels .= '<Relationship Id="rId' . $n . '" Type="' . $rel . '/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
            $ref = preg_replace('/([A-Z]+)(\d+)/', '\$$1\$$2', $filter);
            $names .= '<definedName name="_xlnm._FilterDatabase" localSheetId="' . $i . '" hidden="1">\'' . self::Escape($name) . '\'!' . $ref . '</definedName>'
                . '<definedName name="_xlnm.Print_Titles" localSheetId="' . $i . '">\'' . self::Escape($name) . '\'!$3:$3</definedName>';
        }
        $n = count($this->sheets) + 1;
        return self::Zip([
            '[Content_Types].xml' => $head . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' . $types . '</Types>',
            '_rels/.rels' => $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="' . $rel . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => $head . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="' . $rel . '"><sheets>' . $sheets . '</sheets><definedNames>' . $names . '</definedNames></workbook>',
            'xl/_rels/workbook.xml.rels' => $head . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '<Relationship Id="rId' . $n . '" Type="' . $rel . '/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => $head . self::Styles()
        ] + $files);
    }

    private function Cell(string $ref, $cell): string
    {
        [$value, $style] = is_array($cell) ? $cell : [$cell, self::TEXT];
        if ($value === null || $value === '') {
            return '<c r="' . $ref . '" s="' . $style . '"/>';
        }
        if ($style === self::DATE || $style === self::DATETIME) {
            // Excel zählt Tage ab 1900 in Ortszeit. Bei Uhrzeiten 0,1 s dazu, sonst zeigt die Anzeige durch Rundung eine Minute zu wenig
            $days = ($value + (int) date('Z', $value) + ($style === self::DATETIME ? 0.1 : 0)) / 86400 + 25569;
            return '<c r="' . $ref . '" s="' . $style . '"><v>' . rtrim(rtrim(number_format($days, 8, '.', ''), '0'), '.') . '</v></c>';
        }
        return '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . self::Escape((string) $value) . '</t></is></c>';
    }

    private static function Styles(): string
    {
        $font = fn (string $more) => '<font>' . $more . '<name val="Calibri"/><family val="2"/></font>';
        $xf = fn (int $num, int $font, int $fill, int $border) => '<xf numFmtId="' . $num . '" fontId="' . $font . '" fillId="' . $fill . '" borderId="' . $border . '" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="top"' . ($border ? ' wrapText="1"' : '') . '/></xf>';
        return '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="2"><numFmt numFmtId="164" formatCode="dd\.mm\.yyyy\ hh:mm"/><numFmt numFmtId="165" formatCode="dd\.mm\.yyyy"/></numFmts>'
            . '<fonts count="5">' . $font('<sz val="11"/>') . $font('<b/><sz val="11"/>') . $font('<sz val="11"/><color rgb="FF1E7A3C"/>') . $font('<b/><sz val="11"/><color rgb="FFC62828"/>') . $font('<b/><sz val="14"/>') . '</fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFCCF5EE"/><bgColor indexed="64"/></patternFill></fill></fills>'
            . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left/><right/><top/><bottom style="thin"><color rgb="FFBFBFBF"/></bottom><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="7">' . $xf(0, 0, 0, 1) . $xf(0, 1, 2, 1) . $xf(164, 0, 0, 1) . $xf(165, 0, 0, 1) . $xf(0, 2, 0, 1) . $xf(0, 3, 0, 1) . $xf(0, 4, 0, 0) . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Standard" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }

    private static function Column(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26) . $s;
        }
        return $s;
    }

    private static function Escape(string $s): string
    {
        $s = htmlspecialchars($s, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s);
    }

    /** ZIP ohne Komprimierung */
    private static function Zip(array $files): string
    {
        $body = $dir = '';
        $time = ((int) date('G') << 11) | ((int) date('i') << 5) | intdiv((int) date('s'), 2);
        $date = (((int) date('Y') - 1980) << 9) | ((int) date('n') << 5) | (int) date('j');
        foreach ($files as $name => $data) {
            $info = pack('vvvvVVVvv', 0, 0, $time, $date, crc32($data), strlen($data), strlen($data), strlen($name), 0);
            $dir .= "PK\x01\x02" . pack('vv', 20, 20) . $info . pack('vvvVV', 0, 0, 0, 0, strlen($body)) . $name;
            $body .= "PK\x03\x04" . pack('v', 20) . $info . $name . $data;
        }
        return $body . $dir . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($files), count($files), strlen($dir), strlen($body), 0);
    }
}
