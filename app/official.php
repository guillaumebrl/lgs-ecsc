<?php

declare(strict_types=1);

/**
 * Exports officiels : registre mensuel des effectifs (trame XLSX), organismes
 * destinataires (rectorat, mairies) et envois par courriel.
 *
 * La date de référence d'un mois est son dernier jour, bornée par la fin
 * de l'année scolaire. Le fichier n'est produit que sans erreur bloquante.
 */

const OFFICIAL_ORGANIZATION_TYPES = ['rectorate' => 'Rectorat', 'municipality' => 'Mairie', 'other' => 'Autre organisme'];

const OFFICIAL_DISPATCH_STATUSES = [
    'draft' => 'Brouillon',
    'prepared' => 'Prêt à envoyer',
    'partially_sent' => 'Envoi partiel',
    'sent' => 'Envoyé',
    'failed' => 'Échec',
];

/** Colonnes du registre : champ => libellés acceptés dans une trame (normalisés). */
const OFFICIAL_REGISTER_COLUMNS = [
    'number' => ['N°', ['n', 'no', 'num', 'numero']],
    'last_name' => ['Nom', ['nom']],
    'first_name' => ['Prénom', ['prenom']],
    'gender' => ['Sexe', ['sexe']],
    'birth_date' => ['Date de naissance', ['date de naissance']],
    'grade_class' => ['Niveau / classe', ['niveau classe', 'niveau', 'classe']],
    'birth_place' => ['Lieu de naissance', ['lieu de naissance']],
    'previous_school' => ['Établissement scolaire précédent', ['etablissement scolaire precedent', 'etablissement precedent']],
    'representative_names' => ['Nom et prénom', ['nom et prenom', 'responsables legaux']],
    'representative_addresses' => ['Adresse', ['adresse']],
    'representative_postal_codes' => ['CP', ['cp', 'code postal']],
    'representative_cities' => ['Ville', ['ville', 'commune']],
    'representative_phones' => ['Téléphone', ['telephone']],
    'representative_emails' => ['Courriel', ['courriel', 'email', 'e mail']],
    'entered_at' => ['Date d’entrée dans l’établissement', ['date d entree dans l etablissement', 'date d entree']],
    'left_at' => ['Date de sortie de l’établissement', ['date de sortie de l etablissement', 'date de sortie']],
    'next_school' => ['Coordonnées du nouvel établissement de scolarisation', ['coordonnees du nouvel etablissement de scolarisation', 'nouvel etablissement']],
];

const OFFICIAL_MULTILINE_FIELDS = [
    'representative_names', 'representative_addresses', 'representative_postal_codes',
    'representative_cities', 'representative_phones', 'representative_emails',
];

/**
 * @return array<string, list<string>>
 */
function official_header_aliases(): array
{
    return array_map(fn (array $column): array => $column[1], OFFICIAL_REGISTER_COLUMNS);
}

/**
 * Date de référence d'un mois de situation (dernier jour, borné par l'année).
 *
 * @param array<string, mixed> $year
 */
function official_reference_date(array $year, string $month): string
{
    $end = date('Y-m-t', (int) strtotime($month . '-01'));

    return min($end, (string) $year['ends_on']);
}

/**
 * Clé de commune : code postal et ville normalisés.
 */
function official_municipality_key(?string $postalCode, ?string $city): ?string
{
    if (trim((string) $postalCode) === '' || trim((string) $city) === '') {
        return null;
    }

    return mb_strtoupper(str_replace(' ', '', (string) $postalCode)) . '|' . mb_strtoupper(text_comparison($city));
}

/**
 * Lignes du registre des effectifs à une date, avec avertissements et bloqueurs.
 *
 * @param array<string, mixed> $year
 * @return array{rows: list<array<string, mixed>>, warnings: list<string>, blockers: list<string>, checksum: string}
 */
function official_register_build(array $year, string $referenceDate): array
{
    $referenceDate = min($referenceDate, (string) $year['ends_on']);
    $enrollments = rows(
        'SELECT e.*,s.id student_id,s.last_name,s.first_name,s.gender,s.birth_date,s.birth_place,s.family_id,
                s.postal_code s_postal,s.city s_city,c.level,c.name class_name,
                f.address_line1 f_address1,f.address_line2 f_address2,f.postal_code f_postal,f.city f_city
         FROM enrollments e
         JOIN students s ON s.id=e.student_id AND s.active=1
         JOIN classes c ON c.id=e.class_id
         LEFT JOIN families f ON f.id=s.family_id
         WHERE c.school_year_id=? AND (e.entered_on IS NULL OR e.entered_on<=?)
         ORDER BY s.last_name,s.first_name',
        [$year['id'], $referenceDate]
    );
    $history = [];
    foreach (rows('SELECT e.student_id,e.entered_on,e.left_on,e.previous_school,e.next_school,y.starts_on
        FROM enrollments e JOIN classes c ON c.id=e.class_id JOIN school_years y ON y.id=c.school_year_id ORDER BY y.starts_on') as $row) {
        $history[(int) $row['student_id']][] = $row;
    }
    $warnings = [];
    $blockers = [];
    $rows = [];
    foreach ($enrollments as $enrollment) {
        $name = $enrollment['last_name'] . ' ' . $enrollment['first_name'];
        $studentHistory = $history[(int) $enrollment['student_id']] ?? [];
        $first = $studentHistory[0] ?? null;
        $entry = $first ? ($first['entered_on'] ?: $first['starts_on']) : null;
        $exit = $enrollment['left_on'] !== null && $enrollment['left_on'] <= $referenceDate ? $enrollment['left_on'] : null;
        $previousSchool = $first['previous_school'] ?? null;
        $nextSchool = $exit !== null ? $enrollment['next_school'] : null;
        $ownAddress = trim((string) $enrollment['s_postal']) !== '';
        $postalCode = $ownAddress ? $enrollment['s_postal'] : $enrollment['f_postal'];
        $city = $ownAddress ? $enrollment['s_city'] : $enrollment['f_city'];
        if ($first === null || $first['entered_on'] === null) {
            $warnings[] = "{$name} : date d’entrée non renseignée (début d’année retenu).";
        }
        if (official_municipality_key($postalCode, $city) === null) {
            $blockers[] = "{$name} : commune de résidence non renseignée (adresse de l’élève ou de sa famille).";
        }
        if ($previousSchool === null || $previousSchool === '') {
            $warnings[] = "{$name} : établissement précédent non renseigné.";
        }
        if ($exit !== null && ($nextSchool === null || $nextSchool === '')) {
            $warnings[] = "{$name} : nouvel établissement non renseigné après la sortie.";
        }
        $representatives = $enrollment['family_id'] ? array_values(array_filter(
            family_guardian_links((int) $enrollment['family_id']),
            fn (array $link): bool => (bool) $link['legal_guardian']
        )) : [];
        if ($representatives === []) {
            $warnings[] = "{$name} : aucun représentant légal.";
        }
        $lines = fn (callable $value): string => implode("\n", array_map($value, $representatives));
        $rows[] = [
            'student_id' => (int) $enrollment['student_id'],
            'last_name' => mb_strtoupper((string) $enrollment['last_name']),
            'first_name' => (string) $enrollment['first_name'],
            'gender' => match ($enrollment['gender']) {
                'male' => 'M',
                'female' => 'F',
                default => '',
            },
            'birth_date' => fr_date($enrollment['birth_date']),
            'grade_class' => (string) ($enrollment['level'] ?: $enrollment['class_name']),
            'birth_place' => (string) $enrollment['birth_place'],
            'previous_school' => (string) $previousSchool,
            'representative_names' => $lines(fn (array $guardian): string => adult_display_name($guardian)),
            'representative_addresses' => $lines(fn (array $guardian): string => implode(', ', array_filter([
                $guardian['address_line1'] ?: $enrollment['f_address1'],
                $guardian['address_line1'] ? $guardian['address_line2'] : $enrollment['f_address2'],
            ]))),
            'representative_postal_codes' => $lines(fn (array $guardian): string => (string) ($guardian['postal_code'] ?: $enrollment['f_postal'])),
            'representative_cities' => $lines(fn (array $guardian): string => (string) ($guardian['city'] ?: $enrollment['f_city'])),
            'representative_phones' => $lines(fn (array $guardian): string => phone_display($guardian['phone'])),
            'representative_emails' => $lines(fn (array $guardian): string => (string) $guardian['email']),
            'entered_at' => fr_date($entry),
            'left_at' => fr_date($exit),
            'next_school' => (string) $nextSchool,
            'postal_code' => (string) $postalCode,
            'city' => (string) $city,
            'municipality_key' => official_municipality_key($postalCode, $city),
        ];
    }

    return [
        'rows' => $rows,
        'warnings' => array_values(array_unique($warnings)),
        'blockers' => array_values(array_unique($blockers)),
        'checksum' => hash('sha256', json_encode_safe($rows)),
    ];
}

/**
 * Trame active d'une année (la plus récente).
 *
 * @return array<string, mixed>|null
 */
function official_active_template(int $yearId): ?array
{
    return one('SELECT * FROM official_document_templates WHERE school_year_id=? AND active=1 ORDER BY uploaded_at DESC,id DESC LIMIT 1', [$yearId]);
}

/**
 * Produit le fichier XLSX du registre (trame si disponible, sinon présentation standard).
 *
 * @param array<string, mixed> $year
 * @param list<array<string, mixed>> $rows
 */
function official_register_write(array $year, string $month, array $rows, string $destination, ?array $template = null): void
{
    $settings = one('SELECT * FROM settings WHERE id=1') ?? [];
    $schoolName = (string) (($settings['official_name'] ?? '') ?: ($settings['school_name'] ?? ''));
    $replacements = [
        '{school_year}' => (string) $year['name'],
        '{school_name}' => $schoolName,
        '{rne}' => (string) ($settings['rne_uai'] ?? ''),
        '{month}' => fr_month_label($month . '-01'),
    ];
    if ($template !== null && !empty($template['file_path']) && is_file(storage_path($template['file_path']))) {
        spreadsheet_fill_template(storage_path($template['file_path']), $destination, official_header_aliases(), $rows, $replacements, OFFICIAL_MULTILINE_FIELDS);

        return;
    }
    $fields = array_keys(OFFICIAL_REGISTER_COLUMNS);
    $values = array_map(fn (array $row, int $index): array => array_map(
        fn (string $field): string => $field === 'number' ? (string) ($index + 1) : (string) ($row[$field] ?? ''),
        $fields
    ), $rows, array_keys($rows));
    spreadsheet_write_table($destination, 'Effectifs', array_column(OFFICIAL_REGISTER_COLUMNS, 0), $values, [
        'Suivi des effectifs — ' . $schoolName,
        'RNE/UAI ' . $replacements['{rne}'] . ' · ' . $replacements['{month}'] . ' · année ' . $year['name'],
    ]);
}

/**
 * Téléchargement direct du registre (journalisé comme export sortant).
 */
function official_register_download(): never
{
    $year = one('SELECT * FROM school_years WHERE id=?', [(int) get_string('year')]);
    $month = preg_match('/^\d{4}-\d{2}$/', get_string('month')) === 1 ? get_string('month') : '';
    if (!$year || $month === '') {
        http_response_code(400);
        exit('Paramètres invalides');
    }
    $register = official_register_build($year, official_reference_date($year, $month));
    if ($register['blockers'] !== []) {
        http_response_code(409);
        exit('Le registre contient des erreurs bloquantes.');
    }
    $template = official_active_template((int) $year['id']);
    $path = (string) tempnam(sys_get_temp_dir(), 'registre');
    official_register_write($year, $month, $register['rows'], $path, $template);
    $filename = 'Suivi_effectifs_' . file_slug((string) $year['name']) . '_' . $month . '.xlsx';
    insert_row('data_exchange_runs', [
        'connector_code' => 'official_register',
        'direction' => 'outbound',
        'school_year_id' => $year['id'],
        'reference_date' => official_reference_date($year, $month),
        'user_id' => user()['id'] ?? null,
        'status' => 'completed',
        'filenames_json' => json_encode_safe(['result' => $filename]),
        'file_checksums_json' => json_encode_safe(['result' => hash_file('sha256', $path), 'data' => $register['checksum']]),
        'statistics_json' => json_encode_safe(['rows' => count($register['rows']), 'warnings' => count($register['warnings']), 'template' => $template['id'] ?? null]),
        'started_at' => now_datetime(),
        'completed_at' => now_datetime(),
    ]);
    audit('export', 'official_register', (int) $year['id'], null, ['month' => $month, 'rows' => count($register['rows'])]);
    register_shutdown_function(fn () => @unlink($path));
    send_download($path, $filename, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
}

function render_official_register_tab(): void
{
    $years = rows('SELECT * FROM school_years ORDER BY starts_on DESC');
    $yearId = (int) (get_string('year') ?: current_school_year_id());
    $year = array_values(array_filter($years, fn (array $item): bool => (int) $item['id'] === $yearId))[0] ?? null;
    $month = preg_match('/^\d{4}-\d{2}$/', get_string('month')) === 1 ? get_string('month') : date('Y-m');
    ?>
    <form method="get" class="panel date-bar">
        <input type="hidden" name="page" value="administrative-exchange">
        <input type="hidden" name="tab" value="register">
        <label for="register-year">Année scolaire</label>
        <select id="register-year" name="year"><?= select_options(array_column($years, 'name', 'id'), $yearId) ?></select>
        <label for="register-month">Mois de situation</label>
        <input id="register-month" type="month" name="month" value="<?= e($month) ?>">
        <button>Prévisualiser</button>
    </form>
    <?php
    if (!$year) {
        echo '<p class="empty">Créez d’abord une année scolaire.</p>';

        return;
    }
    $referenceDate = official_reference_date($year, $month);
    $register = official_register_build($year, $referenceDate);
    $template = official_active_template((int) $year['id']);
    $byCity = [];
    foreach ($register['rows'] as $row) {
        $byCity[$row['municipality_key'] === null ? 'Commune inconnue' : trim($row['postal_code'] . ' ' . $row['city'])][] = $row;
    }
    ksort($byCity);
    ?>
    <section class="panel">
        <div class="panel-head">
            <div>
                <p class="eyebrow">Situation au <?= e(fr_date($referenceDate)) ?> · <?= e($template ? 'trame « ' . $template['name'] . ' »' : 'présentation standard (aucune trame active)') ?></p>
                <h2><?= count($register['rows']) ?> élève(s) dans le registre</h2>
            </div>
            <?php if ($register['blockers'] === []): ?>
                <a class="button" href="?page=administrative-exchange&amp;tab=register&amp;year=<?= (int) $year['id'] ?>&amp;month=<?= e($month) ?>&amp;download=1">Télécharger le XLSX</a>
            <?php else: ?>
                <button disabled title="Corrigez d’abord les erreurs bloquantes">Télécharger le XLSX</button>
            <?php endif; ?>
        </div>
        <?php if ($register['blockers']): ?>
            <div class="alert error"><strong><?= count($register['blockers']) ?> erreur(s) bloquante(s)</strong><ul><?php foreach ($register['blockers'] as $blocker): ?><li><?= e($blocker) ?></li><?php endforeach; ?></ul></div>
        <?php endif; ?>
        <?php if ($register['warnings']): ?>
            <details class="alert info"><summary><?= count($register['warnings']) ?> avertissement(s)</summary><ul><?php foreach ($register['warnings'] as $warning): ?><li><?= e($warning) ?></li><?php endforeach; ?></ul></details>
        <?php endif; ?>
        <p class="muted">Empreinte des données : <code><?= e(substr($register['checksum'], 0, 16)) ?>…</code></p>
        <?php foreach ($byCity as $city => $rows): ?>
            <h3><?= e($city) ?> — <?= count($rows) ?> élève(s)</h3>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Nom</th><th>Prénom</th><th>Né(e) le</th><th>Classe</th><th>Entrée</th><th>Sortie</th><th>Responsables</th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <td><a href="?page=student-detail&amp;id=<?= (int) $row['student_id'] ?>"><?= e($row['last_name']) ?></a></td>
                            <td><?= e($row['first_name']) ?></td>
                            <td><?= e($row['birth_date']) ?></td>
                            <td><?= e($row['grade_class']) ?></td>
                            <td><?= e($row['entered_at']) ?></td>
                            <td><?= e($row['left_at']) ?></td>
                            <td><?= nl2br(e($row['representative_names'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endforeach; ?>
    </section>
    <?php
}

// ---------------------------------------------------------------------------
// Organismes, contacts et trames
// ---------------------------------------------------------------------------

function handle_official_actions(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    $action = $_POST['action'] ?? '';
    $handled = ['save_official_organization', 'save_official_contact', 'delete_official_contact', 'upload_official_template',
        'toggle_official_template', 'create_official_dispatch', 'prepare_official_dispatch', 'send_official_dispatch', 'retry_sent_copy'];
    if (!in_array($action, $handled, true)) {
        return;
    }
    require_access(can_manage_exchanges());
    $tab = str_contains($action, 'dispatch') || $action === 'retry_sent_copy' ? 'dispatches' : 'organizations';
    $back = 'index.php?page=administrative-exchange&tab=' . $tab;
    try {
        switch ($action) {
            case 'save_official_organization':
                $type = array_key_exists(post_string('type'), OFFICIAL_ORGANIZATION_TYPES) ? post_string('type') : 'other';
                $values = [
                    'type' => $type,
                    'name' => post_string('name') ?: throw new InvalidArgumentException('Le nom de l’organisme est obligatoire.'),
                    'default_service' => post_nullable('default_service'),
                    'municipality_city' => post_nullable('municipality_city') === null ? null : mb_strtoupper(post_string('municipality_city')),
                    'municipality_postal_code' => post_nullable('municipality_postal_code'),
                    'municipality_insee_code' => post_nullable('municipality_insee_code'),
                    'active' => post_bool('active'),
                ];
                if ($type === 'municipality' && ($values['municipality_city'] === null || $values['municipality_postal_code'] === null)) {
                    throw new InvalidArgumentException('Une mairie doit indiquer sa commune et son code postal.');
                }
                $id = post_int('organization_id');
                if ($id) {
                    update_row('official_organizations', $id, $values);
                } else {
                    $id = insert_row('official_organizations', $values);
                }
                audit('save', 'official_organization', $id, null, $values);
                flash('Organisme enregistré.');
                break;
            case 'save_official_contact':
                $email = email_normalize(post_nullable('email'));
                if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    throw new InvalidArgumentException('L’adresse e-mail du contact est invalide.');
                }
                $values = [
                    'organization_id' => post_int('organization_id'),
                    'title' => title_normalize(post_nullable('title')),
                    'last_name' => post_string('last_name') ?: throw new InvalidArgumentException('Le nom du contact est obligatoire.'),
                    'first_name' => post_nullable('first_name'),
                    'position' => post_nullable('position'),
                    'service' => post_nullable('service'),
                    'phone' => phone_normalize(post_nullable('phone')),
                    'email' => $email,
                    'active' => post_bool('active'),
                ];
                $id = post_int('contact_id');
                $id ? update_row('official_contacts', $id, $values) : insert_row('official_contacts', $values);
                flash('Contact enregistré.');
                break;
            case 'delete_official_contact':
                db()->prepare('DELETE FROM official_contacts WHERE id=?')->execute([post_int('contact_id')]);
                flash('Contact supprimé.');
                break;
            case 'upload_official_template':
                official_template_upload();
                flash('Trame enregistrée et validée.');
                break;
            case 'toggle_official_template':
                $template = one('SELECT * FROM official_document_templates WHERE id=?', [post_int('template_id')]);
                if ($template) {
                    update_row('official_document_templates', (int) $template['id'], ['active' => $template['active'] ? 0 : 1]);
                }
                flash('Trame mise à jour.');
                break;
            case 'create_official_dispatch':
                $id = official_dispatch_create(post_int('school_year_id'), post_string('reporting_month'));
                $back .= '&dispatch=' . $id;
                flash('Envoi créé. Préparez-le pour générer les fichiers.');
                break;
            case 'prepare_official_dispatch':
                official_dispatch_prepare(post_int('dispatch_id'));
                $back .= '&dispatch=' . post_int('dispatch_id');
                flash('Fichiers préparés. Vérifiez-les avant l’envoi.');
                break;
            case 'send_official_dispatch':
                $result = official_dispatch_send(post_int('dispatch_id'));
                $back .= '&dispatch=' . post_int('dispatch_id');
                flash($result);
                break;
            case 'retry_sent_copy':
                official_retry_sent_copy(post_int('recipient_id'));
                $back .= '&dispatch=' . post_int('dispatch_id');
                flash('Nouvel essai de copie effectué.');
                break;
        }
    } catch (InvalidArgumentException | RuntimeException $exception) {
        flash($exception->getMessage(), 'error');
    }
    redirect($back);
}

/**
 * Dépose une nouvelle trame XLSX (une nouvelle version n'écrase jamais l'ancienne).
 */
function official_template_upload(): void
{
    $yearId = post_int('school_year_id');
    if (!one('SELECT id FROM school_years WHERE id=?', [$yearId])) {
        throw new InvalidArgumentException('Choisissez l’année scolaire de la trame.');
    }
    $file = null;
    if (($_FILES['template']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $file = store_uploaded_file($_FILES['template'], 'official/templates', ['xlsx']);
        try {
            exchange_check_file_type(storage_path($file['path']), 'xlsx');
            $missing = spreadsheet_template_missing_headers(storage_path($file['path']), official_header_aliases());
            if ($missing !== []) {
                $labels = array_map(fn (string $field): string => OFFICIAL_REGISTER_COLUMNS[$field][0], $missing);
                throw new InvalidArgumentException('Trame refusée, colonnes manquantes : ' . implode(', ', $labels) . '.');
            }
        } catch (InvalidArgumentException | RuntimeException $exception) {
            storage_delete($file['path']);
            throw new InvalidArgumentException($exception->getMessage());
        }
    }
    $body = trim(post_string('body_template'));
    if ($body === '') {
        throw new InvalidArgumentException('Le texte du message est obligatoire.');
    }
    $id = insert_row('official_document_templates', [
        'school_year_id' => $yearId,
        'name' => post_string('name') ?: 'Suivi mensuel des effectifs',
        'version_label' => post_nullable('version_label'),
        'file_path' => $file['path'] ?? null,
        'original_filename' => $file['original'] ?? null,
        'file_checksum' => $file['checksum'] ?? null,
        'subject_template' => post_nullable('subject_template'),
        'body_template' => $body,
        'active' => 1,
        'uploaded_by' => user()['id'] ?? null,
        'uploaded_at' => now_datetime(),
    ]);
    audit('upload', 'official_document_template', $id);
}

function render_official_organizations_tab(): void
{
    $organizations = rows('SELECT * FROM official_organizations ORDER BY type,name');
    $contacts = [];
    foreach (rows('SELECT * FROM official_contacts ORDER BY last_name') as $contact) {
        $contacts[(int) $contact['organization_id']][] = $contact;
    }
    $templates = rows('SELECT t.*,y.name year_name FROM official_document_templates t JOIN school_years y ON y.id=t.school_year_id ORDER BY y.starts_on DESC,t.uploaded_at DESC');
    $years = array_column(rows('SELECT id,name FROM school_years ORDER BY starts_on DESC'), 'name', 'id');
    $settings = one('SELECT * FROM settings WHERE id=1') ?? [];
    ?>
    <?php if (empty($settings['official_name']) || empty($settings['rne_uai'])): ?>
        <div class="alert info">Renseignez le nom officiel et le RNE/UAI de l’établissement dans <a href="?page=settings">Réglages</a> : ils figurent dans les registres et les messages.</div>
    <?php endif; ?>
    <div class="two-col">
        <section class="panel">
            <div class="panel-head">
                <div><p class="eyebrow">Rectorat et mairies des communes de résidence</p><h2>Organismes destinataires</h2></div>
                <button type="button" data-dialog-open="dialog-organization-new">+ Nouvel organisme</button>
            </div>
            <?php if ($organizations): ?>
                <div class="table-wrap">
                    <table class="organization-table">
                        <thead><tr><th>Organisme</th><th>Destinataires</th><th><span class="sr-only">Actions</span></th></tr></thead>
                        <tbody>
                        <?php foreach ($organizations as $organization): ?>
                            <?php $organizationId = (int) $organization['id']; ?>
                            <tr class="<?= $organization['active'] ? '' : 'archived' ?>">
                                <td>
                                    <span class="tag"><?= e(OFFICIAL_ORGANIZATION_TYPES[$organization['type']] ?? $organization['type']) ?></span>
                                    <strong class="block"><?= e($organization['name']) ?></strong>
                                    <small><?= e(trim(($organization['municipality_postal_code'] ?? '') . ' ' . ($organization['municipality_city'] ?? '') . ($organization['default_service'] ? ' · ' . $organization['default_service'] : '')) . ($organization['active'] ? '' : ' · inactif')) ?></small>
                                </td>
                                <td>
                                    <?php foreach ($contacts[$organizationId] ?? [] as $contact): ?>
                                        <div class="recipient-line">
                                            <span><?= e(trim($contact['title'] . ' ' . $contact['first_name'] . ' ' . $contact['last_name'])) ?><small><?= e(implode(' · ', array_filter([$contact['position'], $contact['email'], phone_display($contact['phone']), $contact['active'] ? null : 'inactif']))) ?></small></span>
                                            <form method="post" data-confirm="Supprimer ce destinataire ?"><?= form_action_fields('delete_official_contact') ?><input type="hidden" name="contact_id" value="<?= (int) $contact['id'] ?>"><button class="danger-link" aria-label="Supprimer ce destinataire">Retirer</button></form>
                                        </div>
                                    <?php endforeach; ?>
                                    <?php if (empty($contacts[$organizationId])): ?><span class="error-text small-text">Aucun destinataire : aucun envoi possible.</span><?php endif; ?>
                                </td>
                                <td class="cell-action">
                                    <button type="button" class="secondary small" data-dialog-open="dialog-contact-<?= $organizationId ?>">+ Destinataire</button>
                                    <button type="button" class="row-edit-toggle" data-dialog-open="dialog-organization-<?= $organizationId ?>">Modifier</button>
                                    <?php
                                    render_official_contact_dialog($organization);
                                    render_official_organization_form($organization);
                                    ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="empty">Aucun organisme : ajoutez le rectorat et les mairies des communes de résidence.</p>
            <?php endif; ?>
            <?php render_official_organization_form([]); ?>
        </section>
        <section class="panel">
            <div class="panel-head">
                <div><p class="eyebrow">Registre des effectifs</p><h2>Trames et messages</h2></div>
                <button type="button" class="secondary" data-dialog-open="dialog-template-new">+ Déposer</button>
            </div>
            <?php foreach ($templates as $template): ?>
                <form method="post" class="list-row">
                    <?= form_action_fields('toggle_official_template') ?>
                    <input type="hidden" name="template_id" value="<?= (int) $template['id'] ?>">
                    <span><strong><?= e($template['name']) ?></strong> <?= $template['active'] ? '<span class="tag">active</span>' : '' ?><small><?= e($template['year_name'] . ($template['version_label'] ? ' · v' . $template['version_label'] : '') . ' · ' . ($template['original_filename'] ?: 'présentation standard') . ' · ' . fr_date($template['uploaded_at'])) ?></small></span>
                    <button class="secondary small"><?= $template['active'] ? 'Désactiver' : 'Activer' ?></button>
                </form>
            <?php endforeach; ?>
            <?php if (!$templates): ?><p class="muted">Sans trame, le registre utilise la présentation standard.</p><?php endif; ?>
        </section>
    </div>
    <dialog id="dialog-template-new" class="panel dialog dialog-wide">
        <form method="post" enctype="multipart/form-data">
            <?= form_action_fields('upload_official_template') ?>
            <div class="dialog-head">
                <div><p class="eyebrow">Registre des effectifs</p><h2>Déposer une trame</h2></div>
                <button type="button" class="icon-close" data-dialog-close aria-label="Fermer">×</button>
            </div>
            <div class="form-row">
                <label>Année scolaire<select name="school_year_id"><?= select_options($years, current_school_year_id()) ?></select></label>
                <label>Version <small>(facultative)</small><input name="version_label"></label>
            </div>
            <label>Nom<input name="name" value="Suivi mensuel des effectifs"></label>
            <label class="file-drop">
                <span class="file-drop-label">Trame XLSX officielle <small>(facultative : à défaut, présentation standard)</small></span>
                <input type="file" name="template" accept=".xlsx">
                <span class="file-drop-name" data-file-name>Déposez le fichier ici ou cliquez pour le choisir</span>
            </label>
            <fieldset class="form-section">
                <legend>Message envoyé avec le registre</legend>
                <label>Objet<input name="subject_template" value="Suivi des effectifs – {school_name} – {month}"></label>
                <label>Texte<textarea name="body_template" rows="6" required>Madame, Monsieur,

Veuillez trouver ci-joint le suivi des effectifs de {school_name} pour {month} ({student_count} élève(s) concerné(s) par {organization}).

Bien cordialement,</textarea></label>
                <p class="muted small-text">Marqueurs : {school_name}, {rne}, {school_year}, {month}, {organization}, {student_count}. La trame doit contenir les colonnes : <?= e(implode(', ', array_column(OFFICIAL_REGISTER_COLUMNS, 0))) ?>.</p>
            </fieldset>
            <div class="dialog-actions">
                <span class="push-right"></span>
                <button type="button" class="secondary" data-dialog-close>Annuler</button>
                <button>Valider et enregistrer</button>
            </div>
        </form>
    </dialog>
    <?php
}

/**
 * Dialogue d'ajout d'un destinataire à un organisme.
 *
 * @param array<string, mixed> $organization
 */
function render_official_contact_dialog(array $organization): void
{
    ?>
    <dialog id="dialog-contact-<?= (int) $organization['id'] ?>" class="panel dialog">
        <form method="post">
            <?= form_action_fields('save_official_contact') ?>
            <input type="hidden" name="organization_id" value="<?= (int) $organization['id'] ?>">
            <div class="dialog-head">
                <div><p class="eyebrow"><?= e($organization['name']) ?></p><h2>Ajouter un destinataire</h2></div>
                <button type="button" class="icon-close" data-dialog-close aria-label="Fermer">×</button>
            </div>
            <div class="form-row form-row-title">
                <label>Civilité<input name="title" list="adult-titles-official"></label>
                <label>Nom<input name="last_name" required></label>
            </div>
            <div class="form-row">
                <label>Prénom<input name="first_name"></label>
                <label>Fonction<input name="position" placeholder="Service scolaire, IEN…"></label>
            </div>
            <div class="form-row">
                <label>E-mail<input type="email" name="email" required></label>
                <label>Téléphone<input type="tel" name="phone"></label>
            </div>
            <label class="check"><input type="checkbox" name="active" value="1" checked> Destinataire actif (reçoit les envois)</label>
            <div class="dialog-actions">
                <span class="push-right"></span>
                <button type="button" class="secondary" data-dialog-close>Annuler</button>
                <button>Ajouter</button>
            </div>
        </form>
        <datalist id="adult-titles-official"><option value="Madame"><option value="Monsieur"><option value="Mme"><option value="M."></datalist>
    </dialog>
    <?php
}

/**
 * Dialogue de création ou de modification d'un organisme.
 *
 * @param array<string, mixed> $organization
 */
function render_official_organization_form(array $organization): void
{
    $id = $organization ? 'dialog-organization-' . (int) $organization['id'] : 'dialog-organization-new';
    ?>
    <dialog id="<?= e($id) ?>" class="panel dialog">
        <form method="post" data-organization-form>
            <?= form_action_fields('save_official_organization') ?>
            <input type="hidden" name="organization_id" value="<?= (int) ($organization['id'] ?? 0) ?>">
            <div class="dialog-head">
                <div><p class="eyebrow">Organisme destinataire</p><h2><?= $organization ? 'Modifier l’organisme' : 'Nouvel organisme' ?></h2></div>
                <button type="button" class="icon-close" data-dialog-close aria-label="Fermer">×</button>
            </div>
            <div class="form-row">
                <label>Type<select name="type" data-organization-type><?= select_options(OFFICIAL_ORGANIZATION_TYPES, $organization['type'] ?? 'municipality') ?></select></label>
                <label>Nom<input name="name" required value="<?= e($organization['name'] ?? '') ?>" placeholder="Mairie de Lyon"></label>
            </div>
            <label>Service <small>(facultatif)</small><input name="default_service" value="<?= e($organization['default_service'] ?? '') ?>" placeholder="Service des affaires scolaires"></label>
            <fieldset class="form-section" data-municipality-fields>
                <legend>Commune couverte</legend>
                <p class="muted small-text">Les élèves domiciliés dans cette commune sont joints au registre envoyé à cette mairie.</p>
                <div class="form-grid-3">
                    <label>Code postal<input name="municipality_postal_code" inputmode="numeric" maxlength="5" value="<?= e($organization['municipality_postal_code'] ?? '') ?>"></label>
                    <label>Commune<input name="municipality_city" value="<?= e($organization['municipality_city'] ?? '') ?>"></label>
                    <label>Code INSEE<input name="municipality_insee_code" maxlength="5" value="<?= e($organization['municipality_insee_code'] ?? '') ?>"></label>
                </div>
            </fieldset>
            <label class="check"><input type="checkbox" name="active" value="1" <?= ($organization['active'] ?? 1) ? 'checked' : '' ?>> Organisme actif</label>
            <div class="dialog-actions">
                <span class="push-right"></span>
                <button type="button" class="secondary" data-dialog-close>Annuler</button>
                <button><?= $organization ? 'Enregistrer' : 'Ajouter l’organisme' ?></button>
            </div>
        </form>
    </dialog>
    <?php
}

// ---------------------------------------------------------------------------
// Envois mensuels
// ---------------------------------------------------------------------------

function official_dispatch_create(int $yearId, string $month): int
{
    $year = one('SELECT * FROM school_years WHERE id=?', [$yearId]);
    if (!$year || preg_match('/^\d{4}-\d{2}$/', $month) !== 1) {
        throw new InvalidArgumentException('Choisissez une année et un mois.');
    }
    $first = $month . '-01';
    if (date('Y-m-t', (int) strtotime($first)) < $year['starts_on'] || $first > $year['ends_on']) {
        throw new InvalidArgumentException('Le mois doit appartenir à l’année scolaire.');
    }
    $template = official_active_template($yearId);
    if (!$template) {
        throw new InvalidArgumentException('Déposez d’abord une trame active pour cette année (onglet Organismes).');
    }
    $existing = one('SELECT id FROM official_dispatches WHERE school_year_id=? AND reporting_month=?', [$yearId, $first]);
    if ($existing) {
        return (int) $existing['id'];
    }

    return insert_row('official_dispatches', ['school_year_id' => $yearId, 'reporting_month' => $first, 'template_id' => $template['id'], 'status' => 'draft']);
}

/**
 * @param array<string, string> $values
 */
function official_render_text(string $template, array $values): string
{
    return strtr($template, $values);
}

/**
 * Génère les pièces jointes : une pour chaque rectorat (tous les élèves),
 * une par mairie (élèves résidant dans la commune).
 */
function official_dispatch_prepare(int $dispatchId): void
{
    $dispatch = one('SELECT * FROM official_dispatches WHERE id=?', [$dispatchId]);
    if (!$dispatch) {
        throw new InvalidArgumentException('Envoi introuvable.');
    }
    if (one("SELECT id FROM official_dispatch_recipients WHERE dispatch_id=? AND status='sent'", [$dispatchId])) {
        throw new InvalidArgumentException('Un envoi déjà commencé ne peut plus être régénéré.');
    }
    $year = one('SELECT * FROM school_years WHERE id=?', [$dispatch['school_year_id']]);
    $template = one('SELECT * FROM official_document_templates WHERE id=?', [$dispatch['template_id']]);
    $month = substr((string) $dispatch['reporting_month'], 0, 7);
    $register = official_register_build($year, official_reference_date($year, $month));
    $organizations = rows('SELECT * FROM official_organizations WHERE active=1');
    $blockers = $register['blockers'];
    $rectorates = array_filter($organizations, fn (array $item): bool => $item['type'] === 'rectorate');
    if (!$rectorates) {
        $blockers[] = 'Aucun rectorat actif n’est configuré.';
    }
    $municipalities = [];
    foreach (array_filter($organizations, fn (array $item): bool => $item['type'] === 'municipality') as $organization) {
        $key = official_municipality_key($organization['municipality_postal_code'], $organization['municipality_city']);
        if ($key === null) {
            $blockers[] = "{$organization['name']} : commune ou code postal non renseigné.";
        } elseif (isset($municipalities[$key])) {
            $blockers[] = "Plusieurs mairies actives correspondent à {$organization['municipality_postal_code']} {$organization['municipality_city']}.";
        } else {
            $municipalities[$key] = $organization;
        }
    }
    $rowsByCity = [];
    foreach ($register['rows'] as $row) {
        if ($row['municipality_key'] !== null) {
            $rowsByCity[$row['municipality_key']][] = $row;
        }
    }
    foreach ($rowsByCity as $key => $rows) {
        if (!isset($municipalities[$key])) {
            $blockers[] = "Aucune mairie n’est configurée pour {$rows[0]['postal_code']} {$rows[0]['city']}.";
        }
    }
    $settings = one('SELECT * FROM settings WHERE id=1') ?? [];
    $directory = 'official/dispatch-' . $dispatchId . '/' . date('YmdHis');
    ensure_directory(storage_path($directory));
    transaction(function () use ($dispatchId, $dispatch, $year, $template, $month, $register, $rectorates, $municipalities, $rowsByCity, $blockers, $settings, $directory): void {
        foreach (rows('SELECT attachment_path FROM official_dispatch_recipients WHERE dispatch_id=?', [$dispatchId]) as $old) {
            storage_delete($old['attachment_path']);
        }
        db()->prepare('DELETE FROM official_dispatch_recipients WHERE dispatch_id=?')->execute([$dispatchId]);
        $targets = [];
        foreach ($rectorates as $organization) {
            $targets[] = [$organization, $register['rows']];
        }
        foreach ($municipalities as $key => $organization) {
            if (isset($rowsByCity[$key])) {
                $targets[] = [$organization, $rowsByCity[$key]];
            }
        }
        foreach ($targets as [$organization, $rows]) {
            $emails = array_values(array_unique(array_filter(array_column(
                rows('SELECT email FROM official_contacts WHERE organization_id=? AND active=1', [$organization['id']]),
                'email'
            ))));
            if ($emails === []) {
                $blockers[] = "{$organization['name']} : aucun destinataire actif avec une adresse e-mail.";
            }
            $suffix = $organization['type'] === 'municipality' ? file_slug((string) $organization['municipality_city']) : file_slug((string) $year['name']);
            $relative = $directory . '/' . $organization['id'] . '-Suivi_effectifs_' . $suffix . '_' . $month . '.xlsx';
            official_register_write($year, $month, $rows, storage_path($relative), $template);
            $values = [
                '{month}' => fr_month_label($dispatch['reporting_month']),
                '{school_year}' => (string) $year['name'],
                '{organization}' => (string) $organization['name'],
                '{student_count}' => (string) count($rows),
                '{school_name}' => (string) (($settings['official_name'] ?? '') ?: ($settings['school_name'] ?? '')),
                '{rne}' => (string) ($settings['rne_uai'] ?? ''),
            ];
            insert_row('official_dispatch_recipients', [
                'dispatch_id' => $dispatchId,
                'organization_id' => $organization['id'],
                'recipient_emails_json' => json_encode_safe($emails),
                'student_count' => count($rows),
                'snapshot_json' => json_encode_safe($rows),
                'attachment_path' => $relative,
                'attachment_checksum' => (string) hash_file('sha256', storage_path($relative)),
                'subject' => official_render_text((string) ($template['subject_template'] ?: 'Suivi des effectifs – {school_name} – {month}'), $values),
                'body' => official_render_text((string) $template['body_template'], $values),
                'status' => 'pending',
            ]);
        }
        update_row('official_dispatches', $dispatchId, [
            'status' => 'prepared',
            'prepared_by' => user()['id'] ?? null,
            'prepared_at' => now_datetime(),
            'sent_by' => null,
            'sent_at' => null,
            'snapshot_checksum' => $register['checksum'],
            'warnings_json' => json_encode_safe($register['warnings']),
            'blockers_json' => json_encode_safe(array_values(array_unique($blockers))),
        ]);
        audit('prepare', 'official_dispatch', $dispatchId, null, ['recipients' => count($targets), 'blockers' => count($blockers)]);
    });
}

/**
 * Envoie les messages en attente, après contrôle d'intégrité des données et pièces jointes.
 */
function official_dispatch_send(int $dispatchId): string
{
    $dispatch = one('SELECT * FROM official_dispatches WHERE id=?', [$dispatchId]);
    if (!$dispatch || $dispatch['status'] === 'draft') {
        throw new InvalidArgumentException('Préparez d’abord l’envoi.');
    }
    if (json_decode_array($dispatch['blockers_json']) !== []) {
        throw new InvalidArgumentException('Les anomalies bloquantes doivent être corrigées puis l’envoi préparé de nouveau.');
    }
    $year = one('SELECT * FROM school_years WHERE id=?', [$dispatch['school_year_id']]);
    $current = official_register_build($year, official_reference_date($year, substr((string) $dispatch['reporting_month'], 0, 7)));
    if (!hash_equals((string) $dispatch['snapshot_checksum'], $current['checksum'])) {
        throw new InvalidArgumentException('Les données élèves ont changé depuis la préparation : préparez de nouveau les fichiers.');
    }
    $sent = 0;
    $failed = 0;
    foreach (rows("SELECT * FROM official_dispatch_recipients WHERE dispatch_id=? AND status<>'sent'", [$dispatchId]) as $recipient) {
        $path = storage_path($recipient['attachment_path']);
        try {
            $emails = json_decode_array($recipient['recipient_emails_json']);
            if ($emails === []) {
                throw new RuntimeException('Aucune adresse e-mail destinataire.');
            }
            if (!is_file($path) || !hash_equals($recipient['attachment_checksum'], (string) hash_file('sha256', $path))) {
                throw new RuntimeException('La pièce jointe est absente ou a été modifiée.');
            }
            $message = mail_build_message($emails, $recipient['subject'], $recipient['body'], [[
                'path' => $path,
                'name' => preg_replace('/^\d+-/', '', basename($path)) ?? basename($path),
                'type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ]]);
            mail_send_raw($emails, $message);
        } catch (Throwable $exception) {
            update_row('official_dispatch_recipients', (int) $recipient['id'], ['status' => 'failed', 'error_message' => mb_substr($exception->getMessage(), 0, 2000)]);
            $failed++;
            continue;
        }
        update_row('official_dispatch_recipients', (int) $recipient['id'], ['status' => 'sent', 'sent_at' => now_datetime(), 'error_message' => null]);
        $sent++;
        if (mail_sent_copy_enabled()) {
            official_store_copy((int) $recipient['id'], $message);
        }
    }
    $remaining = (int) (one("SELECT COUNT(*) total FROM official_dispatch_recipients WHERE dispatch_id=? AND status<>'sent'", [$dispatchId])['total'] ?? 0);
    $total = (int) (one('SELECT COUNT(*) total FROM official_dispatch_recipients WHERE dispatch_id=?', [$dispatchId])['total'] ?? 0);
    update_row('official_dispatches', $dispatchId, [
        'status' => $remaining === 0 && $total > 0 ? 'sent' : ($total - $remaining > 0 ? 'partially_sent' : 'failed'),
        'sent_by' => user()['id'] ?? null,
        'sent_at' => $remaining === 0 ? now_datetime() : null,
    ]);
    audit('send', 'official_dispatch', $dispatchId, null, ['sent' => $sent, 'failed' => $failed]);

    return "{$sent} message(s) envoyé(s)" . ($failed ? ", {$failed} échec(s) : consultez le détail." : '.');
}

/**
 * Dépose la copie IMAP ; en cas d'échec, conserve le message pour un nouvel essai.
 */
function official_store_copy(int $recipientId, string $message): void
{
    $relative = 'official/sent-copies/' . $recipientId . '.eml';
    try {
        mail_store_sent_copy($message);
        update_row('official_dispatch_recipients', $recipientId, ['sent_copy_status' => 'stored', 'sent_copy_at' => now_datetime(), 'sent_copy_error' => null]);
        storage_delete($relative);
    } catch (Throwable $exception) {
        ensure_directory(storage_path('official/sent-copies'));
        file_put_contents(storage_path($relative), $message);
        update_row('official_dispatch_recipients', $recipientId, ['sent_copy_status' => 'failed', 'sent_copy_error' => mb_substr($exception->getMessage(), 0, 2000)]);
    }
}

function official_retry_sent_copy(int $recipientId): void
{
    $path = storage_path('official/sent-copies/' . $recipientId . '.eml');
    if (!is_file($path)) {
        throw new InvalidArgumentException('La copie conservée pour un nouvel essai est introuvable.');
    }
    official_store_copy($recipientId, (string) file_get_contents($path));
}

/**
 * Téléchargement d'une pièce jointe préparée (profils habilités uniquement).
 */
function official_dispatch_attachment(int $recipientId): never
{
    $recipient = one('SELECT * FROM official_dispatch_recipients WHERE id=?', [$recipientId]);
    if (!$recipient) {
        http_response_code(404);
        exit('Pièce jointe introuvable');
    }
    audit('download', 'official_dispatch_recipient', $recipientId);
    send_download(storage_path($recipient['attachment_path']), preg_replace('/^\d+-/', '', basename($recipient['attachment_path'])) ?? 'registre.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
}

function render_official_dispatches_tab(): void
{
    $years = rows('SELECT * FROM school_years ORDER BY starts_on DESC');
    $dispatches = rows('SELECT d.*,y.name year_name FROM official_dispatches d JOIN school_years y ON y.id=d.school_year_id ORDER BY d.reporting_month DESC');
    $dispatchId = (int) get_string('dispatch');
    $dispatch = $dispatchId ? one('SELECT d.*,y.name year_name FROM official_dispatches d JOIN school_years y ON y.id=d.school_year_id WHERE d.id=?', [$dispatchId]) : null;
    ?>
    <?php if (!mail_is_configured()): ?>
        <div class="alert info">L’envoi de courriels n’est pas encore configuré : renseignez MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD et MAIL_FROM_ADDRESS dans le fichier .env (voir DEPLOIEMENT_HOSTINGER.md). Les fichiers restent téléchargeables.</div>
    <?php endif; ?>
    <form class="panel date-bar" method="post">
        <?= form_action_fields('create_official_dispatch') ?>
        <strong class="date-bar-title">Nouvel envoi</strong>
        <label for="dispatch-year">Année</label>
        <select id="dispatch-year" name="school_year_id"><?= select_options(array_column($years, 'name', 'id'), current_school_year_id()) ?></select>
        <label for="dispatch-month">Mois de situation</label>
        <input id="dispatch-month" type="month" name="reporting_month" value="<?= e(date('Y-m')) ?>" required>
        <button>Créer l’envoi</button>
    </form>
    <?php if ($dispatch): ?>
        <?php render_official_dispatch_detail($dispatch); ?>
    <?php endif; ?>
    <section class="panel">
        <p class="eyebrow">Mairies et rectorat</p>
        <h2>Envois mensuels</h2>
        <?php if ($dispatches): ?>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Mois</th><th>Année scolaire</th><th>État</th><th>Envoyé le</th><th><span class="sr-only">Ouvrir</span></th></tr></thead>
                    <tbody>
                    <?php foreach ($dispatches as $item): ?>
                        <tr class="<?= $dispatch && (int) $dispatch['id'] === (int) $item['id'] ? 'selected-row' : '' ?>">
                            <td><strong><?= e(fr_month_label($item['reporting_month'])) ?></strong></td>
                            <td><?= e($item['year_name']) ?></td>
                            <td><span class="status-pill status-<?= e($item['status']) ?>"><?= e(OFFICIAL_DISPATCH_STATUSES[$item['status']] ?? $item['status']) ?></span></td>
                            <td><?= e(!empty($item['sent_at']) ? fr_datetime($item['sent_at']) : '—') ?></td>
                            <td class="cell-action"><a class="button secondary small" href="?page=administrative-exchange&amp;tab=dispatches&amp;dispatch=<?= (int) $item['id'] ?>">Ouvrir</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p class="empty">Aucun envoi.</p>
        <?php endif; ?>
    </section>
    <?php
}

/**
 * @param array<string, mixed> $dispatch
 */
function render_official_dispatch_detail(array $dispatch): void
{
    $recipients = rows('SELECT r.*,o.name organization_name,o.type FROM official_dispatch_recipients r JOIN official_organizations o ON o.id=r.organization_id WHERE r.dispatch_id=? ORDER BY o.type DESC,o.name', [$dispatch['id']]);
    $blockers = json_decode_array($dispatch['blockers_json']);
    $warnings = json_decode_array($dispatch['warnings_json']);
    ?>
    <section class="panel">
        <div class="panel-head">
            <div>
                <p class="eyebrow"><?= e($dispatch['year_name']) ?> · <?= e(OFFICIAL_DISPATCH_STATUSES[$dispatch['status']] ?? $dispatch['status']) ?></p>
                <h2>Envoi de <?= e(fr_month_label($dispatch['reporting_month'])) ?></h2>
            </div>
            <div class="table-actions-bar">
                <?php if (!in_array($dispatch['status'], ['sent'], true)): ?>
                    <form method="post"><?= form_action_fields('prepare_official_dispatch') ?><input type="hidden" name="dispatch_id" value="<?= (int) $dispatch['id'] ?>"><button class="secondary"><?= $dispatch['status'] === 'draft' ? 'Préparer les fichiers' : 'Préparer de nouveau' ?></button></form>
                <?php endif; ?>
                <?php if ($dispatch['status'] !== 'draft' && !$blockers && $dispatch['status'] !== 'sent'): ?>
                    <form method="post" data-confirm="Envoyer les messages en attente ?"><?= form_action_fields('send_official_dispatch') ?><input type="hidden" name="dispatch_id" value="<?= (int) $dispatch['id'] ?>"><button>Envoyer</button></form>
                <?php endif; ?>
            </div>
        </div>
        <?php
        $step = match ($dispatch['status']) {
            'draft' => 1,
            'sent' => 3,
            default => 2,
        };
        ?>
        <ol class="stepper">
            <li class="<?= $step > 1 ? 'done' : 'current' ?>">Préparer les fichiers</li>
            <li class="<?= $step > 2 ? 'done' : ($step === 2 ? 'current' : '') ?>">Vérifier les pièces jointes</li>
            <li class="<?= $step === 3 ? 'done' : '' ?>">Envoyer</li>
        </ol>
        <?php if ($blockers): ?>
            <div class="alert error"><strong>Erreurs bloquantes</strong><ul><?php foreach ($blockers as $blocker): ?><li><?= e($blocker) ?></li><?php endforeach; ?></ul></div>
        <?php endif; ?>
        <?php if ($warnings): ?>
            <details class="alert info"><summary><?= count($warnings) ?> avertissement(s)</summary><ul><?php foreach ($warnings as $warning): ?><li><?= e($warning) ?></li><?php endforeach; ?></ul></details>
        <?php endif; ?>
        <?php foreach ($recipients as $recipient): ?>
            <article class="recipient-row">
                <div>
                    <strong><?= e($recipient['organization_name']) ?></strong>
                    <small><?= e(implode(', ', json_decode_array($recipient['recipient_emails_json'])) ?: 'aucun destinataire') ?> · <?= (int) $recipient['student_count'] ?> élève(s)</small>
                    <small><?= e($recipient['subject']) ?></small>
                    <?php if ($recipient['error_message']): ?><small class="error-text"><?= e($recipient['error_message']) ?></small><?php endif; ?>
                    <?php if ($recipient['sent_copy_status'] === 'failed'): ?>
                        <form method="post" class="inline-form"><?= form_action_fields('retry_sent_copy') ?><input type="hidden" name="recipient_id" value="<?= (int) $recipient['id'] ?>"><input type="hidden" name="dispatch_id" value="<?= (int) $dispatch['id'] ?>"><small class="error-text">Copie dans « Envoyés » échouée : <?= e((string) $recipient['sent_copy_error']) ?></small> <button class="danger-link">Réessayer</button></form>
                    <?php endif; ?>
                </div>
                <div class="table-actions-bar">
                    <span class="status-pill status-<?= e($recipient['status']) ?>"><?= e(['pending' => 'En attente', 'sent' => 'Envoyé ' . fr_datetime($recipient['sent_at']), 'failed' => 'Échec'][$recipient['status']] ?? $recipient['status']) ?></span>
                    <a class="button secondary" href="?page=administrative-exchange&amp;tab=dispatches&amp;attachment=<?= (int) $recipient['id'] ?>">Pièce jointe</a>
                </div>
            </article>
        <?php endforeach; ?>
        <?php if (!$recipients && $dispatch['status'] !== 'draft'): ?><p class="muted">Aucun destinataire préparé.</p><?php endif; ?>
    </section>
    <?php
}
