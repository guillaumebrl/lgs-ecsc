<?php

declare(strict_types=1);

/**
 * Dossier élève : identité, résidence, inscription et registre des entrées/sorties,
 * archivage, restauration et suppression définitive.
 */

const STUDENT_FIELDS = [
    'registration_number', 'last_name', 'birth_name', 'first_name', 'other_first_names', 'gender',
    'birth_date', 'birth_place', 'address_line1', 'address_line2', 'postal_code', 'city', 'country', 'family_id',
];

/**
 * Normalise une saisie du dossier élève.
 *
 * @param array<string, mixed> $input
 * @return array<string, string|int|null>
 */
function student_normalize(array $input): array
{
    $value = fn (string $key): ?string => text_nullable(isset($input[$key]) && is_scalar($input[$key]) ? (string) $input[$key] : null);
    $ine = $value('registration_number');

    return [
        'registration_number' => $ine === null ? null : mb_strtoupper(str_replace(' ', '', $ine)),
        'last_name' => mb_strtoupper((string) $value('last_name')),
        'birth_name' => $value('birth_name') === null ? null : mb_strtoupper((string) $value('birth_name')),
        'first_name' => (string) $value('first_name'),
        'other_first_names' => $value('other_first_names'),
        'gender' => in_array($value('gender'), ['male', 'female'], true) ? $value('gender') : null,
        'birth_date' => is_iso_date($value('birth_date')) ? $value('birth_date') : null,
        'birth_place' => $value('birth_place'),
        'address_line1' => $value('address_line1'),
        'address_line2' => $value('address_line2'),
        'postal_code' => $value('postal_code'),
        'city' => $value('city') === null ? null : mb_strtoupper((string) $value('city')),
        'country' => country_normalize($value('country')),
        'family_id' => ((int) ($input['family_id'] ?? 0)) ?: null,
    ];
}

/**
 * Enregistre l'identité d'un élève et son inscription pour l'année active.
 *
 * Le changement de famille ou de classe est contrôlé pour ne pas rendre
 * invalide un mandat de représentant des parents.
 *
 * @param array<string, string|int|null> $identity
 * @param array<string, string|null> $registry entered_on, left_on, previous_school, next_school
 */
function student_save(int $studentId, array $identity, ?int $classId, array $registry): void
{
    if ($identity['last_name'] === '' || $identity['first_name'] === '') {
        throw new InvalidArgumentException('Le nom et le prénom sont obligatoires.');
    }
    if ($identity['registration_number'] !== null
        && one('SELECT id FROM students WHERE registration_number=? AND id<>?', [$identity['registration_number'], $studentId])) {
        throw new InvalidArgumentException('Cet INE est déjà attribué à un autre élève.');
    }
    foreach (['entered_on' => 'date d’entrée', 'left_on' => 'date de sortie'] as $field => $label) {
        if ($registry[$field] !== null && !is_iso_date($registry[$field])) {
            throw new InvalidArgumentException("La {$label} est invalide.");
        }
    }
    if ($registry['entered_on'] !== null && $registry['left_on'] !== null && $registry['left_on'] < $registry['entered_on']) {
        throw new InvalidArgumentException('La date de sortie doit suivre la date d’entrée.');
    }
    $before = one('SELECT * FROM students WHERE id=?', [$studentId]);
    if (!$before) {
        throw new InvalidArgumentException('Élève introuvable.');
    }
    $guardians = association_guardians_of_families(array_filter([(int) $before['family_id'], (int) $identity['family_id']]));
    association_preserving_mandates($guardians, function () use ($studentId, $identity, $classId, $registry, $before): void {
        update_row('students', $studentId, $identity);
        if ($classId) {
            $class = one('SELECT id,school_year_id FROM classes WHERE id=?', [$classId]);
            if (!$class) {
                throw new InvalidArgumentException('Classe introuvable.');
            }
            $current = one(
                'SELECT e.id FROM enrollments e JOIN classes c ON c.id=e.class_id WHERE e.student_id=? AND c.school_year_id=?',
                [$studentId, $class['school_year_id']]
            );
            $values = ['class_id' => $classId] + $registry;
            if ($current) {
                update_row('enrollments', (int) $current['id'], $values);
            } else {
                insert_row('enrollments', ['student_id' => $studentId] + $values);
            }
        }
        audit('update', 'student', $studentId, $before, $identity + ['class_id' => $classId] + $registry);
    });
}

function handle_student_management_actions(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    $action = $_POST['action'] ?? '';
    if (!in_array($action, ['archive_student', 'restore_student', 'hard_delete_student', 'update_student', 'remove_student_enrollment'], true)) {
        return;
    }
    require_management_mode();
    $studentId = post_int('student_id');
    $student = one('SELECT id,last_name,first_name,active,family_id FROM students WHERE id=?', [$studentId]);
    if (!$student) {
        flash('Élève introuvable.', 'error');
        redirect('index.php?page=student-management');
    }
    $guardians = association_guardians_of_families(array_filter([(int) $student['family_id']]));
    try {
        switch ($action) {
            case 'hard_delete_student':
                if (post_string('confirmation') !== 'SUPPRIMER') {
                    throw new InvalidArgumentException('Saisissez SUPPRIMER pour confirmer.');
                }
                association_preserving_mandates($guardians, function () use ($studentId, $student): void {
                    db()->prepare('DELETE FROM students WHERE id=?')->execute([$studentId]);
                    audit('delete', 'student', $studentId, $student);
                });
                flash('Élève et données associées supprimés définitivement.');
                redirect('index.php?page=student-management');
            case 'remove_student_enrollment':
                $classId = post_int('class_id');
                association_preserving_mandates($guardians, function () use ($studentId, $classId): void {
                    db()->prepare('DELETE FROM enrollments WHERE student_id=? AND class_id=?')->execute([$studentId, $classId]);
                    audit('delete', 'enrollment', $studentId, ['student_id' => $studentId, 'class_id' => $classId]);
                });
                flash('L’élève a été retiré du niveau et reste disponible dans le répertoire général.');
                redirect('index.php?page=student-detail&id=' . $studentId);
            case 'update_student':
                student_save($studentId, student_normalize($_POST), post_int('class_id') ?: null, [
                    'entered_on' => post_nullable('entered_on'),
                    'left_on' => post_nullable('left_on'),
                    'previous_school' => post_nullable('previous_school'),
                    'next_school' => post_nullable('next_school'),
                ]);
                flash('Dossier de l’élève mis à jour.');
                redirect('index.php?page=student-detail&id=' . $studentId);
            default:
                $active = $action === 'restore_student' ? 1 : 0;
                association_preserving_mandates($guardians, function () use ($studentId, $student, $active, $action): void {
                    update_row('students', $studentId, ['active' => $active]);
                    audit($action === 'restore_student' ? 'restore' : 'archive', 'student', $studentId, $student, ['active' => $active]);
                });
                flash($active ? 'Élève restauré.' : 'Élève archivé. Ses notes et bulletins sont conservés et il peut être restauré.');
                redirect('index.php?page=student-management');
        }
    } catch (InvalidArgumentException $exception) {
        flash($exception->getMessage(), 'error');
        redirect('index.php?page=student-detail&id=' . $studentId);
    }
}

/**
 * Fiche de modification d'un élève.
 */
function render_student_detail_page(): never
{
    require_management_mode();
    $studentId = (int) ($_GET['id'] ?? 0);
    $student = one('SELECT * FROM students WHERE id=?', [$studentId]);
    if (!$student) {
        http_response_code(404);
        exit('Élève introuvable');
    }
    $enrollments = rows(
        'SELECT e.*,c.level,c.name class_name,y.name year_name,y.active year_active,y.id year_id
         FROM enrollments e JOIN classes c ON c.id=e.class_id JOIN school_years y ON y.id=c.school_year_id
         WHERE e.student_id=? ORDER BY y.starts_on DESC',
        [$studentId]
    );
    $currentYearId = current_school_year_id();
    $current = array_values(array_filter($enrollments, fn (array $item): bool => (int) $item['year_id'] === $currentYearId))[0] ?? null;
    $classes = rows('SELECT id,level,name FROM classes WHERE school_year_id=? ORDER BY sort_order,level', [$currentYearId]);
    $families = array_column(rows('SELECT id,family_label FROM families ORDER BY family_label'), 'family_label', 'id');
    $guardians = $student['family_id'] ? family_guardian_links((int) $student['family_id']) : [];
    header_html('Dossier de ' . $student['first_name'] . ' ' . $student['last_name']);
    ?>
    <link rel="stylesheet" href="assets/families.css">
    <link rel="stylesheet" href="assets/student-management.css">
    <link rel="stylesheet" href="assets/student-detail.css">
    <nav class="student-subnav">
        <a class="button secondary" href="?page=students">← Liste des élèves</a>
        <a class="button secondary" href="?page=student-profile&amp;id=<?= $studentId ?>">Fiche pédagogique</a>
        <?php if ($student['family_id']): ?>
            <a class="button secondary" href="?page=families&amp;family_id=<?= (int) $student['family_id'] ?>">Voir la famille</a>
        <?php endif; ?>
        <?php if ($current): ?>
            <form method="post" onsubmit="return confirm('Retirer cet élève de son niveau actuel ?')">
                <?= form_action_fields('remove_student_enrollment') ?>
                <input type="hidden" name="student_id" value="<?= $studentId ?>">
                <input type="hidden" name="class_id" value="<?= (int) $current['class_id'] ?>">
                <button class="button secondary"><i class="bi bi-person-dash"></i> Retirer du niveau</button>
            </form>
        <?php endif; ?>
    </nav>
    <form class="two-col" method="post">
        <?= form_action_fields('update_student') ?>
        <input type="hidden" name="student_id" value="<?= $studentId ?>">
        <section class="panel">
            <p class="eyebrow">Identité</p>
            <h2>État civil</h2>
            <div class="form-row">
                <label><span>Nom <span class="required-marker" aria-hidden="true">*</span></span><input required name="last_name" value="<?= e($student['last_name']) ?>"></label>
                <label><span>Prénom <span class="required-marker" aria-hidden="true">*</span></span><input required name="first_name" value="<?= e($student['first_name']) ?>"></label>
            </div>
            <div class="form-row">
                <label>Nom de naissance<input name="birth_name" value="<?= e($student['birth_name']) ?>"></label>
                <label>Autres prénoms<input name="other_first_names" value="<?= e($student['other_first_names']) ?>"></label>
            </div>
            <div class="form-grid-3">
                <label>Sexe<select name="gender"><?= select_options(['male' => 'Masculin', 'female' => 'Féminin'], $student['gender'], true) ?></select></label>
                <label>Date de naissance<input type="date" name="birth_date" value="<?= e($student['birth_date']) ?>"></label>
                <label>Lieu de naissance<input name="birth_place" value="<?= e($student['birth_place']) ?>"></label>
            </div>
            <label>N° INE <small>(facultatif)</small><input name="registration_number" value="<?= e($student['registration_number']) ?>"></label>
            <fieldset>
                <legend>Adresse de résidence <small>(si différente de celle de la famille)</small></legend>
                <label>Adresse<input name="address_line1" value="<?= e($student['address_line1']) ?>"></label>
                <label>Complément<input name="address_line2" value="<?= e($student['address_line2']) ?>"></label>
                <div class="form-grid-3">
                    <label>Code postal<input name="postal_code" value="<?= e($student['postal_code']) ?>"></label>
                    <label>Ville<input name="city" value="<?= e($student['city']) ?>"></label>
                    <label>Pays<input name="country" value="<?= e($student['country']) ?>"></label>
                </div>
            </fieldset>
            <label>Famille<select name="family_id"><?= select_options($families, $student['family_id'], true, 'Aucune famille') ?></select></label>
            <button>Enregistrer le dossier</button>
        </section>
        <section>
            <div class="panel">
                <p class="eyebrow">Année en cours</p>
                <h2>Inscription et registre</h2>
                <label>Niveau
                    <select name="class_id" <?= $classes ? '' : 'disabled' ?>>
                        <?= select_options(array_map(fn (array $class): string => (string) ($class['level'] ?: $class['name']), array_column($classes, null, 'id')), $current['class_id'] ?? '', true, 'Non inscrit') ?>
                    </select>
                </label>
                <div class="form-row">
                    <label>Date d’entrée<input type="date" name="entered_on" value="<?= e($current['entered_on'] ?? '') ?>"></label>
                    <label>Date de sortie<input type="date" name="left_on" value="<?= e($current['left_on'] ?? '') ?>"></label>
                </div>
                <label>Établissement précédent<input name="previous_school" value="<?= e($current['previous_school'] ?? '') ?>"></label>
                <label>Nouvel établissement <small>(après la sortie)</small><input name="next_school" value="<?= e($current['next_school'] ?? '') ?>"></label>
            </div>
            <div class="panel">
                <p class="eyebrow">Famille</p>
                <h2>Représentants</h2>
                <?php foreach ($guardians as $guardian): ?>
                    <div class="contact-card">
                        <strong><a href="?page=adult&amp;id=<?= (int) $guardian['id'] ?>"><?= e(adult_display_name($guardian, true)) ?></a></strong>
                        <small><?= e($guardian['relationship_label']) ?> · <?= $guardian['legal_guardian'] ? 'représentant légal' : 'contact' ?> · <?= e(implode(' · ', array_filter([$guardian['email'], phone_display($guardian['phone'])])) ?: 'sans coordonnées') ?></small>
                    </div>
                <?php endforeach; ?>
                <?php if (!$guardians): ?>
                    <p class="muted">Aucun responsable : rattachez l’élève à une famille.</p>
                <?php endif; ?>
                <?php if ($student['family_id']): ?>
                    <a class="button secondary" href="?page=families&amp;family_id=<?= (int) $student['family_id'] ?>">Gérer les responsables</a>
                <?php endif; ?>
            </div>
            <?php if ($enrollments): ?>
                <div class="panel">
                    <p class="eyebrow">Historique</p>
                    <h2>Scolarité</h2>
                    <?php foreach ($enrollments as $enrollment): ?>
                        <p class="list-row">
                            <span><strong><?= e($enrollment['year_name']) ?></strong><small><?= e($enrollment['level'] ?: $enrollment['class_name']) ?></small></span>
                            <small><?= e(trim(($enrollment['entered_on'] ? 'entrée ' . fr_date($enrollment['entered_on']) : '') . ($enrollment['left_on'] ? ' · sortie ' . fr_date($enrollment['left_on']) : ''))) ?></small>
                        </p>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </form>
    <?php
    footer_html();
    exit;
}

/**
 * Archivage, restauration et suppression définitive des élèves.
 */
function render_student_management_page(): never
{
    require_management_mode();
    $students = rows(
        'SELECT s.*,c.level class_name,y.name year_name,f.family_label
         FROM students s
         LEFT JOIN enrollments e ON e.student_id=s.id
         LEFT JOIN classes c ON c.id=e.class_id
         LEFT JOIN school_years y ON y.id=c.school_year_id
         LEFT JOIN families f ON f.id=s.family_id
         WHERE y.active=1 OR y.id IS NULL
         ORDER BY s.active DESC,s.last_name,s.first_name'
    );
    header_html('Gérer les élèves');
    ?>
    <link rel="stylesheet" href="assets/admin.css">
    <link rel="stylesheet" href="assets/student-management.css?v=25">
    <?php render_student_section_nav('student-management'); ?>
    <section class="panel">
        <p class="eyebrow">Administration</p>
        <h2>Suppression et restauration</h2>
        <div class="alert info">Archiver conserve toutes les données et permet une restauration. La poubelle supprime définitivement l’élève, ses notes, ses bulletins et ses autres données associées.</div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Élève</th><th>Classe</th><th>Famille</th><th>État</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($students as $student): ?>
                    <tr>
                        <td><strong><?= e($student['last_name'] . ' ' . $student['first_name']) ?></strong><small><?= e($student['registration_number']) ?></small></td>
                        <td><?= e($student['class_name'] ?: '—') ?><small><?= e($student['year_name'] ?: '') ?></small></td>
                        <td><?= e($student['family_label'] ?: 'Non rattaché') ?></td>
                        <td><span class="tag"><?= $student['active'] ? 'Actif' : 'Archivé' ?></span></td>
                        <td>
                            <span class="table-actions">
                                <form method="post" onsubmit="return confirm('Archiver cet élève ? Il disparaîtra des listes actives mais pourra être restauré.');">
                                    <?= form_action_fields('archive_student') ?>
                                    <input type="hidden" name="student_id" value="<?= (int) $student['id'] ?>">
                                    <button class="icon-button" title="Archiver" aria-label="Archiver" <?= $student['active'] ? '' : 'disabled' ?>><i class="bi bi-archive"></i></button>
                                </form>
                                <form method="post">
                                    <?= form_action_fields('restore_student') ?>
                                    <input type="hidden" name="student_id" value="<?= (int) $student['id'] ?>">
                                    <button class="icon-button" title="Restaurer" aria-label="Restaurer" <?= $student['active'] ? 'disabled' : '' ?>><i class="bi bi-bootstrap-reboot"></i></button>
                                </form>
                                <form method="post" onsubmit="return confirm('Supprimer définitivement cet élève et toutes ses données ? Cette opération est irréversible.');">
                                    <?= form_action_fields('hard_delete_student') ?>
                                    <input type="hidden" name="student_id" value="<?= (int) $student['id'] ?>">
                                    <input type="hidden" name="confirmation" value="SUPPRIMER">
                                    <button class="icon-button danger" title="Supprimer définitivement" aria-label="Supprimer définitivement"><i class="bi bi-trash"></i></button>
                                </form>
                            </span>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php
    footer_html();
    exit;
}

function render_student_section_nav(string $active): void
{
    $links = [
        'students' => 'Élèves',
        'families' => 'Familles et responsables légaux',
        'student-management' => 'Supprimer ou restaurer un élève',
    ];
    ?>
    <nav class="student-section-nav" aria-label="Gestion des élèves">
        <?php foreach ($links as $page => $label): ?>
            <a class="button <?= $page === $active ? '' : 'secondary' ?>" href="?page=<?= e($page) ?>" <?= $page === $active ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php
}

/**
 * Répertoire des élèves de l'année active.
 */
function render_students_page_with_birthdate(): never
{
    require_management_mode();
    $yearId = current_school_year_id();
    $classes = $yearId ? rows('SELECT id,level name FROM classes WHERE school_year_id=? ORDER BY sort_order,level', [$yearId]) : [];
    $students = $yearId
        ? rows(
            'SELECT DISTINCT s.*,c.level class_name,c.sort_order class_sort_order FROM students s
             LEFT JOIN enrollments e ON e.student_id=s.id
             LEFT JOIN classes c ON c.id=e.class_id AND c.school_year_id=?
             WHERE s.active=1 ORDER BY c.sort_order,s.last_name,s.first_name',
            [$yearId]
        )
        : rows('SELECT s.*,NULL class_name,NULL class_sort_order FROM students s WHERE s.active=1 ORDER BY s.last_name,s.first_name');
    $filters = ['all' => 'Tous les dossiers', 'missing-family' => 'Famille manquante', 'missing-ine' => 'INE manquant', 'unassigned' => 'Sans niveau'];
    $status = array_key_exists(get_string('status'), $filters) ? get_string('status') : 'all';
    $levels = array_values(array_unique(array_column($classes, 'name')));
    $level = in_array(get_string('level'), $levels, true) ? get_string('level') : '';
    $students = array_values(array_filter($students, fn (array $student): bool =>
        ($level === '' || $student['class_name'] === $level) && match ($status) {
            'missing-family' => empty($student['family_id']),
            'missing-ine' => empty($student['registration_number']),
            'unassigned' => empty($student['class_name']),
            default => true,
        }
    ));
    header_html('Élèves');
    render_student_section_nav('students');
    ?>
    <div class="registry-layout">
        <section class="registry-surface registry-directory" aria-labelledby="student-directory-title">
            <div class="registry-heading">
                <div>
                    <h2 id="student-directory-title">Répertoire</h2>
                    <p class="registry-count" data-student-count role="status"><?= count($students) ?> élève<?= count($students) !== 1 ? 's' : '' ?></p>
                </div>
                <a class="button" href="#student-enrollment">Inscrire un élève</a>
            </div>
            <div class="registry-toolbar">
                <label for="student-search">Rechercher dans la liste
                    <input id="student-search" type="search" placeholder="Nom, prénom, INE…" data-student-search autocomplete="off">
                </label>
                <form method="get" class="registry-filters">
                    <input type="hidden" name="page" value="students">
                    <label>Niveau<select name="level"><?= select_options(['' => 'Tous les niveaux'] + array_combine($levels, $levels), $level) ?></select></label>
                    <label>État du dossier<select name="status"><?= select_options($filters, $status) ?></select></label>
                    <button class="button secondary">Filtrer</button>
                </form>
            </div>
            <p class="registry-scroll-hint" id="student-table-help">Faites défiler le tableau pour voir toutes les colonnes et les actions.</p>
            <div class="table-wrap registry-table-wrap" role="region" aria-label="Tableau des élèves" aria-describedby="student-table-help" tabindex="0">
                <table data-student-directory data-sortable-table>
                    <thead>
                    <tr>
                        <th scope="col"><button type="button" class="table-sort" data-sort-column="0">Élève <span aria-hidden="true">↕</span></button></th>
                        <th scope="col"><button type="button" class="table-sort" data-sort-column="1" data-sort-type="number">Niveau <span aria-hidden="true">↕</span></button></th>
                        <th scope="col">N° INE</th>
                        <th scope="col">Date de naissance</th>
                        <th scope="col">Actions</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($students as $student): ?>
                        <tr data-student-row>
                            <td data-sort-value="<?= e($student['last_name'] . ' ' . $student['first_name']) ?>"><strong><a href="?page=student-profile&amp;id=<?= (int) $student['id'] ?>"><?= e($student['last_name'] . ' ' . $student['first_name']) ?></a></strong></td>
                            <td data-sort-value="<?= e($student['class_sort_order'] ?? 9999) ?>"><?= e($student['class_name'] ?: 'Non affecté') ?></td>
                            <td><?= e($student['registration_number'] ?: 'En attente') ?></td>
                            <td><?= $student['birth_date'] ? e(fr_date($student['birth_date'])) : 'Non renseignée' ?></td>
                            <td>
                                <span class="table-actions">
                                    <a class="icon-button" href="?page=student-detail&amp;id=<?= (int) $student['id'] ?>" title="Modifier" aria-label="Modifier le dossier de <?= e($student['first_name'] . ' ' . $student['last_name']) ?>"><i class="bi bi-pencil-square" aria-hidden="true"></i></a>
                                    <form method="post" onsubmit="return confirm('Archiver cet élève ? Il pourra être restauré ensuite.')">
                                        <?= form_action_fields('archive_student') ?>
                                        <input type="hidden" name="student_id" value="<?= (int) $student['id'] ?>">
                                        <button class="icon-button danger" title="Archiver" aria-label="Archiver <?= e($student['first_name'] . ' ' . $student['last_name']) ?>"><i class="bi bi-archive" aria-hidden="true"></i></button>
                                    </form>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$students): ?>
                        <tr><td colspan="5" class="empty">Aucun élève pour ce filtre.</td></tr>
                    <?php endif; ?>
                        <tr data-student-no-results hidden><td colspan="5" class="empty">Aucun élève ne correspond à la recherche.</td></tr>
                    </tbody>
                </table>
            </div>
        </section>
        <aside class="registry-enrollment" aria-label="Inscription et import">
            <form class="registry-surface registry-form" id="student-enrollment" method="post" tabindex="-1">
                <h2>Inscrire un élève</h2>
                <?= form_action_fields('add_student') ?>
                <label>N° INE<input name="registration_number"></label>
                <div class="form-row">
                    <label><span>Nom <span class="required-marker" aria-hidden="true">*</span></span><input required name="last_name"></label>
                    <label><span>Prénom <span class="required-marker" aria-hidden="true">*</span></span><input required name="first_name"></label>
                </div>
                <label>Date de naissance<input type="date" name="birth_date"></label>
                <label>
                    <span>Niveau <span class="required-marker" aria-hidden="true">*</span></span>
                    <select required name="class_id" <?= $classes ? '' : 'disabled' ?>><?= select_options(array_column($classes, 'name', 'id'), '') ?></select>
                </label>
                <button <?= $classes ? '' : 'disabled' ?>>Inscrire l’élève</button>
            </form>
            <div class="registry-surface registry-related">
                <h2>Créer une famille avec ses enfants</h2>
                <p>Ajoutez les responsables légaux, puis inscrivez un ou plusieurs enfants depuis le même dossier.</p>
                <a class="button secondary" href="?page=families">Ouvrir les familles</a>
            </div>
            <?php if (can_manage_exchanges()): ?>
                <div class="registry-surface registry-related">
                    <h2>Importer depuis ONDE ou SIECLE</h2>
                    <p>Créez ou mettez à jour les élèves, responsables et inscriptions à partir des exports administratifs.</p>
                    <a class="button secondary" href="?page=administrative-exchange">Échanges administratifs</a>
                </div>
            <?php endif; ?>
        </aside>
    </div>
    <?php
    footer_html();
    exit;
}
