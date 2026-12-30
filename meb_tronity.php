<?php
declare(strict_types=1);

/**
 * Official Tronity XLSX importer (Charges.xlsx and Trips.xlsx).
 *
 * Pure PHP 8.3 with zero external dependencies: reads OpenXML (.xlsx) spreadsheets via
 * ZipArchive with a built-in pure-PHP ZIP central-directory fallback (zlib/gzinflate),
 * converts Tronity charges into <prefix>charge_sessions + charging snapshots, and converts
 * Tronity trips into synthetic <prefix>snapshots (with 20-minute interpolation for long trips
 * so calendar/charts/mileage reconstruction matches live We Connect polling).
 *
 * Non-destructive and idempotent by default: never overwrites existing live data.
 */

require_once __DIR__ . '/meb_lib.php';

const MEB_TRONITY_MAX_FILE_BYTES = 20 * 1024 * 1024;
const MEB_TRONITY_MAX_XML_BYTES = 50 * 1024 * 1024;
const MEB_TRONITY_INTERP_THRESHOLD_SEC = 1500; // 25 min
const MEB_TRONITY_INTERP_STEP_SEC = 1200;      // 20 min (< MEB_TRIP_GAP_SECONDS = 1800)
const MEB_TRONITY_SESSION_DUP_WINDOW_SEC = 120;
const MEB_TRONITY_FALLBACK_VIN = 'TRONITYIMPORT0000';

/**
 * Reads a single named entry from a ZIP archive (.xlsx).
 * Uses ZipArchive when available, falling back to a pure-PHP ZIP central-directory reader.
 */
function meb_zip_read_entry(string $zipPath, string $entryName, bool $forcePurePhp = false): ?string
{
    if (!is_file($zipPath) || !is_readable($zipPath)) {
        throw new RuntimeException(meb_t('import.err_file_unreadable'));
    }
    $size = filesize($zipPath);
    if ($size === false || $size <= 0 || $size > MEB_TRONITY_MAX_FILE_BYTES) {
        throw new RuntimeException(meb_t('import.err_file_size'));
    }

    $normalized = ltrim(str_replace('\\', '/', $entryName), '/');

    if (!$forcePurePhp && class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException(meb_t('import.err_invalid_xlsx'));
        }
        try {
            $stat = $zip->statName($normalized);
            if (!is_array($stat)) {
                return null;
            }
            if (($stat['size'] ?? 0) > MEB_TRONITY_MAX_XML_BYTES) {
                throw new RuntimeException(meb_t('import.err_file_size'));
            }
            $data = $zip->getFromName($normalized);
            return is_string($data) ? $data : null;
        } finally {
            $zip->close();
        }
    }

    return meb_zip_read_entry_pure($zipPath, $normalized);
}

/**
 * Pure-PHP ZIP central-directory reader supporting stored (0) and deflated (8) entries.
 */
function meb_zip_read_entry_pure(string $zipPath, string $entryName): ?string
{
    $bin = file_get_contents($zipPath);
    if (!is_string($bin) || strlen($bin) < 22) {
        throw new RuntimeException(meb_t('import.err_invalid_xlsx'));
    }
    $len = strlen($bin);

    // Locate End of Central Directory record (PK\x05\x06) within the trailing 65557 bytes.
    $searchStart = max(0, $len - 65557);
    $eocdPos = strrpos(substr($bin, $searchStart), "\x50\x4b\x05\x06");
    if ($eocdPos === false) {
        throw new RuntimeException(meb_t('import.err_invalid_xlsx'));
    }
    $eocdPos += $searchStart;
    $eocd = unpack('vdisk/vcdDisk/ventriesDisk/ventriesTotal/VcdSize/VcdOffset/vcommentLen', substr($bin, $eocdPos + 4, 18));
    if (!is_array($eocd)) {
        throw new RuntimeException(meb_t('import.err_invalid_xlsx'));
    }

    $pos = (int) $eocd['cdOffset'];
    $cdEnd = $pos + (int) $eocd['cdSize'];
    if ($pos < 0 || $cdEnd > $len) {
        throw new RuntimeException(meb_t('import.err_invalid_xlsx'));
    }

    while ($pos + 46 <= $cdEnd) {
        if (substr($bin, $pos, 4) !== "\x50\x4b\x01\x02") {
            break;
        }
        $hdr = unpack(
            'vverMade/vverNeed/vflags/vmethod/vmtime/vmdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen/vdiskStart/vinternalAttr/VexternalAttr/VlocalOffset',
            substr($bin, $pos + 4, 42)
        );
        if (!is_array($hdr)) {
            break;
        }
        $nameLen = (int) $hdr['nameLen'];
        $name = substr($bin, $pos + 46, $nameLen);
        $nextPos = $pos + 46 + $nameLen + (int) $hdr['extraLen'] + (int) $hdr['commentLen'];

        if (ltrim(str_replace('\\', '/', $name), '/') === $entryName) {
            $uncompSize = (int) $hdr['uncompSize'];
            if ($uncompSize > MEB_TRONITY_MAX_XML_BYTES) {
                throw new RuntimeException(meb_t('import.err_file_size'));
            }
            $localOffset = (int) $hdr['localOffset'];
            if ($localOffset < 0 || $localOffset + 30 > $len || substr($bin, $localOffset, 4) !== "\x50\x4b\x03\x04") {
                throw new RuntimeException(meb_t('import.err_invalid_xlsx'));
            }
            $lh = unpack('vver/vflags/vmethod/vmtime/vmdate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen', substr($bin, $localOffset + 4, 26));
            if (!is_array($lh)) {
                throw new RuntimeException(meb_t('import.err_invalid_xlsx'));
            }
            $dataOffset = $localOffset + 30 + (int) $lh['nameLen'] + (int) $lh['extraLen'];
            $compSize = (int) $hdr['compSize'];
            if ($dataOffset + $compSize > $len) {
                throw new RuntimeException(meb_t('import.err_invalid_xlsx'));
            }
            $raw = substr($bin, $dataOffset, $compSize);
            $method = (int) $hdr['method'];
            if ($method === 0) {
                return $raw;
            }
            if ($method === 8) {
                if (!function_exists('gzinflate')) {
                    throw new RuntimeException(meb_t('import.err_zip_unsupported'));
                }
                $inflated = @gzinflate($raw);
                if (!is_string($inflated) || strlen($inflated) > MEB_TRONITY_MAX_XML_BYTES) {
                    throw new RuntimeException(meb_t('import.err_invalid_xlsx'));
                }
                return $inflated;
            }
            throw new RuntimeException(meb_t('import.err_zip_unsupported'));
        }
        $pos = $nextPos;
    }

    return null;
}

/**
 * Parses an XML string safely (rejects DTD/ENTITY declarations and disables network access).
 */
function meb_xlsx_load_xml(string $xml): SimpleXMLElement
{
    if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $xml)) {
        throw new RuntimeException(meb_t('import.err_invalid_xlsx'));
    }
    $prev = libxml_use_internal_errors(true);
    try {
        $el = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        if (!$el instanceof SimpleXMLElement) {
            throw new RuntimeException(meb_t('import.err_invalid_xlsx'));
        }
        return $el;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
    }
}

/**
 * Converts an Excel cell reference (e.g. 'AB12') to a 0-based column index.
 */
function meb_xlsx_col_index(string $cellRef): int
{
    if (!preg_match('/^([A-Z]+)/i', $cellRef, $m)) {
        return -1;
    }
    $letters = strtoupper($m[1]);
    $idx = 0;
    $len = strlen($letters);
    for ($i = 0; $i < $len; $i++) {
        $idx = $idx * 26 + (ord($letters[$i]) - ord('A') + 1);
    }
    return $idx - 1;
}

/**
 * Resolves the archive path to the first worksheet in an .xlsx file.
 */
function meb_xlsx_first_sheet_path(string $filePath, bool $forcePurePhp = false): string
{
    $wbXml = meb_zip_read_entry($filePath, 'xl/workbook.xml', $forcePurePhp);
    $relsXml = meb_zip_read_entry($filePath, 'xl/_rels/workbook.xml.rels', $forcePurePhp);
    if ($wbXml !== null && $relsXml !== null) {
        try {
            $wb = meb_xlsx_load_xml($wbXml);
            $wb->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $sheets = $wb->xpath('//m:sheets/m:sheet');
            if (is_array($sheets) && isset($sheets[0])) {
                $rAttrs = $sheets[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $rid = $rAttrs !== null ? (string) ($rAttrs['id'] ?? '') : '';
                if ($rid !== '') {
                    $rels = meb_xlsx_load_xml($relsXml);
                    $relNsMap = $rels->getNamespaces(true);
                    $relNs = $relNsMap[''] ?? 'http://schemas.openxmlformats.org/package/2006/relationships';
                    foreach ($rels->children($relNs) as $rel) {
                        $relAttrs = $rel->attributes();
                        if ($relAttrs !== null && (string) ($relAttrs['Id'] ?? '') === $rid) {
                            $target = ltrim(str_replace('\\', '/', (string) ($relAttrs['Target'] ?? '')), '/');
                            if ($target !== '') {
                                return str_starts_with($target, 'xl/') ? $target : ('xl/' . $target);
                            }
                        }
                    }
                }
            }
        } catch (Throwable) {
            // Fall through to standard sheet1.xml path.
        }
    }
    return 'xl/worksheets/sheet1.xml';
}

/**
 * Reads all rows from the first worksheet of an .xlsx file as associative arrays keyed by header.
 *
 * @return array{headers:list<string>, rows:list<array<string,?string>>}
 */
function meb_xlsx_read_rows(string $filePath, bool $forcePurePhp = false): array
{
    $sharedStrings = [];
    $ssXml = meb_zip_read_entry($filePath, 'xl/sharedStrings.xml', $forcePurePhp);
    if ($ssXml !== null && $ssXml !== '') {
        $ss = meb_xlsx_load_xml($ssXml);
        $ns = $ss->getNamespaces(true);
        $mainNs = $ns[''] ?? 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        foreach ($ss->children($mainNs)->si as $si) {
            $text = '';
            $si->registerXPathNamespace('m', $mainNs);
            $tNodes = $si->xpath('.//m:t');
            if (is_array($tNodes)) {
                foreach ($tNodes as $tNode) {
                    $text .= (string) $tNode;
                }
            }
            $sharedStrings[] = $text;
        }
    }

    $sheetPath = meb_xlsx_first_sheet_path($filePath, $forcePurePhp);
    $sheetXml = meb_zip_read_entry($filePath, $sheetPath, $forcePurePhp);
    if ($sheetXml === null || $sheetXml === '') {
        throw new RuntimeException(meb_t('import.err_invalid_xlsx'));
    }

    $sheet = meb_xlsx_load_xml($sheetXml);
    $ns = $sheet->getNamespaces(true);
    $mainNs = $ns[''] ?? 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $sheetData = $sheet->children($mainNs)->sheetData;
    if (!$sheetData instanceof SimpleXMLElement) {
        throw new RuntimeException(meb_t('import.err_invalid_xlsx'));
    }

    $headersByCol = [];
    $headers = [];
    $rows = [];
    $headerParsed = false;

    foreach ($sheetData->children($mainNs)->row as $rowEl) {
        $cells = [];
        $nextCol = 0;
        foreach ($rowEl->children($mainNs)->c as $c) {
            $cAttrs = $c->attributes();
            $ref = $cAttrs !== null ? (string) ($cAttrs['r'] ?? '') : '';
            $colIdx = $ref !== '' ? meb_xlsx_col_index($ref) : $nextCol;
            if ($colIdx < 0) {
                $colIdx = $nextCol;
            }
            $nextCol = $colIdx + 1;

            $type = $cAttrs !== null ? (string) ($cAttrs['t'] ?? '') : '';
            $children = $c->children($mainNs);
            $val = null;
            if ($type === 's') {
                if (isset($children->v)) {
                    $sIdx = (int) (string) $children->v;
                    $val = $sharedStrings[$sIdx] ?? null;
                }
            } elseif ($type === 'inlineStr') {
                if (isset($children->is)) {
                    $isEl = $children->is;
                    $isEl->registerXPathNamespace('m', $mainNs);
                    $tNodes = $isEl->xpath('.//m:t');
                    if (is_array($tNodes)) {
                        $buf = '';
                        foreach ($tNodes as $tNode) {
                            $buf .= (string) $tNode;
                        }
                        $val = $buf;
                    }
                }
            } elseif (isset($children->v)) {
                $val = (string) $children->v;
            }

            if ($val !== null && $val === '') {
                $val = null;
            }
            $cells[$colIdx] = $val;
        }

        if (!$headerParsed) {
            $nonEmpty = array_filter($cells, static fn (?string $v): bool => $v !== null && trim($v) !== '');
            if ($nonEmpty === []) {
                continue;
            }
            foreach ($cells as $colIdx => $hVal) {
                if ($hVal !== null && trim($hVal) !== '') {
                    $clean = trim($hVal);
                    $headersByCol[$colIdx] = $clean;
                    $headers[] = $clean;
                }
            }
            $headerParsed = true;
            continue;
        }

        $assoc = [];
        $hasData = false;
        foreach ($headersByCol as $colIdx => $hName) {
            $v = $cells[$colIdx] ?? null;
            if ($v !== null) {
                $hasData = true;
            }
            $assoc[$hName] = $v;
        }
        if ($hasData) {
            $rows[] = $assoc;
        }
    }

    if (!$headerParsed || $headers === []) {
        throw new RuntimeException(meb_t('import.err_empty_sheet'));
    }

    return ['headers' => $headers, 'rows' => $rows];
}

/**
 * Normalizes a header label for case- and whitespace-insensitive matching.
 */
function meb_tronity_norm_header(string $header): string
{
    $s = trim(str_replace("\xC2\xA0", ' ', $header));
    $s = (string) preg_replace('/\s+/', ' ', $s);
    return strtolower($s);
}

/**
 * Detects whether an XLSX sheet is a Tronity Charges or Trips export.
 *
 * @param list<string> $headers
 * @return 'charges'|'trips'|null
 */
function meb_tronity_detect_type(array $headers): ?string
{
    $norm = array_map('meb_tronity_norm_header', $headers);
    $hasStartDate = in_array('start date', $norm, true);
    $hasStart = in_array('start', $norm, true);
    $hasEnd = in_array('end', $norm, true);
    $hasCharged = false;
    $hasDistance = false;
    foreach ($norm as $h) {
        if (str_starts_with($h, 'charged')) {
            $hasCharged = true;
        }
        if (str_starts_with($h, 'distance')) {
            $hasDistance = true;
        }
    }

    if ($hasStartDate && $hasCharged) {
        return 'charges';
    }
    if ($hasStart && $hasEnd && $hasDistance && !$hasStartDate) {
        return 'trips';
    }
    return null;
}

/**
 * Parses a Tronity / Excel datetime cell into 'YYYY-MM-DD HH:MM:SS' in configured timezone.
 */
function meb_tronity_parse_datetime(?string $raw): ?string
{
    if ($raw === null) {
        return null;
    }
    $s = trim(str_replace("\xC2\xA0", ' ', $raw));
    if ($s === '') {
        return null;
    }

    // Excel serial date number (e.g. when re-saved in Excel/LibreOffice).
    if (is_numeric($s)) {
        $serial = (float) $s;
        if ($serial >= 20000.0 && $serial <= 100000.0) {
            $base = new DateTimeImmutable('1899-12-30 00:00:00', new DateTimeZone('UTC'));
            $secs = (int) round($serial * 86400.0);
            return $base->modify(($secs >= 0 ? '+' : '') . $secs . ' seconds')->format('Y-m-d H:i:s');
        }
        return null;
    }

    // Standard Tronity string: YYYY-MM-DD HH:MM or YYYY-MM-DD HH:MM:SS
    if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})(?::(\d{2}))?$/', $s, $m)) {
        $sec = $m[3] ?? '00';
        $cand = $m[1] . ' ' . $m[2] . ':' . $sec;
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $cand, meb_tz());
        $errs = DateTimeImmutable::getLastErrors();
        if ($dt !== false && ($errs === false || ($errs['warning_count'] === 0 && $errs['error_count'] === 0))) {
            return $dt->format('Y-m-d H:i:s');
        }
        return null;
    }

    // European format: DD.MM.YYYY HH:MM(:SS)?
    if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})[ T](\d{1,2}:\d{2})(?::(\d{2}))?$/', $s, $m)) {
        $sec = $m[5] ?? '00';
        $cand = sprintf('%04d-%02d-%02d %s:%s', (int) $m[3], (int) $m[2], (int) $m[1], str_pad($m[4], 5, '0', STR_PAD_LEFT), $sec);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $cand, meb_tz());
        $errs = DateTimeImmutable::getLastErrors();
        if ($dt !== false && ($errs === false || ($errs['warning_count'] === 0 && $errs['error_count'] === 0))) {
            return $dt->format('Y-m-d H:i:s');
        }
        return null;
    }

    // ISO 8601 with timezone offset or trailing Z
    if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $s)) {
        try {
            return (new DateTimeImmutable($s))->setTimezone(meb_tz())->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    return null;
}

function meb_tronity_parse_number(?string $raw): ?float
{
    if ($raw === null) {
        return null;
    }
    $s = trim(str_replace(["\xC2\xA0", ' '], '', $raw));
    if ($s === '') {
        return null;
    }
    // Handle comma decimal separator (when no dot is present).
    if (str_contains($s, ',') && !str_contains($s, '.')) {
        $s = str_replace(',', '.', $s);
    }
    if (!is_numeric($s)) {
        return null;
    }
    return (float) $s;
}

/**
 * Extracts a numeric unit electricity price from free-text Tronity Charging rate strings
 * such as '9', '7.9', '0 Kč', '10kč', '7.5 DC', '0.39 EUR', '0,35 €', '$0.28'.
 */
function meb_tronity_parse_rate(?string $raw): ?float
{
    if ($raw === null) {
        return null;
    }
    $s = trim(str_replace("\xC2\xA0", ' ', $raw));
    if ($s === '') {
        return null;
    }
    if (!preg_match('/(\d+(?:[.,]\d+)?)/', $s, $m)) {
        return null;
    }
    $val = (float) str_replace(',', '.', $m[1]);
    if ($val < 0.0 || $val > 1000.0) {
        return null;
    }
    return round($val, 3);
}

function meb_tronity_parse_duration_min(?string $raw): ?int
{
    if ($raw === null) {
        return null;
    }
    $s = trim($raw);
    if ($s === '') {
        return null;
    }
    if (preg_match('/^(\d+):(\d{2})(?::(\d{2}))?$/', $s, $m)) {
        $mins = ((int) $m[1]) * 60 + (int) $m[2];
        if (isset($m[3]) && (int) $m[3] >= 30) {
            $mins++;
        }
        return $mins;
    }
    if (is_numeric($s)) {
        $v = (float) $s;
        if ($v >= 0.0 && $v < 10.0) {
            return (int) round($v * 1440.0);
        }
    }
    return null;
}

function meb_tronity_parse_soc(?string $raw): ?int
{
    $n = meb_tronity_parse_number($raw);
    if ($n === null) {
        return null;
    }
    $i = (int) round($n);
    return ($i >= 0 && $i <= 100) ? $i : null;
}

function meb_tronity_parse_temp_c(?string $raw, bool $isFahrenheit = false): ?float
{
    $n = meb_tronity_parse_number($raw);
    if ($n === null) {
        return null;
    }
    if ($isFahrenheit) {
        $n = ($n - 32.0) * 5.0 / 9.0;
    }
    $n = round($n, 1);
    return ($n >= -50.0 && $n <= 60.0) ? $n : null;
}

/**
 * Finds the first header name in $headers matching any candidate exact normalized name or regex.
 *
 * @param list<string> $headers
 * @param list<string> $exact
 */
function meb_tronity_find_col(array $headers, array $exact, ?string $regex = null): ?string
{
    foreach ($headers as $h) {
        $norm = meb_tronity_norm_header($h);
        if (in_array($norm, $exact, true)) {
            return $h;
        }
    }
    if ($regex !== null) {
        foreach ($headers as $h) {
            if (preg_match($regex, meb_tronity_norm_header($h))) {
                return $h;
            }
        }
    }
    return null;
}

/**
 * Parses raw XLSX rows from a Tronity Charges export into normalized charge session records.
 * Personal columns (Address, Charging point, Tags, Comment) are intentionally ignored.
 *
 * @param list<string> $headers
 * @param list<array<string,?string>> $rows
 * @return list<array<string,mixed>>
 */
function meb_tronity_parse_charges(
    array $headers,
    array $rows,
    ?float $defaultPrice = null,
    ?float $batteryCapacityKwh = null
): array {
    $defPrice = $defaultPrice ?? meb_default_price_per_kwh();
    $cap = $batteryCapacityKwh ?? (float) (meb_config()['weconnect']['battery_capacity_kwh'] ?? 77.0);

    $cStart = meb_tronity_find_col($headers, ['start date']);
    $cEnd = meb_tronity_find_col($headers, ['end date']);
    $cStartSoc = meb_tronity_find_col($headers, ['start level', 'start level (%)']);
    $cEndSoc = meb_tronity_find_col($headers, ['end level', 'end level (%)']);
    $cDur = meb_tronity_find_col($headers, ['duration']);
    $cCharged = meb_tronity_find_col($headers, ['charged (kwh)', 'charged']);
    $cChargedTotal = meb_tronity_find_col($headers, ['charged total (kwh)', 'charged total']);
    $cRange = meb_tronity_find_col($headers, ['range (km)', 'range (mi)', 'range'], '/^range\b/');
    $cMaxKw = meb_tronity_find_col($headers, ['max (kw)', 'max power (kw)'], '/^max\s*\(kw\)/');
    $cCost = meb_tronity_find_col($headers, ['costs', 'cost'], '/^costs?\b/');
    $cOdo = meb_tronity_find_col($headers, ['odometer (km)', 'odometer (mi)', 'odometer'], '/^odometer\b/');
    $cRate = meb_tronity_find_col($headers, ['charging rate', 'rate']);
    $cLat = meb_tronity_find_col($headers, ['latitude']);
    $cLon = meb_tronity_find_col($headers, ['longitude']);

    if ($cStart === null) {
        throw new RuntimeException(meb_t('import.err_wrong_charges_format'));
    }

    $rangeIsMiles = $cRange !== null && str_contains(meb_tronity_norm_header($cRange), '(mi)');
    $odoIsMiles = $cOdo !== null && str_contains(meb_tronity_norm_header($cOdo), '(mi)');

    $out = [];
    foreach ($rows as $r) {
        $startedAt = meb_tronity_parse_datetime($r[$cStart] ?? null);
        if ($startedAt === null) {
            continue;
        }
        $endedAt = $cEnd !== null ? meb_tronity_parse_datetime($r[$cEnd] ?? null) : null;
        if ($endedAt !== null && $endedAt < $startedAt) {
            $endedAt = $startedAt;
        }

        $startSoc = $cStartSoc !== null ? meb_tronity_parse_soc($r[$cStartSoc] ?? null) : null;
        $endSoc = $cEndSoc !== null ? meb_tronity_parse_soc($r[$cEndSoc] ?? null) : null;
        $durationMin = $cDur !== null ? meb_tronity_parse_duration_min($r[$cDur] ?? null) : null;

        $chargedKwh = $cCharged !== null ? meb_tronity_parse_number($r[$cCharged] ?? null) : null;
        if ($chargedKwh !== null && $chargedKwh < 0.0) {
            $chargedKwh = null;
        }
        $chargedTotalKwh = $cChargedTotal !== null ? meb_tronity_parse_number($r[$cChargedTotal] ?? null) : null;
        if ($chargedTotalKwh !== null && $chargedTotalKwh <= 0.0) {
            $chargedTotalKwh = null;
        }

        $energyEst = $chargedKwh !== null
            ? round($chargedKwh, 3)
            : meb_estimate_energy_kwh($startSoc, $endSoc, $cap);
        $energyManual = $chargedTotalKwh !== null
            ? round($chargedTotalKwh, 3)
            : ($chargedKwh !== null && $chargedKwh > 0.0 ? round($chargedKwh, 3) : null);
        $billedKwh = $energyManual ?? $energyEst;

        $rawCost = $cCost !== null ? meb_tronity_parse_number($r[$cCost] ?? null) : null;
        if ($rawCost !== null && $rawCost < 0.0) {
            $rawCost = null;
        }
        $rate = $cRate !== null ? meb_tronity_parse_rate($r[$cRate] ?? null) : null;
        if ($rate === null) {
            if ($rawCost !== null && $billedKwh !== null && $billedKwh > 0.0) {
                $rate = round($rawCost / $billedKwh, 3);
            } else {
                $rate = $defPrice;
            }
        }
        $cost = $rawCost !== null
            ? round($rawCost, 2)
            : ($rate === 0.0 ? 0.0 : meb_calc_cost($billedKwh, $rate));

        $maxPower = $cMaxKw !== null ? meb_tronity_parse_number($r[$cMaxKw] ?? null) : null;
        if ($maxPower !== null) {
            $maxPower = ($maxPower >= 0.0 && $maxPower <= 500.0) ? round($maxPower, 2) : null;
        }

        $rangeKm = null;
        if ($cRange !== null) {
            $rng = meb_tronity_parse_number($r[$cRange] ?? null);
            if ($rng !== null && $rng > 0.0) {
                if ($rangeIsMiles) {
                    $rng *= 1.609344;
                }
                $rangeKm = (int) round($rng);
            }
        }

        $odoKm = null;
        if ($cOdo !== null) {
            $odo = meb_tronity_parse_number($r[$cOdo] ?? null);
            if ($odo !== null && $odo > 0.0) {
                if ($odoIsMiles) {
                    $odo *= 1.609344;
                }
                $odoKm = (int) round($odo);
            }
        }

        $lat = $cLat !== null ? meb_tronity_parse_number($r[$cLat] ?? null) : null;
        $lon = $cLon !== null ? meb_tronity_parse_number($r[$cLon] ?? null) : null;
        if ($lat === null || $lon === null || $lat < -90.0 || $lat > 90.0 || $lon < -180.0 || $lon > 180.0 || ($lat === 0.0 && $lon === 0.0)) {
            $lat = null;
            $lon = null;
        } else {
            $lat = round($lat, 7);
            $lon = round($lon, 7);
        }

        $out[] = [
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
            'start_soc_pct' => $startSoc,
            'end_soc_pct' => $endSoc,
            'duration_min' => $durationMin,
            'energy_kwh_est' => $energyEst,
            'energy_kwh_manual' => $energyManual,
            'price_per_kwh' => $rate,
            'cost' => $cost,
            'max_power_kw' => $maxPower,
            'range_km' => $rangeKm,
            'odometer_km' => $odoKm,
            'latitude' => $lat,
            'longitude' => $lon,
        ];
    }

    usort($out, static fn (array $a, array $b): int => strcmp((string) $a['started_at'], (string) $b['started_at']));
    return $out;
}

/**
 * Parses raw XLSX rows from a Tronity Trips export into normalized trip records.
 * Personal columns (Company, Reason, Start/Destination address, Tags, Comment) are intentionally ignored.
 *
 * @param list<string> $headers
 * @param list<array<string,?string>> $rows
 * @return list<array<string,mixed>>
 */
function meb_tronity_parse_trips(array $headers, array $rows): array
{
    $cStart = meb_tronity_find_col($headers, ['start']);
    $cEnd = meb_tronity_find_col($headers, ['end']);
    $cStartSoc = meb_tronity_find_col($headers, ['start level', 'start level (%)']);
    $cEndSoc = meb_tronity_find_col($headers, ['end level', 'end level (%)']);
    $cDist = meb_tronity_find_col($headers, ['distance (km)', 'distance (mi)', 'distance'], '/^distance\b/');
    $cOdo = meb_tronity_find_col($headers, ['odometer (km)', 'odometer (mi)', 'odometer'], '/^odometer\b/');
    $cWeather = meb_tronity_find_col($headers, ['weather (c)', 'weather (°c)', 'weather (f)', 'weather (°f)'], '/^weather\b/');

    if ($cStart === null || $cEnd === null || $cDist === null || $cOdo === null) {
        throw new RuntimeException(meb_t('import.err_wrong_trips_format'));
    }

    $distIsMiles = str_contains(meb_tronity_norm_header($cDist), '(mi)');
    $odoIsMiles = str_contains(meb_tronity_norm_header($cOdo), '(mi)');
    $weatherIsF = $cWeather !== null && (bool) preg_match('/\(°?f\)/i', $cWeather);

    $out = [];
    foreach ($rows as $r) {
        $startedAt = meb_tronity_parse_datetime($r[$cStart] ?? null);
        $endedAt = meb_tronity_parse_datetime($r[$cEnd] ?? null);
        if ($startedAt === null || $endedAt === null || $endedAt < $startedAt) {
            continue;
        }

        $odoRaw = meb_tronity_parse_number($r[$cOdo] ?? null);
        $distRaw = meb_tronity_parse_number($r[$cDist] ?? null);
        if ($odoRaw === null || $odoRaw <= 0.0 || $distRaw === null || $distRaw <= 0.0) {
            continue;
        }
        if ($odoIsMiles) {
            $odoRaw *= 1.609344;
        }
        if ($distIsMiles) {
            $distRaw *= 1.609344;
        }
        $endOdo = (int) round($odoRaw);
        $distKm = (int) round($distRaw);
        if ($endOdo <= 0 || $distKm <= 0) {
            continue;
        }
        $startOdo = max(0, $endOdo - $distKm);

        $startSoc = $cStartSoc !== null ? meb_tronity_parse_soc($r[$cStartSoc] ?? null) : null;
        $endSoc = $cEndSoc !== null ? meb_tronity_parse_soc($r[$cEndSoc] ?? null) : null;
        $weatherC = $cWeather !== null ? meb_tronity_parse_temp_c($r[$cWeather] ?? null, $weatherIsF) : null;

        $out[] = [
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
            'start_soc_pct' => $startSoc,
            'end_soc_pct' => $endSoc,
            'distance_km' => $distKm,
            'start_odometer_km' => $startOdo,
            'end_odometer_km' => $endOdo,
            'weather_c' => $weatherC,
        ];
    }

    usort($out, static function (array $a, array $b): int {
        $c = strcmp((string) $a['started_at'], (string) $b['started_at']);
        return $c !== 0 ? $c : strcmp((string) $a['ended_at'], (string) $b['ended_at']);
    });
    return $out;
}

/**
 * Adds $seconds to a 'YYYY-MM-DD HH:MM:SS' timestamp string in the configured timezone.
 */
function meb_tronity_add_seconds(string $dtSql, int $seconds): string
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $dtSql, meb_tz());
    if ($dt === false) {
        return $dtSql;
    }
    return $dt->modify(($seconds >= 0 ? '+' : '') . $seconds . ' seconds')->format('Y-m-d H:i:s');
}

function meb_tronity_diff_seconds(string $startSql, string $endSql): int
{
    $a = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $startSql, meb_tz());
    $b = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $endSql, meb_tz());
    if ($a === false || $b === false) {
        return 0;
    }
    return $b->getTimestamp() - $a->getTimestamp();
}

/**
 * Builds synthetic snapshot rows for normalized Tronity trips (including 20-min interpolation
 * for trips longer than 25 min so meb_trips_from_readings() reconstructs them intact).
 *
 * @param list<array<string,mixed>> $trips
 * @return list<array<string,mixed>>
 */
function meb_tronity_build_trip_snapshots(array $trips, string $vin): array
{
    $snaps = [];
    foreach ($trips as $t) {
        $startedAt = (string) $t['started_at'];
        $endedAt = (string) $t['ended_at'];
        $durSec = meb_tronity_diff_seconds($startedAt, $endedAt);
        $startOdo = (int) $t['start_odometer_km'];
        $endOdo = (int) $t['end_odometer_km'];
        $distKm = (int) $t['distance_km'];
        $startSoc = $t['start_soc_pct'];
        $endSoc = $t['end_soc_pct'];

        $startTs = $durSec > 0 ? meb_tronity_add_seconds($startedAt, 1) : $startedAt;
        $endTs = $durSec > 0 ? $endedAt : meb_tronity_add_seconds($endedAt, 10);

        $makeSnap = static fn (string $ts, ?int $soc, int $odo): array => [
            'vin' => $vin,
            'captured_at' => $ts,
            'car_timestamp' => $ts,
            'soc_pct' => $soc,
            'range_km' => null,
            'charging_state' => 'readyForCharging',
            'charge_power_kw' => 0.0,
            'charge_rate_kmph' => 0.0,
            'remaining_minutes' => null,
            'plug_connection' => 'disconnected',
            'plug_lock' => 'unlocked',
            'external_power' => 'unavailable',
            'target_soc_pct' => null,
            'odometer_km' => $odo,
            'latitude' => null,
            'longitude' => null,
            'is_charging' => 0,
            'is_plugged' => 0,
        ];

        $snaps[] = $makeSnap($startTs, $startSoc, $startOdo);

        if ($durSec > MEB_TRONITY_INTERP_THRESHOLD_SEC && $distKm > 1) {
            $prevOdo = $startOdo;
            for ($offset = MEB_TRONITY_INTERP_STEP_SEC; $offset < $durSec; $offset += MEB_TRONITY_INTERP_STEP_SEC) {
                $ratio = $offset / $durSec;
                $midOdo = $startOdo + (int) round($distKm * $ratio);
                if ($midOdo <= $prevOdo || $midOdo >= $endOdo) {
                    continue;
                }
                $midSoc = ($startSoc !== null && $endSoc !== null)
                    ? (int) round($startSoc + ($endSoc - $startSoc) * $ratio)
                    : null;
                $snaps[] = $makeSnap(meb_tronity_add_seconds($startedAt, $offset), $midSoc, $midOdo);
                $prevOdo = $midOdo;
            }
        }

        $snaps[] = $makeSnap($endTs, $endSoc, $endOdo);
    }

    return $snaps;
}

/**
 * Builds synthetic start/end charging snapshots for normalized Tronity charges so SoC
 * continuity and charging pauses between nearby trips work identically to live polls.
 *
 * @param list<array<string,mixed>> $charges
 * @return list<array<string,mixed>>
 */
function meb_tronity_build_charge_snapshots(array $charges, string $vin): array
{
    $snaps = [];
    foreach ($charges as $c) {
        $startTs = meb_tronity_add_seconds((string) $c['started_at'], 2);
        $snaps[] = [
            'vin' => $vin,
            'captured_at' => $startTs,
            'car_timestamp' => $startTs,
            'soc_pct' => $c['start_soc_pct'],
            'range_km' => null,
            'charging_state' => 'charging',
            'charge_power_kw' => $c['max_power_kw'],
            'charge_rate_kmph' => null,
            'remaining_minutes' => $c['duration_min'],
            'plug_connection' => 'connected',
            'plug_lock' => 'locked',
            'external_power' => 'active',
            'target_soc_pct' => null,
            'odometer_km' => $c['odometer_km'],
            'latitude' => $c['latitude'],
            'longitude' => $c['longitude'],
            'is_charging' => 1,
            'is_plugged' => 1,
        ];

        if (!empty($c['ended_at'])) {
            $endTs = meb_tronity_add_seconds((string) $c['ended_at'], 3);
            $snaps[] = [
                'vin' => $vin,
                'captured_at' => $endTs,
                'car_timestamp' => $endTs,
                'soc_pct' => $c['end_soc_pct'],
                'range_km' => $c['range_km'],
                'charging_state' => 'readyForCharging',
                'charge_power_kw' => 0.0,
                'charge_rate_kmph' => 0.0,
                'remaining_minutes' => 0,
                'plug_connection' => 'connected',
                'plug_lock' => 'unlocked',
                'external_power' => 'ready',
                'target_soc_pct' => null,
                'odometer_km' => $c['odometer_km'],
                'latitude' => $c['latitude'],
                'longitude' => $c['longitude'],
                'is_charging' => 0,
                'is_plugged' => 1,
            ];
        }
    }
    return $snaps;
}

/**
 * Inspects current database state for the Tronity import UI/CLI (counts, auto-cutoff, VIN).
 *
 * @return array{
 *   sessions_count:int,
 *   snapshots_count:int,
 *   earliest_session:?string,
 *   earliest_snapshot:?string,
 *   auto_cutoff:?string,
 *   resolved_vin:string
 * }
 */
function meb_tronity_db_overview(): array
{
    $db = meb_db();
    $tSessions = meb_table('charge_sessions');
    $tSnapshots = meb_table('snapshots');

    $sessCount = 0;
    $earliestSess = null;
    $res = $db->query("SELECT COUNT(*) AS c, MIN(started_at) AS min_at FROM `{$tSessions}`");
    if ($res instanceof mysqli_result && ($row = $res->fetch_assoc())) {
        $sessCount = (int) ($row['c'] ?? 0);
        $earliestSess = !empty($row['min_at']) ? (string) $row['min_at'] : null;
        $res->free();
    }

    $snapCount = 0;
    $earliestSnap = null;
    $res = $db->query("SELECT COUNT(*) AS c, MIN(captured_at) AS min_at FROM `{$tSnapshots}`");
    if ($res instanceof mysqli_result && ($row = $res->fetch_assoc())) {
        $snapCount = (int) ($row['c'] ?? 0);
        $earliestSnap = !empty($row['min_at']) ? (string) $row['min_at'] : null;
        $res->free();
    }

    $autoCutoff = null;
    if ($earliestSnap !== null && $earliestSess !== null) {
        $autoCutoff = $earliestSnap <= $earliestSess ? $earliestSnap : $earliestSess;
    } else {
        $autoCutoff = $earliestSnap ?? $earliestSess;
    }

    $vin = meb_tronity_resolve_vin(null);

    return [
        'sessions_count' => $sessCount,
        'snapshots_count' => $snapCount,
        'earliest_session' => $earliestSess,
        'earliest_snapshot' => $earliestSnap,
        'auto_cutoff' => $autoCutoff,
        'resolved_vin' => $vin,
    ];
}

/**
 * Resolves the 17-char VIN used for imported rows (explicit -> config -> DB -> placeholder).
 */
function meb_tronity_resolve_vin(?string $explicitVin): string
{
    $clean = static function (?string $v): ?string {
        if ($v === null) {
            return null;
        }
        $s = strtoupper(trim($v));
        if ($s === '' || !preg_match('/^[A-Z0-9]{1,17}$/', $s)) {
            return null;
        }
        return substr($s, 0, 17);
    };

    if (($v = $clean($explicitVin)) !== null) {
        return $v;
    }
    if (($v = $clean((string) (meb_config()['weconnect']['vin'] ?? ''))) !== null) {
        return $v;
    }

    $db = meb_db();
    foreach (['snapshots' => 'captured_at', 'charge_sessions' => 'started_at'] as $base => $col) {
        $t = meb_table($base);
        $res = $db->query("SELECT vin FROM `{$t}` WHERE vin IS NOT NULL AND vin <> '' ORDER BY {$col} DESC, id DESC LIMIT 1");
        if ($res instanceof mysqli_result) {
            $row = $res->fetch_assoc();
            $res->free();
            if (is_array($row) && ($v = $clean((string) ($row['vin'] ?? ''))) !== null) {
                return $v;
            }
        }
    }

    return MEB_TRONITY_FALLBACK_VIN;
}

/**
 * Imports Tronity Charges.xlsx and/or Trips.xlsx into native MEB Log tables.
 *
 * @param array{
 *   charges_path?:?string,
 *   trips_path?:?string,
 *   cutoff_mode?:string,
 *   before?:?string,
 *   dry_run?:bool,
 *   import_weather?:bool,
 *   vin?:?string
 * } $options
 * @return array<string,mixed>
 */
function meb_tronity_import(array $options): array
{
    $chargesPath = isset($options['charges_path']) && is_string($options['charges_path']) && $options['charges_path'] !== ''
        ? $options['charges_path']
        : null;
    $tripsPath = isset($options['trips_path']) && is_string($options['trips_path']) && $options['trips_path'] !== ''
        ? $options['trips_path']
        : null;

    if ($chargesPath === null && $tripsPath === null) {
        throw new InvalidArgumentException(meb_t('import.err_no_files'));
    }

    $cutoffMode = (string) ($options['cutoff_mode'] ?? 'auto');
    if (!in_array($cutoffMode, ['auto', 'before', 'all'], true)) {
        throw new InvalidArgumentException('Invalid cutoff_mode');
    }
    $dryRun = !empty($options['dry_run']);
    $importWeather = !empty($options['import_weather']);

    $parsedCharges = [];
    if ($chargesPath !== null) {
        $sheet = meb_xlsx_read_rows($chargesPath);
        $detected = meb_tronity_detect_type($sheet['headers']);
        if ($detected === 'trips') {
            throw new RuntimeException(meb_t('import.err_trips_in_charges'));
        }
        $parsedCharges = meb_tronity_parse_charges($sheet['headers'], $sheet['rows']);
    }

    $parsedTrips = [];
    if ($tripsPath !== null) {
        $sheet = meb_xlsx_read_rows($tripsPath);
        $detected = meb_tronity_detect_type($sheet['headers']);
        if ($detected === 'charges') {
            throw new RuntimeException(meb_t('import.err_charges_in_trips'));
        }
        $parsedTrips = meb_tronity_parse_trips($sheet['headers'], $sheet['rows']);
    }

    meb_ensure_schema();
    $overview = meb_tronity_db_overview();
    $vin = meb_tronity_resolve_vin(isset($options['vin']) && is_string($options['vin']) ? $options['vin'] : null);

    $cutoff = null;
    if ($cutoffMode === 'auto') {
        $cutoff = $overview['auto_cutoff'];
    } elseif ($cutoffMode === 'before') {
        $rawBefore = trim((string) ($options['before'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawBefore)) {
            $rawBefore .= ' 00:00:00';
        }
        $cutoff = meb_tronity_parse_datetime($rawBefore);
        if ($cutoff === null) {
            throw new InvalidArgumentException(meb_t('import.err_invalid_before'));
        }
    }

    $db = meb_db();
    $tSessions = meb_table('charge_sessions');
    $tSnapshots = meb_table('snapshots');
    $tOverrides = meb_table('trip_temp_overrides');

    // Load existing session start timestamps for ±2 min duplicate detection.
    $existingSessionTs = [];
    $res = $db->query("SELECT started_at FROM `{$tSessions}`");
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) $row['started_at'], meb_tz());
            if ($dt !== false) {
                $existingSessionTs[] = $dt->getTimestamp();
            }
        }
        $res->free();
    }

    // Load existing snapshot timestamps for O(1) duplicate skipping.
    $existingSnapTimes = [];
    $res = $db->query("SELECT captured_at FROM `{$tSnapshots}`");
    if ($res instanceof mysqli_result) {
        while ($row = $res->fetch_assoc()) {
            $existingSnapTimes[(string) $row['captured_at']] = true;
        }
        $res->free();
    }

    $existingOverrides = [];
    if ($importWeather) {
        $res = $db->query("SELECT trip_end_at FROM `{$tOverrides}`");
        if ($res instanceof mysqli_result) {
            while ($row = $res->fetch_assoc()) {
                $existingOverrides[(string) $row['trip_end_at']] = true;
            }
            $res->free();
        }
    }

    // Filter charges by cutoff & duplicates.
    $chargesToInsert = [];
    $chargesSkippedCutoff = 0;
    $chargesSkippedDup = 0;
    foreach ($parsedCharges as $c) {
        $startStr = (string) $c['started_at'];
        if ($cutoff !== null && $startStr >= $cutoff) {
            $chargesSkippedCutoff++;
            continue;
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $startStr, meb_tz());
        $ts = $dt !== false ? $dt->getTimestamp() : 0;
        $isDup = false;
        foreach ($existingSessionTs as $exTs) {
            if (abs($exTs - $ts) < MEB_TRONITY_SESSION_DUP_WINDOW_SEC) {
                $isDup = true;
                break;
            }
        }
        if ($isDup) {
            $chargesSkippedDup++;
            continue;
        }
        $existingSessionTs[] = $ts;
        $chargesToInsert[] = $c;
    }

    // Filter trips by cutoff & end-snapshot duplicate check.
    $tripsToInsert = [];
    $tripsSkippedCutoff = 0;
    $tripsSkippedDup = 0;
    foreach ($parsedTrips as $t) {
        $startedAt = (string) $t['started_at'];
        $endedAt = (string) $t['ended_at'];
        if ($cutoff !== null && $endedAt >= $cutoff) {
            $tripsSkippedCutoff++;
            continue;
        }
        $durSec = meb_tronity_diff_seconds($startedAt, $endedAt);
        $endTs = $durSec > 0 ? $endedAt : meb_tronity_add_seconds($endedAt, 10);
        if (isset($existingSnapTimes[$endTs])) {
            $tripsSkippedDup++;
            continue;
        }
        $tripsToInsert[] = $t;
    }

    // Build and deduplicate synthetic snapshots (trips first, then charges).
    $tripSnapsRaw = meb_tronity_build_trip_snapshots($tripsToInsert, $vin);
    $chargeSnapsRaw = meb_tronity_build_charge_snapshots($chargesToInsert, $vin);

    $tripSnapsToInsert = [];
    foreach ($tripSnapsRaw as $s) {
        $capAt = (string) $s['captured_at'];
        if ($cutoff !== null && $capAt >= $cutoff) {
            continue;
        }
        if (isset($existingSnapTimes[$capAt])) {
            continue;
        }
        $existingSnapTimes[$capAt] = true;
        $tripSnapsToInsert[] = $s;
    }

    $chargeSnapsToInsert = [];
    foreach ($chargeSnapsRaw as $s) {
        $capAt = (string) $s['captured_at'];
        if ($cutoff !== null && $capAt >= $cutoff) {
            continue;
        }
        if (isset($existingSnapTimes[$capAt])) {
            continue;
        }
        $existingSnapTimes[$capAt] = true;
        $chargeSnapsToInsert[] = $s;
    }

    // Optional trip temperature overrides from Tronity Weather (C).
    $weatherToInsert = [];
    if ($importWeather) {
        foreach ($tripsToInsert as $t) {
            if ($t['weather_c'] === null) {
                continue;
            }
            $durSec = meb_tronity_diff_seconds((string) $t['started_at'], (string) $t['ended_at']);
            $endTs = $durSec > 0 ? (string) $t['ended_at'] : meb_tronity_add_seconds((string) $t['ended_at'], 10);
            if (isset($existingOverrides[$endTs])) {
                continue;
            }
            $existingOverrides[$endTs] = true;
            $weatherToInsert[] = ['trip_end_at' => $endTs, 'temp_c' => (float) $t['weather_c']];
        }
    }

    if (!$dryRun) {
        $db->begin_transaction();
        try {
            if ($chargesToInsert !== []) {
                $stmtSess = $db->prepare(
                    "INSERT INTO `{$tSessions}` (
                        vin, started_at, ended_at, start_soc_pct, end_soc_pct,
                        energy_kwh_est, energy_kwh_manual, price_per_kwh, cost,
                        max_power_kw, start_odometer_km, end_odometer_km,
                        latitude, longitude, status, updated_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'closed', ?)"
                );
                foreach ($chargesToInsert as $c) {
                    $startedAt = (string) $c['started_at'];
                    $endedAt = $c['ended_at'] !== null ? (string) $c['ended_at'] : null;
                    $startSoc = $c['start_soc_pct'];
                    $endSoc = $c['end_soc_pct'];
                    $eEst = $c['energy_kwh_est'];
                    $eMan = $c['energy_kwh_manual'];
                    $price = (float) $c['price_per_kwh'];
                    $cost = $c['cost'];
                    $maxKw = $c['max_power_kw'];
                    $odo = $c['odometer_km'];
                    $lat = $c['latitude'];
                    $lon = $c['longitude'];
                    $updAt = $endedAt ?? $startedAt;

                    $stmtSess->bind_param(
                        'sssiidddddiidds',
                        $vin,
                        $startedAt,
                        $endedAt,
                        $startSoc,
                        $endSoc,
                        $eEst,
                        $eMan,
                        $price,
                        $cost,
                        $maxKw,
                        $odo,
                        $odo,
                        $lat,
                        $lon,
                        $updAt
                    );
                    $stmtSess->execute();
                }
                $stmtSess->close();
            }

            $allSnaps = array_merge($tripSnapsToInsert, $chargeSnapsToInsert);
            if ($allSnaps !== []) {
                $stmtSnap = $db->prepare(
                    "INSERT INTO `{$tSnapshots}` (
                        vin, captured_at, car_timestamp, soc_pct, range_km,
                        charging_state, charge_power_kw, charge_rate_kmph, remaining_minutes,
                        plug_connection, plug_lock, external_power, target_soc_pct,
                        odometer_km, latitude, longitude, is_charging, is_plugged, raw_json
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)"
                );
                foreach ($allSnaps as $s) {
                    $sVin = (string) $s['vin'];
                    $sCapAt = (string) $s['captured_at'];
                    $sCarTs = (string) $s['car_timestamp'];
                    $sSoc = $s['soc_pct'];
                    $sRange = $s['range_km'];
                    $sState = $s['charging_state'];
                    $sPower = $s['charge_power_kw'];
                    $sRate = $s['charge_rate_kmph'];
                    $sRem = $s['remaining_minutes'];
                    $sPlug = $s['plug_connection'];
                    $sLock = $s['plug_lock'];
                    $sExt = $s['external_power'];
                    $sTarget = $s['target_soc_pct'];
                    $sOdo = $s['odometer_km'];
                    $sLat = $s['latitude'];
                    $sLon = $s['longitude'];
                    $sChg = (int) $s['is_charging'];
                    $sPlg = (int) $s['is_plugged'];

                    $stmtSnap->bind_param(
                        'sssiisddisssiiddii',
                        $sVin,
                        $sCapAt,
                        $sCarTs,
                        $sSoc,
                        $sRange,
                        $sState,
                        $sPower,
                        $sRate,
                        $sRem,
                        $sPlug,
                        $sLock,
                        $sExt,
                        $sTarget,
                        $sOdo,
                        $sLat,
                        $sLon,
                        $sChg,
                        $sPlg
                    );
                    $stmtSnap->execute();
                }
                $stmtSnap->close();
            }

            if ($weatherToInsert !== []) {
                $nowSql = meb_now_sql();
                $stmtW = $db->prepare(
                    "INSERT IGNORE INTO `{$tOverrides}` (trip_end_at, temp_c, updated_at) VALUES (?, ?, ?)"
                );
                foreach ($weatherToInsert as $w) {
                    $wEnd = (string) $w['trip_end_at'];
                    $wTemp = (float) $w['temp_c'];
                    $stmtW->bind_param('sds', $wEnd, $wTemp, $nowSql);
                    $stmtW->execute();
                }
                $stmtW->close();
                meb_trip_temp_overrides_map(true);
            }

            $db->commit();
        } catch (Throwable $e) {
            $db->rollback();
            throw $e;
        }

        meb_log(sprintf(
            'tronity import: +%d charges, +%d trips (+%d snapshots%s)',
            count($chargesToInsert),
            count($tripsToInsert),
            count($tripSnapsToInsert) + count($chargeSnapsToInsert),
            $weatherToInsert !== [] ? (', +' . count($weatherToInsert) . ' temps') : ''
        ), true);
    }

    return [
        'dry_run' => $dryRun,
        'vin' => $vin,
        'cutoff_mode' => $cutoffMode,
        'cutoff' => $cutoff,
        'import_weather' => $importWeather,
        'charges' => [
            'parsed' => count($parsedCharges),
            'inserted' => count($chargesToInsert),
            'skipped_cutoff' => $chargesSkippedCutoff,
            'skipped_duplicate' => $chargesSkippedDup,
            'snapshots_inserted' => count($chargeSnapsToInsert),
        ],
        'trips' => [
            'parsed' => count($parsedTrips),
            'inserted' => count($tripsToInsert),
            'skipped_cutoff' => $tripsSkippedCutoff,
            'skipped_duplicate' => $tripsSkippedDup,
            'snapshots_inserted' => count($tripSnapsToInsert),
            'weather_inserted' => count($weatherToInsert),
        ],
        'snapshots_inserted_total' => count($tripSnapsToInsert) + count($chargeSnapsToInsert),
    ];
}
