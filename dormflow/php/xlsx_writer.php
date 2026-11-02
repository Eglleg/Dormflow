<?php
/**
 * ============================================================
 * DormFlow — Minimal streaming .xlsx writer
 * ------------------------------------------------------------
 * Produces a genuine Office Open XML workbook using only PHP's
 * built-in ZipArchive (no Composer / third-party library).
 *
 * Memory: every worksheet's rows are streamed to a temp file as
 * they are added, so only one row is held in memory at a time.
 * The workbook is zipped to a temp file and streamed to the
 * browser in chunks.
 *
 * Safety:
 *  - Text is always written as an inline string, which Excel never
 *    evaluates as a formula, so it is stored exactly as given.
 *  - Control characters that are illegal in XML are stripped.
 *  - A sheet that would pass Excel's 1,048,576-row limit throws;
 *    rows are never silently dropped.
 *
 * Cell types: text | int | num | money | pct | date | datetime
 *   pct values are given as 0-100 and stored as a real percentage.
 * ============================================================
 */

class XlsxWriter
{
    const MAX_ROWS = 1048576;

    // cellXfs indexes (see styles_xml())
    const S_DEFAULT = 0, S_TITLE = 1, S_HEADER = 2, S_DATE = 3, S_DATETIME = 4, S_MONEY = 5,
          S_PCT = 6, S_INT = 7, S_BOLD = 8, S_MONEY_BOLD = 9, S_WRAP = 10, S_NUM = 11, S_NOTE = 12;

    private $sheets = [];
    private $tmp = [];

    public function __construct()
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('The PHP "zip" extension is required to create .xlsx files. Enable extension=zip in php.ini.');
        }
    }

    /* ---------- public API ---------- */

    /** Add a worksheet and return its index. Names are sanitised and made unique. */
    public function sheet(string $name): int
    {
        $name = trim(preg_replace('/[\[\]\:\*\?\/\\\\]/', ' ', $name));
        $name = trim($name, " '");
        if ($name === '') $name = 'Sheet';
        $name = function_exists('mb_substr') ? mb_substr($name, 0, 31) : substr($name, 0, 31);
        $base = $name; $n = 2;
        while ($this->nameTaken($name)) {
            $suffix = ' (' . $n++ . ')';
            $cut = function_exists('mb_substr') ? mb_substr($base, 0, 31 - strlen($suffix)) : substr($base, 0, 31 - strlen($suffix));
            $name = $cut . $suffix;
        }
        $path = $this->tempFile();
        $fh = fopen($path, 'wb');
        if (!$fh) throw new RuntimeException('Could not create a temporary file for the export.');
        $this->sheets[] = [
            'name' => $name, 'path' => $path, 'fh' => $fh, 'row' => 0, 'cols' => [], 'widths' => [],
            'hdrRow' => null, 'lastCol' => 2, 'dataFrom' => null,
        ];
        return count($this->sheets) - 1;
    }

    /** Bold title line (one cell). */
    public function title(int $s, string $text): void
    {
        $this->rawRow($s, [[$text, 'text', self::S_TITLE]]);
    }

    /** A "label: value" line, e.g. generation timestamp or an applied filter. */
    public function kv(int $s, string $label, $value, string $type = 'text'): void
    {
        $this->rawRow($s, [[$label, 'text', self::S_BOLD], [$value, $type, $this->styleFor($type)]]);
    }

    /** Italic note (one cell). */
    public function note(int $s, string $text): void
    {
        $this->rawRow($s, [[$text, 'text', self::S_NOTE]]);
    }

    public function blank(int $s): void
    {
        $this->rawRow($s, []);
    }

    /**
     * Column header row. $cols = list of ['label' =>, 'type' =>, 'width' =>].
     * Freezes the pane under the header and adds an auto-filter.
     */
    public function header(int $s, array $cols): void
    {
        $sh =& $this->sheets[$s];
        $cells = [];
        $sh['cols'] = [];
        foreach ($cols as $i => $c) {
            $label = (string)($c['label'] ?? $c['key'] ?? '');
            $sh['cols'][$i] = $c['type'] ?? 'text';
            $sh['widths'][$i] = (float)($c['width'] ?? 16);
            $cells[] = [$label, 'text', self::S_HEADER];
        }
        $sh['lastCol'] = max(1, count($cols));
        $this->rawRow($s, $cells);
        $sh['hdrRow'] = $sh['row'];
        $sh['dataFrom'] = $sh['row'] + 1;
    }

    /** Add a data row using the types declared in header(). Values are positional. */
    public function row(int $s, array $values): void
    {
        $sh =& $this->sheets[$s];
        $cells = [];
        foreach (array_values($values) as $i => $v) {
            $type = $sh['cols'][$i] ?? 'text';
            $cells[] = [$v, $type, $this->styleFor($type)];
        }
        $this->rawRow($s, $cells);
    }

    /** Totals row: first cell is a bold label, the others use explicit types. */
    public function totalsRow(int $s, array $values, array $types): void
    {
        $cells = [];
        foreach (array_values($values) as $i => $v) {
            $t = $types[$i] ?? 'text';
            $cells[] = [$v, $t, $t === 'money' ? self::S_MONEY_BOLD : ($t === 'text' ? self::S_BOLD : $this->styleFor($t))];
        }
        $this->rawRow($s, $cells);
    }

    /** Number of data rows written below the header of this sheet. */
    public function dataRows(int $s): int
    {
        $sh = $this->sheets[$s];
        return $sh['dataFrom'] === null ? 0 : max(0, $sh['row'] - $sh['dataFrom'] + 1);
    }

    /** Build the workbook and send it to the browser. Always cleans up temp files. */
    public function output(string $downloadName): void
    {
        $zipPath = $this->build();
        try {
            // Anything printed before the file (a PHP notice, a stray space/BOM) corrupts the download,
            // and gzip/zlib compression breaks Content-Length. Remove both risks first.
            @ini_set('display_errors', '0');
            @ini_set('zlib.output_compression', 'Off');
            while (ob_get_level() > 0) { @ob_end_clean(); }
            if (headers_sent($hsFile, $hsLine)) {
                throw new RuntimeException('Output had already started in ' . basename((string)$hsFile) . ' line ' . $hsLine . ', so the file cannot be sent. Remove any spaces or text outside the PHP tags in that file.');
            }
            $size = filesize($zipPath);
            $magic = ($size !== false && $size >= 100) ? (string)file_get_contents($zipPath, false, null, 0, 2) : '';
            if ($magic !== 'PK') throw new RuntimeException('The generated workbook is not a valid .xlsx archive (check that the PHP zip extension and the temp folder work).');
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $downloadName) . '"');
            header('Content-Length: ' . $size);
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            header('Content-Transfer-Encoding: binary');
            $in = fopen($zipPath, 'rb');
            while (!feof($in)) {
                echo fread($in, 65536);
                if (function_exists('flush')) flush();
            }
            fclose($in);
        } finally {
            @unlink($zipPath);
            $this->cleanup();
        }
    }

    /** Build the workbook to a temp file and return its path (caller deletes it). */
    public function build(): string
    {
        foreach ($this->sheets as &$sh) { if ($sh['fh']) { fclose($sh['fh']); $sh['fh'] = null; } }
        unset($sh);

        // Assemble each worksheet file: head + streamed rows + tail.
        $final = [];
        foreach ($this->sheets as $i => $sh) {
            $out = $this->tempFile();
            $fh = fopen($out, 'wb');
            fwrite($fh, $this->sheetHead($sh));
            $in = fopen($sh['path'], 'rb');
            stream_copy_to_stream($in, $fh);
            fclose($in);
            fwrite($fh, '</sheetData>' . $this->sheetTail($sh) . '</worksheet>');
            fclose($fh);
            $final[$i] = $out;
        }

        $zipPath = $this->tempFile();
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
            throw new RuntimeException('Could not create the .xlsx archive.');
        }
        $zip->addFromString('[Content_Types].xml', $this->contentTypes());
        $zip->addFromString('_rels/.rels', $this->rootRels());
        $zip->addFromString('xl/workbook.xml', $this->workbookXml());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRels());
        $zip->addFromString('xl/styles.xml', $this->stylesXml());
        foreach ($final as $i => $path) {
            $zip->addFile($path, 'xl/worksheets/sheet' . ($i + 1) . '.xml');
        }
        if (!$zip->close()) throw new RuntimeException('Could not finish the .xlsx archive.');
        return $zipPath;
    }

    public function cleanup(): void
    {
        foreach ($this->sheets as $sh) { if (!empty($sh['fh'])) @fclose($sh['fh']); }
        foreach ($this->tmp as $p) { if (is_file($p)) @unlink($p); }
        $this->tmp = [];
    }

    public function __destruct() { $this->cleanup(); }

    /* ---------- internals ---------- */

    private function nameTaken(string $n): bool
    {
        foreach ($this->sheets as $s) if (strcasecmp($s['name'], $n) === 0) return true;
        return false;
    }

    private function tempFile(): string
    {
        $p = tempnam(sys_get_temp_dir(), 'dfx');
        if ($p === false) throw new RuntimeException('No writable temporary directory for the export.');
        $this->tmp[] = $p;
        return $p;
    }

    private function styleFor(string $type): int
    {
        switch ($type) {
            case 'date':     return self::S_DATE;
            case 'datetime': return self::S_DATETIME;
            case 'money':    return self::S_MONEY;
            case 'pct':      return self::S_PCT;
            case 'int':      return self::S_INT;
            case 'num':      return self::S_NUM;
            default:         return self::S_DEFAULT;
        }
    }

    private static function col(int $i): string // 1-based -> A, B, ... AA
    {
        $s = '';
        while ($i > 0) { $m = ($i - 1) % 26; $s = chr(65 + $m) . $s; $i = intdiv($i - 1, 26); }
        return $s;
    }

    private static function esc(string $s): string
    {
        if (!preg_match('//u', $s)) {
            $conv = @iconv('UTF-8', 'UTF-8//IGNORE', $s);
            $s = $conv === false ? '' : $conv;
        }
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', '', $s);
        if ($s === null) $s = '';
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function serial($v, bool $withTime): ?float
    {
        if ($v === null || $v === '') return null;
        try { $dt = new DateTimeImmutable((string)$v, new DateTimeZone('UTC')); }
        catch (Throwable $e) { return null; }
        $days = $dt->getTimestamp() / 86400 + 25569;
        return $withTime ? round($days, 6) : floor($days);
    }

    private function rawRow(int $s, array $cells): void
    {
        $sh =& $this->sheets[$s];
        if ($sh['row'] >= self::MAX_ROWS) {
            throw new RuntimeException('This export has more rows than one Excel worksheet can hold (1,048,576). Narrow the filters and export again.');
        }
        $sh['row']++;
        $r = $sh['row'];
        $xml = '<row r="' . $r . '">';
        $ci = 0;
        foreach ($cells as $cell) {
            $ci++;
            [$v, $type, $style] = $cell;
            if ($v === null || $v === '') continue;
            $ref = self::col($ci) . $r;
            switch ($type) {
                case 'int':
                case 'num':
                case 'money':
                case 'pct':
                    if (!is_numeric($v)) { $xml .= $this->textCell($ref, (string)$v, self::S_DEFAULT); break; }
                    $n = (float)$v;
                    if ($type === 'pct') $n = $n / 100;
                    $xml .= '<c r="' . $ref . '" s="' . $style . '"><v>' . rtrim(rtrim(sprintf('%.10F', $n), '0'), '.') . '</v></c>';
                    break;
                case 'date':
                case 'datetime':
                    $ser = self::serial($v, $type === 'datetime');
                    if ($ser === null) { $xml .= $this->textCell($ref, (string)$v, self::S_DEFAULT); break; }
                    $xml .= '<c r="' . $ref . '" s="' . $style . '"><v>' . $ser . '</v></c>';
                    break;
                default:
                    $xml .= $this->textCell($ref, (string)$v, $style);
            }
        }
        $xml .= '</row>';
        fwrite($sh['fh'], $xml);
    }

    private function textCell(string $ref, string $text, int $style): string
    {
        // Cells are written as inline strings, which Excel never evaluates as formulas, so the text is stored as-is.
        if (strlen($text) > 32000) $text = substr($text, 0, 32000);
        return '<c r="' . $ref . '" t="inlineStr" s="' . $style . '"><is><t xml:space="preserve">' . self::esc($text) . '</t></is></c>';
    }

    private function sheetHead(array $sh): string
    {
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
           . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
        $x .= '<sheetViews><sheetView workbookViewId="0">';
        if ($sh['hdrRow'] !== null) {
            $x .= '<pane ySplit="' . $sh['hdrRow'] . '" topLeftCell="A' . ($sh['hdrRow'] + 1) . '" activePane="bottomLeft" state="frozen"/>'
              . '<selection pane="bottomLeft" activeCell="A' . ($sh['hdrRow'] + 1) . '" sqref="A' . ($sh['hdrRow'] + 1) . '"/>';
        }
        $x .= '</sheetView></sheetViews><sheetFormatPr defaultRowHeight="15"/>';
        $x .= '<cols>';
        $n = max(1, $sh['lastCol']);
        for ($i = 1; $i <= $n; $i++) {
            $w = min(255, max(4, (float)($sh['widths'][$i - 1] ?? ($i === 1 ? 30 : 18))));
            $x .= '<col min="' . $i . '" max="' . $i . '" width="' . $w . '" customWidth="1"/>';
        }
        $x .= '</cols><sheetData>';
        return $x;
    }

    private function sheetTail(array $sh): string
    {
        if ($sh['hdrRow'] === null || $sh['row'] <= $sh['hdrRow']) return '';
        return '<autoFilter ref="A' . $sh['hdrRow'] . ':' . self::col($sh['lastCol']) . $sh['row'] . '"/>';
    }

    private function contentTypes(): string
    {
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
           . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
           . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
           . '<Default Extension="xml" ContentType="application/xml"/>'
           . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
           . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        foreach ($this->sheets as $i => $_) {
            $x .= '<Override PartName="/xl/worksheets/sheet' . ($i + 1) . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        return $x . '</Types>';
    }

    private function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
             . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
             . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
             . '</Relationships>';
    }

    private function workbookXml(): string
    {
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
           . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
        foreach ($this->sheets as $i => $sh) {
            $x .= '<sheet name="' . self::esc($sh['name']) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>';
        }
        return $x . '</sheets></workbook>';
    }

    private function workbookRels(): string
    {
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
           . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        foreach ($this->sheets as $i => $_) {
            $x .= '<Relationship Id="rId' . ($i + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . ($i + 1) . '.xml"/>';
        }
        $x .= '<Relationship Id="rId' . (count($this->sheets) + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        return $x . '</Relationships>';
    }

    private function stylesXml(): string
    {
        // fonts: 0 normal, 1 bold 14, 2 bold, 3 italic grey
        // fills: 0 none, 1 gray125 (required), 2 light blue header
        // cellXfs order must match the S_* constants.
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="3">'
            . '<numFmt numFmtId="164" formatCode="yyyy\-mm\-dd"/>'
            . '<numFmt numFmtId="165" formatCode="yyyy\-mm\-dd\ hh:mm"/>'
            . '<numFmt numFmtId="166" formatCode="&quot;₱&quot;#,##0.00"/>'
            . '</numFmts>'
            . '<fonts count="4">'
            . '<font><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="14"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><name val="Calibri"/></font>'
            . '<font><i/><sz val="10"/><color rgb="FF555555"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFDDE7F5"/><bgColor indexed="64"/></patternFill></fill></fills>'
            . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border><left/><right/><top/><bottom style="thin"><color auto="1"/></bottom><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="13">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'                                                              // 0 default
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                                                // 1 title
            . '<xf numFmtId="0" fontId="2" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>' // 2 header
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'                                      // 3 date
            . '<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'                                      // 4 datetime
            . '<xf numFmtId="166" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'                                      // 5 money
            . '<xf numFmtId="10" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'                                       // 6 pct 0.00%
            . '<xf numFmtId="1" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'                                        // 7 int
            . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                                                // 8 bold
            . '<xf numFmtId="166" fontId="2" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>'                        // 9 money bold
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment wrapText="1" vertical="top"/></xf>' // 10 wrap
            . '<xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'                                        // 11 #,##0.00
            . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                                                // 12 note
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }
}
