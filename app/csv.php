<?php

declare(strict_types=1);

/**
 * Lecture et écriture de fichiers CSV (exports ONDE, tableurs, annuaire).
 */

const CSV_MAX_BYTES = 10485760;

/**
 * Lit un CSV en détectant l'encodage (UTF-8 ou Windows-1252) et le séparateur.
 *
 * @return array{headers: list<string>, rows: list<array{line: int, values: list<string>}>, encoding: string, delimiter: string}
 */
function csv_read_table(string $path, string $displayName): array
{
    if (!is_file($path) || !is_readable($path)) {
        throw new InvalidArgumentException("Le fichier {$displayName} est introuvable ou illisible.");
    }
    $size = filesize($path);
    if ($size === false || $size === 0 || $size > CSV_MAX_BYTES) {
        throw new InvalidArgumentException("Le fichier {$displayName} est vide ou dépasse 10 Mo.");
    }
    $raw = (string) file_get_contents($path);
    $raw = str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw;
    $encoding = mb_check_encoding($raw, 'UTF-8') ? 'UTF-8' : 'Windows-1252';
    $contents = $encoding === 'UTF-8' ? $raw : mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    $delimiter = csv_detect_delimiter($contents, $displayName);

    $stream = fopen('php://temp', 'w+b');
    if ($stream === false) {
        throw new RuntimeException('Impossible de préparer la lecture du fichier.');
    }
    fwrite($stream, $contents);
    rewind($stream);
    $headers = fgetcsv($stream, 0, $delimiter, '"', '\\');
    if (!is_array($headers)) {
        fclose($stream);
        throw new InvalidArgumentException("Le fichier {$displayName} ne contient pas d’en-tête valide.");
    }
    $rows = [];
    $line = 1;
    while (($values = fgetcsv($stream, 0, $delimiter, '"', '\\')) !== false) {
        $line++;
        $values = array_map(fn (mixed $value): string => text_display((string) $value), $values);
        if (implode('', $values) === '') {
            continue;
        }
        $rows[] = ['line' => $line, 'values' => array_values($values)];
    }
    fclose($stream);

    return [
        'headers' => array_values(array_map(fn (mixed $value): string => text_display((string) $value), $headers)),
        'rows' => $rows,
        'encoding' => $encoding,
        'delimiter' => $delimiter,
    ];
}

function csv_detect_delimiter(string $contents, string $displayName): string
{
    $firstLine = (string) strtok($contents, "\r\n");
    $scores = [];
    foreach ([';', ',', "\t"] as $candidate) {
        $scores[$candidate] = count(str_getcsv($firstLine, $candidate, '"', '\\'));
    }
    arsort($scores);
    $delimiter = (string) array_key_first($scores);
    if ($scores[$delimiter] < 2) {
        throw new InvalidArgumentException("Le séparateur du fichier {$displayName} n’a pas pu être détecté.");
    }

    return $delimiter;
}

/**
 * Neutralise les formules lors de l'ouverture dans un tableur.
 */
function csv_safe_cell(string $value): string
{
    return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'" . $value : $value;
}

/**
 * Envoie un CSV (UTF-8 avec BOM, séparateur « ; ») au navigateur.
 *
 * @param list<string> $headers
 * @param list<list<string>> $rows
 */
function csv_download(string $filename, array $headers, array $rows): never
{
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $filename) . '"');
    header('Cache-Control: private, no-store');
    $stream = fopen('php://output', 'wb');
    if ($stream === false) {
        exit;
    }
    fwrite($stream, "\xEF\xBB\xBF");
    fputcsv($stream, array_map('csv_safe_cell', $headers), ';', '"', '');
    foreach ($rows as $row) {
        fputcsv($stream, array_map(fn (mixed $value): string => csv_safe_cell((string) $value), $row), ';', '"', '');
    }
    fclose($stream);
    exit;
}
