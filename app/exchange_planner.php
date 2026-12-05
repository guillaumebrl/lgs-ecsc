<?php

declare(strict_types=1);

/**
 * Moteur commun des imports : rapprochement, plan d'opérations et application.
 *
 * Le plan est calculé sans aucune écriture. Il est appliqué en une seule
 * transaction après recalcul : si la base a changé depuis l'analyse,
 * l'empreinte diffère et l'application est refusée (plan périmé).
 *
 * Décisions de résolution (par clé source) :
 *   ['identity' => 'new' | 'skip' | '<id>', 'fields' => [champ => 'keep'|'source'], 'snapshot' => sha256]
 */

const EXCHANGE_STUDENT_FIELDS = [
    'last_name', 'birth_name', 'first_name', 'other_first_names', 'gender', 'birth_date', 'birth_place',
    'registration_number', 'address_line1', 'address_line2', 'postal_code', 'city', 'country',
];

const EXCHANGE_ADULT_FIELDS = [
    'title', 'last_name', 'birth_name', 'first_name', 'other_first_names', 'birth_date', 'birth_place',
    'email', 'phone', 'address_line1', 'address_line2', 'postal_code', 'city', 'country', 'notes',
];

/** Champs sensibles : une différence exige toujours un choix explicite. */
const EXCHANGE_SENSITIVE_FIELDS = ['birth_date', 'registration_number'];

/**
 * @return array<string, string>
 */
function exchange_action_labels(): array
{
    return [
        'create' => 'Création',
        'update' => 'Mise à jour',
        'unchanged' => 'Inchangé',
        'warning' => 'Avertissement',
        'resolve' => 'À résoudre',
        'conflict' => 'Conflit',
        'skip' => 'Ignoré',
    ];
}

/**
 * @return array<string, string>
 */
function exchange_entity_labels(): array
{
    return [
        'source' => 'Fichier',
        'student' => 'Élève',
        'adult' => 'Adulte',
        'family' => 'Famille',
        'link' => 'Lien familial',
        'enrollment' => 'Inscription',
        'role' => 'Rôle',
        'position' => 'Mandat',
    ];
}

/**
 * Valeur comparable d'un champ.
 */
function exchange_comparable(string $field, mixed $value): string
{
    $value = $value === null ? '' : (string) $value;

    return match ($field) {
        'email' => (string) email_normalize($value),
        'phone' => (string) phone_normalize($value),
        'title' => text_comparison((string) title_normalize($value)),
        'birth_date' => $value,
        default => text_comparison($value),
    };
}

/**
 * Empreinte des champs d'un enregistrement existant (invalidation des décisions).
 *
 * @param array<string, mixed> $record
 * @param list<string> $fields
 */
function exchange_record_snapshot(array $record, array $fields): string
{
    return hash('sha256', json_encode_safe(array_map(fn (string $field): string => (string) ($record[$field] ?? ''), $fields)));
}

/**
 * Noms comparables d'une personne (nom d'usage et de naissance).
 *
 * @return list<string>
 */
function exchange_names(?string ...$names): array
{
    return array_values(array_unique(array_filter(array_map(fn (?string $name): string => text_comparison($name), $names))));
}

function exchange_close(string $left, string $right): bool
{
    return mb_strlen($left) >= 4 && mb_strlen($right) >= 4 && levenshtein($left, $right) === 1;
}

/**
 * @param array<string, mixed> $record
 * @param array<string, mixed> $source
 */
function exchange_names_compatible(array $record, array $source): bool
{
    return array_intersect(
        exchange_names($record['last_name'] ?? null, $record['birth_name'] ?? null),
        exchange_names($source['last_name'] ?? null, $source['birth_name'] ?? null)
    ) !== [];
}

/**
 * @param array<string, mixed> $record
 * @param array<string, mixed> $source
 */
function exchange_names_close(array $record, array $source): bool
{
    foreach (exchange_names($record['last_name'] ?? null, $record['birth_name'] ?? null) as $existing) {
        foreach (exchange_names($source['last_name'] ?? null, $source['birth_name'] ?? null) as $candidate) {
            if (exchange_close($existing, $candidate)) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Candidat de rapprochement présenté à l'opérateur.
 *
 * @param array<string, mixed> $record
 * @param array<string, mixed> $source
 * @param list<string> $fields
 * @param list<string> $reasons
 * @return array<string, mixed>
 */
function exchange_candidate(array $record, array $source, array $fields, array $reasons, int $score): array
{
    $differences = [];
    foreach ($fields as $field) {
        $sourceValue = $source[$field] ?? null;
        $existing = $record[$field] ?? null;
        if ($sourceValue !== null && $sourceValue !== '' && $existing !== null && $existing !== ''
            && exchange_comparable($field, $sourceValue) !== exchange_comparable($field, $existing)) {
            $differences[$field] = ['existing' => (string) $existing, 'source' => (string) $sourceValue];
        }
    }

    return [
        'id' => (int) $record['id'],
        'label' => trim(mb_strtoupper((string) $record['last_name']) . ' ' . $record['first_name'])
            . (!empty($record['birth_date']) ? ' (' . fr_date($record['birth_date']) . ')' : ''),
        'score' => $score,
        'reasons' => $reasons,
        'differences' => $differences,
        'snapshot' => exchange_record_snapshot($record, $fields),
    ];
}

/**
 * Rapprochement d'un élève : identifiant source, INE, puis identité.
 *
 * @param array<string, mixed> $source
 * @param array<int, array<string, mixed>> $students
 * @param array<string, int> $identities identifiant source => élève
 * @return array{category: string, candidates: list<array<string, mixed>>, message: ?string}
 */
function exchange_match_student(array $source, array $students, array $identities): array
{
    $fields = EXCHANGE_STUDENT_FIELDS;
    if (!empty($source['external_id']) && isset($identities[$source['external_id']], $students[$identities[$source['external_id']]])) {
        $record = $students[$identities[$source['external_id']]];

        return ['category' => 'certain', 'candidates' => [exchange_candidate($record, $source, $fields, ['Identifiant source déjà connu'], 100)], 'message' => null];
    }
    if (!empty($source['registration_number'])) {
        $matches = array_values(array_filter($students, fn (array $record): bool => mb_strtoupper((string) $record['registration_number']) === $source['registration_number']));
        if (count($matches) > 1) {
            return ['category' => 'blocked', 'candidates' => [], 'message' => "Plusieurs élèves portent l’INE {$source['registration_number']}."];
        }
        if ($matches !== []) {
            $record = $matches[0];
            $compatible = same_text($record['first_name'], $source['first_name'])
                && ($record['birth_date'] === null || $record['birth_date'] === $source['birth_date'])
                && exchange_names_compatible($record, $source);
            if (!$compatible) {
                return ['category' => 'blocked', 'candidates' => [], 'message' => "L’INE {$source['registration_number']} existe avec une identité incompatible."];
            }

            return ['category' => 'certain', 'candidates' => [exchange_candidate($record, $source, $fields, ['INE identique', 'Identité compatible'], 100)], 'message' => null];
        }
    }
    $candidates = [];
    foreach ($students as $record) {
        if (($record['birth_date'] ?? null) !== $source['birth_date'] || $source['birth_date'] === null) {
            continue;
        }
        $firstExact = same_text($record['first_name'], $source['first_name']);
        $compatible = exchange_names_compatible($record, $source);
        if ($firstExact && $compatible) {
            $candidates[] = exchange_candidate($record, $source, $fields, ['Date de naissance identique', 'Prénom identique', 'Nom compatible'], 80);
        } elseif (($firstExact || exchange_close(text_comparison($record['first_name']), text_comparison($source['first_name'])))
            && ($compatible || exchange_names_close($record, $source))) {
            $candidates[] = exchange_candidate($record, $source, $fields, ['Date de naissance identique', 'Identité proche à contrôler'], 45);
        }
    }
    $strong = array_values(array_filter($candidates, fn (array $candidate): bool => $candidate['score'] >= 80));
    if (count($strong) === 1) {
        $record = $students[$strong[0]['id']];
        if (!empty($source['registration_number']) && !empty($record['registration_number'])) {
            return ['category' => 'blocked', 'candidates' => [], 'message' => 'Cette identité correspond à un élève portant un autre INE.'];
        }

        return ['category' => 'certain', 'candidates' => $strong, 'message' => null];
    }

    return ['category' => $candidates === [] ? 'none' : 'ambiguous', 'candidates' => $candidates, 'message' => null];
}

/**
 * Rapprochement d'un adulte par score : un e-mail ou un téléphone partagé
 * ne suffit jamais sans prénom et nom compatibles.
 *
 * @param array<string, mixed> $source
 * @param array<int, array<string, mixed>> $adults
 * @param array<string, int> $identities
 * @return array{category: string, candidates: list<array<string, mixed>>, message: ?string}
 */
function exchange_match_adult(array $source, array $adults, array $identities): array
{
    $fields = EXCHANGE_ADULT_FIELDS;
    if (!empty($source['external_id']) && isset($identities[$source['external_id']], $adults[$identities[$source['external_id']]])) {
        $record = $adults[$identities[$source['external_id']]];

        return ['category' => 'certain', 'candidates' => [exchange_candidate($record, $source, $fields, ['Identifiant source déjà connu'], 100)], 'message' => null];
    }
    $candidates = [];
    foreach ($adults as $record) {
        $firstExact = same_text($record['first_name'], $source['first_name']);
        $firstClose = exchange_close(text_comparison($record['first_name']), text_comparison($source['first_name']));
        $compatible = exchange_names_compatible($record, $source);
        $close = exchange_names_close($record, $source);
        if ((!$firstExact && !$firstClose) || (!$compatible && !$close)) {
            continue;
        }
        $reasons = [$firstExact ? 'Prénom identique' : 'Prénom proche', $compatible ? 'Nom compatible' : 'Nom proche à contrôler'];
        $score = ($firstExact ? 20 : 5) + ($compatible ? 20 : 5);
        $corroborations = 0;
        foreach (['birth_date' => 40, 'email' => 20, 'phone' => 20] as $field => $points) {
            if (!empty($record[$field]) && !empty($source[$field]) && exchange_comparable($field, $record[$field]) === exchange_comparable($field, $source[$field])) {
                $reasons[] = ['birth_date' => 'Date de naissance identique', 'email' => 'E-mail identique', 'phone' => 'Téléphone identique'][$field];
                $score += $points;
                $corroborations++;
            }
        }
        if (!empty($record['address_line1']) && !empty($source['address_line1']) && same_text($record['address_line1'], $source['address_line1'])) {
            $reasons[] = 'Adresse identique';
            $score += 20;
            $corroborations++;
        }
        if (!empty($record['birth_date']) && !empty($source['birth_date']) && $record['birth_date'] !== $source['birth_date']) {
            $score -= 40;
            $reasons[] = 'Date de naissance différente';
        }
        if ((!$firstExact || !$compatible) && $corroborations === 0) {
            continue;
        }
        $candidates[] = exchange_candidate($record, $source, $fields, $reasons, $score);
    }
    if ($candidates === []) {
        return ['category' => 'none', 'candidates' => [], 'message' => null];
    }
    usort($candidates, fn (array $a, array $b): int => $b['score'] <=> $a['score']);
    $best = array_values(array_filter($candidates, fn (array $candidate): bool => $candidate['score'] === $candidates[0]['score']));
    if (count($best) === 1 && $best[0]['score'] >= 60) {
        return ['category' => 'certain', 'candidates' => [$best[0]], 'message' => null];
    }

    return ['category' => 'ambiguous', 'candidates' => $candidates, 'message' => null];
}

/**
 * Compare la source à un enregistrement existant selon la politique choisie.
 *
 * - valeur existante vide : complétée automatiquement ;
 * - valeur différente : politique « ask » (choix), « keep » ou « source » ;
 * - champs sensibles et décisions explicites toujours respectés.
 *
 * @param array<string, mixed> $existing
 * @param array<string, mixed> $source
 * @param list<string> $fields
 * @param array<string, string> $decisions
 * @param list<string> $protected Champs jamais modifiés automatiquement.
 * @return array{changes: array<string, array{0: ?string, 1: string}>, pending: array<string, array{existing: string, source: string}>, kept: int}
 */
function exchange_compare(array $existing, array $source, array $fields, array $decisions, string $policy, array $protected = []): array
{
    $changes = [];
    $pending = [];
    $kept = 0;
    foreach ($fields as $field) {
        $value = $source[$field] ?? null;
        if ($value === null || $value === '') {
            continue;
        }
        $current = $existing[$field] ?? null;
        if ($current === null || $current === '') {
            $changes[$field] = [null, (string) $value];
            continue;
        }
        if (exchange_comparable($field, $current) === exchange_comparable($field, $value)) {
            continue;
        }
        $decision = $decisions[$field] ?? null;
        if ($decision === null && !in_array($field, EXCHANGE_SENSITIVE_FIELDS, true) && !in_array($field, $protected, true)) {
            $decision = match ($policy) {
                'keep' => 'keep',
                'source' => 'source',
                default => null,
            };
        }
        if ($decision === null && in_array($field, $protected, true)) {
            $decision = 'keep';
        }
        if ($decision === 'source') {
            $changes[$field] = [(string) $current, (string) $value];
        } elseif ($decision === 'keep') {
            $kept++;
        } else {
            $pending[$field] = ['existing' => (string) $current, 'source' => (string) $value];
        }
    }

    return ['changes' => $changes, 'pending' => $pending, 'kept' => $kept];
}

/**
 * Formes comparables d'un code de niveau (« 6E » → 6e, 6, 6eme, sixieme…).
 *
 * @return list<string>
 */
function exchange_grade_forms(string $code): array
{
    $base = text_comparison($code);
    $forms = [$base, str_replace(' ', '', $base)];
    if (preg_match('/^(\d)\s*(e|eme|ieme)?$/', $base, $match) === 1) {
        $words = ['6' => 'sixieme', '5' => 'cinquieme', '4' => 'quatrieme', '3' => 'troisieme', '2' => 'seconde'];
        array_push($forms, $match[1], $match[1] . 'e', $match[1] . 'eme', $match[1] . ' eme', $words[$match[1]] ?? '');
    }
    $named = ['ps' => 'petite section', 'ms' => 'moyenne section', 'gs' => 'grande section', 'cp' => 'cours preparatoire'];
    if (isset($named[$base])) {
        $forms[] = $named[$base];
    }

    return array_values(array_unique(array_filter($forms)));
}

/**
 * Classe de l'année correspondant à un code de niveau.
 *
 * @param list<array<string, mixed>> $classes
 * @return array<string, mixed>|null
 */
function exchange_find_class(string $gradeCode, array $classes): ?array
{
    $forms = exchange_grade_forms($gradeCode);
    $matches = array_values(array_filter($classes, function (array $class) use ($forms): bool {
        foreach ([(string) $class['level'], (string) $class['name']] as $label) {
            $key = text_comparison($label);
            if ($key !== '' && (in_array($key, $forms, true) || in_array(str_replace(' ', '', $key), $forms, true))) {
                return true;
            }
        }

        return false;
    }));

    return count($matches) === 1 ? $matches[0] : null;
}

/**
 * Calcule le plan d'un import sans écrire en base.
 *
 * @param array<string, mixed> $dataset
 * @param array{connector: string, school_year: ?array<string, mixed>, reference_date: string, policy: string} $context
 * @param array<string, array<string, mixed>> $decisions
 * @return array{operations: list<array<string, mixed>>, issues: array<string, array<string, mixed>>, statistics: array<string, mixed>, blocked: bool, fingerprint: string}
 */
function exchange_plan(array $dataset, array $context, array $decisions = []): array
{
    $plan = ['operations' => [], 'issues' => []];
    $add = function (array $operation) use (&$plan): void {
        $plan['operations'][] = $operation + ['changes' => [], 'messages' => [], 'payload' => [], 'target_id' => null];
    };
    $connector = $context['connector'];
    $year = $context['school_year'];
    $policy = in_array($context['policy'], ['ask', 'keep', 'source'], true) ? $context['policy'] : 'ask';

    foreach ($dataset['metadata']['warnings'] ?? [] as $warning) {
        $add(['key' => '__source__', 'entity' => 'source', 'action' => 'warning', 'label' => 'Fichier', 'source' => '', 'messages' => [$warning]]);
    }
    if (isset($dataset['metadata']['school_year']) && $year !== null && $dataset['metadata']['school_year'] !== $year['name']
        && substr((string) $year['starts_on'], 0, 4) !== substr((string) $dataset['metadata']['school_year'], 0, 4)) {
        $add(['key' => '__run__', 'entity' => 'source', 'action' => 'conflict', 'label' => 'Année scolaire', 'source' => '',
            'messages' => ["Les fichiers concernent l’année {$dataset['metadata']['school_year']}, mais l’année {$year['name']} a été choisie."]]);
    }
    if (isset($dataset['metadata']['uaj'])) {
        $rne = (string) (one('SELECT rne_uai FROM settings WHERE id=1')['rne_uai'] ?? '');
        if ($rne !== '' && mb_strtoupper($rne) !== mb_strtoupper((string) $dataset['metadata']['uaj'])) {
            $add(['key' => '__source__', 'entity' => 'source', 'action' => 'warning', 'label' => 'Établissement', 'source' => '',
                'messages' => ["L’UAJ des fichiers ({$dataset['metadata']['uaj']}) diffère de celui des réglages ({$rne})."]]);
        }
    }
    foreach ($dataset['metadata']['row_errors'] ?? [] as $error) {
        $key = 'row:' . (int) filter_var($error['source'], FILTER_SANITIZE_NUMBER_INT);
        $decision = $decisions[$key]['identity'] ?? null;
        $add(['key' => $key, 'entity' => 'source', 'action' => $decision === 'skip' ? 'skip' : 'conflict', 'label' => $error['source'], 'source' => $error['source'], 'messages' => [$error['message']]]);
    }

    $students = [];
    foreach (rows('SELECT * FROM students') as $student) {
        $students[(int) $student['id']] = $student;
    }
    $adults = [];
    foreach (rows('SELECT * FROM guardians') as $adult) {
        $adults[(int) $adult['id']] = $adult;
    }
    $identities = ['student' => [], 'guardian' => []];
    foreach (rows('SELECT * FROM data_exchange_identities WHERE connector_code=?', [$connector]) as $identity) {
        $identities[$identity['entity_type']][$identity['external_id']] = (int) $identity['entity_id'];
    }
    $links = [];
    foreach (rows('SELECT * FROM family_guardians') as $link) {
        $links[(int) $link['guardian_id']][(int) $link['family_id']] = $link;
    }
    $classes = $year ? rows('SELECT id,name,level FROM classes WHERE school_year_id=?', [$year['id']]) : [];
    $enrollments = [];
    if ($year) {
        foreach (rows('SELECT e.* FROM enrollments e JOIN classes c ON c.id=e.class_id WHERE c.school_year_id=?', [$year['id']]) as $enrollment) {
            $enrollments[(int) $enrollment['student_id']] = $enrollment;
        }
    }

    $resolvedStudents = exchange_plan_people('student', $dataset['students'], $students, $identities['student'], $decisions, $policy, $add, $plan);
    $resolvedAdults = exchange_plan_people('adult', $dataset['adults'], $adults, $identities['guardian'], $decisions, $policy, $add, $plan);

    foreach ($dataset['students'] as $source) {
        $resolved = $resolvedStudents[$source['key']] ?? null;
        if ($resolved === null || $year === null || empty($source['grade_code'])) {
            continue;
        }
        if (!empty($source['previous_year_exit'])) {
            $add(['key' => $source['key'], 'entity' => 'enrollment', 'action' => 'warning', 'label' => $resolved['label'], 'source' => $source['source'],
                'messages' => ['Élève sorti avant le début de l’année : aucune inscription n’est créée pour ' . $year['name'] . '.']]);
            continue;
        }
        $class = exchange_find_class((string) $source['grade_code'], $classes);
        if ($class === null) {
            $decision = $decisions[$source['key']]['enrollment'] ?? null;
            $add(['key' => $source['key'] . '#enrollment', 'entity' => 'enrollment', 'action' => $decision === 'skip' ? 'skip' : 'conflict', 'label' => $resolved['label'], 'source' => $source['source'],
                'messages' => ["Aucune classe de l’année {$year['name']} ne correspond au niveau « {$source['grade_code']} » (créez-la dans Organisation ou ignorez l’inscription)."]]);
            continue;
        }
        $registry = array_filter([
            'entered_on' => $source['entered_on'] ?? null,
            'left_on' => $source['left_on'] ?? null,
            'previous_school' => $source['previous_school'] ?? null,
            'next_school' => $source['next_school'] ?? null,
        ], fn (?string $value): bool => $value !== null && $value !== '');
        $current = $resolved['id'] !== null ? ($enrollments[$resolved['id']] ?? null) : null;
        if ($current === null) {
            $add(['key' => $source['key'], 'entity' => 'enrollment', 'action' => 'create', 'label' => $resolved['label'], 'source' => $source['source'],
                'messages' => [($class['level'] ?: $class['name']) . ' · ' . $year['name']], 'payload' => ['student_key' => $source['key'], 'class_id' => (int) $class['id']] + $registry]);
            continue;
        }
        $changes = [];
        $messages = [];
        if ((int) $current['class_id'] !== (int) $class['id']) {
            $changes['class_id'] = [(string) $current['class_id'], (string) $class['id']];
            $messages[] = 'Changement de niveau vers ' . ($class['level'] ?: $class['name']) . '.';
        }
        foreach ($registry as $field => $value) {
            if ($current[$field] === null || $current[$field] === '') {
                $changes[$field] = [null, $value];
            } elseif ((string) $current[$field] !== (string) $value) {
                $messages[] = 'Valeur existante conservée pour « ' . $field . ' ».';
            }
        }
        $add(['key' => $source['key'], 'entity' => 'enrollment', 'action' => $changes === [] ? 'unchanged' : 'update', 'label' => $resolved['label'], 'source' => $source['source'],
            'target_id' => (int) $current['id'], 'changes' => $changes, 'messages' => $messages]);
    }

    exchange_plan_families($dataset, $resolvedStudents, $resolvedAdults, $students, $adults, $links, $add);
    if ($connector === 'generic_tabular') {
        exchange_plan_associations($dataset['adults'], $resolvedAdults, $context['reference_date'], $decisions, $add);
    }

    foreach ($plan['operations'] as $index => &$operation) {
        $operation['id'] = $index + 1;
    }
    unset($operation);
    $statistics = [];
    foreach ($plan['operations'] as $operation) {
        $statistics[$operation['entity']][$operation['action']] = ($statistics[$operation['entity']][$operation['action']] ?? 0) + 1;
        $statistics['_total'][$operation['action']] = ($statistics['_total'][$operation['action']] ?? 0) + 1;
    }
    $blocked = ($statistics['_total']['conflict'] ?? 0) > 0 || ($statistics['_total']['resolve'] ?? 0) > 0;

    return [
        'operations' => $plan['operations'],
        'issues' => $plan['issues'],
        'statistics' => $statistics,
        'blocked' => $blocked,
        'fingerprint' => hash('sha256', json_encode_safe($plan['operations'])),
    ];
}

/**
 * Rapproche les élèves ou les adultes et prépare leurs créations/mises à jour.
 *
 * @param list<array<string, mixed>> $sources
 * @param array<int, array<string, mixed>> $existing
 * @param array<string, int> $identities
 * @param array<string, array<string, mixed>> $decisions
 * @param array<string, mixed> $plan Modifié par référence (issues).
 * @return array<string, array{id: ?int, label: string, key: string}> Personnes résolues par clé source.
 */
function exchange_plan_people(string $entity, array $sources, array $existing, array $identities, array $decisions, string $policy, callable $add, array &$plan): array
{
    $fields = $entity === 'student' ? EXCHANGE_STUDENT_FIELDS : EXCHANGE_ADULT_FIELDS;
    $unique = [];
    foreach ($sources as $source) {
        if ($entity === 'student') {
            $source['registration_number'] = $source['ine'] ?? null;
        }
        $key = $source['key'];
        if (!isset($unique[$key])) {
            $unique[$key] = $source;
            continue;
        }
        foreach ($fields as $field) {
            $first = $unique[$key][$field] ?? null;
            $other = $source[$field] ?? null;
            if ($first !== null && $first !== '' && $other !== null && $other !== '' && exchange_comparable($field, $first) !== exchange_comparable($field, $other)) {
                $add(['key' => $key, 'entity' => $entity, 'action' => 'conflict', 'label' => $source['last_name'] . ' ' . $source['first_name'], 'source' => $source['source'],
                    'messages' => ['La même personne apparaît plusieurs fois avec des données contradictoires (' . $field . ').']]);
                $unique[$key]['_conflict'] = true;
                continue 2;
            }
            if (($first === null || $first === '') && $other !== null) {
                $unique[$key][$field] = $other;
            }
        }
    }

    $matches = [];
    $claims = [];
    foreach ($unique as $key => $source) {
        if (!empty($source['_conflict'])) {
            continue;
        }
        $match = $entity === 'student'
            ? exchange_match_student($source, $existing, $identities)
            : exchange_match_adult($source, $existing, $identities);
        $matches[$key] = $match;
        if ($match['category'] === 'certain') {
            $claims[$match['candidates'][0]['id']][] = $key;
        }
    }

    $resolved = [];
    foreach ($unique as $key => $source) {
        if (!empty($source['_conflict'])) {
            continue;
        }
        $label = mb_strtoupper((string) $source['last_name']) . ' ' . $source['first_name'];
        $decision = $decisions[$key] ?? [];
        $match = $matches[$key];
        if (($decision['identity'] ?? null) === 'skip') {
            $add(['key' => $key, 'entity' => $entity, 'action' => 'skip', 'label' => $label, 'source' => $source['source'], 'messages' => ['Ligne ignorée sur décision de l’opérateur.']]);
            continue;
        }
        if ($match['category'] === 'blocked') {
            $add(['key' => $key, 'entity' => $entity, 'action' => 'conflict', 'label' => $label, 'source' => $source['source'], 'messages' => [(string) $match['message']]]);
            continue;
        }
        $targetId = null;
        $manual = false;
        $identityDecision = $decision['identity'] ?? null;
        if ($identityDecision !== null && $identityDecision !== 'new' && ctype_digit((string) $identityDecision)) {
            $candidate = array_values(array_filter($match['candidates'], fn (array $item): bool => $item['id'] === (int) $identityDecision))[0] ?? null;
            if ($candidate !== null && ($decision['snapshot'] ?? $candidate['snapshot']) === $candidate['snapshot']) {
                $targetId = (int) $identityDecision;
                $manual = true;
            }
        }
        $collision = $match['category'] === 'certain' && count($claims[$match['candidates'][0]['id']] ?? []) > 1;
        if ($targetId === null && $identityDecision !== 'new') {
            if ($match['category'] === 'certain' && !$collision) {
                $targetId = $match['candidates'][0]['id'];
            } elseif ($match['category'] !== 'none') {
                $plan['issues'][$key] = [
                    'type' => 'identity',
                    'entity' => $entity,
                    'label' => $label,
                    'source_values' => array_filter(array_intersect_key($source, array_flip($fields)), fn (mixed $value): bool => $value !== null && $value !== ''),
                    'candidates' => $match['candidates'],
                    'message' => $collision
                        ? 'Plusieurs lignes du fichier correspondent à la même fiche existante : choisissez laquelle lui correspond.'
                        : 'Plusieurs rapprochements sont possibles : choisissez une fiche existante ou créez une nouvelle fiche.',
                ];
                $add(['key' => $key, 'entity' => $entity, 'action' => 'resolve', 'label' => $label, 'source' => $source['source'], 'messages' => [$plan['issues'][$key]['message']]]);
                continue;
            }
        }
        $values = array_intersect_key($source, array_flip($fields));
        if ($targetId === null) {
            $values = array_filter($values, fn (mixed $value): bool => $value !== null && $value !== '');
            $add(['key' => $key, 'entity' => $entity, 'action' => 'create', 'label' => $label, 'source' => $source['source'],
                'payload' => ['values' => $values, 'external_id' => $source['external_id'] ?? null]]);
            $resolved[$key] = ['id' => null, 'label' => $label, 'key' => $key];
            continue;
        }
        $record = $existing[$targetId];
        $protected = $entity === 'adult' && in_array($record['title'], ['Abbé', 'Monseigneur'], true) ? ['title'] : [];
        $comparison = exchange_compare($record, $values, $fields, (array) ($decision['fields'] ?? []), $policy, $protected);
        if ($comparison['pending'] !== []) {
            $plan['issues'][$key] = [
                'type' => 'fields',
                'entity' => $entity,
                'label' => $label,
                'target_id' => $targetId,
                'target_label' => mb_strtoupper((string) $record['last_name']) . ' ' . $record['first_name'],
                'fields' => $comparison['pending'],
                'identity' => $manual ? (string) $targetId : null,
                'snapshot' => exchange_record_snapshot($record, $fields),
                'message' => 'Des valeurs diffèrent de la fiche existante : choisissez les valeurs à conserver.',
            ];
            $add(['key' => $key, 'entity' => $entity, 'action' => 'resolve', 'label' => $label, 'source' => $source['source'], 'target_id' => $targetId, 'messages' => [$plan['issues'][$key]['message']]]);
            continue;
        }
        $messages = $comparison['kept'] > 0 ? [$comparison['kept'] . ' valeur(s) existante(s) conservée(s).'] : [];
        if ($manual) {
            $messages[] = 'Rapprochement choisi par l’opérateur.';
        }
        $add(['key' => $key, 'entity' => $entity, 'action' => $comparison['changes'] === [] ? 'unchanged' : 'update', 'label' => $label, 'source' => $source['source'],
            'target_id' => $targetId, 'changes' => $comparison['changes'], 'messages' => $messages, 'payload' => ['external_id' => $source['external_id'] ?? null]]);
        $resolved[$key] = ['id' => $targetId, 'label' => $label, 'key' => $key];
    }

    return $resolved;
}

/**
 * Rattachements familiaux : familles existantes réutilisées, nouvelles familles
 * constituées à partir des responsables communs.
 *
 * @param array<string, mixed> $dataset
 * @param array<string, array{id: ?int, label: string, key: string}> $resolvedStudents
 * @param array<string, array{id: ?int, label: string, key: string}> $resolvedAdults
 * @param array<int, array<string, mixed>> $students
 * @param array<int, array<string, mixed>> $adults
 * @param array<int, array<int, array<string, mixed>>> $links
 */
function exchange_plan_families(array $dataset, array $resolvedStudents, array $resolvedAdults, array $students, array $adults, array $links, callable $add): void
{
    $linksByStudent = [];
    foreach ($dataset['links'] as $link) {
        $linksByStudent[$link['student_key']][$link['adult_key']] = $link;
    }
    $sourceAdults = [];
    foreach ($dataset['adults'] as $adult) {
        $sourceAdults[$adult['key']] = $adult;
    }
    $newFamilies = [];
    $plannedFamilyByAdult = [];
    $plannedLinks = [];
    foreach ($dataset['students'] as $source) {
        $student = $resolvedStudents[$source['key']] ?? null;
        $studentLinks = $linksByStudent[$source['key']] ?? [];
        if ($student === null || $studentLinks === []) {
            if ($student !== null && $dataset['metadata']['connector'] !== 'generic_tabular' && ($student['id'] === null || empty($students[$student['id']]['family_id']))) {
                $add(['key' => $source['key'], 'entity' => 'family', 'action' => 'warning', 'label' => $student['label'], 'source' => $source['source'], 'messages' => ['Aucun responsable lié dans le fichier : l’élève reste sans famille.']]);
            }
            continue;
        }
        $pending = array_filter(array_keys($studentLinks), fn (string $adultKey): bool => !isset($resolvedAdults[$adultKey]));
        if ($pending !== []) {
            $add(['key' => $source['key'], 'entity' => 'family', 'action' => 'warning', 'label' => $student['label'], 'source' => $source['source'], 'messages' => ['Rattachement familial partiel : un responsable est ignoré ou en attente de résolution.']]);
        }
        $familyId = $student['id'] !== null ? ((int) ($students[$student['id']]['family_id'] ?? 0) ?: null) : null;
        if ($familyId === null) {
            $counts = [];
            foreach (array_keys($studentLinks) as $adultKey) {
                $adultId = $resolvedAdults[$adultKey]['id'] ?? null;
                foreach (array_keys($adultId !== null ? ($links[$adultId] ?? []) : []) as $candidateFamily) {
                    $counts[$candidateFamily] = ($counts[$candidateFamily] ?? 0) + 1;
                }
            }
            arsort($counts);
            $familyId = $counts === [] ? null : (int) array_key_first($counts);
        }
        $familyKey = null;
        if ($familyId === null) {
            $plannedCounts = [];
            foreach (array_keys($studentLinks) as $adultKey) {
                if (isset($plannedFamilyByAdult[$adultKey])) {
                    $plannedCounts[$plannedFamilyByAdult[$adultKey]] = ($plannedCounts[$plannedFamilyByAdult[$adultKey]] ?? 0) + 1;
                }
            }
            arsort($plannedCounts);
            $familyKey = $plannedCounts === [] ? null : (string) array_key_first($plannedCounts);
        }
        if ($familyId === null && $familyKey === null) {
            $signature = implode('|', array_keys(array_filter($studentLinks, fn (array $link): bool => isset($resolvedAdults[$link['adult_key']]))));
            $signature = $signature === '' ? 'student:' . $source['key'] : $signature;
            $familyKey = 'family:' . $signature;
            if (!isset($newFamilies[$familyKey])) {
                $address = [];
                foreach (array_keys($studentLinks) as $adultKey) {
                    $adult = $sourceAdults[$adultKey] ?? [];
                    if (!empty($adult['address_line1'])) {
                        $address = array_intersect_key($adult, array_flip(['address_line1', 'address_line2', 'postal_code', 'city']));
                        break;
                    }
                }
                $newFamilies[$familyKey] = true;
                $add(['key' => $familyKey, 'entity' => 'family', 'action' => 'create', 'label' => 'Famille ' . mb_strtoupper((string) $source['last_name']), 'source' => $source['source'],
                    'payload' => ['values' => ['family_label' => 'Famille ' . mb_strtoupper((string) $source['last_name'])] + $address]]);
            }
        }
        if ($familyKey !== null) {
            foreach (array_keys($studentLinks) as $adultKey) {
                $plannedFamilyByAdult[$adultKey] ??= $familyKey;
            }
        }
        $familyLabel = $familyKey === null ? 'famille existante n°' . $familyId : 'nouvelle famille';
        $currentFamily = $student['id'] !== null ? ((int) ($students[$student['id']]['family_id'] ?? 0) ?: null) : null;
        if ($currentFamily === null) {
            $add(['key' => $source['key'], 'entity' => 'family', 'action' => 'update', 'label' => $student['label'], 'source' => $source['source'],
                'messages' => ['Rattachement à la ' . $familyLabel . '.'], 'payload' => ['student_key' => $source['key'], 'family_id' => $familyId, 'family_key' => $familyKey]]);
        }
        foreach ($studentLinks as $adultKey => $link) {
            $adult = $resolvedAdults[$adultKey] ?? null;
            if ($adult === null) {
                continue;
            }
            $existingLink = $adult['id'] !== null && $familyId !== null ? ($links[$adult['id']][$familyId] ?? null) : null;
            $payload = ['family_id' => $familyId, 'family_key' => $familyKey, 'adult_key' => $adultKey, 'relationship' => $link['relationship'], 'legal' => $link['legal'] ? 1 : 0];
            $linkKey = 'link:' . ($familyKey ?? $familyId) . '|' . $adultKey;
            if (isset($plannedLinks[$linkKey])) {
                continue;
            }
            $plannedLinks[$linkKey] = true;
            if ($existingLink === null) {
                $add(['key' => $linkKey, 'entity' => 'link', 'action' => 'create', 'label' => $adult['label'], 'source' => $link['source'],
                    'messages' => [$link['relationship'] . ($link['legal'] ? ' · représentant légal' : '') . ' de ' . $student['label']], 'payload' => $payload]);
                continue;
            }
            $changes = [];
            if ($link['legal'] && !$existingLink['legal_guardian']) {
                $changes['legal_guardian'] = ['0', '1'];
            }
            if (in_array($existingLink['relationship_label'], ['Parent', 'Responsable', ''], true) && !in_array($link['relationship'], ['Parent', 'Responsable'], true)) {
                $changes['relationship_label'] = [$existingLink['relationship_label'], $link['relationship']];
            }
            $add(['key' => $linkKey, 'entity' => 'link', 'action' => $changes === [] ? 'unchanged' : 'update', 'label' => $adult['label'], 'source' => $link['source'],
                'target_id' => (int) $existingLink['id'], 'changes' => $changes]);
        }
    }
}

/**
 * Rôles et mandats d'un import tabulaire (adultes uniquement).
 *
 * @param list<array<string, mixed>> $sources
 * @param array<string, array{id: ?int, label: string, key: string}> $resolved
 * @param array<string, array<string, mixed>> $decisions
 */
function exchange_plan_associations(array $sources, array $resolved, string $referenceDate, array $decisions, callable $add): void
{
    $roles = association_roles(true);
    $positions = association_positions(true);
    foreach ($sources as $source) {
        $adult = $resolved[$source['key']] ?? null;
        if ($adult === null) {
            continue;
        }
        $start = $source['assignment_start'] ?? null ?: $referenceDate;
        $end = $source['assignment_end'] ?? null;
        $plannedRoles = [];
        foreach ($source['roles'] ?? [] as $code) {
            $role = $roles[$code] ?? null;
            if ($role === null) {
                continue;
            }
            $plannedRoles[$code] = ['start' => $start, 'end' => $end];
            $key = $source['key'] . '#role:' . $code;
            $payload = ['adult_key' => $source['key'], 'association_role_id' => (int) $role['id'], 'starts_on' => $start, 'ends_on' => $end];
            if ($adult['id'] !== null) {
                $existing = association_role_periods([$adult['id']])[$adult['id']][$code] ?? [];
                $overlap = array_filter($existing, fn (array $period): bool => association_periods_overlap($start, $end, $period['start'], $period['end']));
                if ($overlap !== []) {
                    $add(['key' => $key, 'entity' => 'role', 'action' => 'unchanged', 'label' => $adult['label'] . ' — ' . $role['name'], 'source' => $source['source'], 'messages' => ['Rôle déjà attribué sur cette période.']]);
                    continue;
                }
                $errors = validate_role_assignment(['guardian_id' => $adult['id'], 'association_role_id' => (int) $role['id'], 'starts_on' => $start, 'ends_on' => $end]);
                if ($errors !== []) {
                    $add(['key' => $key, 'entity' => 'role', 'action' => ($decisions[$key]['identity'] ?? null) === 'skip' ? 'skip' : 'conflict', 'label' => $adult['label'] . ' — ' . $role['name'], 'source' => $source['source'], 'messages' => array_values($errors)]);
                    continue;
                }
            }
            $add(['key' => $key, 'entity' => 'role', 'action' => 'create', 'label' => $adult['label'] . ' — ' . $role['name'], 'source' => $source['source'],
                'messages' => [association_period_label($start, $end)], 'payload' => $payload]);
        }
        $positionName = $source['position'] ?? null;
        if ($positionName === null || $positionName === '') {
            continue;
        }
        $key = $source['key'] . '#position';
        $position = array_values(array_filter($positions, fn (array $item): bool => in_array(text_comparison($positionName), [text_comparison($item['code']), text_comparison($item['name'])], true)))[0] ?? null;
        $skip = ($decisions[$key]['identity'] ?? null) === 'skip';
        if ($position === null) {
            $add(['key' => $key, 'entity' => 'position', 'action' => $skip ? 'skip' : 'conflict', 'label' => $adult['label'], 'source' => $source['source'], 'messages' => ["Fonction inconnue « {$positionName} » : aucun référentiel n’est créé automatiquement."]]);
            continue;
        }
        $label = $adult['label'] . ' — ' . $position['name'];
        $payload = ['adult_key' => $source['key'], 'association_position_id' => (int) $position['id'], 'starts_on' => $start, 'ends_on' => $end];
        $required = $position['required_role_code'];
        $coveredByRow = $required !== null && isset($plannedRoles[$required])
            && intervals_first_gap([['start' => $plannedRoles[$required]['start'], 'end' => $plannedRoles[$required]['end']]], $start, $end) === null;
        if ($adult['id'] !== null) {
            $current = rows('SELECT * FROM association_position_assignments WHERE guardian_id=? AND association_position_id=?', [$adult['id'], $position['id']]);
            if (array_filter($current, fn (array $item): bool => association_periods_overlap($start, $end, $item['starts_on'], $item['ends_on'])) !== []) {
                $add(['key' => $key, 'entity' => 'position', 'action' => 'unchanged', 'label' => $label, 'source' => $source['source'], 'messages' => ['Mandat déjà attribué sur cette période.']]);
                continue;
            }
            $errors = validate_position_assignment(['guardian_id' => $adult['id'], 'association_position_id' => (int) $position['id'], 'starts_on' => $start, 'ends_on' => $end]);
            if ($coveredByRow && isset($errors['starts_on']) && str_contains($errors['starts_on'], 'doit couvrir')) {
                unset($errors['starts_on']);
            }
            if ($errors !== []) {
                $add(['key' => $key, 'entity' => 'position', 'action' => $skip ? 'skip' : 'conflict', 'label' => $label, 'source' => $source['source'], 'messages' => array_values($errors)]);
                continue;
            }
        } elseif ($required !== null && !$coveredByRow) {
            $add(['key' => $key, 'entity' => 'position', 'action' => $skip ? 'skip' : 'conflict', 'label' => $label, 'source' => $source['source'],
                'messages' => ["Nouvelle personne : le rôle « {$position['required_role_name']} » doit être fourni sur la même ligne et couvrir le mandat."]]);
            continue;
        }
        $add(['key' => $key, 'entity' => 'position', 'action' => 'create', 'label' => $label, 'source' => $source['source'],
            'messages' => [association_period_label($start, $end)], 'payload' => $payload]);
    }
}

/**
 * Applique un plan en une transaction. Lève une exception (et annule tout) en cas d'erreur.
 *
 * @param array<string, mixed> $plan
 * @return array<string, int> Bilan par type d'opération.
 */
function exchange_apply_plan(array $plan, string $connector): array
{
    if ($plan['blocked']) {
        throw new InvalidArgumentException('Le plan contient des conflits ou des résolutions en attente.');
    }

    return transaction(function () use ($plan, $connector): array {
        $ids = ['student' => [], 'adult' => [], 'family' => []];
        $summary = [];
        $order = ['student', 'adult', 'family', 'link', 'enrollment', 'role', 'position'];
        $operations = $plan['operations'];
        usort($operations, function (array $a, array $b) use ($order): int {
            $rank = fn (array $operation): int => (int) (array_search($operation['entity'], $order, true) ?: 0) * 10
                + ($operation['entity'] === 'family' && $operation['action'] === 'create' ? 0 : 1);

            return [$rank($a), $a['id']] <=> [$rank($b), $b['id']];
        });
        foreach ($operations as $operation) {
            if (in_array($operation['action'], ['unchanged', 'warning', 'skip'], true)) {
                if (in_array($operation['entity'], ['student', 'adult'], true) && $operation['target_id'] !== null) {
                    $ids[$operation['entity']][$operation['key']] = $operation['target_id'];
                    exchange_remember_identity($connector, $operation, $operation['target_id']);
                }
                continue;
            }
            $summary[$operation['entity'] . '.' . $operation['action']] = ($summary[$operation['entity'] . '.' . $operation['action']] ?? 0) + 1;
            exchange_apply_operation($operation, $ids, $connector);
        }

        return $summary;
    });
}

/**
 * @param array<string, mixed> $operation
 * @param array<string, array<string, int>> $ids Modifié par référence.
 */
function exchange_apply_operation(array $operation, array &$ids, string $connector): void
{
    $payload = $operation['payload'];
    $resolveFamily = fn (): int => (int) ($payload['family_id'] ?? $ids['family'][$payload['family_key']] ?? 0);
    switch ($operation['entity'] . '.' . $operation['action']) {
        case 'student.create':
            $values = $payload['values'];
            $values['last_name'] = mb_strtoupper((string) $values['last_name']);
            $id = insert_row('students', $values + ['active' => 1]);
            $ids['student'][$operation['key']] = $id;
            exchange_remember_identity($connector, $operation, $id);
            audit('import_create', 'student', $id, null, $values);
            break;
        case 'adult.create':
            $values = adult_normalize($payload['values']);
            $id = insert_row('guardians', array_filter($values, fn (?string $value): bool => $value !== null) + ['active' => 1]);
            $ids['adult'][$operation['key']] = $id;
            exchange_remember_identity($connector, $operation, $id);
            audit('import_create', 'guardian', $id, null, $values);
            break;
        case 'student.update':
        case 'adult.update':
            $table = $operation['entity'] === 'student' ? 'students' : 'guardians';
            $values = array_map(fn (array $change): string => $change[1], $operation['changes']);
            if ($operation['entity'] === 'adult') {
                $values = array_intersect_key(adult_normalize($values + adult_find((int) $operation['target_id'])), $values);
            }
            $before = one("SELECT * FROM {$table} WHERE id=?", [$operation['target_id']]);
            update_row($table, (int) $operation['target_id'], $values);
            $ids[$operation['entity']][$operation['key']] = (int) $operation['target_id'];
            exchange_remember_identity($connector, $operation, (int) $operation['target_id']);
            audit('import_update', $operation['entity'] === 'student' ? 'student' : 'guardian', (int) $operation['target_id'], $before, $values);
            break;
        case 'family.create':
            $id = insert_row('families', $payload['values']);
            $ids['family'][$operation['key']] = $id;
            audit('import_create', 'family', $id, null, $payload['values']);
            break;
        case 'family.update':
            $studentId = $ids['student'][$payload['student_key']] ?? null;
            if ($studentId !== null) {
                update_row('students', $studentId, ['family_id' => $resolveFamily()]);
            }
            break;
        case 'link.create':
            $guardianId = $ids['adult'][$payload['adult_key']] ?? null;
            $familyId = $resolveFamily();
            if ($guardianId !== null && $familyId > 0 && !one('SELECT id FROM family_guardians WHERE family_id=? AND guardian_id=?', [$familyId, $guardianId])) {
                $order = (int) (one('SELECT COUNT(*) total FROM family_guardians WHERE family_id=?', [$familyId])['total'] ?? 0) + 1;
                insert_row('family_guardians', [
                    'family_id' => $familyId,
                    'guardian_id' => $guardianId,
                    'relationship_label' => $payload['relationship'],
                    'legal_guardian' => $payload['legal'],
                    'receives_bulletin' => $payload['legal'],
                    'display_order' => $order,
                ]);
            }
            break;
        case 'link.update':
            update_row('family_guardians', (int) $operation['target_id'], array_map(fn (array $change): string => $change[1], $operation['changes']));
            break;
        case 'enrollment.create':
            $studentId = $ids['student'][$payload['student_key']] ?? null;
            if ($studentId !== null) {
                insert_row('enrollments', ['student_id' => $studentId] + array_diff_key($payload, ['student_key' => 1]));
            }
            break;
        case 'enrollment.update':
            update_row('enrollments', (int) $operation['target_id'], array_map(fn (array $change): string => $change[1], $operation['changes']));
            break;
        case 'role.create':
            association_save_role_assignment(null, [
                'guardian_id' => $ids['adult'][$payload['adult_key']],
                'association_role_id' => $payload['association_role_id'],
                'starts_on' => $payload['starts_on'],
                'ends_on' => $payload['ends_on'],
                'decision_reference' => 'Import',
                'notes' => null,
                'source' => 'import',
            ]);
            break;
        case 'position.create':
            association_save_position_assignment(null, [
                'guardian_id' => $ids['adult'][$payload['adult_key']],
                'association_position_id' => $payload['association_position_id'],
                'starts_on' => $payload['starts_on'],
                'ends_on' => $payload['ends_on'],
                'decision_reference' => 'Import',
            ]);
            break;
    }
}

/**
 * Mémorise l'identifiant du logiciel source pour les prochains imports.
 *
 * @param array<string, mixed> $operation
 */
function exchange_remember_identity(string $connector, array $operation, int $entityId): void
{
    $externalId = $operation['payload']['external_id'] ?? null;
    if ($externalId === null || $externalId === '') {
        return;
    }
    $type = $operation['entity'] === 'student' ? 'student' : 'guardian';
    if (!one('SELECT id FROM data_exchange_identities WHERE connector_code=? AND entity_type=? AND external_id=?', [$connector, $type, $externalId])) {
        insert_row('data_exchange_identities', ['connector_code' => $connector, 'entity_type' => $type, 'external_id' => (string) $externalId, 'entity_id' => $entityId]);
    }
}
