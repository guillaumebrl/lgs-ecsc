<?php

declare(strict_types=1);

/**
 * Règles métier de l'association : calculs purs, statuts datés et validations.
 *
 * Toutes les dates sont des chaînes ISO (AAAA-MM-JJ) ; les fins sont inclusives
 * et une fin nulle signifie « sans terme ». Les statuts ne sont jamais stockés :
 * ils sont recalculés à la date de référence demandée.
 *
 * Statuts :
 * - Représentant légal : responsable légal (family_guardians) d'une famille dont
 *   un élève actif est inscrit à la date (année scolaire, dates d'entrée/sortie
 *   et dates du lien familial comprises).
 * - Rôles manuels : attributions datées (enseignant, intervenant, membre actif…).
 * - Membre de droit / du bureau / du CA : mandat actif dont le prérequis est couvert.
 * - Adhérent : au moins un rôle effectif dont grants_membership = 1.
 */

/**
 * @return array<string, array<string, mixed>> Rôles indexés par code.
 */
function association_roles(bool $activeOnly = false): array
{
    $roles = [];
    $sql = 'SELECT * FROM association_roles' . ($activeOnly ? ' WHERE active=1' : '') . ' ORDER BY sort_order,name';
    foreach (rows($sql) as $role) {
        $roles[$role['code']] = $role;
    }

    return $roles;
}

/**
 * Rôles attribuables manuellement.
 *
 * @return array<string, array<string, mixed>>
 */
function association_manual_roles(): array
{
    return array_filter(
        association_roles(true),
        fn (array $role): bool => in_array($role['assignment_mode'], ['manual', 'both'], true)
    );
}

/**
 * @return array<int, array<string, mixed>> Fonctions indexées par identifiant.
 */
function association_positions(bool $activeOnly = false): array
{
    $positions = [];
    $sql = 'SELECT p.*,r.code required_role_code,r.name required_role_name
            FROM association_positions p LEFT JOIN association_roles r ON r.id=p.required_role_id'
        . ($activeOnly ? ' WHERE p.active=1' : '') . ' ORDER BY p.sort_order,p.name';
    foreach (rows($sql) as $position) {
        $positions[(int) $position['id']] = $position;
    }

    return $positions;
}

/**
 * Effets d'une fonction, sous forme de libellés.
 *
 * @param array<string, mixed> $position
 * @return list<string>
 */
function association_position_effects(array $position): array
{
    return array_values(array_filter([
        $position['grants_executive_board_member'] ? 'Membre du bureau' : null,
        $position['grants_board_member'] ? 'Membre du CA' : null,
        $position['grants_statutory_member'] ? 'Membre de droit' : null,
    ]));
}

function association_period_active(string $start, ?string $end, string $date): bool
{
    return $start <= $date && ($end === null || $end >= $date);
}

/**
 * RM-PER-04 : [A, B] et [C, D] se chevauchent si (B nul ou B ≥ C) et (D nul ou D ≥ A).
 */
function association_periods_overlap(string $startA, ?string $endA, string $startB, ?string $endB): bool
{
    return ($endA === null || $endA >= $startB) && ($endB === null || $endB >= $startA);
}

/**
 * État lisible d'une période à une date.
 */
function association_period_state(string $start, ?string $end, string $date): string
{
    if ($start > $date) {
        return 'À venir';
    }

    return $end !== null && $end < $date ? 'Terminé' : 'En cours';
}

function association_period_label(string $start, ?string $end): string
{
    return 'du ' . fr_date($start) . ($end !== null ? ' au ' . fr_date($end) : ', sans date de fin');
}

/**
 * @param list<array{start: ?string, end: ?string}> $intervals
 */
function intervals_cover_date(array $intervals, string $date): bool
{
    foreach ($intervals as $interval) {
        if (($interval['start'] === null || $interval['start'] <= $date) && ($interval['end'] === null || $interval['end'] >= $date)) {
            return true;
        }
    }

    return false;
}

/**
 * Premier jour de [start, end] non couvert par les périodes, ou null si tout est couvert.
 *
 * La couverture ne peut changer qu'au début d'une période ou au lendemain de
 * sa fin : seules ces dates sont contrôlées. Une fin nulle est sans terme.
 *
 * @param list<array{start: ?string, end: ?string}> $intervals
 */
function intervals_first_gap(array $intervals, string $start, ?string $end): ?string
{
    $boundaries = [$start];
    foreach ($intervals as $interval) {
        if ($interval['start'] !== null) {
            $boundaries[] = $interval['start'];
        }
        if ($interval['end'] !== null) {
            $boundaries[] = add_days($interval['end'], 1);
        }
    }
    $boundaries = array_unique($boundaries);
    sort($boundaries);
    foreach ($boundaries as $date) {
        if ($date < $start || ($end !== null && $date > $end)) {
            continue;
        }
        if (!intervals_cover_date($intervals, $date)) {
            return $date;
        }
    }

    return null;
}

/**
 * Clause de verrouillage de ligne (ignorée par SQLite lors des tests).
 */
function sql_lock_clause(): string
{
    return db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
}

/**
 * @param list<int> $ids
 */
function sql_placeholders(array $ids): string
{
    return implode(',', array_fill(0, max(1, count($ids)), '?'));
}

/**
 * Périodes de représentation légale de chaque adulte, avec leur justification.
 *
 * @param list<int> $guardianIds
 * @return array<int, list<array{start: string, end: string, source: string}>>
 */
function association_legal_representative_periods(array $guardianIds): array
{
    $result = array_fill_keys($guardianIds, []);
    if ($guardianIds === []) {
        return $result;
    }
    $sql = 'SELECT fg.guardian_id,fg.starts_on link_start,fg.ends_on link_end,f.family_label,
                   s.first_name,s.last_name,y.name year_name,y.starts_on,y.ends_on,e.entered_on,e.left_on
            FROM family_guardians fg
            JOIN families f ON f.id=fg.family_id
            JOIN students s ON s.family_id=fg.family_id AND s.active=1
            JOIN enrollments e ON e.student_id=s.id
            JOIN classes c ON c.id=e.class_id
            JOIN school_years y ON y.id=c.school_year_id
            WHERE fg.legal_guardian=1 AND fg.guardian_id IN (' . sql_placeholders($guardianIds) . ')';
    foreach (rows($sql, $guardianIds) as $row) {
        $start = max(array_filter([(string) $row['starts_on'], $row['entered_on'], $row['link_start']]));
        $end = min(array_filter([(string) $row['ends_on'], $row['left_on'], $row['link_end']]));
        if ($start <= $end) {
            $result[(int) $row['guardian_id']][] = [
                'start' => $start,
                'end' => $end,
                'source' => sprintf(
                    'via « %s » et l’inscription de %s %s (%s)',
                    $row['family_label'],
                    $row['first_name'],
                    $row['last_name'],
                    $row['year_name']
                ),
            ];
        }
    }

    return $result;
}

/**
 * Attributions de rôles manuels par adulte puis par code de rôle.
 *
 * @param list<int> $guardianIds
 * @return array<int, array<string, list<array{id: int, start: string, end: ?string, name: string}>>>
 */
function association_role_periods(array $guardianIds): array
{
    $result = array_fill_keys($guardianIds, []);
    if ($guardianIds === []) {
        return $result;
    }
    $sql = 'SELECT a.id,a.guardian_id,a.starts_on,a.ends_on,r.code,r.name
            FROM association_role_assignments a JOIN association_roles r ON r.id=a.association_role_id
            WHERE a.guardian_id IN (' . sql_placeholders($guardianIds) . ')';
    foreach (rows($sql, $guardianIds) as $row) {
        $result[(int) $row['guardian_id']][$row['code']][] = [
            'id' => (int) $row['id'],
            'start' => (string) $row['starts_on'],
            'end' => $row['ends_on'],
            'name' => $row['name'],
        ];
    }

    return $result;
}

/**
 * Périodes pendant lesquelles un adulte possède un rôle (dérivé ou manuel).
 *
 * @param list<array{id: int, start: string, end: ?string}>|null $manualOverride Périodes manuelles simulées.
 * @return list<array{start: ?string, end: ?string}>
 */
function association_requirement_periods(int $guardianId, string $roleCode, ?array $manualOverride = null): array
{
    $periods = $manualOverride ?? (association_role_periods([$guardianId])[$guardianId][$roleCode] ?? []);
    if ($roleCode === 'legal_representative') {
        $periods = array_merge($periods, association_legal_representative_periods([$guardianId])[$guardianId] ?? []);
    }

    return array_map(fn (array $period): array => ['start' => $period['start'], 'end' => $period['end']], $periods);
}

/**
 * Statuts associatifs de plusieurs adultes à une date, avec leurs justifications.
 *
 * @param list<int> $guardianIds
 * @return array<int, array<string, list<string>>> Adulte => code de statut => sources.
 */
function association_statuses(array $guardianIds, string $date): array
{
    $guardianIds = array_values(array_unique(array_map('intval', $guardianIds)));
    $roles = association_roles();
    $legal = association_legal_representative_periods($guardianIds);
    $manual = association_role_periods($guardianIds);
    $mandates = [];
    if ($guardianIds !== []) {
        $sql = 'SELECT a.guardian_id,a.starts_on,a.ends_on,p.name,p.grants_statutory_member,
                       p.grants_executive_board_member,p.grants_board_member,r.code required_role_code
                FROM association_position_assignments a
                JOIN association_positions p ON p.id=a.association_position_id
                LEFT JOIN association_roles r ON r.id=p.required_role_id
                WHERE a.guardian_id IN (' . sql_placeholders($guardianIds) . ')
                  AND a.starts_on<=? AND (a.ends_on IS NULL OR a.ends_on>=?)
                ORDER BY p.sort_order';
        foreach (rows($sql, [...$guardianIds, $date, $date]) as $row) {
            $mandates[(int) $row['guardian_id']][] = $row;
        }
    }
    $result = [];
    foreach ($guardianIds as $guardianId) {
        $statuses = [];
        foreach ($legal[$guardianId] ?? [] as $period) {
            if ($period['start'] <= $date && $period['end'] >= $date) {
                $statuses['legal_representative'][] = $period['source'];
            }
        }
        foreach ($manual[$guardianId] ?? [] as $code => $periods) {
            foreach ($periods as $period) {
                if (association_period_active($period['start'], $period['end'], $date)) {
                    $statuses[$code][] = 'via le rôle « ' . $period['name'] . ' », ' . association_period_label($period['start'], $period['end']);
                }
            }
        }
        foreach ($mandates[$guardianId] ?? [] as $mandate) {
            $required = $mandate['required_role_code'];
            if ($required !== null && !isset($statuses[$required])) {
                continue;
            }
            $source = 'via le mandat « ' . $mandate['name'] . ' », ' . association_period_label($mandate['starts_on'], $mandate['ends_on']);
            foreach (['statutory_member', 'executive_board_member', 'board_member'] as $grant) {
                if ($mandate['grants_' . $grant]) {
                    $statuses[$grant][] = $source;
                }
            }
        }
        foreach (array_keys($statuses) as $code) {
            if (!empty($roles[$code]['grants_membership'])) {
                $statuses['member'][] = 'via « ' . $roles[$code]['name'] . ' »';
            }
        }
        $result[$guardianId] = association_sort_statuses($statuses, $roles);
    }

    return $result;
}

/**
 * Trie les statuts : Adhérent en premier, puis l'ordre du référentiel.
 *
 * @param array<string, list<string>> $statuses
 * @param array<string, array<string, mixed>> $roles
 * @return array<string, list<string>>
 */
function association_sort_statuses(array $statuses, array $roles): array
{
    uksort($statuses, function (string $left, string $right) use ($roles): int {
        $rank = fn (string $code): int => $code === 'member' ? -1 : (int) ($roles[$code]['sort_order'] ?? 999);

        return $rank($left) <=> $rank($right);
    });

    return array_map(fn (array $sources): array => array_values(array_unique($sources)), $statuses);
}

/**
 * Libellés des statuts calculables.
 *
 * @return array<string, string>
 */
function association_status_labels(): array
{
    $labels = ['member' => 'Adhérent'];
    foreach (association_roles() as $code => $role) {
        $labels[$code] = $role['name'];
    }

    return $labels;
}

/**
 * Contrôle les dates d'une attribution.
 *
 * @return array{0: ?string, 1: ?string, 2: array<string, string>}
 */
function association_check_dates(?string $start, ?string $end): array
{
    $errors = [];
    if ($start === null || !is_iso_date($start)) {
        $errors['starts_on'] = 'La date de début est obligatoire.';
    }
    if ($end !== null && !is_iso_date($end)) {
        $errors['ends_on'] = 'La date de fin est invalide.';
    } elseif ($end !== null && $start !== null && $end < $start) {
        $errors['ends_on'] = 'La date de fin doit être postérieure ou égale au début.';
    }

    return [$start, $end, $errors];
}

/**
 * Message d'erreur de prérequis non couvert, ou null.
 *
 * @param array<string, mixed> $position
 * @param list<array{id: int, start: string, end: ?string}>|null $manualOverride
 */
function association_prerequisite_error(int $guardianId, array $position, string $start, ?string $end, ?array $manualOverride = null): ?string
{
    $roleCode = $position['required_role_code'] ?? null;
    if ($roleCode === null) {
        return null;
    }
    $gap = intervals_first_gap(association_requirement_periods($guardianId, $roleCode, $manualOverride), $start, $end);

    return $gap === null ? null : sprintf(
        'Le rôle « %s » doit couvrir toute la période du mandat « %s » (non couvert le %s).',
        $position['required_role_name'],
        $position['name'],
        fr_date($gap)
    );
}

/**
 * Message d'erreur de civilité exigée, ou null (RM-MAN-07 : seuls les mandats en cours ou à venir).
 *
 * @param array<string, mixed> $position
 */
function association_title_error(array $position, ?string $end, string $title): ?string
{
    $required = $position['required_title'] ?? null;
    if ($required === null || $required === '' || ($end !== null && $end < today())) {
        return null;
    }

    return mb_strtolower(trim($title)) === mb_strtolower(trim((string) $required)) ? null : sprintf(
        'La civilité doit être « %s » pour exercer la fonction « %s ».',
        $required,
        $position['name']
    );
}

/**
 * Mandats d'un adulte dépendant d'un rôle, rendus invalides par de nouvelles périodes de ce rôle.
 *
 * @param list<array{id: int, start: string, end: ?string}> $roleOverride
 * @return list<string>
 */
function association_dependent_mandate_errors(int $guardianId, string $roleCode, array $roleOverride): array
{
    $errors = [];
    $positions = association_positions();
    foreach (rows('SELECT * FROM association_position_assignments WHERE guardian_id=?', [$guardianId]) as $mandate) {
        $position = $positions[(int) $mandate['association_position_id']];
        if (($position['required_role_code'] ?? null) !== $roleCode) {
            continue;
        }
        $error = association_prerequisite_error($guardianId, $position, $mandate['starts_on'], $mandate['ends_on'], $roleOverride);
        if ($error !== null) {
            $errors[] = 'Mandat impacté « ' . $position['name'] . ' » ' . association_period_label($mandate['starts_on'], $mandate['ends_on']) . ' : ' . $error;
        }
    }

    return $errors;
}

/**
 * Erreurs d'une attribution de rôle manuel (tableau vide si valide).
 *
 * @param array{guardian_id: int, association_role_id: int, starts_on: ?string, ends_on: ?string} $data
 * @return array<string, string>
 */
function validate_role_assignment(array $data, ?int $assignmentId = null): array
{
    [$start, $end, $errors] = association_check_dates($data['starts_on'], $data['ends_on']);
    $role = one('SELECT * FROM association_roles WHERE id=?', [$data['association_role_id']]);
    if (!$role || !in_array($role['assignment_mode'], ['manual', 'both'], true) || (!$assignmentId && !$role['active'])) {
        $errors['association_role_id'] = 'Choisissez un rôle attribuable manuellement.';
    }
    $guardian = one('SELECT id,active FROM guardians WHERE id=?', [$data['guardian_id']]);
    if (!$guardian) {
        $errors['guardian_id'] = 'Choisissez un adulte existant.';
    } elseif (!$assignmentId && !$guardian['active']) {
        $errors['guardian_id'] = 'Un adulte archivé ne peut pas recevoir de nouvelle attribution.';
    }
    if ($errors !== [] || !$role) {
        return $errors;
    }
    $periods = association_role_periods([(int) $data['guardian_id']])[(int) $data['guardian_id']][$role['code']] ?? [];
    $others = array_values(array_filter($periods, fn (array $period): bool => $period['id'] !== $assignmentId));
    foreach ($others as $period) {
        if (association_periods_overlap((string) $start, $end, $period['start'], $period['end'])) {
            return ['starts_on' => 'Cette période chevauche une attribution du même rôle (' . association_period_label($period['start'], $period['end']) . ').'];
        }
    }
    $simulated = [...$others, ['id' => $assignmentId ?? 0, 'start' => (string) $start, 'end' => $end, 'name' => $role['name']]];
    $impacts = association_dependent_mandate_errors((int) $data['guardian_id'], $role['code'], $simulated);
    if ($impacts !== []) {
        $errors['ends_on'] = implode(' ', $impacts);
    }

    return $errors;
}

/**
 * Erreurs d'une attribution de fonction (tableau vide si valide).
 *
 * @param array{guardian_id: int, association_position_id: int, starts_on: ?string, ends_on: ?string} $data
 * @return array<string, string>
 */
function validate_position_assignment(array $data, ?int $assignmentId = null): array
{
    [$start, $end, $errors] = association_check_dates($data['starts_on'], $data['ends_on']);
    $position = association_positions()[$data['association_position_id']] ?? null;
    if ($position === null || (!$assignmentId && !$position['active'])) {
        $errors['association_position_id'] = 'Choisissez une fonction active.';
    }
    $guardian = one('SELECT id,title,active FROM guardians WHERE id=?', [$data['guardian_id']]);
    if (!$guardian) {
        $errors['guardian_id'] = 'Choisissez un adulte existant.';
    } elseif (!$assignmentId && !$guardian['active']) {
        $errors['guardian_id'] = 'Un adulte archivé ne peut pas recevoir de nouvelle attribution.';
    }
    if ($errors !== [] || $position === null || !$guardian) {
        return $errors;
    }
    $holders = rows(
        'SELECT a.id,a.guardian_id,a.starts_on,a.ends_on,g.last_name,g.first_name
         FROM association_position_assignments a JOIN guardians g ON g.id=a.guardian_id
         WHERE a.association_position_id=?',
        [$position['id']]
    );
    foreach ($holders as $holder) {
        if ((int) $holder['id'] === $assignmentId) {
            continue;
        }
        $sameGuardian = (int) $holder['guardian_id'] === (int) $data['guardian_id'];
        if (($position['cardinality'] === 'single' || $sameGuardian)
            && association_periods_overlap((string) $start, $end, $holder['starts_on'], $holder['ends_on'])) {
            return ['starts_on' => $sameGuardian
                ? 'Cette personne exerce déjà cette fonction sur une période chevauchante.'
                : sprintf(
                    'Cette fonction est déjà occupée par %s %s %s.',
                    mb_strtoupper($holder['last_name']),
                    $holder['first_name'],
                    association_period_label($holder['starts_on'], $holder['ends_on'])
                )];
        }
    }
    $prerequisite = association_prerequisite_error((int) $data['guardian_id'], $position, (string) $start, $end);
    if ($prerequisite !== null) {
        $errors['starts_on'] = $prerequisite;
    }
    $title = association_title_error($position, $end, (string) $guardian['title']);
    if ($title !== null) {
        $errors['guardian_id'] = $title;
    }

    return $errors;
}

/**
 * Lève une exception lisible à partir d'erreurs de validation.
 *
 * @param array<string, string> $errors
 */
function association_throw_errors(array $errors): void
{
    if ($errors !== []) {
        throw new InvalidArgumentException(implode(' ', array_unique(array_values($errors))));
    }
}

/**
 * Identifiants des mandats invalides d'une liste d'adultes.
 *
 * @param list<int> $guardianIds
 * @return array<int, string> Identifiant du mandat => message.
 */
function association_invalid_mandates(array $guardianIds): array
{
    if ($guardianIds === []) {
        return [];
    }
    $positions = association_positions();
    $invalid = [];
    $sql = 'SELECT a.*,g.title FROM association_position_assignments a JOIN guardians g ON g.id=a.guardian_id
            WHERE a.guardian_id IN (' . sql_placeholders($guardianIds) . ')';
    foreach (rows($sql, $guardianIds) as $mandate) {
        $position = $positions[(int) $mandate['association_position_id']];
        $error = association_prerequisite_error((int) $mandate['guardian_id'], $position, $mandate['starts_on'], $mandate['ends_on'])
            ?? association_title_error($position, $mandate['ends_on'], (string) $mandate['title']);
        if ($error !== null) {
            $invalid[(int) $mandate['id']] = $error;
        }
    }

    return $invalid;
}

/**
 * Exécute une modification indirecte (famille, inscription, civilité…) sans
 * rendre invalide un mandat jusque-là valide (cahier des charges § 6.6).
 *
 * Une incohérence préexistante ne bloque pas une correction partielle.
 *
 * @template T
 * @param list<int> $guardianIds Adultes potentiellement concernés.
 * @param callable(): T $operation
 * @return T
 */
function association_preserving_mandates(array $guardianIds, callable $operation): mixed
{
    $guardianIds = array_values(array_unique(array_filter(array_map('intval', $guardianIds))));

    return transaction(function () use ($guardianIds, $operation): mixed {
        $before = association_invalid_mandates($guardianIds);
        $result = $operation();
        foreach (association_invalid_mandates($guardianIds) as $mandateId => $message) {
            if (!isset($before[$mandateId])) {
                throw new InvalidArgumentException('Opération refusée : elle rendrait un mandat invalide. ' . $message);
            }
        }

        return $result;
    });
}

/**
 * Responsables légaux liés aux familles indiquées.
 *
 * @param list<int> $familyIds
 * @return list<int>
 */
function association_guardians_of_families(array $familyIds): array
{
    $familyIds = array_values(array_filter(array_map('intval', $familyIds)));
    if ($familyIds === []) {
        return [];
    }
    $sql = 'SELECT DISTINCT guardian_id FROM family_guardians WHERE family_id IN (' . sql_placeholders($familyIds) . ')';

    return array_map(fn (array $row): int => (int) $row['guardian_id'], rows($sql, $familyIds));
}

/**
 * Attributions identiques qui se chevauchent pour un même adulte (après une fusion).
 *
 * @return list<string>
 */
function association_guardian_overlap_errors(int $guardianId): array
{
    $errors = [];
    $groups = [
        'rôle' => rows('SELECT a.association_role_id item,a.starts_on,a.ends_on,r.name FROM association_role_assignments a
            JOIN association_roles r ON r.id=a.association_role_id WHERE a.guardian_id=? ORDER BY a.starts_on', [$guardianId]),
        'mandat' => rows('SELECT a.association_position_id item,a.starts_on,a.ends_on,p.name FROM association_position_assignments a
            JOIN association_positions p ON p.id=a.association_position_id WHERE a.guardian_id=? ORDER BY a.starts_on', [$guardianId]),
    ];
    foreach ($groups as $kind => $items) {
        foreach ($items as $index => $item) {
            foreach (array_slice($items, $index + 1) as $other) {
                if ($other['item'] === $item['item']
                    && association_periods_overlap($item['starts_on'], $item['ends_on'], $other['starts_on'], $other['ends_on'])) {
                    $errors[] = "le {$kind} « {$item['name']} » serait attribué deux fois sur des périodes qui se chevauchent.";
                }
            }
        }
    }

    return array_values(array_unique($errors));
}

/**
 * Rapport de cohérence en lecture seule.
 *
 * @return list<array{domain: string, type: string, record: string, message: string, link: ?string}>
 */
function association_consistency_report(): array
{
    $problems = [];
    $add = function (string $domain, string $type, string $record, string $message, ?string $link = null) use (&$problems): void {
        $problems[] = compact('domain', 'type', 'record', 'message', 'link');
    };
    $roles = association_roles();
    $positions = association_positions();
    $today = today();

    $roleAssignments = rows(
        'SELECT a.*,r.code,r.name,r.assignment_mode,g.last_name,g.first_name,g.active guardian_active
         FROM association_role_assignments a JOIN association_roles r ON r.id=a.association_role_id
         JOIN guardians g ON g.id=a.guardian_id ORDER BY a.guardian_id,a.association_role_id,a.starts_on'
    );
    foreach ($roleAssignments as $index => $assignment) {
        $who = mb_strtoupper($assignment['last_name']) . ' ' . $assignment['first_name'];
        $record = $who . ' — rôle « ' . $assignment['name'] . ' » ' . association_period_label($assignment['starts_on'], $assignment['ends_on']);
        $link = '?page=adult&id=' . (int) $assignment['guardian_id'];
        if ($assignment['ends_on'] !== null && $assignment['ends_on'] < $assignment['starts_on']) {
            $add('Association', 'Période', $record, 'La date de fin précède la date de début.', $link);
        }
        if ($assignment['assignment_mode'] === 'derived') {
            $add('Association', 'Rôle interdit', $record, 'Ce rôle est calculé automatiquement et ne doit pas être attribué manuellement.', $link);
        }
        if (!$assignment['guardian_active'] && ($assignment['ends_on'] === null || $assignment['ends_on'] >= $today)) {
            $add('Association', 'Adulte archivé', $record, 'L’attribution est toujours active alors que l’adulte est archivé.', $link);
        }
        foreach (array_slice($roleAssignments, $index + 1) as $other) {
            if ($other['guardian_id'] === $assignment['guardian_id'] && $other['association_role_id'] === $assignment['association_role_id']
                && association_periods_overlap($assignment['starts_on'], $assignment['ends_on'], $other['starts_on'], $other['ends_on'])) {
                $add('Association', 'Chevauchement', $record, 'Chevauche une autre attribution du même rôle ' . association_period_label($other['starts_on'], $other['ends_on']) . '.', $link);
            }
        }
    }

    $mandates = rows(
        'SELECT a.*,g.last_name,g.first_name,g.title,g.active guardian_active
         FROM association_position_assignments a JOIN guardians g ON g.id=a.guardian_id
         ORDER BY a.association_position_id,a.starts_on'
    );
    foreach ($mandates as $index => $mandate) {
        $position = $positions[(int) $mandate['association_position_id']];
        $who = mb_strtoupper($mandate['last_name']) . ' ' . $mandate['first_name'];
        $record = $who . ' — mandat « ' . $position['name'] . ' » ' . association_period_label($mandate['starts_on'], $mandate['ends_on']);
        $link = '?page=adult&id=' . (int) $mandate['guardian_id'];
        if ($mandate['ends_on'] !== null && $mandate['ends_on'] < $mandate['starts_on']) {
            $add('Association', 'Période', $record, 'La date de fin précède la date de début.', $link);
            continue;
        }
        $error = association_prerequisite_error((int) $mandate['guardian_id'], $position, $mandate['starts_on'], $mandate['ends_on']);
        if ($error !== null) {
            $add('Association', 'Prérequis', $record, $error, $link);
        }
        $titleError = association_title_error($position, $mandate['ends_on'], (string) $mandate['title']);
        if ($titleError !== null) {
            $add('Association', 'Civilité', $record, $titleError, $link);
        }
        if (!$mandate['guardian_active'] && ($mandate['ends_on'] === null || $mandate['ends_on'] >= $today)) {
            $add('Association', 'Adulte archivé', $record, 'Le mandat est toujours actif alors que l’adulte est archivé.', $link);
        }
        foreach (array_slice($mandates, $index + 1) as $other) {
            if ($other['association_position_id'] !== $mandate['association_position_id']) {
                continue;
            }
            $sameGuardian = $other['guardian_id'] === $mandate['guardian_id'];
            if (($position['cardinality'] === 'single' || $sameGuardian)
                && association_periods_overlap($mandate['starts_on'], $mandate['ends_on'], $other['starts_on'], $other['ends_on'])) {
                $add('Association', $sameGuardian ? 'Chevauchement' : 'Fonction unique', $record, 'Chevauche le mandat ' . association_period_label($other['starts_on'], $other['ends_on']) . ($sameGuardian ? '.' : ' d’un autre titulaire.'), $link);
            }
        }
    }

    foreach (rows('SELECT id,last_name,first_name FROM students WHERE active=1 AND family_id IS NULL ORDER BY last_name,first_name') as $student) {
        $add('Scolarité', 'Famille manquante', $student['last_name'] . ' ' . $student['first_name'], 'Élève actif sans famille : aucun représentant légal n’est connu.', '?page=student-profile&id=' . (int) $student['id']);
    }
    $sql = 'SELECT f.id,f.family_label FROM families f
            WHERE EXISTS (SELECT 1 FROM students s WHERE s.family_id=f.id AND s.active=1)
              AND NOT EXISTS (SELECT 1 FROM family_guardians fg WHERE fg.family_id=f.id AND fg.legal_guardian=1)';
    foreach (rows($sql) as $family) {
        $add('Scolarité', 'Représentant légal manquant', $family['family_label'], 'La famille a des élèves actifs mais aucun responsable légal.', '?page=families&family_id=' . (int) $family['id']);
    }
    $sql = 'SELECT e.id,e.entered_on,e.left_on,s.id student_id,s.last_name,s.first_name,y.name year_name,y.starts_on,y.ends_on
            FROM enrollments e JOIN students s ON s.id=e.student_id JOIN classes c ON c.id=e.class_id
            JOIN school_years y ON y.id=c.school_year_id
            WHERE (e.left_on IS NOT NULL AND e.entered_on IS NOT NULL AND e.left_on<e.entered_on)
               OR (e.entered_on IS NOT NULL AND (e.entered_on>y.ends_on))
               OR (e.left_on IS NOT NULL AND e.left_on<y.starts_on)';
    foreach (rows($sql) as $enrollment) {
        $add('Scolarité', 'Dates d’inscription', $enrollment['last_name'] . ' ' . $enrollment['first_name'] . ' (' . $enrollment['year_name'] . ')', 'Les dates d’entrée et de sortie sont incohérentes avec l’année scolaire.', '?page=student-profile&id=' . (int) $enrollment['student_id']);
    }
    $sql = 'SELECT s.id,s.last_name,s.first_name,y.name year_name,COUNT(*) total
            FROM enrollments e JOIN students s ON s.id=e.student_id JOIN classes c ON c.id=e.class_id
            JOIN school_years y ON y.id=c.school_year_id
            GROUP BY s.id,s.last_name,s.first_name,y.id,y.name HAVING COUNT(*)>1';
    foreach (rows($sql) as $student) {
        $add('Scolarité', 'Inscriptions multiples', $student['last_name'] . ' ' . $student['first_name'] . ' (' . $student['year_name'] . ')', 'L’élève est inscrit dans plusieurs classes la même année.', '?page=student-profile&id=' . (int) $student['id']);
    }
    foreach (adult_probable_duplicates() as [$left, $right]) {
        $add('Annuaire', 'Doublon probable', adult_display_name($left) . ' (#' . $left['id'] . ' et #' . $right['id'] . ')', 'Deux fiches portent le même nom sans coordonnée contradictoire : fusionnez-les si elles désignent la même personne.', '?page=association&tab=control#merge');
    }

    return $problems;
}
