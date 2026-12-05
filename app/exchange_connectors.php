<?php

declare(strict_types=1);

/**
 * Connecteurs d'import : lecture des fichiers sources et conversion vers un
 * jeu de données canonique commun, sans aucune écriture en base.
 *
 * Jeu de données canonique :
 * - students : identité, INE, adresse, niveau, dates d'entrée/sortie ;
 * - adults   : identité, coordonnées, rôles et mandat associatifs (tableur) ;
 * - links    : liens adulte → élève (représentant légal, mère, père) ;
 * - metadata : informations de contrôle et avertissements.
 */

const EXCHANGE_CONNECTORS = [
    'primary_csv' => [
        'name' => 'Premier degré — ONDE (2 fichiers CSV)',
        'files' => ['students' => 'Export Élèves (CSV)', 'guardians' => 'Export Responsables (CSV)'],
        'extensions' => ['csv'],
        'needs_year' => true,
    ],
    'college_bee_xml' => [
        'name' => 'Collège — SIECLE BEE (2 fichiers XML)',
        'files' => ['students' => 'BEE_ELEVES (XML, version 5.0)', 'guardians' => 'BEE_RESPONSABLES (XML, version 2.1)'],
        'extensions' => ['xml'],
        'needs_year' => true,
    ],
    'generic_tabular' => [
        'name' => 'Tableur libre (CSV ou XLSX, avec correspondance des colonnes)',
        'files' => ['source' => 'Fichier CSV ou XLSX'],
        'extensions' => ['csv', 'xlsx'],
        'needs_year' => false,
    ],
];

/**
 * Jeu de données vide.
 *
 * @return array{students: list<array<string, mixed>>, adults: list<array<string, mixed>>, links: list<array<string, mixed>>, metadata: array<string, mixed>}
 */
function exchange_empty_dataset(): array
{
    return ['students' => [], 'adults' => [], 'links' => [], 'metadata' => ['warnings' => []]];
}

/**
 * Clé d'identité d'un élève : nom, prénom et date de naissance normalisés.
 */
function exchange_student_identity(string $lastName, string $firstName, ?string $birthDate): string
{
    return text_comparison($lastName) . '|' . text_comparison($firstName) . '|' . (string) $birthDate;
}

/**
 * Valeur obligatoire d'une ligne source.
 */
function exchange_required(?string $value, string $label, string $source): string
{
    $value = text_nullable($value);
    if ($value === null) {
        throw new InvalidArgumentException("{$source} : {$label} obligatoire.");
    }

    return $value;
}

function exchange_strict_date(?string $value, string $source): string
{
    $display = text_display($value);
    if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $display, $parts) !== 1 || !checkdate((int) $parts[2], (int) $parts[1], (int) $parts[3])) {
        throw new InvalidArgumentException("{$source} : date invalide « {$display} » (format attendu : jj/mm/aaaa).");
    }

    return sprintf('%04d-%02d-%02d', $parts[3], $parts[2], $parts[1]);
}

/**
 * Analyse un import selon son connecteur.
 *
 * @param array<string, string> $paths Rôle du fichier => chemin absolu.
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function exchange_parse(string $connector, array $paths, array $options = []): array
{
    return match ($connector) {
        'primary_csv' => exchange_parse_primary_csv($paths['students'] ?? '', $paths['guardians'] ?? ''),
        'college_bee_xml' => exchange_parse_bee_xml($paths['students'] ?? '', $paths['guardians'] ?? ''),
        'generic_tabular' => exchange_parse_generic($paths['source'] ?? '', $options),
        default => throw new InvalidArgumentException('Connecteur inconnu.'),
    };
}

// ---------------------------------------------------------------------------
// Premier degré : paire CSV ONDE (Élèves + Responsables)
// ---------------------------------------------------------------------------

const ONDE_STUDENT_HEADERS = [
    'Nom élève', "Nom d'usage élève", 'Prénom élève', 'Date naissance', 'Sexe', 'INE',
    'Adresse1', 'Cp1', 'Commune1', 'Pays1', 'Niveau',
];

const ONDE_ADULT_HEADERS = [
    'Civilité Responsable', 'Nom usage responsable', 'Nom responsable', 'Prénom responsable',
    'Adresse responsable', 'CP responsable', 'Commune responsable', 'Pays', 'Courriel',
    'Communication adresses', 'Téléphone domicile', 'Téléphone travail', 'Téléphone portable', 'PCS',
];

const ONDE_CHILD_HEADERS = [
    "Nom d'usage élève", 'Nom de famille élève', 'Prénom élève', 'Date de Naissance élève', 'Classes élèves',
];

const ONDE_GUARDIAN_COLUMNS = 34;

const ONDE_GUARDIAN_ROW_WIDTHS = [19, 24, 29, 34];

/**
 * @param list<string> $actual
 * @param list<string> $expected
 */
function exchange_assert_headers(array $actual, array $expected, string $file): void
{
    if (array_map('text_comparison', $actual) !== array_map('text_comparison', $expected)) {
        throw new InvalidArgumentException("La structure du fichier {$file} ne correspond pas à l’export attendu.");
    }
}

/**
 * @return array<string, mixed>
 */
function exchange_parse_primary_csv(string $studentPath, string $guardianPath): array
{
    if ($studentPath === '' || $guardianPath === '') {
        throw new InvalidArgumentException('Les deux fichiers Élèves et Responsables sont obligatoires.');
    }
    $studentTable = csv_read_table($studentPath, 'Élèves');
    foreach ($studentTable['rows'] as $row) {
        if (count($row['values']) !== count($studentTable['headers'])) {
            throw new InvalidArgumentException("Élèves, ligne {$row['line']} : nombre de colonnes incohérent.");
        }
    }
    exchange_assert_headers($studentTable['headers'], ONDE_STUDENT_HEADERS, 'Élèves');
    $guardianTable = exchange_onde_normalize_guardians(csv_read_table($guardianPath, 'Responsables'));
    exchange_assert_headers(array_slice($guardianTable['headers'], 0, 14), ONDE_ADULT_HEADERS, 'Responsables');
    $offsets = exchange_onde_child_offsets($guardianTable['headers']);
    if ($offsets === []) {
        throw new InvalidArgumentException('Le fichier Responsables ne contient aucun bloc enfant reconnu.');
    }

    $dataset = exchange_empty_dataset();
    foreach ($studentTable['rows'] as $row) {
        $values = $row['values'];
        $source = 'Élèves, ligne ' . $row['line'];
        $lastName = exchange_required($values[0], 'nom de l’élève', $source);
        $firstName = exchange_required($values[2], 'prénom de l’élève', $source);
        $birthDate = exchange_strict_date($values[3], $source);
        try {
            $gender = gender_normalize($values[4]);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException($source . ' : ' . $exception->getMessage());
        }
        $ine = text_nullable($values[5]);
        $dataset['students'][] = [
            'key' => exchange_student_identity($lastName, $firstName, $birthDate),
            'external_id' => null,
            'last_name' => $lastName,
            'birth_name' => null,
            'first_name' => $firstName,
            'other_first_names' => null,
            'birth_date' => $birthDate,
            'gender' => $gender,
            'ine' => $ine === null ? null : mb_strtoupper($ine),
            'address_line1' => text_nullable($values[6]),
            'address_line2' => null,
            'postal_code' => text_nullable($values[7]),
            'city' => text_nullable($values[8]),
            'country' => country_normalize($values[9]),
            'grade_code' => mb_strtoupper(exchange_required($values[10], 'niveau', $source)),
            'entered_on' => null,
            'left_on' => null,
            'source' => $source,
        ];
    }
    foreach ($guardianTable['rows'] as $row) {
        $values = $row['values'];
        $source = 'Responsables, ligne ' . $row['line'];
        $familyName = exchange_required($values[2], 'nom du responsable', $source);
        $usageName = text_nullable($values[1]);
        $firstName = exchange_required($values[3], 'prénom du responsable', $source);
        $key = 'adult:' . text_comparison($familyName) . '|' . text_comparison($firstName);
        $dataset['adults'][] = [
            'key' => $key,
            'external_id' => null,
            'title' => title_normalize($values[0]),
            'last_name' => $usageName ?? $familyName,
            'birth_name' => $usageName === null ? null : $familyName,
            'first_name' => $firstName,
            'address_line1' => text_nullable($values[4]),
            'address_line2' => null,
            'postal_code' => text_nullable($values[5]),
            'city' => text_nullable($values[6]),
            'country' => country_normalize($values[7]),
            'email' => email_normalize($values[8]),
            'phone' => phone_normalize($values[12]) ?? phone_normalize($values[10]) ?? phone_normalize($values[11]),
            'source' => $source,
        ];
        foreach ($offsets as $offset) {
            $block = array_slice($values, $offset, 5);
            if (implode('', array_map('strval', $block)) === '') {
                continue;
            }
            $dataset['links'][] = [
                'adult_key' => $key,
                'student_key' => exchange_student_identity(
                    exchange_required($block[1], 'nom de l’enfant lié', $source),
                    exchange_required($block[2], 'prénom de l’enfant lié', $source),
                    exchange_strict_date($block[3], $source)
                ),
                'legal' => true,
                'relationship' => 'Parent',
                'source' => $source,
            ];
        }
    }
    $dataset['metadata'] += [
        'connector' => 'primary_csv',
        'student_count' => count($studentTable['rows']),
        'adult_count' => count($guardianTable['rows']),
        'encodings' => $studentTable['encoding'] . ' / ' . $guardianTable['encoding'],
        'ignored_fields' => 'nom d’usage de l’élève, préférence de communication, PCS, téléphones secondaires',
    ];

    return $dataset;
}

/**
 * Normalise la largeur variable des lignes de l'export Responsables ONDE.
 *
 * @param array{headers: list<string>, rows: list<array{line: int, values: list<string>}>, encoding: string, delimiter: string} $table
 * @return array{headers: list<string>, rows: list<array{line: int, values: list<string|null>}>, encoding: string, delimiter: string}
 */
function exchange_onde_normalize_guardians(array $table): array
{
    $lastHeader = $table['headers'][array_key_last($table['headers'])] ?? null;
    $trailing = $lastHeader === '' || ($lastHeader !== null && str_starts_with(text_comparison($lastHeader), 'unnamed'));
    if ($trailing) {
        array_pop($table['headers']);
    }
    if (count($table['headers']) !== ONDE_GUARDIAN_COLUMNS) {
        throw new InvalidArgumentException('La structure du fichier Responsables ne correspond pas à l’export attendu.');
    }
    $rows = [];
    $lastGuardianLine = 1;
    $lastIndex = array_key_last($table['rows']);
    foreach ($table['rows'] as $index => $row) {
        $values = $row['values'];
        if ($trailing && in_array(count($values) - 1, ONDE_GUARDIAN_ROW_WIDTHS, true) && trim((string) end($values)) === '') {
            array_pop($values);
        }
        if (in_array(count($values), ONDE_GUARDIAN_ROW_WIDTHS, true)) {
            $rows[] = ['line' => $row['line'], 'values' => array_pad($values, ONDE_GUARDIAN_COLUMNS, null)];
            $lastGuardianLine = $row['line'];
            continue;
        }
        if ($index === $lastIndex && $row['line'] >= $lastGuardianLine + 3 && exchange_onde_is_footer($row['values'])) {
            continue;
        }
        throw new InvalidArgumentException("Responsables, ligne {$row['line']} : structure de colonnes non reconnue.");
    }
    $table['rows'] = $rows;

    return $table;
}

/**
 * Reconnaît le pied de page ajouté par certains exports ONDE.
 *
 * @param list<string> $values
 */
function exchange_onde_is_footer(array $values): bool
{
    if (count($values) !== 7 || end($values) !== '') {
        return false;
    }
    $labels = array_map('text_comparison', array_slice($values, 0, 6));
    if (count(array_filter($labels)) !== 6 || preg_match('/\d/', implode(' ', $labels)) === 1) {
        return false;
    }

    return in_array('pays', $labels, true)
        && count(array_filter($labels, fn (string $label): bool => str_contains($label, 'adresse'))) === 1
        && count(array_filter($labels, fn (string $label): bool => str_contains($label, 'commune'))) === 1;
}

/**
 * @param list<string> $headers
 * @return list<int>
 */
function exchange_onde_child_offsets(array $headers): array
{
    $expected = array_map('text_comparison', ONDE_CHILD_HEADERS);
    $offsets = [];
    for ($offset = 14; $offset + 4 < count($headers); $offset += 5) {
        $block = array_map('text_comparison', array_slice($headers, $offset, 5));
        if ($block === $expected) {
            $offsets[] = $offset;
            continue;
        }
        if (count(array_filter($block)) > 0 && !str_starts_with($block[0], 'unnamed')) {
            throw new InvalidArgumentException('La structure des blocs enfant du fichier Responsables est invalide.');
        }
    }

    return $offsets;
}

// ---------------------------------------------------------------------------
// Collège : paire XML SIECLE BEE (BEE_ELEVES 5.0 + BEE_RESPONSABLES 2.1)
// ---------------------------------------------------------------------------

const BEE_SUPPORTED_VERSIONS = ['BEE_ELEVES' => ['5.0'], 'BEE_RESPONSABLES' => ['2.1']];

/** Code MEF national (10 positions + type) → niveau interne. */
const BEE_GRADE_BY_MEF = [
    '10010012110' => '6E',
    '10110001110' => '5E',
    '10210001110' => '4E',
    '10310019110' => '3E',
];

/** Code de lien de parenté BEE → libellé du lien familial. */
const BEE_RELATIONSHIP_BY_CODE = ['10' => 'Mère', '20' => 'Père'];

/**
 * Charge un XML sans DTD, entité externe ni accès réseau.
 */
function exchange_read_xml(string $path, string $label): DOMDocument
{
    if (!is_file($path) || !is_readable($path)) {
        throw new InvalidArgumentException("Le fichier {$label} est introuvable ou illisible.");
    }
    $size = filesize($path);
    if ($size === false || $size === 0 || $size > CSV_MAX_BYTES) {
        throw new InvalidArgumentException("Le fichier {$label} est vide ou dépasse 10 Mo.");
    }
    $contents = (string) file_get_contents($path);
    if (preg_match('/<!\s*(DOCTYPE|ENTITY)\b/i', $contents) === 1 || stripos($contents, 'xinclude') !== false) {
        throw new InvalidArgumentException("Le fichier {$label} contient une DTD, une entité ou une inclusion XML interdite.");
    }
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $document = new DOMDocument();
    $document->resolveExternals = false;
    $document->substituteEntities = false;
    $loaded = $document->loadXML($contents, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOBLANKS);
    $error = libxml_get_last_error();
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded || !$document->documentElement) {
        throw new InvalidArgumentException("Le fichier {$label} contient un XML mal formé" . ($error ? ' : ' . trim($error->message) : '') . '.');
    }

    return $document;
}

/**
 * Texte d'un sous-élément (« A/B » pour un chemin).
 */
function exchange_xml_text(DOMElement $element, string $path): ?string
{
    $current = $element;
    foreach (explode('/', $path) as $tag) {
        $next = null;
        foreach ($current->childNodes as $child) {
            if ($child instanceof DOMElement && $child->tagName === $tag) {
                $next = $child;
                break;
            }
        }
        if ($next === null) {
            return null;
        }
        $current = $next;
    }

    return $current->textContent;
}

function exchange_xml_required(DOMElement $element, string $path, string $label, string $source): string
{
    return exchange_required(exchange_xml_text($element, $path), $label, $source);
}

/**
 * Éléments indexés par identifiant, en refusant les doublons incohérents.
 *
 * @return array<string, DOMElement>
 */
function exchange_xml_unique(DOMDocument $document, string $tag, string $attribute, string $label): array
{
    $elements = [];
    $signatures = [];
    foreach ($document->getElementsByTagName($tag) as $node) {
        $id = text_display($node->getAttribute($attribute));
        if ($id === '') {
            throw new InvalidArgumentException("L’identifiant {$attribute} d’un {$label} est obligatoire (ligne {$node->getLineNo()}).");
        }
        $signature = (string) $document->saveXML($node);
        if (isset($elements[$id]) && $signatures[$id] !== $signature) {
            throw new InvalidArgumentException("L’identifiant {$attribute} {$id} est dupliqué avec des données incohérentes.");
        }
        $elements[$id] = $node;
        $signatures[$id] = $signature;
    }

    return $elements;
}

/**
 * @return array<string, mixed>
 */
function exchange_parse_bee_xml(string $firstPath, string $secondPath): array
{
    if ($firstPath === '' || $secondPath === '') {
        throw new InvalidArgumentException('Les fichiers BEE_ELEVES et BEE_RESPONSABLES sont obligatoires.');
    }
    $documents = [];
    foreach ([$firstPath, $secondPath] as $path) {
        $document = exchange_read_xml($path, basename($path));
        $root = (string) $document->documentElement?->tagName;
        if (!isset(BEE_SUPPORTED_VERSIONS[$root])) {
            throw new InvalidArgumentException('Un fichier ne possède pas une racine BEE_ELEVES ou BEE_RESPONSABLES reconnue.');
        }
        if (isset($documents[$root])) {
            throw new InvalidArgumentException("La paire contient deux fichiers {$root}.");
        }
        $version = (string) $document->documentElement->getAttribute('VERSION');
        if (!in_array($version, BEE_SUPPORTED_VERSIONS[$root], true)) {
            throw new InvalidArgumentException("La version « {$version} » du fichier {$root} n’est pas prise en charge (attendue : " . implode(', ', BEE_SUPPORTED_VERSIONS[$root]) . ').');
        }
        $documents[$root] = $document;
    }
    foreach (array_keys(BEE_SUPPORTED_VERSIONS) as $root) {
        if (!isset($documents[$root])) {
            throw new InvalidArgumentException("Le fichier {$root} est manquant.");
        }
    }
    $parameters = [];
    foreach ($documents as $root => $document) {
        $element = $document->documentElement;
        $source = $root;
        $year = exchange_xml_required($element, 'PARAMETRES/ANNEE_SCOLAIRE', 'année scolaire', $source);
        if (preg_match('/^\d{4}$/', $year) !== 1) {
            throw new InvalidArgumentException("{$root} : ANNEE_SCOLAIRE invalide « {$year} ».");
        }
        $parameters[$root] = [
            'uaj' => exchange_xml_required($element, 'PARAMETRES/UAJ', 'UAJ', $source),
            'year' => $year,
            'export_date' => exchange_strict_date(exchange_xml_text($element, 'PARAMETRES/DATE_EXPORT'), $source),
        ];
    }
    if ($parameters['BEE_ELEVES']['uaj'] !== $parameters['BEE_RESPONSABLES']['uaj']
        || $parameters['BEE_ELEVES']['year'] !== $parameters['BEE_RESPONSABLES']['year']) {
        throw new InvalidArgumentException('Les fichiers BEE_ELEVES et BEE_RESPONSABLES ne concernent pas le même établissement et la même année scolaire.');
    }
    $startYear = (int) $parameters['BEE_ELEVES']['year'];
    $yearStart = sprintf('%04d-09-01', $startYear);
    $students = $documents['BEE_ELEVES'];
    $guardians = $documents['BEE_RESPONSABLES'];
    $studentElements = exchange_xml_unique($students, 'ELEVE', 'ELEVE_ID', 'élève');
    $personElements = exchange_xml_unique($guardians, 'PERSONNE', 'PERSONNE_ID', 'responsable');
    $addressElements = exchange_xml_unique($guardians, 'ADRESSE', 'ADRESSE_ID', 'adresse');

    $dataset = exchange_empty_dataset();
    $identityById = [];
    $mefCodes = [];
    foreach ($studentElements as $studentId => $element) {
        $source = 'BEE_ELEVES, ligne ' . $element->getLineNo();
        $familyName = exchange_xml_required($element, 'NOM_DE_FAMILLE', 'nom de l’élève', $source);
        $usageName = text_nullable(exchange_xml_text($element, 'NOM_USAGE'));
        $firstName = exchange_xml_required($element, 'PRENOM', 'prénom de l’élève', $source);
        $lastName = $usageName ?? $familyName;
        $birthDate = exchange_strict_date(exchange_xml_text($element, 'DATE_NAISS'), $source);
        $entered = text_nullable(exchange_xml_text($element, 'DATE_ENTREE'));
        $left = text_nullable(exchange_xml_text($element, 'DATE_SORTIE'));
        $entered = $entered === null ? null : exchange_strict_date($entered, $source);
        $left = $left === null ? null : exchange_strict_date($left, $source);
        $previousYear = $left !== null && $left < $yearStart;
        $mef = text_nullable($previousYear ? exchange_xml_text($element, 'SCOLARITE_AN_DERNIER/CODE_MEF') : exchange_xml_text($element, 'CODE_MEF'));
        if ($mef === null) {
            throw new InvalidArgumentException("{$source} : CODE_MEF obligatoire pour déterminer le niveau scolaire.");
        }
        $mefCodes[] = $mef;
        $genderCode = text_display(exchange_xml_text($element, 'CODE_SEXE'));
        try {
            $gender = gender_normalize($genderCode);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException($source . ' : ' . $exception->getMessage());
        }
        $ine = text_nullable(exchange_xml_text($element, 'ID_NATIONAL'));
        $otherFirstNames = trim(implode(' ', array_filter([
            text_nullable(exchange_xml_text($element, 'PRENOM2')),
            text_nullable(exchange_xml_text($element, 'PRENOM3')),
        ])));
        $key = 'bee-student:' . $studentId;
        $identityById[$studentId] = $key;
        $dataset['students'][] = [
            'key' => $key,
            'external_id' => $studentId,
            'last_name' => $lastName,
            'birth_name' => $usageName === null ? null : $familyName,
            'first_name' => $firstName,
            'other_first_names' => $otherFirstNames === '' ? null : $otherFirstNames,
            'birth_date' => $birthDate,
            'gender' => $gender,
            'ine' => $ine === null ? null : mb_strtoupper($ine),
            'address_line1' => null,
            'address_line2' => null,
            'postal_code' => null,
            'city' => null,
            'country' => null,
            'grade_code' => BEE_GRADE_BY_MEF[$mef] ?? $mef,
            'entered_on' => $entered,
            'left_on' => $left,
            'previous_year_exit' => $previousYear,
            'source' => $source,
        ];
    }

    $addresses = [];
    foreach ($addressElements as $addressId => $element) {
        $lines = array_map(fn (string $tag): ?string => text_nullable(exchange_xml_text($element, $tag)), ['LIGNE1_ADRESSE', 'LIGNE2_ADRESSE', 'LIGNE3_ADRESSE', 'LIGNE4_ADRESSE']);
        $primaryIndex = $lines[2] !== null ? 2 : array_key_first(array_filter($lines));
        $secondary = implode(', ', array_filter($lines, fn (?string $line, int $index): bool => $line !== null && $index !== $primaryIndex, ARRAY_FILTER_USE_BOTH));
        $addresses[$addressId] = [
            'address_line1' => $primaryIndex === null ? null : $lines[$primaryIndex],
            'address_line2' => $secondary === '' ? null : $secondary,
            'postal_code' => text_nullable(exchange_xml_text($element, 'CODE_POSTAL')),
            'city' => text_nullable(exchange_xml_text($element, 'LIBELLE_POSTAL')),
            'country' => country_normalize(exchange_xml_text($element, 'LL_PAYS')),
        ];
    }

    $referenced = [];
    $seen = [];
    foreach ($guardians->getElementsByTagName('RESPONSABLE_ELEVE') as $link) {
        $source = 'BEE_RESPONSABLES, ligne ' . $link->getLineNo();
        $studentId = exchange_xml_required($link, 'ELEVE_ID', 'ELEVE_ID', $source);
        $personId = exchange_xml_required($link, 'PERSONNE_ID', 'PERSONNE_ID', $source);
        if (!isset($identityById[$studentId])) {
            throw new InvalidArgumentException("{$source} : l’ELEVE_ID {$studentId} est introuvable dans BEE_ELEVES.");
        }
        if (!isset($personElements[$personId])) {
            throw new InvalidArgumentException("{$source} : le PERSONNE_ID {$personId} est introuvable.");
        }
        $responsibility = exchange_xml_required($link, 'NIVEAU_RESPONSABILITE', 'niveau de responsabilité', $source);
        $parentage = text_nullable(exchange_xml_text($link, 'CODE_PARENTE'));
        $signature = $responsibility . '|' . $parentage;
        if (isset($seen[$studentId . '|' . $personId])) {
            if ($seen[$studentId . '|' . $personId] !== $signature) {
                throw new InvalidArgumentException("{$source} : le lien entre ELEVE_ID {$studentId} et PERSONNE_ID {$personId} est dupliqué avec des données incohérentes.");
            }
            continue;
        }
        $seen[$studentId . '|' . $personId] = $signature;
        if ($parentage !== null && !isset(BEE_RELATIONSHIP_BY_CODE[$parentage])) {
            $dataset['metadata']['warnings'][] = "Le CODE_PARENTE {$parentage} n’est pas reconnu : le lien sera libellé « Responsable ».";
        }
        $legal = $responsibility === '1';
        if (!$legal && $parentage === null) {
            continue;
        }
        $referenced[$personId] = true;
        $dataset['links'][] = [
            'adult_key' => 'bee-adult:' . $personId,
            'student_key' => $identityById[$studentId],
            'legal' => $legal,
            'relationship' => BEE_RELATIONSHIP_BY_CODE[$parentage] ?? 'Responsable',
            'source' => $source,
        ];
    }

    foreach ($personElements as $personId => $element) {
        if (!isset($referenced[$personId])) {
            continue;
        }
        $source = 'BEE_RESPONSABLES, ligne ' . $element->getLineNo();
        $addressId = text_nullable(exchange_xml_text($element, 'ADRESSE_ID'));
        if ($addressId !== null && !isset($addresses[$addressId])) {
            throw new InvalidArgumentException("{$source} : l’ADRESSE_ID {$addressId} est introuvable.");
        }
        $familyName = exchange_xml_required($element, 'NOM_DE_FAMILLE', 'nom du responsable', $source);
        $usageName = text_nullable(exchange_xml_text($element, 'NOM_USAGE'));
        $dataset['adults'][] = [
            'key' => 'bee-adult:' . $personId,
            'external_id' => $personId,
            'title' => title_normalize(exchange_xml_text($element, 'LC_CIVILITE')),
            'last_name' => $usageName ?? $familyName,
            'birth_name' => $usageName === null ? null : $familyName,
            'first_name' => exchange_xml_required($element, 'PRENOM', 'prénom du responsable', $source),
            'email' => email_normalize(exchange_xml_text($element, 'MEL')),
            'phone' => phone_normalize(exchange_xml_text($element, 'TEL_PORTABLE'))
                ?? phone_normalize(exchange_xml_text($element, 'TEL_PERSONNEL'))
                ?? phone_normalize(exchange_xml_text($element, 'TEL_PROFESSIONNEL')),
            'source' => $source,
        ] + ($addressId === null ? [] : $addresses[$addressId]);
    }
    $dataset['metadata'] += [
        'connector' => 'college_bee_xml',
        'uaj' => $parameters['BEE_ELEVES']['uaj'],
        'school_year' => $startYear . '-' . ($startYear + 1),
        'export_date' => $parameters['BEE_ELEVES']['export_date'],
        'student_count' => count($studentElements),
        'adult_count' => count($dataset['adults']),
        'mef_codes' => array_values(array_unique($mefCodes)),
    ];
    $dataset['metadata']['warnings'] = array_values(array_unique($dataset['metadata']['warnings']));

    return $dataset;
}

// ---------------------------------------------------------------------------
// Tableur libre : correspondance des colonnes
// ---------------------------------------------------------------------------

/**
 * Champs internes proposés pour la correspondance des colonnes.
 *
 * @return array<string, string>
 */
function exchange_generic_targets(): array
{
    return [
        'person_type' => 'Type de personne (Adulte / Élève)',
        'title' => 'Civilité',
        'last_name' => 'Nom',
        'birth_name' => 'Nom de naissance',
        'first_name' => 'Prénom',
        'other_first_names' => 'Autres prénoms',
        'gender' => 'Sexe',
        'birth_date' => 'Date de naissance',
        'birth_place' => 'Lieu de naissance',
        'email' => 'E-mail',
        'phone' => 'Téléphone',
        'address_line1' => 'Adresse',
        'address_line2' => 'Complément d’adresse',
        'postal_code' => 'Code postal',
        'city' => 'Ville',
        'country' => 'Pays',
        'notes' => 'Notes (adultes)',
        'ine' => 'Élève — INE',
        'grade_code' => 'Élève — Niveau / classe',
        'entered_on' => 'Élève — Date d’entrée',
        'left_on' => 'Élève — Date de sortie',
        'previous_school' => 'Élève — Établissement précédent',
        'next_school' => 'Élève — Nouvel établissement',
        'role_active_member' => 'Rôle — Membre actif (Oui/Non)',
        'role_teacher' => 'Rôle — Enseignant (Oui/Non)',
        'role_intervenant' => 'Rôle — Intervenant (Oui/Non)',
        'position' => 'Fonction / mandat associatif',
        'assignment_start' => 'Rôle / mandat — date de début',
        'assignment_end' => 'Rôle / mandat — date de fin',
    ];
}

/**
 * Propose une correspondance automatique à partir des intitulés de colonnes.
 *
 * @param list<string> $headers
 * @return array<int, string> Index de colonne => champ.
 */
function exchange_guess_mapping(array $headers): array
{
    $aliases = [
        'title' => ['civilite', 'titre'],
        'last_name' => ['nom', 'nom de famille', 'nom usage', 'nom d usage'],
        'birth_name' => ['nom de naissance', 'nom jeune fille'],
        'first_name' => ['prenom', 'prenom usuel'],
        'gender' => ['sexe', 'genre'],
        'birth_date' => ['date de naissance', 'naissance', 'ne le', 'nee le'],
        'birth_place' => ['lieu de naissance'],
        'email' => ['email', 'e mail', 'courriel', 'mail', 'adresse mail'],
        'phone' => ['telephone', 'tel', 'portable', 'mobile', 'telephone portable'],
        'address_line1' => ['adresse', 'adresse 1', 'rue'],
        'address_line2' => ['complement', 'adresse 2', 'complement d adresse'],
        'postal_code' => ['code postal', 'cp'],
        'city' => ['ville', 'commune'],
        'country' => ['pays'],
        'ine' => ['ine', 'numero ine'],
        'grade_code' => ['niveau', 'classe'],
        'position' => ['fonction', 'mandat'],
        'notes' => ['notes', 'commentaire'],
    ];
    $mapping = [];
    $used = [];
    foreach ($headers as $index => $header) {
        $key = text_comparison($header);
        foreach ($aliases as $field => $accepted) {
            if (!isset($used[$field]) && in_array($key, $accepted, true)) {
                $mapping[$index] = $field;
                $used[$field] = true;
                break;
            }
        }
    }

    return $mapping;
}

/**
 * En-têtes et lignes d'un fichier tabulaire.
 *
 * @return array{headers: list<string>, rows: list<array{line: int, values: list<string>}>, sheets: list<string>}
 */
function exchange_read_tabular(string $path, ?string $sheet, int $headerRow): array
{
    $isXlsx = strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'xlsx';
    $sheets = $isXlsx ? spreadsheet_sheet_names($path) : [];
    if ($isXlsx) {
        $rows = spreadsheet_read_rows($path, $sheet);
    } else {
        $table = csv_read_table($path, 'Fichier');
        $rows = [['line' => 1, 'values' => $table['headers']], ...$table['rows']];
    }
    $headers = [];
    $data = [];
    foreach ($rows as $row) {
        if ($row['line'] < $headerRow) {
            continue;
        }
        if ($row['line'] === $headerRow) {
            $headers = $row['values'];
            continue;
        }
        $data[] = $row;
    }
    if ($headers === []) {
        throw new InvalidArgumentException('La ligne d’en-tête indiquée est vide.');
    }

    return ['headers' => $headers, 'rows' => $data, 'sheets' => $sheets];
}

/**
 * Jeu de données d'un tableur selon la correspondance de colonnes.
 *
 * Options : mapping (index => champ), population (adults|students|column),
 * sheet, header_row, default_start.
 *
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function exchange_parse_generic(string $path, array $options): array
{
    $mapping = array_filter(array_map('strval', (array) ($options['mapping'] ?? [])), fn (string $field): bool => $field !== '');
    $targets = exchange_generic_targets();
    foreach ($mapping as $field) {
        if (!isset($targets[$field])) {
            throw new InvalidArgumentException('La correspondance contient un champ inconnu.');
        }
    }
    if (count($mapping) !== count(array_unique($mapping))) {
        throw new InvalidArgumentException('Un même champ est associé à plusieurs colonnes.');
    }
    if (!in_array('last_name', $mapping, true) || !in_array('first_name', $mapping, true)) {
        throw new InvalidArgumentException('Les colonnes Nom et Prénom doivent être associées.');
    }
    $population = (string) ($options['population'] ?? 'adults');
    if ($population === 'column' && !in_array('person_type', $mapping, true)) {
        throw new InvalidArgumentException('Associez la colonne « Type de personne » ou choisissez une population fixe.');
    }
    $table = exchange_read_tabular($path, $options['sheet'] ?? null, max(1, (int) ($options['header_row'] ?? 1)));
    $dataset = exchange_empty_dataset();
    $truthy = ['oui', 'o', 'x', '1', 'vrai', 'true', 'yes'];
    foreach ($table['rows'] as $row) {
        $source = 'Ligne ' . $row['line'];
        $values = [];
        foreach ($mapping as $index => $field) {
            $values[$field] = text_nullable($row['values'][(int) $index] ?? null);
        }
        if (implode('', array_map('strval', $values)) === '') {
            continue;
        }
        $type = $population;
        if ($population === 'column') {
            $raw = text_comparison($values['person_type'] ?? '');
            $type = in_array($raw, ['eleve', 'enfant', 'child', 'student'], true) ? 'students' : (in_array($raw, ['adulte', 'adult', 'parent', 'responsable'], true) ? 'adults' : '');
            if ($type === '') {
                $dataset['metadata']['row_errors'][] = ['source' => $source, 'message' => 'Type de personne inconnu « ' . ($values['person_type'] ?? '') . ' ».'];
                continue;
            }
        }
        try {
            $common = [
                'key' => 'row:' . $row['line'],
                'external_id' => null,
                'last_name' => exchange_required($values['last_name'] ?? null, 'nom', $source),
                'first_name' => exchange_required($values['first_name'] ?? null, 'prénom', $source),
                'birth_name' => $values['birth_name'] ?? null,
                'birth_date' => date_from_input($values['birth_date'] ?? null, $source),
                'address_line1' => $values['address_line1'] ?? null,
                'address_line2' => $values['address_line2'] ?? null,
                'postal_code' => $values['postal_code'] ?? null,
                'city' => $values['city'] ?? null,
                'country' => country_normalize($values['country'] ?? null),
                'source' => $source,
            ];
            if ($type === 'students') {
                $dataset['students'][] = $common + [
                    'other_first_names' => $values['other_first_names'] ?? null,
                    'gender' => gender_normalize($values['gender'] ?? null),
                    'birth_place' => $values['birth_place'] ?? null,
                    'ine' => isset($values['ine']) ? mb_strtoupper(str_replace(' ', '', $values['ine'])) : null,
                    'grade_code' => isset($values['grade_code']) ? mb_strtoupper($values['grade_code']) : null,
                    'entered_on' => date_from_input($values['entered_on'] ?? null, $source),
                    'left_on' => date_from_input($values['left_on'] ?? null, $source),
                    'previous_school' => $values['previous_school'] ?? null,
                    'next_school' => $values['next_school'] ?? null,
                ];
                continue;
            }
            $roles = [];
            foreach (['active_member', 'teacher', 'intervenant'] as $code) {
                if (in_array(text_comparison($values['role_' . $code] ?? ''), $truthy, true)) {
                    $roles[] = $code;
                }
            }
            $dataset['adults'][] = $common + [
                'title' => title_normalize($values['title'] ?? null),
                'other_first_names' => $values['other_first_names'] ?? null,
                'birth_place' => $values['birth_place'] ?? null,
                'email' => email_normalize($values['email'] ?? null),
                'phone' => phone_normalize($values['phone'] ?? null),
                'notes' => $values['notes'] ?? null,
                'roles' => $roles,
                'position' => $values['position'] ?? null,
                'assignment_start' => date_from_input($values['assignment_start'] ?? null, $source),
                'assignment_end' => date_from_input($values['assignment_end'] ?? null, $source),
            ];
        } catch (InvalidArgumentException $exception) {
            $dataset['metadata']['row_errors'][] = ['source' => $source, 'message' => $exception->getMessage()];
        }
    }
    $dataset['metadata'] += ['connector' => 'generic_tabular', 'row_count' => count($table['rows'])];

    return $dataset;
}
