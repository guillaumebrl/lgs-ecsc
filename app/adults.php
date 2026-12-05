<?php

declare(strict_types=1);

/**
 * Annuaire des adultes (table guardians) et rattachements aux familles.
 *
 * Une fiche adulte existe une seule fois, qu'elle soit responsable de
 * plusieurs familles, membre de l'association ou titulaire d'un compte.
 * Le lien avec une famille (lien de parenté, représentation légale,
 * destinataire du bulletin) est porté par family_guardians.
 */

const ADULT_TITLES = ['M.', 'Mme', 'Mx', 'Abbé', 'Monseigneur', 'Père', 'Sœur', 'Frère', 'Dr'];

const ADULT_FIELDS = [
    'title', 'first_name', 'other_first_names', 'last_name', 'birth_name', 'birth_date', 'birth_place',
    'email', 'phone', 'address_line1', 'address_line2', 'postal_code', 'city', 'country', 'notes',
];

/**
 * @return array<string, string>
 */
function adult_field_labels(): array
{
    return [
        'title' => 'Civilité',
        'first_name' => 'Prénom',
        'other_first_names' => 'Autres prénoms',
        'last_name' => 'Nom',
        'birth_name' => 'Nom de naissance',
        'birth_date' => 'Date de naissance',
        'birth_place' => 'Lieu de naissance',
        'email' => 'E-mail',
        'phone' => 'Téléphone',
        'address_line1' => 'Adresse',
        'address_line2' => 'Complément d’adresse',
        'postal_code' => 'Code postal',
        'city' => 'Ville',
        'country' => 'Pays',
        'notes' => 'Notes internes',
    ];
}

/**
 * @return array<string, mixed>|null
 */
function adult_find(int $guardianId): ?array
{
    return one('SELECT * FROM guardians WHERE id=?', [$guardianId]);
}

/**
 * @param array<string, mixed> $adult
 */
function adult_display_name(array $adult, bool $withTitle = false): string
{
    $name = trim(mb_strtoupper((string) $adult['last_name']) . ' ' . (string) $adult['first_name']);

    return $withTitle && !empty($adult['title']) ? $adult['title'] . ' ' . $name : $name;
}

/**
 * Normalise une saisie de fiche adulte.
 *
 * @param array<string, mixed> $input
 * @return array<string, string|null>
 */
function adult_normalize(array $input): array
{
    $data = [];
    foreach (ADULT_FIELDS as $field) {
        $data[$field] = text_nullable(isset($input[$field]) && is_scalar($input[$field]) ? (string) $input[$field] : null);
    }
    $data['notes'] = isset($input['notes']) && is_string($input['notes']) ? (trim($input['notes']) ?: null) : null;
    $data['title'] = title_normalize($data['title']) ?? '';
    $data['last_name'] = $data['last_name'] === null ? null : mb_strtoupper($data['last_name']);
    $data['birth_name'] = $data['birth_name'] === null ? null : mb_strtoupper($data['birth_name']);
    $data['email'] = email_normalize($data['email']);
    $data['phone'] = phone_normalize($data['phone']);
    $data['country'] = country_normalize($data['country']);
    $data['city'] = $data['city'] === null ? null : mb_strtoupper($data['city']);

    return $data;
}

/**
 * @param array<string, string|null> $data
 * @return list<string>
 */
function adult_validate(array $data): array
{
    $errors = [];
    if ($data['last_name'] === null || $data['first_name'] === null) {
        $errors[] = 'Le nom et le prénom sont obligatoires.';
    }
    if ($data['email'] !== null && filter_var($data['email'], FILTER_VALIDATE_EMAIL) === false) {
        $errors[] = 'L’adresse e-mail est invalide.';
    }
    if ($data['birth_date'] !== null && !is_iso_date($data['birth_date'])) {
        $errors[] = 'La date de naissance est invalide.';
    }
    $limits = ['last_name' => 100, 'first_name' => 100, 'birth_name' => 100, 'other_first_names' => 255,
        'email' => 190, 'phone' => 40, 'title' => 50, 'birth_place' => 150, 'postal_code' => 20, 'city' => 120];
    foreach ($limits as $field => $max) {
        if ($data[$field] !== null && mb_strlen($data[$field]) > $max) {
            $errors[] = 'Le champ « ' . adult_field_labels()[$field] . ' » est trop long.';
        }
    }

    return $errors;
}

/**
 * Crée ou modifie une fiche adulte. Les mandats exigeant une civilité
 * sont revalidés dans la même transaction.
 *
 * @param array<string, string|null> $data Données normalisées.
 */
function adult_save(?int $guardianId, array $data): int
{
    $errors = adult_validate($data);
    if ($errors !== []) {
        throw new InvalidArgumentException(implode(' ', $errors));
    }
    $values = array_intersect_key($data, array_flip(ADULT_FIELDS));

    return association_preserving_mandates($guardianId ? [$guardianId] : [], function () use ($guardianId, $values): int {
        if ($guardianId) {
            $before = adult_find($guardianId);
            if (!$before) {
                throw new InvalidArgumentException('Fiche adulte introuvable.');
            }
            update_row('guardians', $guardianId, $values);
            audit('update', 'guardian', $guardianId, $before, $values);

            return $guardianId;
        }
        $id = insert_row('guardians', $values + ['active' => 1]);
        audit('create', 'guardian', $id, null, $values);

        return $id;
    });
}

/**
 * Archive une fiche : son historique est conservé, ses attributions en cours sont signalées.
 */
function adult_set_active(int $guardianId, bool $active): void
{
    $adult = adult_find($guardianId);
    if (!$adult) {
        throw new InvalidArgumentException('Fiche adulte introuvable.');
    }
    if (!$active) {
        $open = one(
            'SELECT (SELECT COUNT(*) FROM association_role_assignments WHERE guardian_id=? AND (ends_on IS NULL OR ends_on>=?))
                  + (SELECT COUNT(*) FROM association_position_assignments WHERE guardian_id=? AND (ends_on IS NULL OR ends_on>=?)) total',
            [$guardianId, today(), $guardianId, today()]
        );
        if ((int) ($open['total'] ?? 0) > 0) {
            throw new InvalidArgumentException('Clôturez d’abord les rôles et mandats en cours de cette personne.');
        }
    }
    update_row('guardians', $guardianId, ['active' => $active ? 1 : 0]);
    audit($active ? 'restore' : 'archive', 'guardian', $guardianId, $adult);
}

/**
 * Fusionne une fiche en doublon dans la fiche conservée.
 */
function adult_merge(int $keptId, int $duplicateId): void
{
    if ($keptId === $duplicateId) {
        throw new InvalidArgumentException('Choisissez deux fiches différentes.');
    }
    association_preserving_mandates([$keptId], function () use ($keptId, $duplicateId): void {
        $kept = adult_find($keptId);
        $duplicate = adult_find($duplicateId);
        if (!$kept || !$duplicate) {
            throw new InvalidArgumentException('Fiche adulte introuvable.');
        }
        $completion = [];
        foreach ([...ADULT_FIELDS, 'user_id'] as $field) {
            if (($kept[$field] ?? null) === null && ($duplicate[$field] ?? null) !== null) {
                $completion[$field] = $duplicate[$field];
            }
        }
        if (isset($completion['user_id'])) {
            update_row('guardians', $duplicateId, ['user_id' => null]);
        }
        update_row('guardians', $keptId, $completion);
        foreach (rows('SELECT * FROM family_guardians WHERE guardian_id=?', [$duplicateId]) as $link) {
            $existing = one('SELECT id FROM family_guardians WHERE family_id=? AND guardian_id=?', [$link['family_id'], $keptId]);
            if ($existing) {
                db()->prepare('DELETE FROM family_guardians WHERE id=?')->execute([$link['id']]);
            } else {
                update_row('family_guardians', (int) $link['id'], ['guardian_id' => $keptId]);
            }
        }
        foreach (['association_role_assignments', 'association_position_assignments'] as $table) {
            db()->prepare("UPDATE {$table} SET guardian_id=? WHERE guardian_id=?")->execute([$keptId, $duplicateId]);
        }
        db()->prepare("UPDATE data_exchange_identities SET entity_id=? WHERE entity_type='guardian' AND entity_id=?")
            ->execute([$keptId, $duplicateId]);
        update_row('guardians', $duplicateId, ['active' => 0]);
        $overlaps = association_guardian_overlap_errors($keptId);
        if ($overlaps !== []) {
            throw new InvalidArgumentException('Fusion impossible : ' . implode(' ', $overlaps));
        }
        audit('merge', 'guardian', $keptId, $duplicate, ['merged_from' => $duplicateId]);
    });
}

/**
 * Paires de fiches actives portant le même nom sans coordonnée contradictoire.
 *
 * @return list<array{0: array<string, mixed>, 1: array<string, mixed>}>
 */
function adult_probable_duplicates(): array
{
    $groups = [];
    foreach (rows('SELECT * FROM guardians WHERE active=1 ORDER BY last_name,first_name,id') as $adult) {
        $groups[text_comparison((string) $adult['last_name']) . '|' . text_comparison((string) $adult['first_name'])][] = $adult;
    }
    $pairs = [];
    foreach ($groups as $group) {
        $count = count($group);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $conflict = false;
                foreach (['email', 'phone', 'birth_date'] as $field) {
                    $left = $group[$i][$field];
                    $right = $group[$j][$field];
                    $conflict = $conflict || ($left !== null && $right !== null && $left !== $right);
                }
                if (!$conflict) {
                    $pairs[] = [$group[$i], $group[$j]];
                }
            }
        }
    }

    return $pairs;
}

/**
 * Responsables d'une famille, dans l'ordre d'affichage.
 *
 * @return list<array<string, mixed>> Fiche adulte + champs du lien (link_id, relationship_label…).
 */
function family_guardian_links(int $familyId): array
{
    return rows(
        'SELECT g.*,fg.id link_id,fg.relationship_label,fg.legal_guardian,fg.receives_bulletin,
                fg.display_order,fg.starts_on link_starts_on,fg.ends_on link_ends_on
         FROM family_guardians fg JOIN guardians g ON g.id=fg.guardian_id
         WHERE fg.family_id=? ORDER BY fg.display_order,fg.id',
        [$familyId]
    );
}

/**
 * Familles d'un adulte avec leurs élèves actifs.
 *
 * @return list<array<string, mixed>>
 */
function adult_family_links(int $guardianId): array
{
    $links = rows(
        'SELECT fg.*,f.family_label FROM family_guardians fg JOIN families f ON f.id=fg.family_id
         WHERE fg.guardian_id=? ORDER BY f.family_label',
        [$guardianId]
    );
    foreach ($links as &$link) {
        $link['children'] = rows(
            'SELECT id,last_name,first_name FROM students WHERE family_id=? AND active=1 ORDER BY last_name,first_name',
            [(int) $link['family_id']]
        );
    }
    unset($link);

    return $links;
}

/**
 * Enregistre un responsable de famille : fiche adulte (création ou mise à jour)
 * et lien familial. Utilisé par les écrans Familles et Élèves.
 *
 * @param array<string, mixed> $input Identité (title, first_name, last_name, email, phone)
 *                                    et lien (relationship, legal_guardian, receives_bulletin, display_order).
 */
function family_guardian_save(int $familyId, ?int $guardianId, array $input): int
{
    $family = one('SELECT * FROM families WHERE id=?', [$familyId]);
    if (!$family) {
        throw new InvalidArgumentException('Famille introuvable.');
    }
    $guardianIds = array_values(array_filter([$guardianId, ...association_guardians_of_families([$familyId])]));

    return association_preserving_mandates($guardianIds, function () use ($family, $familyId, $guardianId, $input): int {
        $existing = $guardianId ? adult_find($guardianId) : null;
        if ($guardianId && !$existing) {
            throw new InvalidArgumentException('Responsable introuvable.');
        }
        $identity = adult_normalize(array_merge($existing ?? [], [
            'title' => $input['title'] ?? ($existing['title'] ?? 'M.'),
            'first_name' => $input['first_name'] ?? '',
            'last_name' => $input['last_name'] ?? '',
            'email' => $input['email'] ?? null,
            'phone' => $input['phone'] ?? null,
        ]));
        if ($existing === null) {
            foreach (['address_line1', 'address_line2', 'postal_code', 'city'] as $field) {
                $identity[$field] = $identity[$field] ?? text_nullable($family[$field] ?? null);
            }
        }
        $id = adult_save($existing ? (int) $existing['id'] : null, $identity);
        family_link_save($familyId, $id, $input);

        return $id;
    });
}

/**
 * Crée ou met à jour le lien entre une famille et un adulte.
 *
 * @param array<string, mixed> $input
 */
function family_link_save(int $familyId, int $guardianId, array $input): void
{
    $values = [
        'relationship_label' => text_nullable(isset($input['relationship']) ? (string) $input['relationship'] : null) ?? 'Parent',
        'legal_guardian' => empty($input['legal_guardian']) ? 0 : 1,
        'receives_bulletin' => empty($input['receives_bulletin']) ? 0 : 1,
        'display_order' => max(1, min(20, (int) ($input['display_order'] ?? 1))),
    ];
    association_preserving_mandates([$guardianId], function () use ($familyId, $guardianId, $values): void {
        $link = one('SELECT * FROM family_guardians WHERE family_id=? AND guardian_id=?', [$familyId, $guardianId]);
        if ($link) {
            update_row('family_guardians', (int) $link['id'], $values);
            audit('update', 'family_guardian', (int) $link['id'], $link, $values);

            return;
        }
        $id = insert_row('family_guardians', ['family_id' => $familyId, 'guardian_id' => $guardianId] + $values);
        audit('create', 'family_guardian', $id, null, $values);
    });
}

/**
 * Retire un adulte d'une famille (sa fiche et son historique sont conservés).
 */
function family_link_remove(int $familyId, int $guardianId): void
{
    association_preserving_mandates([$guardianId], function () use ($familyId, $guardianId): void {
        $link = one('SELECT * FROM family_guardians WHERE family_id=? AND guardian_id=?', [$familyId, $guardianId]);
        if (!$link) {
            throw new InvalidArgumentException('Ce responsable n’est pas rattaché à la famille.');
        }
        db()->prepare('DELETE FROM family_guardians WHERE id=?')->execute([$link['id']]);
        audit('delete', 'family_guardian', (int) $link['id'], $link);
    });
}

/**
 * Formule d'adressage du bulletin pour une famille.
 */
function family_addressee(int $familyId): string
{
    $family = one('SELECT * FROM families WHERE id=?', [$familyId]);
    if (!$family) {
        return '';
    }
    if ($family['addressee_mode'] === 'custom' && trim((string) $family['custom_addressee']) !== '') {
        return trim($family['custom_addressee']);
    }
    $guardians = array_values(array_filter(family_guardian_links($familyId), fn (array $link): bool => (bool) $link['receives_bulletin']));
    if (!$guardians) {
        return '';
    }
    if ($family['addressee_mode'] === 'shared_couple' && count($guardians) >= 2) {
        [$first, $second] = $guardians;

        return trim($first['title'] . ' et ' . $second['title'] . ' ' . $first['first_name'] . ' ' . trim($first['last_name']));
    }

    return implode(' et ', array_map(
        fn (array $guardian): string => trim($guardian['title'] . ' ' . $guardian['first_name'] . ' ' . $guardian['last_name']),
        $guardians
    ));
}

function handle_adult_actions(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    $action = $_POST['action'] ?? '';
    $handled = ['save_adult', 'archive_adult', 'restore_adult', 'merge_adults', 'link_adult_family', 'unlink_adult_family', 'link_adult_user'];
    if (!in_array($action, $handled, true)) {
        return;
    }
    $guardianId = post_int('guardian_id');
    $back = 'index.php?page=adult&id=' . $guardianId;
    try {
        switch ($action) {
            case 'save_adult':
                require_access(can_manage_association() || can_manage_exchanges());
                $guardianId = adult_save($guardianId ?: null, adult_normalize($_POST));
                $back = 'index.php?page=adult&id=' . $guardianId;
                flash('Fiche enregistrée.');
                break;
            case 'archive_adult':
            case 'restore_adult':
                require_access(can_manage_association() || can_manage_exchanges());
                adult_set_active($guardianId, $action === 'restore_adult');
                flash($action === 'restore_adult' ? 'Fiche restaurée.' : 'Fiche archivée.');
                break;
            case 'merge_adults':
                require_access(can_manage_association() || can_manage_exchanges());
                [$keptId, $duplicateId] = array_map('intval', explode(':', post_string('pair')) + [0, 0]);
                adult_merge($keptId, $duplicateId);
                $back = 'index.php?page=adult&id=' . $keptId;
                flash('Fiches fusionnées.');
                break;
            case 'link_adult_family':
                require_management_mode();
                family_link_save(post_int('family_id'), $guardianId, $_POST);
                flash('Rattachement familial enregistré.');
                break;
            case 'unlink_adult_family':
                require_management_mode();
                family_link_remove(post_int('family_id'), $guardianId);
                flash('Adulte retiré de la famille. Sa fiche est conservée.');
                break;
            case 'link_adult_user':
                require_role(['admin']);
                $userId = post_int('user_id') ?: null;
                transaction(function () use ($guardianId, $userId): void {
                    if ($userId !== null) {
                        db()->prepare('UPDATE guardians SET user_id=NULL WHERE user_id=? AND id<>?')->execute([$userId, $guardianId]);
                    }
                    update_row('guardians', $guardianId, ['user_id' => $userId]);
                    audit('link_user', 'guardian', $guardianId, null, ['user_id' => $userId]);
                });
                flash('Compte lié mis à jour.');
                break;
        }
    } catch (InvalidArgumentException $exception) {
        flash($exception->getMessage(), 'error');
        if ($action === 'merge_adults') {
            $back = 'index.php?page=association&tab=control';
        }
    }
    redirect($back);
}

/**
 * Champs de formulaire d'une fiche adulte.
 *
 * @param array<string, mixed> $adult
 */
function render_adult_form_fields(array $adult, bool $withPrivate = true): void
{
    $labels = adult_field_labels();
    $field = function (string $name, string $type = 'text', bool $required = false) use ($adult, $labels): void {
        $value = $name === 'phone' ? phone_display($adult['phone'] ?? null) : (string) ($adult[$name] ?? '');
        ?>
        <label>
            <span><?= e($labels[$name]) ?><?php if ($required): ?> <span class="required-marker" aria-hidden="true">*</span><?php endif; ?></span>
            <input type="<?= e($type) ?>" name="<?= e($name) ?>" value="<?= e($value) ?>"<?= $required ? ' required' : '' ?><?= $name === 'title' ? ' list="adult-titles"' : '' ?>>
        </label>
        <?php
    };
    ?>
    <datalist id="adult-titles">
        <?php foreach (ADULT_TITLES as $title): ?>
            <option value="<?= e($title) ?>">
        <?php endforeach; ?>
    </datalist>
    <div class="form-grid-3">
        <?php $field('title'); ?>
        <?php $field('last_name', 'text', true); ?>
        <?php $field('first_name', 'text', true); ?>
    </div>
    <div class="form-row">
        <?php $field('email', 'email'); ?>
        <?php $field('phone', 'tel'); ?>
    </div>
    <?php if ($withPrivate): ?>
        <div class="form-row">
            <?php $field('birth_name'); ?>
            <?php $field('other_first_names'); ?>
        </div>
        <div class="form-row">
            <?php $field('birth_date', 'date'); ?>
            <?php $field('birth_place'); ?>
        </div>
        <?php $field('address_line1'); ?>
        <?php $field('address_line2'); ?>
        <div class="form-grid-3">
            <?php $field('postal_code'); ?>
            <?php $field('city'); ?>
            <?php $field('country'); ?>
        </div>
        <label>
            <?= e($labels['notes']) ?>
            <textarea name="notes" rows="3"><?= e($adult['notes'] ?? '') ?></textarea>
        </label>
    <?php endif; ?>
    <?php
}

/**
 * Fiche adulte : identité, familles, statuts expliqués, rôles et mandats.
 */
function render_adult_page(): never
{
    require_access(can_view_association());
    $guardianId = (int) ($_GET['id'] ?? 0);
    $adult = $guardianId ? adult_find($guardianId) : null;
    if ($guardianId && !$adult) {
        http_response_code(404);
        exit('Fiche introuvable');
    }
    $canEdit = can_manage_association() || can_manage_exchanges();
    header_html($adult ? adult_display_name($adult, true) : 'Nouvelle fiche adulte');
    render_association_nav('directory');
    if (!$adult) {
        require_access($canEdit);
        ?>
        <form class="panel narrow" method="post">
            <p class="eyebrow">Annuaire</p>
            <h2>Créer une fiche adulte</h2>
            <p class="muted">Pour un responsable d’élève, passez plutôt par la fiche de sa famille.</p>
            <?= form_action_fields('save_adult') ?>
            <?php render_adult_form_fields([]); ?>
            <button>Enregistrer la fiche</button>
        </form>
        <?php
        footer_html();
        exit;
    }
    $date = is_iso_date(get_string('date')) ? get_string('date') : today();
    $statuses = association_statuses([$guardianId], $date)[$guardianId] ?? [];
    $labels = association_status_labels();
    $families = adult_family_links($guardianId);
    $private = can_view_private_contact_data();
    $account = $adult['user_id'] ? one('SELECT id,name,login_identifier,active FROM users WHERE id=?', [$adult['user_id']]) : null;
    $history = rows(
        "SELECT a.*,u.name user_name FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id
         WHERE (a.entity_type='guardian' AND a.entity_id=?)
            OR (a.entity_type IN ('association_role_assignment','association_position_assignment') AND (a.after_json LIKE ? OR a.before_json LIKE ?))
         ORDER BY a.created_at DESC LIMIT 15",
        [$guardianId, '%"guardian_id":' . $guardianId . '%', '%"guardian_id":' . $guardianId . '%']
    );
    ?>
    <section class="adult-header panel">
        <div>
            <p class="eyebrow">Fiche adulte<?= $adult['active'] ? '' : ' · archivée' ?></p>
            <h2><?= e(adult_display_name($adult, true)) ?></h2>
            <p class="muted">
                <?= e(implode(' · ', array_filter([$adult['email'], phone_display($adult['phone']), $private ? $adult['city'] : null]))) ?: 'Aucune coordonnée' ?>
            </p>
        </div>
        <form method="get" class="inline-date">
            <input type="hidden" name="page" value="adult">
            <input type="hidden" name="id" value="<?= $guardianId ?>">
            <label>Situation au<input type="date" name="date" value="<?= e($date) ?>" onchange="this.form.submit()"></label>
        </form>
    </section>
    <div class="adult-layout">
        <div>
            <section class="panel">
                <p class="eyebrow">Au <?= e(fr_date($date)) ?></p>
                <h2>Statuts associatifs</h2>
                <?php if (!$statuses): ?>
                    <p class="muted">Aucun statut associatif à cette date.</p>
                <?php endif; ?>
                <ul class="status-explanations">
                    <?php foreach ($statuses as $code => $sources): ?>
                        <li>
                            <span class="status-chip status-<?= e($code) ?>"><?= e($labels[$code] ?? $code) ?></span>
                            <span><?= e(implode(' ; ', $sources)) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
            <?php render_adult_assignments_panel($adult, $date); ?>
        </div>
        <aside>
            <section class="panel">
                <p class="eyebrow">Familles</p>
                <h2>Élèves représentés</h2>
                <?php foreach ($families as $link): ?>
                    <div class="contact-card">
                        <strong><a href="?page=families&amp;family_id=<?= (int) $link['family_id'] ?>"><?= e($link['family_label']) ?></a></strong>
                        <small>
                            <?= e($link['relationship_label']) ?> · <?= $link['legal_guardian'] ? 'représentant légal' : 'contact' ?>
                            <?= $link['receives_bulletin'] ? ' · reçoit le bulletin' : '' ?>
                        </small>
                        <small><?= e(implode(', ', array_map(fn (array $child): string => $child['first_name'] . ' ' . $child['last_name'], $link['children'])) ?: 'Aucun élève actif') ?></small>
                    </div>
                <?php endforeach; ?>
                <?php if (!$families): ?>
                    <p class="muted">Adulte indépendant, sans famille.</p>
                <?php endif; ?>
            </section>
            <section class="panel">
                <p class="eyebrow">Compte applicatif</p>
                <?php if ($account): ?>
                    <p><strong><?= e($account['name']) ?></strong><br><small class="muted"><?= e($account['login_identifier']) ?><?= $account['active'] ? '' : ' · désactivé' ?></small></p>
                <?php else: ?>
                    <p class="muted">Aucun compte lié (non requis pour être membre).</p>
                <?php endif; ?>
                <?php if (is_admin()): ?>
                    <form method="post" class="compact-form">
                        <?= form_action_fields('link_adult_user') ?>
                        <input type="hidden" name="guardian_id" value="<?= $guardianId ?>">
                        <select name="user_id" aria-label="Compte lié">
                            <?= select_options(
                                array_column(rows('SELECT id,name FROM users WHERE active=1 ORDER BY name'), 'name', 'id'),
                                $adult['user_id'] ?? '',
                                true,
                                'Aucun compte'
                            ) ?>
                        </select>
                        <button class="secondary">Lier</button>
                    </form>
                <?php endif; ?>
            </section>
            <?php if ($canEdit): ?>
                <details class="panel">
                    <summary><strong>Modifier la fiche</strong></summary>
                    <form method="post">
                        <?= form_action_fields('save_adult') ?>
                        <input type="hidden" name="guardian_id" value="<?= $guardianId ?>">
                        <?php render_adult_form_fields($adult, $private); ?>
                        <button>Enregistrer</button>
                    </form>
                    <form method="post" onsubmit="return confirm('Confirmer ?');">
                        <?= form_action_fields($adult['active'] ? 'archive_adult' : 'restore_adult') ?>
                        <input type="hidden" name="guardian_id" value="<?= $guardianId ?>">
                        <button class="secondary"><?= $adult['active'] ? 'Archiver la fiche' : 'Restaurer la fiche' ?></button>
                    </form>
                </details>
            <?php elseif ($private): ?>
                <section class="panel">
                    <h2>Coordonnées</h2>
                    <p class="postal-address"><?= nl2br(e(trim(implode("\n", array_filter([
                        $adult['address_line1'], $adult['address_line2'], trim($adult['postal_code'] . ' ' . $adult['city']),
                    ]))))) ?></p>
                </section>
            <?php endif; ?>
            <?php if ($history && $private): ?>
                <details class="panel">
                    <summary><strong>Journal des modifications</strong></summary>
                    <?php foreach ($history as $entry): ?>
                        <p class="list-row"><span><?= e($entry['action'] . ' · ' . str_replace('_', ' ', $entry['entity_type'])) ?><small><?= e($entry['user_name'] ?? 'Système') ?></small></span><small><?= e(fr_datetime($entry['created_at'])) ?></small></p>
                    <?php endforeach; ?>
                </details>
            <?php endif; ?>
        </aside>
    </div>
    <?php
    footer_html();
    exit;
}
