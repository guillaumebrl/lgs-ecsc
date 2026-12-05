<?php

declare(strict_types=1);

/**
 * Lecture et écriture de classeurs XLSX avec PhpSpreadsheet (dossier vendor/).
 */

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Shared\Date as SpreadsheetDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

const SPREADSHEET_MAX_ROWS = 20000;
const SPREADSHEET_MAX_COLUMNS = 200;
const SPREADSHEET_MAX_UNCOMPRESSED_BYTES = 104857600;

function spreadsheet_boot(): void
{
    require_once dirname(__DIR__) . '/vendor/autoload.php';
}

/**
 * Contrôle l'archive XLSX avant ouverture (bombe ZIP, macros, chemins).
 */
function spreadsheet_assert_safe_archive(string $path): void
{
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new InvalidArgumentException('Le fichier n’est pas un classeur XLSX valide.');
    }
    $total = 0;
    try {
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            if ($stat === false) {
                continue;
            }
            $name = (string) $stat['name'];
            if (str_contains($name, '..') || str_starts_with($name, '/')) {
                throw new InvalidArgumentException('Le classeur contient un chemin interdit.');
            }
            if (str_contains(strtolower($name), 'vbaproject')) {
                throw new InvalidArgumentException('Les classeurs contenant des macros sont refusés.');
            }
            $total += (int) $stat['size'];
            if ($total > SPREADSHEET_MAX_UNCOMPRESSED_BYTES) {
                throw new InvalidArgumentException('Le classeur décompressé est trop volumineux.');
            }
        }
        if ($zip->locateName('xl/workbook.xml') === false) {
            throw new InvalidArgumentException('Le fichier n’est pas un classeur XLSX valide.');
        }
    } finally {
        $zip->close();
    }
}

function spreadsheet_open(string $path): Spreadsheet
{
    spreadsheet_assert_safe_archive($path);
    spreadsheet_boot();
    $reader = new XlsxReader();

    return $reader->load($path);
}

/**
 * @return list<string>
 */
function spreadsheet_sheet_names(string $path): array
{
    spreadsheet_assert_safe_archive($path);
    spreadsheet_boot();

    return array_values((new XlsxReader())->listWorksheetNames($path));
}

/**
 * Valeur affichable d'une cellule (les dates sont rendues en jj/mm/aaaa).
 */
function spreadsheet_cell_text(Worksheet $sheet, int $column, int $row): string
{
    $cell = $sheet->getCell([$column, $row]);
    $value = $cell->getCalculatedValue();
    if ($value === null) {
        return '';
    }
    if (is_float($value) || is_int($value)) {
        if (SpreadsheetDate::isDateTime($cell)) {
            return SpreadsheetDate::excelToDateTimeObject((float) $value)->format('d/m/Y');
        }
        if (is_float($value) && floor($value) === $value) {
            return (string) (int) $value;
        }
    }
    if (is_bool($value)) {
        return $value ? 'VRAI' : 'FAUX';
    }

    return text_display((string) $value);
}

/**
 * Lit les lignes non vides d'une feuille.
 *
 * @return list<array{line: int, values: list<string>}>
 */
function spreadsheet_read_rows(string $path, ?string $sheetName = null): array
{
    $workbook = spreadsheet_open($path);
    try {
        $sheet = $sheetName !== null && $sheetName !== '' ? $workbook->getSheetByName($sheetName) : $workbook->getSheet(0);
        if ($sheet === null) {
            throw new InvalidArgumentException("La feuille « {$sheetName} » est introuvable.");
        }
        $lastRow = $sheet->getHighestDataRow();
        $lastColumn = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
        if ($lastRow > SPREADSHEET_MAX_ROWS || $lastColumn > SPREADSHEET_MAX_COLUMNS) {
            throw new InvalidArgumentException('La feuille dépasse la taille autorisée (20 000 lignes, 200 colonnes).');
        }
        $rows = [];
        for ($line = 1; $line <= $lastRow; $line++) {
            $values = [];
            for ($column = 1; $column <= $lastColumn; $column++) {
                $values[] = spreadsheet_cell_text($sheet, $column, $line);
            }
            if (implode('', $values) !== '') {
                $rows[] = ['line' => $line, 'values' => $values];
            }
        }

        return $rows;
    } finally {
        $workbook->disconnectWorksheets();
    }
}

/**
 * Écrit un classeur simple : titre facultatif, ligne d'en-têtes, données.
 *
 * @param list<string> $headers
 * @param list<list<scalar|null>> $rows
 * @param list<string> $titleLines Lignes de titre placées au-dessus des en-têtes.
 */
function spreadsheet_write_table(string $destination, string $sheetTitle, array $headers, array $rows, array $titleLines = []): void
{
    spreadsheet_boot();
    $workbook = new Spreadsheet();
    $sheet = $workbook->getActiveSheet();
    $sheet->setTitle(mb_substr(preg_replace('/[\\\\\/?*\[\]:]/u', ' ', $sheetTitle) ?? 'Feuille', 0, 31));
    $line = 1;
    foreach ($titleLines as $title) {
        $sheet->setCellValue([1, $line], $title);
        $sheet->getStyle([1, $line])->getFont()->setBold(true)->setSize($line === 1 ? 14 : 11);
        $line++;
    }
    if ($titleLines !== []) {
        $line++;
    }
    $headerLine = $line;
    foreach ($headers as $index => $header) {
        $sheet->setCellValue([$index + 1, $headerLine], $header);
    }
    $lastColumn = max(1, count($headers));
    $headerStyle = $sheet->getStyle([1, $headerLine, $lastColumn, $headerLine]);
    $headerStyle->getFont()->setBold(true);
    $headerStyle->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE5F4F1');
    foreach ($rows as $offset => $row) {
        foreach (array_values($row) as $index => $value) {
            $sheet->setCellValueExplicit(
                [$index + 1, $headerLine + 1 + $offset],
                (string) ($value ?? ''),
                \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING
            );
        }
    }
    $lastLine = $headerLine + max(1, count($rows));
    $sheet->getStyle([1, $headerLine + 1, $lastColumn, $lastLine])->getAlignment()
        ->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
    for ($column = 1; $column <= $lastColumn; $column++) {
        $width = mb_strlen((string) ($headers[$column - 1] ?? ''));
        foreach ($rows as $row) {
            foreach (explode("\n", (string) (array_values($row)[$column - 1] ?? '')) as $part) {
                $width = max($width, mb_strlen($part));
            }
        }
        $sheet->getColumnDimensionByColumn($column)->setWidth(min(60, max(10, $width + 2)));
    }
    $sheet->freezePane([1, $headerLine + 1]);
    (new XlsxWriter($workbook))->save($destination);
    $workbook->disconnectWorksheets();
}

/**
 * Repère la ligne d'en-têtes d'une trame à partir d'alias normalisés.
 *
 * @param array<string, list<string>> $aliases
 * @return array{0: int, 1: array<string, int>, 2: list<string>} Ligne, colonnes trouvées, champs manquants.
 */
function spreadsheet_find_headers(Worksheet $sheet, array $aliases): array
{
    $best = ['line' => 0, 'columns' => []];
    $lastRow = min($sheet->getHighestDataRow(), 60);
    $lastColumn = min(Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), SPREADSHEET_MAX_COLUMNS);
    for ($line = 1; $line <= $lastRow; $line++) {
        $found = [];
        for ($column = 1; $column <= $lastColumn; $column++) {
            $key = text_comparison(spreadsheet_cell_text($sheet, $column, $line));
            foreach ($aliases as $field => $accepted) {
                if (!isset($found[$field]) && in_array($key, $accepted, true)) {
                    $found[$field] = $column;
                    break;
                }
            }
        }
        if (count($found) > count($best['columns'])) {
            $best = ['line' => $line, 'columns' => $found];
        }
    }

    return [$best['line'], $best['columns'], array_values(array_diff(array_keys($aliases), array_keys($best['columns'])))];
}

/**
 * Champs obligatoires absents d'une trame XLSX.
 *
 * @param array<string, list<string>> $aliases
 * @return list<string>
 */
function spreadsheet_template_missing_headers(string $path, array $aliases): array
{
    $workbook = spreadsheet_open($path);
    try {
        return spreadsheet_find_headers($workbook->getActiveSheet(), $aliases)[2];
    } finally {
        $workbook->disconnectWorksheets();
    }
}

/**
 * Remplit une trame XLSX en conservant sa mise en forme.
 *
 * Les lignes d'exemple sous l'en-tête sont remplacées par les données,
 * les marqueurs {xxx} sont remplacés dans toutes les feuilles.
 *
 * @param array<string, list<string>> $aliases Champ => libellés normalisés acceptés.
 * @param list<array<string, scalar|null>> $rows
 * @param array<string, string> $replacements
 * @param list<string> $wrapFields Champs pouvant contenir plusieurs lignes.
 */
function spreadsheet_fill_template(
    string $templatePath,
    string $destination,
    array $aliases,
    array $rows,
    array $replacements,
    array $wrapFields = []
): void {
    $workbook = spreadsheet_open($templatePath);
    try {
        $sheet = $workbook->getActiveSheet();
        [$headerLine, $columns, $missing] = spreadsheet_find_headers($sheet, $aliases);
        if ($missing !== []) {
            throw new RuntimeException('La trame XLSX ne contient pas toutes les colonnes attendues : ' . implode(', ', $missing) . '.');
        }
        spreadsheet_replace_markers($workbook, $replacements);
        $dataLine = $headerLine + 1;
        $maxColumn = max($columns);
        $keyColumns = array_values(array_filter([$columns['last_name'] ?? null, $columns['first_name'] ?? null]));
        $exampleCount = 0;
        for ($line = $dataLine; $line <= $sheet->getHighestDataRow(); $line++) {
            $filled = false;
            foreach ($keyColumns as $column) {
                $filled = $filled || spreadsheet_cell_text($sheet, $column, $line) !== '';
            }
            if (!$filled) {
                break;
            }
            $exampleCount++;
        }
        $exampleCount = max(1, $exampleCount);
        if ($exampleCount > 1) {
            $sheet->removeRow($dataLine + 1, $exampleCount - 1);
        }
        if (count($rows) > 1) {
            $sheet->insertNewRowBefore($dataLine + 1, count($rows) - 1);
        }
        $templateRange = [1, $dataLine, $maxColumn, $dataLine];
        $templateHeight = $sheet->getRowDimension($dataLine)->getRowHeight();
        foreach ($rows === [] ? [[]] : array_values($rows) as $offset => $row) {
            $line = $dataLine + $offset;
            if ($offset > 0) {
                $sheet->duplicateStyle($sheet->getStyle($templateRange), Coordinate::stringFromColumnIndex(1) . $line . ':' . Coordinate::stringFromColumnIndex($maxColumn) . $line);
            }
            $values = $row === [] ? [] : ['number' => $offset + 1] + $row;
            $lines = 1;
            foreach ($columns as $field => $column) {
                $value = $values[$field] ?? '';
                if (is_int($value)) {
                    $sheet->setCellValue([$column, $line], $value);
                } else {
                    $sheet->setCellValueExplicit([$column, $line], (string) $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                }
                if (in_array($field, $wrapFields, true)) {
                    $sheet->getStyle([$column, $line])->getAlignment()->setWrapText(true);
                    $lines = max($lines, substr_count((string) $value, "\n") + 1);
                }
            }
            if ($lines > 1) {
                $sheet->getRowDimension($line)->setRowHeight(max($templateHeight > 0 ? $templateHeight : 15, 15 * $lines));
            }
        }
        (new XlsxWriter($workbook))->save($destination);
    } finally {
        $workbook->disconnectWorksheets();
    }
}

/**
 * @param array<string, string> $replacements
 */
function spreadsheet_replace_markers(Spreadsheet $workbook, array $replacements): void
{
    if ($replacements === []) {
        return;
    }
    foreach ($workbook->getAllSheets() as $sheet) {
        foreach ($sheet->getCellCollection()->getCoordinates() as $coordinate) {
            $cell = $sheet->getCell($coordinate);
            $value = $cell->getValue();
            if (is_string($value) && str_contains($value, '{')) {
                $cell->setValue(strtr($value, $replacements));
            }
        }
    }
}
