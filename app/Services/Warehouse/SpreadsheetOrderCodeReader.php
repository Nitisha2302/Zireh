<?php

namespace App\Services\Warehouse;

use Illuminate\Validation\ValidationException;
use XMLReader;
use ZipArchive;

class SpreadsheetOrderCodeReader
{
    /**
     * Header keywords ranked by specificity for automatic barcode/order column detection.
     *
     * @var list<string>
     */
    private const HEADER_KEYWORDS = [
        'parcel_code',
        'parcel code',
        'order_code',
        'order code',
        'elim_order_id',
        'elim order',
        'tracking_id',
        'tracking_number',
        'tracking',
        'barcode',
        'order_id',
        'order id',
        'parcel',
        'waybill',
        'code',
        'track',
        'awb',
        'id',
        '运单号',
        '快递单号',
        '物流单号',
        '包裹号',
        '订单号',
        '单号',
        '条形码',
        '条码',
        'номер заказа',
        'трек',
        'штрихкод',
        'код',
        'рамз',
        'фармоиш',
    ];

    /**
     * Inspect an uploaded spreadsheet (.xlsx, .csv, .tsv, .txt) and extract order codes.
     *
     * @return array{
     *     columns: array<string, string>,
     *     selected_column: string,
     *     detected_column: string,
     *     has_header: bool,
     *     detected_has_header: bool,
     *     sample_rows: list<array<string, string>>,
     *     rows: list<array{row_number: int, raw_code: string}>
     * }
     */
    public function inspect(
        string $filePath,
        string $extension,
        ?string $columnOverride = null,
        ?bool $hasHeaderOverride = null,
    ): array {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw ValidationException::withMessages([
                'spreadsheetFile' => [__('admin.bulk_upload_file_unreadable')],
            ]);
        }

        $ext = strtolower(trim($extension));

        $grid = match ($ext) {
            'xlsx' => $this->readXlsxGrid($filePath),
            'xls' => $this->readXlsCompatibleGrid($filePath),
            'csv', 'tsv', 'txt' => $this->readDelimitedGrid($filePath, $ext === 'tsv' ? "\t" : null),
            default => throw ValidationException::withMessages([
                'spreadsheetFile' => [__('admin.bulk_upload_unsupported_format')],
            ]),
        };

        if ($grid === []) {
            throw ValidationException::withMessages([
                'spreadsheetFile' => [__('admin.bulk_upload_empty_file')],
            ]);
        }

        $columnKeys = $this->collectColumnKeys($grid);
        if ($columnKeys === []) {
            throw ValidationException::withMessages([
                'spreadsheetFile' => [__('admin.bulk_upload_empty_file')],
            ]);
        }

        $firstRowNumber = array_key_first($grid);
        $firstRow = $grid[$firstRowNumber] ?? [];

        $detectedHasHeader = $this->detectHasHeader($firstRow, $columnKeys);
        $hasHeader = $hasHeaderOverride ?? $detectedHasHeader;

        $detectedColumn = $this->detectBestColumn($grid, $columnKeys, $firstRow, $hasHeader);
        $selectedColumn = ($columnOverride !== null && in_array($columnOverride, $columnKeys, true))
            ? $columnOverride
            : $detectedColumn;

        $columns = [];
        foreach ($columnKeys as $colKey) {
            $headerPreview = $hasHeader ? trim((string) ($firstRow[$colKey] ?? '')) : '';
            $columns[$colKey] = $headerPreview !== ''
                ? sprintf('%s (%s)', $colKey, mb_strimwidth($headerPreview, 0, 28, '…'))
                : sprintf('%s %s', __('admin.column'), $colKey);
        }

        $sampleRows = [];
        $sampleCount = 0;
        foreach ($grid as $rowNumber => $rowCells) {
            if ($sampleCount >= 5) {
                break;
            }
            $sample = ['_row' => (string) $rowNumber];
            foreach ($columnKeys as $colKey) {
                $sample[$colKey] = (string) ($rowCells[$colKey] ?? '');
            }
            $sampleRows[] = $sample;
            $sampleCount++;
        }

        $extractedRows = [];
        foreach ($grid as $rowNumber => $rowCells) {
            if ($hasHeader && $rowNumber === $firstRowNumber) {
                continue;
            }

            $rawValue = $this->cleanCellValue((string) ($rowCells[$selectedColumn] ?? ''));
            if ($rawValue === '') {
                continue;
            }

            $extractedRows[] = [
                'row_number' => (int) $rowNumber,
                'raw_code' => $rawValue,
            ];
        }

        return [
            'columns' => $columns,
            'selected_column' => $selectedColumn,
            'detected_column' => $detectedColumn,
            'has_header' => $hasHeader,
            'detected_has_header' => $detectedHasHeader,
            'sample_rows' => $sampleRows,
            'rows' => $extractedRows,
        ];
    }

    /**
     * Generate a minimal valid binary .xlsx file from an array of rows.
     *
     * @param  list<list<string|int|float>>  $rows
     */
    public static function buildXlsxContent(array $rows): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new \RuntimeException('PHP zip extension is required to build XLSX files.');
        }

        $tmpPath = tempnam(sys_get_temp_dir(), 'zireh_xlsx_');
        if ($tmpPath === false) {
            throw new \RuntimeException('Unable to allocate temporary file for XLSX generation.');
        }

        $zip = new ZipArchive;
        if ($zip->open($tmpPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpPath);
            throw new \RuntimeException('Unable to create XLSX archive.');
        }

        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'</Types>';

        $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';

        $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="Scanned Orders" sheetId="1" r:id="rId1"/></sheets>'
            .'</workbook>';

        $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'</Relationships>';

        $sheetRowsXml = '';
        foreach (array_values($rows) as $rowIdx => $cells) {
            $excelRow = $rowIdx + 1;
            $cellsXml = '';
            foreach (array_values($cells) as $colIdx => $value) {
                $colLetter = self::indexToColumnLetters($colIdx);
                $escaped = htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $cellsXml .= sprintf(
                    '<c r="%s%d" t="inlineStr"><is><t>%s</t></is></c>',
                    $colLetter,
                    $excelRow,
                    $escaped
                );
            }
            $sheetRowsXml .= sprintf('<row r="%d">%s</row>', $excelRow, $cellsXml);
        }

        $sheet1 = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetData>'.$sheetRowsXml.'</sheetData>'
            .'</worksheet>';

        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rootRels);
        $zip->addFromString('xl/workbook.xml', $workbook);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet1);
        $zip->close();

        $binary = file_get_contents($tmpPath);
        @unlink($tmpPath);

        if ($binary === false) {
            throw new \RuntimeException('Failed to read generated XLSX content.');
        }

        return $binary;
    }

    /**
     * Read all populated rows from the primary worksheet of an .xlsx file.
     *
     * @return array<int, array<string, string>>
     */
    protected function readXlsxGrid(string $filePath): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw ValidationException::withMessages([
                'spreadsheetFile' => [__('admin.bulk_upload_zip_extension_missing')],
            ]);
        }

        $zip = new ZipArchive;
        if ($zip->open($filePath) !== true) {
            throw ValidationException::withMessages([
                'spreadsheetFile' => [__('admin.bulk_upload_invalid_xlsx')],
            ]);
        }

        try {
            $sharedStrings = $this->readXlsxSharedStrings($zip);
            $sheetPath = $this->resolvePrimaryWorksheetPath($zip);

            if ($sheetPath === null) {
                throw ValidationException::withMessages([
                    'spreadsheetFile' => [__('admin.bulk_upload_invalid_xlsx')],
                ]);
            }

            $sheetXml = $zip->getFromName($sheetPath);
            if ($sheetXml === false || trim($sheetXml) === '') {
                return [];
            }

            return $this->parseWorksheetXml($sheetXml, $sharedStrings);
        } finally {
            $zip->close();
        }
    }

    /**
     * @return list<string>
     */
    protected function readXlsxSharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false || trim($xml) === '') {
            return [];
        }

        $reader = new XMLReader;
        if (! @$reader->XML($xml, 'UTF-8', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [];
        }

        $strings = [];
        $inSi = false;
        $currentText = '';

        while (@$reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                if ($reader->localName === 'si') {
                    $inSi = true;
                    $currentText = '';
                } elseif ($inSi && $reader->localName === 't') {
                    $currentText .= $reader->readString();
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'si') {
                $strings[] = $currentText;
                $inSi = false;
                $currentText = '';
            }
        }

        $reader->close();

        return $strings;
    }

    protected function resolvePrimaryWorksheetPath(ZipArchive $zip): ?string
    {
        $workbookXml = $zip->getFromName('xl/workbook.xml');
        $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');

        if ($workbookXml !== false && $relsXml !== false) {
            $workbook = @simplexml_load_string($workbookXml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOERROR);
            $rels = @simplexml_load_string($relsXml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOERROR);

            if ($workbook !== false && $rels !== false) {
                $relMap = [];
                foreach ($rels->Relationship as $rel) {
                    $id = (string) ($rel['Id'] ?? '');
                    $target = (string) ($rel['Target'] ?? '');
                    if ($id !== '' && $target !== '') {
                        $relMap[$id] = ltrim($target, '/');
                    }
                }

                $firstRid = null;
                if (isset($workbook->sheets->sheet[0])) {
                    $attrs = $workbook->sheets->sheet[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                    $firstRid = $attrs && isset($attrs['id']) ? (string) $attrs['id'] : null;
                }

                if ($firstRid !== null && isset($relMap[$firstRid])) {
                    $target = $relMap[$firstRid];
                    $candidate = str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
                    if ($zip->locateName($candidate) !== false) {
                        return $candidate;
                    }
                }
            }
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (is_string($name) && preg_match('#^xl/worksheets/sheet\d+\.xml$#i', $name) === 1) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $sharedStrings
     * @return array<int, array<string, string>>
     */
    protected function parseWorksheetXml(string $sheetXml, array $sharedStrings): array
    {
        $reader = new XMLReader;
        if (! @$reader->XML($sheetXml, 'UTF-8', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw ValidationException::withMessages([
                'spreadsheetFile' => [__('admin.bulk_upload_invalid_xlsx')],
            ]);
        }

        $grid = [];
        $currentRowNumber = 0;
        $currentRowCells = [];
        $currentColLetter = null;
        $currentCellType = '';
        $currentCellValue = '';
        $sequentialColIndex = 0;
        $inCell = false;

        while (@$reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                $name = $reader->localName;

                if ($name === 'row') {
                    $rAttr = $reader->getAttribute('r');
                    $currentRowNumber = ($rAttr !== null && ctype_digit($rAttr))
                        ? (int) $rAttr
                        : ($currentRowNumber + 1);
                    $currentRowCells = [];
                    $sequentialColIndex = 0;
                } elseif ($name === 'c') {
                    $inCell = true;
                    $ref = (string) ($reader->getAttribute('r') ?? '');
                    $col = preg_replace('/\d+/', '', $ref);
                    $currentColLetter = ($col !== null && $col !== '')
                        ? strtoupper($col)
                        : self::indexToColumnLetters($sequentialColIndex);
                    $sequentialColIndex++;
                    $currentCellType = (string) ($reader->getAttribute('t') ?? '');
                    $currentCellValue = '';
                } elseif ($inCell && $name === 'v') {
                    $currentCellValue = $reader->readString();
                } elseif ($inCell && $name === 't') {
                    $currentCellValue .= $reader->readString();
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                $name = $reader->localName;

                if ($name === 'c' && $inCell && $currentColLetter !== null) {
                    $resolved = $this->resolveCellValue($currentCellType, $currentCellValue, $sharedStrings);
                    if ($resolved !== '') {
                        $currentRowCells[$currentColLetter] = $resolved;
                    }
                    $inCell = false;
                    $currentColLetter = null;
                    $currentCellType = '';
                    $currentCellValue = '';
                } elseif ($name === 'row' && $currentRowCells !== []) {
                    $grid[$currentRowNumber] = $currentRowCells;
                }
            }
        }

        $reader->close();

        return $grid;
    }

    /**
     * @param  list<string>  $sharedStrings
     */
    protected function resolveCellValue(string $type, string $rawValue, array $sharedStrings): string
    {
        $value = trim($rawValue);
        if ($value === '') {
            return '';
        }

        if ($type === 's') {
            $idx = (int) $value;

            return $this->cleanCellValue((string) ($sharedStrings[$idx] ?? ''));
        }

        if ($type === 'b') {
            return $value === '1' ? 'TRUE' : 'FALSE';
        }

        // Preserve exact digits when a barcode number was stored in scientific notation by Excel.
        if (($type === '' || $type === 'n') && preg_match('/^\d+(?:\.\d+)?[eE]\+\d+$/', $value) === 1) {
            $formatted = sprintf('%.0f', (float) $value);

            return $this->cleanCellValue($formatted);
        }

        // Strip Excel's ".0" suffix when long numeric tracking numbers were stored as floats.
        if (($type === '' || $type === 'n') && preg_match('/^(\d+)\.0+$/', $value, $intMatch) === 1) {
            return $this->cleanCellValue($intMatch[1]);
        }

        return $this->cleanCellValue($value);
    }

    /**
     * Handle .xls files exported by scanner tools (may actually be XLSX, HTML table,
     * SpreadsheetML XML, or CSV/TSV text). Legacy binary BIFF8 .xls asks user to save as .xlsx/.csv.
     *
     * @return array<int, array<string, string>>
     */
    protected function readXlsCompatibleGrid(string $filePath): array
    {
        $head = (string) file_get_contents($filePath, false, null, 0, 2048);

        // Zip header (PK..) → actually an .xlsx
        if (str_starts_with($head, "PK\x03\x04")) {
            return $this->readXlsxGrid($filePath);
        }

        // Legacy binary OLE2 Compound Document (.xls BIFF8)
        if (str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            throw ValidationException::withMessages([
                'spreadsheetFile' => [__('admin.bulk_upload_legacy_xls_hint')],
            ]);
        }

        // HTML table masquerading as .xls
        if (stripos($head, '<table') !== false || stripos($head, '<html') !== false) {
            return $this->readHtmlTableGrid($filePath);
        }

        // SpreadsheetML 2003 XML
        if (stripos($head, 'schemas-microsoft-com:office:spreadsheet') !== false) {
            return $this->readSpreadsheetMlGrid($filePath);
        }

        // Otherwise treat as delimited CSV/TSV text
        return $this->readDelimitedGrid($filePath);
    }

    /**
     * @return array<int, array<string, string>>
     */
    protected function readHtmlTableGrid(string $filePath): array
    {
        $html = (string) file_get_contents($filePath);
        if (trim($html) === '') {
            return [];
        }

        $dom = new \DOMDocument;
        libxml_use_internal_errors(true);
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();

        $grid = [];
        $rowNumber = 0;
        foreach ($dom->getElementsByTagName('tr') as $tr) {
            $rowNumber++;
            $cells = [];
            $colIndex = 0;
            foreach ($tr->childNodes as $child) {
                if (! $child instanceof \DOMElement) {
                    continue;
                }
                $tag = strtolower($child->tagName);
                if ($tag !== 'td' && $tag !== 'th') {
                    continue;
                }
                $val = $this->cleanCellValue($child->textContent);
                if ($val !== '') {
                    $cells[self::indexToColumnLetters($colIndex)] = $val;
                }
                $colIndex++;
            }
            if ($cells !== []) {
                $grid[$rowNumber] = $cells;
            }
        }

        return $grid;
    }

    /**
     * @return array<int, array<string, string>>
     */
    protected function readSpreadsheetMlGrid(string $filePath): array
    {
        $xml = (string) file_get_contents($filePath);
        $doc = @simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOERROR);
        if ($doc === false) {
            return [];
        }

        $doc->registerXPathNamespace('ss', 'urn:schemas-microsoft-com:office:spreadsheet');
        $rows = $doc->xpath('//ss:Worksheet[1]//ss:Table/ss:Row') ?: [];

        $grid = [];
        $rowNumber = 0;
        foreach ($rows as $rowNode) {
            $rowNumber++;
            $cells = [];
            $colIndex = 0;
            foreach ($rowNode->children('urn:schemas-microsoft-com:office:spreadsheet')->Cell as $cellNode) {
                $attrs = $cellNode->attributes('urn:schemas-microsoft-com:office:spreadsheet');
                if (isset($attrs['Index']) && (int) $attrs['Index'] > 0) {
                    $colIndex = (int) $attrs['Index'] - 1;
                }
                $dataNode = $cellNode->children('urn:schemas-microsoft-com:office:spreadsheet')->Data;
                $val = $this->cleanCellValue((string) $dataNode);
                if ($val !== '') {
                    $cells[self::indexToColumnLetters($colIndex)] = $val;
                }
                $colIndex++;
            }
            if ($cells !== []) {
                $grid[$rowNumber] = $cells;
            }
        }

        return $grid;
    }

    /**
     * Read CSV/TSV/plain-text barcode export into the same grid shape as XLSX.
     *
     * @return array<int, array<string, string>>
     */
    protected function readDelimitedGrid(string $filePath, ?string $forcedDelimiter = null): array
    {
        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw ValidationException::withMessages([
                'spreadsheetFile' => [__('admin.bulk_upload_file_unreadable')],
            ]);
        }

        try {
            $firstSampleLines = [];
            for ($i = 0; $i < 5 && ! feof($handle); $i++) {
                $line = fgets($handle);
                if ($line !== false) {
                    $firstSampleLines[] = $line;
                }
            }
            rewind($handle);

            $delimiter = $forcedDelimiter ?? $this->detectDelimiter(implode("\n", $firstSampleLines));

            $grid = [];
            $rowNumber = 0;

            while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
                $rowNumber++;

                if ($rowNumber === 1 && isset($row[0])) {
                    $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $row[0]) ?? (string) $row[0];
                }

                $cells = [];
                foreach (array_values($row) as $colIndex => $cellValue) {
                    $cleaned = $this->cleanCellValue((string) $cellValue);
                    if ($cleaned !== '') {
                        $cells[self::indexToColumnLetters($colIndex)] = $cleaned;
                    }
                }

                if ($cells !== []) {
                    $grid[$rowNumber] = $cells;
                }
            }

            return $grid;
        } finally {
            fclose($handle);
        }
    }

    protected function detectDelimiter(string $sample): string
    {
        $counts = [
            ',' => substr_count($sample, ','),
            ';' => substr_count($sample, ';'),
            "\t" => substr_count($sample, "\t"),
        ];

        arsort($counts);
        $top = array_key_first($counts);

        return ($top !== null && $counts[$top] > 0) ? $top : ',';
    }

    /**
     * @param  array<int, array<string, string>>  $grid
     * @return list<string>
     */
    protected function collectColumnKeys(array $grid): array
    {
        $keys = [];
        foreach ($grid as $rowCells) {
            foreach (array_keys($rowCells) as $col) {
                $keys[$col] = true;
            }
        }

        $colList = array_keys($keys);
        usort($colList, static function (string $a, string $b): int {
            $lenDiff = strlen($a) <=> strlen($b);

            return $lenDiff !== 0 ? $lenDiff : ($a <=> $b);
        });

        return $colList;
    }

    /**
     * @param  array<string, string>  $firstRow
     * @param  list<string>  $columnKeys
     */
    protected function detectHasHeader(array $firstRow, array $columnKeys): bool
    {
        foreach ($columnKeys as $colKey) {
            $cell = mb_strtolower(trim((string) ($firstRow[$colKey] ?? '')), 'UTF-8');
            if ($cell === '') {
                continue;
            }

            // If row 1 already matches a known barcode pattern, there is no header row.
            if ($this->looksLikeOrderCode($cell)) {
                return false;
            }

            foreach (self::HEADER_KEYWORDS as $keyword) {
                if ($cell === $keyword || str_contains($cell, $keyword)) {
                    return true;
                }
            }
        }

        // If row 1 contains alphabetic labels (Latin/Cyrillic/CJK without digits), treat it as header.
        foreach ($columnKeys as $colKey) {
            $cell = trim((string) ($firstRow[$colKey] ?? ''));
            if ($cell !== '' && preg_match('/^[\p{L}][\p{L}\s_\-#]{0,30}$/u', $cell) === 1 && ! $this->looksLikeOrderCode($cell)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, array<string, string>>  $grid
     * @param  list<string>  $columnKeys
     * @param  array<string, string>  $firstRow
     */
    protected function detectBestColumn(array $grid, array $columnKeys, array $firstRow, bool $hasHeader): string
    {
        if (count($columnKeys) === 1) {
            return $columnKeys[0];
        }

        if ($hasHeader) {
            $bestCol = null;
            $bestKeywordRank = PHP_INT_MAX;

            foreach ($columnKeys as $colKey) {
                $header = mb_strtolower(trim((string) ($firstRow[$colKey] ?? '')), 'UTF-8');
                if ($header === '') {
                    continue;
                }

                foreach (self::HEADER_KEYWORDS as $rank => $keyword) {
                    if ($header === $keyword || str_contains($header, $keyword)) {
                        if ($rank < $bestKeywordRank) {
                            $bestKeywordRank = $rank;
                            $bestCol = $colKey;
                        }
                        break;
                    }
                }
            }

            if ($bestCol !== null) {
                return $bestCol;
            }
        }

        // Otherwise score columns by how many of the first 25 data rows look like order/parcel codes.
        $scores = array_fill_keys($columnKeys, 0);
        $firstRowNum = array_key_first($grid);
        $checked = 0;

        foreach ($grid as $rowNum => $rowCells) {
            if ($hasHeader && $rowNum === $firstRowNum) {
                continue;
            }
            if ($checked >= 25) {
                break;
            }
            $checked++;

            foreach ($columnKeys as $colKey) {
                $val = trim((string) ($rowCells[$colKey] ?? ''));
                if ($val === '') {
                    continue;
                }

                if ($this->looksLikeOrderCode($val)) {
                    $scores[$colKey] += 5;
                } elseif (preg_match('/^[A-Za-z0-9\-_#]{4,}$/', $val) === 1) {
                    $scores[$colKey] += 2;
                } else {
                    $scores[$colKey] += 1;
                }
            }
        }

        arsort($scores);

        return (string) (array_key_first($scores) ?? $columnKeys[0]);
    }

    protected function looksLikeOrderCode(string $value): bool
    {
        $upper = strtoupper(trim($value));

        if (str_starts_with($upper, 'PCL-') || str_starts_with($upper, 'CARGO-PARCEL:') || str_starts_with($upper, 'CARGO-PICKUP:')) {
            return true;
        }

        if (preg_match('/^ORD[-_A-Z]*\d+$/', $upper) === 1) {
            return true;
        }

        if (preg_match('/^#\d+$/', $upper) === 1) {
            return true;
        }

        // Tracking / courier barcodes are usually >= 8 alphanumeric characters containing digits (no spaces).
        return preg_match('/^(?=.*\d)[A-Za-z0-9\-_]{8,64}$/', $upper) === 1;
    }

    protected function cleanCellValue(string $value): string
    {
        // Remove invisible zero-width chars, BOM, and surrounding whitespace.
        $cleaned = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $value) ?? $value;

        return trim($cleaned);
    }

    public static function indexToColumnLetters(int $index): string
    {
        $letters = '';
        $num = $index + 1;

        while ($num > 0) {
            $remainder = ($num - 1) % 26;
            $letters = chr(65 + $remainder).$letters;
            $num = intdiv($num - 1, 26);
        }

        return $letters;
    }
}
