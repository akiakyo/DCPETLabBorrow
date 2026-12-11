<?php
// csv download with a utf-8 bom so excel reads names with ñ correctly
function send_csv(string $filename, array $headers, array $rows): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $headers);
    foreach ($rows as $row) {
        fputcsv($out, array_map('csv_safe', $row));
    }
    fclose($out);
    exit;
}

// stops a cell like =HYPERLINK(...) from running as a formula in excel
function csv_safe($value): string
{
    $value = (string) $value;
    return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
}

// reads an uploaded csv into [line number => [header => value]]
function read_csv_upload(string $path, array $expected, ?string &$error): array
{
    $error = null;
    $handle = fopen($path, 'r');
    if (!$handle) {
        $error = 'The file could not be opened.';
        return [];
    }
    $header = fgetcsv($handle);
    if (!$header) {
        $error = 'The file is empty.';
        return [];
    }
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
    $header = array_map(fn($h) => strtolower(trim((string) $h)), $header);
    $missing = array_diff($expected, $header);
    if ($missing) {
        $error = 'The first row must name these columns: ' . implode(', ', $expected) . '. Missing: ' . implode(', ', $missing) . '.';
        return [];
    }
    $rows = [];
    $line = 1;
    while (($cells = fgetcsv($handle)) !== false) {
        $line++;
        if ($cells === [null] || implode('', array_map('trim', array_map('strval', $cells))) === '') continue;
        $row = [];
        foreach ($expected as $col) {
            $i = array_search($col, $header, true);
            $row[$col] = trim((string) ($cells[$i] ?? ''));
        }
        $rows[$line] = $row;
        if (count($rows) > 500) {
            $error = 'Import at most 500 rows at a time.';
            return [];
        }
    }
    fclose($handle);
    if (!$rows) $error = 'The file has a header row but no items.';
    return $rows;
}
