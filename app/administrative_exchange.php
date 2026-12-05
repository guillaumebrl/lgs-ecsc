<?php

declare(strict_types=1);

/**
 * Module « Échanges administratifs » : cycle sécurisé des imports
 * (téléversé → analysé → à résoudre → prêt → terminé) et accès aux exports officiels.
 */

const EXCHANGE_STATUS_LABELS = [
    'uploaded' => 'Téléversé',
    'mapping' => 'Correspondance à définir',
    'needs_resolution' => 'À résoudre',
    'conflict' => 'Conflits à corriger',
    'ready' => 'Prêt à appliquer',
    'completed' => 'Terminé',
    'failed' => 'Échec',
];

const EXCHANGE_FILE_RETENTION_DAYS = 7;

/**
 * Contrôle le type réel d'un fichier, sans se fier à son seul nom.
 */
function exchange_check_file_type(string $path, string $extension): void
{
    $head = (string) file_get_contents($path, false, null, 0, 512);
    $valid = match ($extension) {
        'xlsx' => str_starts_with($head, "PK\x03\x04"),
        'xml' => str_starts_with(ltrim(preg_replace('/^\xEF\xBB\xBF/', '', $head) ?? ''), '<'),
        'csv' => !str_contains($head, "\0") && !str_starts_with($head, 'PK'),
        default => false,
    };
    if (!$valid) {
        throw new InvalidArgumentException('Le contenu du fichier ne correspond pas à son extension (.' . $extension . ').');
    }
}

/**
 * @return array<string, mixed>|null
 */
function exchange_run_find(int $runId): ?array
{
    $run = one('SELECT * FROM data_exchange_runs WHERE id=?', [$runId]);
    if (!$run) {
        return null;
    }
    foreach (['filenames_json', 'file_checksums_json', 'stored_files_json', 'options_json', 'plan_json', 'statistics_json'] as $field) {
        $run[str_replace('_json', '', $field)] = json_decode_array($run[$field] ?? null);
    }

    return $run;
}

/**
 * Chemins absolus des fichiers conservés d'un traitement.
 *
 * @param array<string, mixed> $run
 * @return array<string, string>
 */
function exchange_run_paths(array $run): array
{
    $paths = [];
    foreach ($run['stored_files'] as $role => $relative) {
        $path = storage_path((string) $relative);
        if (!is_file($path)) {
            throw new InvalidArgumentException('Les fichiers source ont été supprimés : relancez un nouvel import.');
        }
        $paths[$role] = $path;
    }

    return $paths;
}

/**
 * Décisions de résolution enregistrées pour un traitement.
 *
 * @return array<string, array<string, mixed>>
 */
function exchange_run_decisions(int $runId): array
{
    $decisions = [];
    foreach (rows('SELECT source_key,decision_json FROM data_exchange_resolutions WHERE run_id=?', [$runId]) as $row) {
        $decisions[$row['source_key']] = json_decode_array($row['decision_json']);
    }

    return $decisions;
}

/**
 * Recalcule le plan d'un traitement à partir de ses fichiers et décisions.
 *
 * @param array<string, mixed> $run
 * @return array<string, mixed>
 */
function exchange_run_plan(array $run): array
{
    $year = $run['school_year_id'] ? one('SELECT * FROM school_years WHERE id=?', [$run['school_year_id']]) : null;
    $dataset = exchange_parse($run['connector_code'], exchange_run_paths($run), $run['options']);

    return exchange_plan($dataset, [
        'connector' => $run['connector_code'],
        'school_year' => $year,
        'reference_date' => $run['reference_date'] ?: today(),
        'policy' => (string) ($run['options']['policy'] ?? 'ask'),
    ], exchange_run_decisions((int) $run['id']));
}

/**
 * Analyse (ou réanalyse) un traitement et enregistre son plan.
 */
function exchange_run_analyze(int $runId): void
{
    $run = exchange_run_find($runId);
    if (!$run) {
        throw new InvalidArgumentException('Traitement introuvable.');
    }
    try {
        $plan = exchange_run_plan($run);
    } catch (InvalidArgumentException | RuntimeException $exception) {
        update_row('data_exchange_runs', $runId, ['status' => 'failed', 'failure_message' => mb_substr($exception->getMessage(), 0, 2000), 'analyzed_at' => now_datetime()]);
        throw new InvalidArgumentException($exception->getMessage());
    }
    $total = $plan['statistics']['_total'] ?? [];
    $status = ($total['conflict'] ?? 0) > 0 ? 'conflict' : (($total['resolve'] ?? 0) > 0 ? 'needs_resolution' : 'ready');
    update_row('data_exchange_runs', $runId, [
        'status' => $status,
        'plan_json' => json_encode_safe(['operations' => $plan['operations'], 'issues' => $plan['issues']]),
        'plan_fingerprint' => $plan['fingerprint'],
        'statistics_json' => json_encode_safe($plan['statistics']),
        'failure_message' => null,
        'analyzed_at' => now_datetime(),
    ]);
    audit('analyze', 'data_exchange_run', $runId, null, ['status' => $status, 'statistics' => $total]);
}

/**
 * Crée un traitement à partir des fichiers téléversés.
 *
 * @param array<string, array<string, mixed>> $files Entrées $_FILES par rôle.
 */
function exchange_run_create(string $connector, ?int $schoolYearId, string $referenceDate, string $policy, array $files): int
{
    $definition = EXCHANGE_CONNECTORS[$connector] ?? null;
    if ($definition === null) {
        throw new InvalidArgumentException('Choisissez un format d’import.');
    }
    if ($definition['needs_year'] && !$schoolYearId) {
        throw new InvalidArgumentException('Choisissez l’année scolaire concernée.');
    }
    if (!is_iso_date($referenceDate)) {
        throw new InvalidArgumentException('La date de référence est invalide.');
    }
    $runId = insert_row('data_exchange_runs', [
        'connector_code' => $connector,
        'direction' => 'inbound',
        'school_year_id' => $schoolYearId,
        'reference_date' => $referenceDate,
        'user_id' => user()['id'] ?? null,
        'status' => 'uploaded',
        'filenames_json' => '[]',
        'file_checksums_json' => '[]',
        'options_json' => json_encode_safe(['policy' => in_array($policy, ['ask', 'keep', 'source'], true) ? $policy : 'ask']),
        'started_at' => now_datetime(),
    ]);
    $names = [];
    $checksums = [];
    $stored = [];
    try {
        foreach (array_keys($definition['files']) as $role) {
            if (!isset($files[$role]) || ($files[$role]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                throw new InvalidArgumentException('Tous les fichiers attendus doivent être fournis.');
            }
            $file = store_uploaded_file($files[$role], 'exchanges/run-' . $runId, $definition['extensions']);
            exchange_check_file_type(storage_path($file['path']), $file['extension']);
            $names[$role] = $file['original'];
            $checksums[$role] = $file['checksum'];
            $stored[$role] = $file['path'];
        }
    } catch (InvalidArgumentException | RuntimeException $exception) {
        exchange_run_delete_files(['id' => $runId, 'stored_files' => $stored]);
        db()->prepare('DELETE FROM data_exchange_runs WHERE id=?')->execute([$runId]);
        throw new InvalidArgumentException($exception->getMessage());
    }
    update_row('data_exchange_runs', $runId, [
        'filenames_json' => json_encode_safe($names),
        'file_checksums_json' => json_encode_safe($checksums),
        'stored_files_json' => json_encode_safe($stored),
        'status' => $connector === 'generic_tabular' ? 'mapping' : 'uploaded',
    ]);
    audit('upload', 'data_exchange_run', $runId, null, ['connector' => $connector, 'files' => $names, 'checksums' => $checksums]);

    return $runId;
}

/**
 * @param array<string, mixed> $run
 */
function exchange_run_delete_files(array $run): void
{
    foreach ($run['stored_files'] ?? [] as $relative) {
        storage_delete((string) $relative);
    }
    $directory = storage_path('exchanges/run-' . (int) $run['id']);
    if (is_dir($directory)) {
        @rmdir($directory);
    }
}

/**
 * Supprime les fichiers source conservés au-delà de la durée de rétention.
 */
function exchange_purge_old_files(): void
{
    $limit = date('Y-m-d H:i:s', time() - EXCHANGE_FILE_RETENTION_DAYS * 86400);
    foreach (rows("SELECT id,stored_files_json FROM data_exchange_runs WHERE direction='inbound' AND stored_files_json IS NOT NULL AND created_at<?", [$limit]) as $run) {
        exchange_run_delete_files(['id' => $run['id'], 'stored_files' => json_decode_array($run['stored_files_json'])]);
        update_row('data_exchange_runs', (int) $run['id'], ['stored_files_json' => null]);
    }
}

/**
 * Indique si les mêmes fichiers ont déjà été importés avec succès.
 *
 * @param array<string, mixed> $run
 */
function exchange_run_is_repeated(array $run): bool
{
    foreach (rows("SELECT id,file_checksums_json FROM data_exchange_runs WHERE connector_code=? AND status='completed' AND id<>?", [$run['connector_code'], $run['id']]) as $other) {
        $checksums = json_decode_array($other['file_checksums_json']);
        if ($checksums !== [] && array_values($checksums) == array_values($run['file_checksums'])) {
            return true;
        }
    }

    return false;
}

/**
 * Applique un traitement prêt, après vérification que le plan n'est pas périmé.
 */
function exchange_run_apply(int $runId, bool $confirmRepeat): string
{
    $run = exchange_run_find($runId);
    if (!$run || $run['status'] !== 'ready') {
        throw new InvalidArgumentException('Ce traitement n’est pas prêt à être appliqué.');
    }
    if (exchange_run_is_repeated($run) && !$confirmRepeat) {
        throw new InvalidArgumentException('Ces fichiers ont déjà été importés : cochez la confirmation de réimport.');
    }
    $plan = exchange_run_plan($run);
    if (!hash_equals((string) $run['plan_fingerprint'], $plan['fingerprint'])) {
        exchange_run_analyze($runId);
        throw new InvalidArgumentException('Les données ont changé depuis l’analyse : le plan a été recalculé, vérifiez-le avant d’appliquer.');
    }
    try {
        $summary = exchange_apply_plan($plan, $run['connector_code']);
    } catch (Throwable $exception) {
        update_row('data_exchange_runs', $runId, ['status' => 'failed', 'failure_message' => mb_substr($exception->getMessage(), 0, 2000)]);
        audit('apply_failed', 'data_exchange_run', $runId, null, ['message' => $exception->getMessage()]);
        throw new InvalidArgumentException('L’import a échoué et aucune donnée n’a été modifiée : ' . $exception->getMessage());
    }
    exchange_run_delete_files($run);
    update_row('data_exchange_runs', $runId, [
        'status' => 'completed',
        'completed_at' => now_datetime(),
        'stored_files_json' => null,
        'statistics_json' => json_encode_safe($plan['statistics'] + ['_applied' => $summary]),
    ]);
    audit('apply', 'data_exchange_run', $runId, null, $summary);

    return 'Import appliqué : ' . (array_sum($summary) ?: 0) . ' opération(s) enregistrée(s).';
}

/**
 * Enregistre les décisions saisies dans le formulaire de résolution.
 *
 * @param array<string, mixed> $input
 */
function exchange_save_decisions(int $runId, array $input): void
{
    $run = exchange_run_find($runId);
    if (!$run) {
        throw new InvalidArgumentException('Traitement introuvable.');
    }
    $issues = $run['plan']['issues'] ?? [];
    $existing = exchange_run_decisions($runId);
    $decisions = [];
    foreach ((array) ($input['identity'] ?? []) as $key => $choice) {
        $key = (string) $key;
        if (!isset($issues[$key]) || !is_string($choice) || $choice === '') {
            continue;
        }
        $decision = ['identity' => $choice];
        foreach ($issues[$key]['candidates'] ?? [] as $candidate) {
            if ((string) $candidate['id'] === $choice) {
                $decision['snapshot'] = $candidate['snapshot'];
            }
        }
        $decisions[$key] = $decision;
    }
    foreach ((array) ($input['fields'] ?? []) as $key => $fields) {
        $key = (string) $key;
        if (!isset($issues[$key]) || !is_array($fields)) {
            continue;
        }
        $decisions[$key] = ($decisions[$key] ?? []) + ($existing[$key] ?? []);
        if (!empty($issues[$key]['identity'])) {
            $decisions[$key]['identity'] = $issues[$key]['identity'];
        }
        $decisions[$key]['fields'] = array_filter(
            array_map('strval', $fields),
            fn (string $choice): bool => in_array($choice, ['keep', 'source'], true)
        ) + (array) ($existing[$key]['fields'] ?? []);
        $decisions[$key]['snapshot'] ??= $issues[$key]['snapshot'] ?? null;
    }
    foreach ((array) ($input['skip'] ?? []) as $key => $value) {
        $key = (string) $key;
        if ($value !== '1' || $key === '__run__') {
            continue;
        }
        if (str_ends_with($key, '#enrollment')) {
            $base = substr($key, 0, -strlen('#enrollment'));
            $decisions[$base] = ($decisions[$base] ?? $existing[$base] ?? []) + ['enrollment' => 'skip'];
        } else {
            $decisions[$key] = ['identity' => 'skip'];
        }
    }
    transaction(function () use ($runId, $decisions): void {
        foreach ($decisions as $key => $decision) {
            db()->prepare('DELETE FROM data_exchange_resolutions WHERE run_id=? AND source_key=?')->execute([$runId, $key]);
            insert_row('data_exchange_resolutions', [
                'run_id' => $runId,
                'source_key' => mb_substr($key, 0, 190),
                'decision_json' => json_encode_safe($decision),
                'resolved_by' => user()['id'] ?? null,
                'resolved_at' => now_datetime(),
            ]);
        }
        audit('resolve', 'data_exchange_run', $runId, null, ['decisions' => count($decisions)]);
    });
}

function handle_administrative_exchange_actions(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    $action = $_POST['action'] ?? '';
    $handled = ['exchange_upload', 'exchange_mapping', 'exchange_resolve', 'exchange_apply', 'exchange_reanalyze', 'exchange_delete', 'exchange_delete_template'];
    if (!in_array($action, $handled, true)) {
        return;
    }
    require_access(can_manage_exchanges());
    $runId = post_int('run_id');
    $back = 'index.php?page=administrative-exchange' . ($runId ? '&run=' . $runId : '');
    try {
        switch ($action) {
            case 'exchange_upload':
                $runId = exchange_run_create(
                    post_string('connector_code'),
                    post_int('school_year_id') ?: null,
                    post_string('reference_date') ?: today(),
                    post_string('policy'),
                    $_FILES
                );
                if (post_string('connector_code') !== 'generic_tabular') {
                    exchange_run_analyze($runId);
                }
                $back = 'index.php?page=administrative-exchange&run=' . $runId;
                flash('Fichiers reçus et analysés. Aucune donnée n’a encore été modifiée.');
                break;
            case 'exchange_mapping':
                exchange_save_mapping($runId, $_POST);
                flash('Correspondance enregistrée et fichier analysé.');
                break;
            case 'exchange_resolve':
                exchange_save_decisions($runId, $_POST);
                exchange_run_analyze($runId);
                flash('Décisions enregistrées. Le plan a été recalculé.');
                break;
            case 'exchange_reanalyze':
                exchange_run_analyze($runId);
                flash('Plan recalculé.');
                break;
            case 'exchange_apply':
                flash(exchange_run_apply($runId, post_bool('confirm_repeat') === 1));
                break;
            case 'exchange_delete':
                $run = exchange_run_find($runId);
                if ($run && $run['status'] !== 'completed') {
                    exchange_run_delete_files($run);
                    db()->prepare('DELETE FROM data_exchange_runs WHERE id=?')->execute([$runId]);
                    audit('delete', 'data_exchange_run', $runId);
                }
                flash('Traitement supprimé avec ses fichiers.');
                $back = 'index.php?page=administrative-exchange';
                break;
            case 'exchange_delete_template':
                db()->prepare('DELETE FROM data_exchange_mapping_templates WHERE id=? AND user_id=?')->execute([post_int('template_id'), user()['id']]);
                flash('Modèle de correspondance supprimé.');
                break;
        }
    } catch (InvalidArgumentException | RuntimeException $exception) {
        flash($exception->getMessage(), 'error');
    }
    redirect($back);
}

/**
 * Enregistre la correspondance des colonnes d'un tableur, puis analyse.
 *
 * @param array<string, mixed> $input
 */
function exchange_save_mapping(int $runId, array $input): void
{
    $run = exchange_run_find($runId);
    if (!$run || $run['connector_code'] !== 'generic_tabular' || $run['status'] === 'completed') {
        throw new InvalidArgumentException('Traitement introuvable.');
    }
    $mapping = [];
    foreach ((array) ($input['mapping'] ?? []) as $index => $field) {
        if (is_string($field) && $field !== '') {
            $mapping[(int) $index] = $field;
        }
    }
    $options = [
        'policy' => $run['options']['policy'] ?? 'ask',
        'mapping' => $mapping,
        'population' => in_array($input['population'] ?? '', ['adults', 'students', 'column'], true) ? $input['population'] : 'adults',
        'sheet' => is_string($input['sheet'] ?? null) && $input['sheet'] !== '' ? $input['sheet'] : null,
        'header_row' => max(1, min(50, (int) ($input['header_row'] ?? 1))),
    ];
    update_row('data_exchange_runs', $runId, ['options_json' => json_encode_safe($options)]);
    $templateName = text_nullable(is_string($input['template_name'] ?? null) ? $input['template_name'] : null);
    if ($templateName !== null) {
        db()->prepare('DELETE FROM data_exchange_mapping_templates WHERE user_id=? AND name=?')->execute([user()['id'], $templateName]);
        insert_row('data_exchange_mapping_templates', [
            'user_id' => user()['id'],
            'name' => mb_substr($templateName, 0, 150),
            'mapping_json' => json_encode_safe(['headers' => $input['headers'] ?? [], 'mapping' => $mapping]),
            'options_json' => json_encode_safe(array_intersect_key($options, ['population' => 1, 'header_row' => 1])),
        ]);
    }
    exchange_run_analyze($runId);
}

function render_exchange_nav(string $active): void
{
    $tabs = [
        'imports' => 'Imports',
        'register' => 'Registre des effectifs',
        'dispatches' => 'Envois officiels',
        'organizations' => 'Organismes',
    ];
    ?>
    <nav class="module-tabs" aria-label="Échanges administratifs">
        <?php foreach ($tabs as $tab => $label): ?>
            <a class="button <?= $active === $tab ? '' : 'secondary' ?>" href="?page=administrative-exchange&amp;tab=<?= $tab ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
        <a class="button secondary push-right" href="?page=association&amp;tab=directory">Annuaire</a>
    </nav>
    <?php
}

function render_administrative_exchange_page(): never
{
    require_access(can_manage_exchanges());
    exchange_purge_old_files();
    $runId = (int) ($_GET['run'] ?? 0);
    $tab = get_string('tab') ?: 'imports';
    if ($tab === 'register' && in_array(get_string('download'), ['1'], true)) {
        official_register_download();
    }
    if ($tab === 'dispatches' && get_string('attachment') !== '') {
        official_dispatch_attachment((int) get_string('attachment'));
    }
    header_html('Échanges administratifs');
    render_exchange_nav($runId ? 'imports' : $tab);
    if ($runId) {
        render_exchange_run($runId);
    } else {
        match ($tab) {
            'register' => render_official_register_tab(),
            'dispatches' => render_official_dispatches_tab(),
            'organizations' => render_official_organizations_tab(),
            default => render_exchange_imports(),
        };
    }
    footer_html();
    exit;
}

function render_exchange_imports(): void
{
    $years = array_column(rows('SELECT id,name FROM school_years ORDER BY starts_on DESC'), 'name', 'id');
    $runs = rows(
        "SELECT r.*,u.name user_name,y.name year_name FROM data_exchange_runs r
         LEFT JOIN users u ON u.id=r.user_id LEFT JOIN school_years y ON y.id=r.school_year_id
         ORDER BY r.id DESC LIMIT 50"
    );
    $templates = rows('SELECT id,name,created_at FROM data_exchange_mapping_templates WHERE user_id=? ORDER BY name', [user()['id']]);
    $hints = [
        'primary_csv' => 'Exports « Élèves » et « Responsables » de ONDE.',
        'college_bee_xml' => 'Fichiers BEE_ELEVES et BEE_RESPONSABLES de SIECLE.',
        'generic_tabular' => 'Annuaire, liste d’adhérents… vous associez les colonnes ensuite.',
    ];
    $first = array_key_first(EXCHANGE_CONNECTORS);
    ?>
    <form class="panel import-form" method="post" enctype="multipart/form-data" data-exchange-form>
        <?= form_action_fields('exchange_upload') ?>
        <div class="panel-head">
            <div><p class="eyebrow">Nouvel import</p><h2>Importer des fichiers</h2></div>
            <p class="muted small-text">L’analyse ne modifie aucune donnée : vous validez le plan avant toute écriture.</p>
        </div>
        <div class="import-steps">
            <fieldset class="import-step">
                <legend><span class="step-number">1</span> Format</legend>
                <div class="choice-cards">
                    <?php foreach (EXCHANGE_CONNECTORS as $code => $definition): ?>
                        <label class="choice-card">
                            <input type="radio" name="connector_code" value="<?= e($code) ?>" data-exchange-connector
                                   data-needs-year="<?= $definition['needs_year'] ? '1' : '0' ?>" <?= $code === $first ? 'checked' : '' ?> required>
                            <span><strong><?= e($definition['name']) ?></strong><small><?= e($hints[$code] ?? '') ?></small></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <fieldset class="import-step">
                <legend><span class="step-number">2</span> Fichiers</legend>
                <?php foreach (EXCHANGE_CONNECTORS as $code => $definition): ?>
                    <div class="file-group" data-exchange-files="<?= e($code) ?>">
                        <?php foreach ($definition['files'] as $role => $label): ?>
                            <label class="file-drop">
                                <span class="file-drop-label"><?= e($label) ?></span>
                                <input type="file" name="<?= e($role) ?>" accept="<?= e(implode(',', array_map(fn (string $extension): string => '.' . $extension, $definition['extensions']))) ?>">
                                <span class="file-drop-name" data-file-name>Déposez le fichier ici ou cliquez pour le choisir</span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
                <small class="muted">10 Mo maximum par fichier.</small>
            </fieldset>
            <fieldset class="import-step">
                <legend><span class="step-number">3</span> Paramètres</legend>
                <label data-year-field>Année scolaire<select name="school_year_id"><?= select_options($years, current_school_year_id(), true, 'Aucune') ?></select></label>
                <details class="form-more">
                    <summary>Options avancées</summary>
                    <label>Date de référence<input type="date" name="reference_date" value="<?= e(today()) ?>"></label>
                    <label>Si une valeur diffère d’une fiche existante
                        <select name="policy">
                            <?= select_options(['ask' => 'Me demander à chaque fois', 'keep' => 'Conserver la valeur existante', 'source' => 'Prendre la valeur du fichier'], 'ask') ?>
                        </select>
                        <small class="muted">Une date de naissance ou un INE différent demande toujours un choix explicite.</small>
                    </label>
                </details>
                <button class="import-submit">Téléverser et analyser</button>
            </fieldset>
        </div>
    </form>
    <div class="two-col">
        <section class="panel">
            <p class="eyebrow">Historique</p>
            <h2>Traitements</h2>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>N°</th><th>Format</th><th>Fichiers</th><th>État</th><th>Par</th><th>Date</th></tr></thead>
                    <tbody>
                    <?php foreach ($runs as $run): ?>
                        <?php $names = json_decode_array($run['filenames_json']); ?>
                        <tr>
                            <td><a href="?page=administrative-exchange&amp;run=<?= (int) $run['id'] ?>">#<?= (int) $run['id'] ?></a></td>
                            <td><?= e(EXCHANGE_CONNECTORS[$run['connector_code']]['name'] ?? ($run['direction'] === 'outbound' ? 'Export : ' . $run['connector_code'] : $run['connector_code'])) ?><small><?= e($run['year_name'] ?? '') ?></small></td>
                            <td><?= e(implode(', ', $names)) ?></td>
                            <td><a href="?page=administrative-exchange&amp;run=<?= (int) $run['id'] ?>"><span class="status-pill status-<?= e($run['status']) ?>"><?= e(EXCHANGE_STATUS_LABELS[$run['status']] ?? $run['status']) ?></span></a></td>
                            <td><?= e($run['user_name'] ?? '') ?></td>
                            <td><?= e(fr_datetime($run['created_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if (!$runs): ?><p class="empty">Aucun échange pour l’instant.</p><?php endif; ?>
        </section>
        <section class="panel">
            <p class="eyebrow">Tableur libre</p>
            <h2>Mes modèles de correspondance</h2>
            <?php foreach ($templates as $template): ?>
                <form method="post" class="list-row" data-confirm="Supprimer ce modèle ?">
                    <?= form_action_fields('exchange_delete_template') ?>
                    <input type="hidden" name="template_id" value="<?= (int) $template['id'] ?>">
                    <span><?= e($template['name']) ?><small>Créé le <?= e(fr_date(substr((string) $template['created_at'], 0, 10))) ?></small></span>
                    <button class="danger-link">Supprimer</button>
                </form>
            <?php endforeach; ?>
            <?php if (!$templates): ?><p class="muted">Enregistrez une correspondance de colonnes comme modèle lors d’un import « Tableur libre » pour la réutiliser.</p><?php endif; ?>
        </section>
    </div>
    <?php
}

/**
 * @param array<string, mixed> $run
 */
function render_exchange_mapping(array $run): void
{
    try {
        $paths = exchange_run_paths($run);
        $options = $run['options'];
        $table = exchange_read_tabular($paths['source'], $options['sheet'] ?? null, (int) ($options['header_row'] ?? 1));
    } catch (InvalidArgumentException | RuntimeException $exception) {
        echo '<div class="alert error">' . e($exception->getMessage()) . '</div>';

        return;
    }
    $templateId = (int) ($_GET['template'] ?? 0);
    $template = $templateId ? one('SELECT * FROM data_exchange_mapping_templates WHERE id=? AND user_id=?', [$templateId, user()['id']]) : null;
    $mapping = $options['mapping'] ?? null;
    if ($template) {
        $saved = json_decode_array($template['mapping_json']);
        $mapping = [];
        foreach ($table['headers'] as $index => $header) {
            $savedIndex = array_search($header, $saved['headers'] ?? [], true);
            if ($savedIndex !== false && isset($saved['mapping'][$savedIndex])) {
                $mapping[$index] = $saved['mapping'][$savedIndex];
            }
        }
    }
    $mapping ??= exchange_guess_mapping($table['headers']);
    $templates = rows('SELECT id,name FROM data_exchange_mapping_templates WHERE user_id=? ORDER BY name', [user()['id']]);
    ?>
    <form class="panel mapping-form" method="post" data-mapping-form>
        <div class="panel-head">
            <div><p class="eyebrow">Étape 2 sur 3</p><h2>Correspondance des colonnes</h2></div>
            <p class="mapping-summary" data-mapping-summary aria-live="polite"></p>
        </div>
        <?= form_action_fields('exchange_mapping') ?>
        <input type="hidden" name="run_id" value="<?= (int) $run['id'] ?>">
        <div class="filter-grid">
            <?php if ($table['sheets']): ?>
                <label>Feuille<select name="sheet"><?= select_options(array_combine($table['sheets'], $table['sheets']), $options['sheet'] ?? '') ?></select></label>
            <?php endif; ?>
            <label>Ligne d’en-tête<input type="number" min="1" max="50" name="header_row" value="<?= (int) ($options['header_row'] ?? 1) ?>"></label>
            <label>Population
                <select name="population"><?= select_options(['adults' => 'Adultes (annuaire, association)', 'students' => 'Élèves', 'column' => 'Indiquée par une colonne « Type de personne »'], $options['population'] ?? 'adults') ?></select>
            </label>
            <?php if ($templates): ?>
                <label>Appliquer un modèle
                    <select data-nav-select="?page=administrative-exchange&amp;run=<?= (int) $run['id'] ?>&amp;template=">
                        <?= select_options(array_column($templates, 'name', 'id'), $templateId, true, 'Choisir…') ?>
                    </select>
                </label>
            <?php endif; ?>
        </div>
        <div class="table-wrap">
            <table class="mapping-table">
                <thead><tr><th>Colonne du fichier</th><th>Exemples</th><th>Champ de lgs-ecsc</th></tr></thead>
                <tbody>
                <?php foreach ($table['headers'] as $index => $header): ?>
                    <tr data-mapping-row>
                        <td><strong><?= e($header ?: 'Colonne ' . ($index + 1)) ?></strong><input type="hidden" name="headers[<?= $index ?>]" value="<?= e($header) ?>"></td>
                        <td><small><?= e(implode(' · ', array_filter(array_map(fn (array $row): string => (string) ($row['values'][$index] ?? ''), array_slice($table['rows'], 0, 3))))) ?></small></td>
                        <td><select name="mapping[<?= $index ?>]" data-mapping-target><?= select_options(exchange_generic_targets(), $mapping[$index] ?? '', true, 'Ignorer cette colonne') ?></select></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="muted"><?= count($table['rows']) ?> ligne(s) de données. Les colonnes Oui/Non acceptent : Oui, X, 1, Vrai.</p>
        <div class="sticky-actions">
            <label>Enregistrer comme modèle <small>(facultatif)</small><input name="template_name" placeholder="Annuaire association"></label>
            <button>Analyser avec cette correspondance</button>
        </div>
    </form>
    <?php
}

function render_exchange_run(int $runId): void
{
    $run = exchange_run_find($runId);
    if (!$run) {
        echo '<div class="alert error">Traitement introuvable.</div>';

        return;
    }
    $statistics = $run['statistics'];
    $operations = $run['plan']['operations'] ?? [];
    $issues = $run['plan']['issues'] ?? [];
    $actionLabels = exchange_action_labels();
    $entityLabels = exchange_entity_labels();
    $filter = get_string('show') ?: 'changes';
    $visible = array_filter($operations, fn (array $operation): bool => match ($filter) {
        'all' => true,
        'problems' => in_array($operation['action'], ['conflict', 'resolve', 'warning'], true),
        default => !in_array($operation['action'], ['unchanged'], true),
    });
    $definition = EXCHANGE_CONNECTORS[$run['connector_code']] ?? ['name' => $run['connector_code']];
    ?>
    <section class="panel run-header">
        <div>
            <p class="eyebrow">Traitement #<?= $runId ?> · <?= e($definition['name']) ?></p>
            <h2><span class="status-pill status-<?= e($run['status']) ?>"><?= e(EXCHANGE_STATUS_LABELS[$run['status']] ?? $run['status']) ?></span></h2>
            <p class="muted">
                <?php foreach ($run['filenames'] as $role => $name): ?>
                    <?= e($name) ?> <small title="Empreinte SHA-256">(<?= e(substr((string) ($run['file_checksums'][$role] ?? ''), 0, 12)) ?>…)</small><br>
                <?php endforeach; ?>
                Date de référence : <?= e(fr_date($run['reference_date'])) ?>
            </p>
        </div>
        <?php if ($run['status'] !== 'completed'): ?>
            <div class="table-actions-bar">
                <?php if (!in_array($run['status'], ['mapping'], true)): ?>
                    <form method="post"><?= form_action_fields('exchange_reanalyze') ?><input type="hidden" name="run_id" value="<?= $runId ?>"><button class="secondary">Réanalyser</button></form>
                <?php endif; ?>
                <form method="post" onsubmit="return confirm('Supprimer ce traitement et ses fichiers ?');"><?= form_action_fields('exchange_delete') ?><input type="hidden" name="run_id" value="<?= $runId ?>"><button class="secondary">Supprimer</button></form>
            </div>
        <?php endif; ?>
    </section>
    <?php if ($run['failure_message']): ?>
        <div class="alert error"><?= e($run['failure_message']) ?></div>
    <?php endif; ?>
    <?php
    if ($run['status'] === 'mapping') {
        render_exchange_mapping($run);

        return;
    }
    $totals = $statistics['_total'] ?? [];
    ?>
    <div class="stats">
        <?php foreach (['create', 'update', 'resolve', 'conflict'] as $action): ?>
            <article><span><?= e($actionLabels[$action]) ?></span><strong><?= (int) ($totals[$action] ?? 0) ?></strong></article>
        <?php endforeach; ?>
    </div>
    <?php if ($issues || ($totals['conflict'] ?? 0) > 0): ?>
        <?php render_exchange_resolution_form($run, $issues, $operations); ?>
    <?php endif; ?>
    <?php if ($run['status'] === 'ready'): ?>
        <form method="post" class="panel apply-panel" onsubmit="return confirm('Appliquer ce plan ? Les créations et mises à jour seront enregistrées en une seule opération.');">
            <?= form_action_fields('exchange_apply') ?>
            <input type="hidden" name="run_id" value="<?= $runId ?>">
            <div>
                <p class="eyebrow">Étape finale</p>
                <h2>Appliquer le plan</h2>
                <p class="muted">L’application est entièrement transactionnelle. Si les données ont changé depuis l’analyse, le plan est recalculé et l’application est suspendue.</p>
                <?php if (exchange_run_is_repeated($run)): ?>
                    <label class="check alert info"><input type="checkbox" name="confirm_repeat" value="1"> Ces fichiers ont déjà été importés : je confirme vouloir les réimporter.</label>
                <?php endif; ?>
            </div>
            <button class="success-button">Appliquer l’import</button>
        </form>
    <?php endif; ?>
    <section class="panel">
        <div class="panel-head">
            <div><p class="eyebrow">Plan d’opérations</p><h2><?= count($visible) ?> opération(s) affichée(s)</h2></div>
            <div class="table-actions-bar">
                <?php foreach (['changes' => 'Modifications', 'problems' => 'Points d’attention', 'all' => 'Tout'] as $key => $label): ?>
                    <a class="button <?= $filter === $key ? '' : 'secondary' ?>" href="?page=administrative-exchange&amp;run=<?= $runId ?>&amp;show=<?= $key ?>"><?= e($label) ?></a>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="table-wrap">
            <table class="plan-table">
                <thead><tr><th>Type</th><th>Action</th><th>Personne / objet</th><th>Détail</th><th>Source</th></tr></thead>
                <tbody>
                <?php foreach ($visible as $operation): ?>
                    <tr class="action-<?= e($operation['action']) ?>">
                        <td><?= e($entityLabels[$operation['entity']] ?? $operation['entity']) ?></td>
                        <td><span class="action-chip action-<?= e($operation['action']) ?>"><?= e($actionLabels[$operation['action']] ?? $operation['action']) ?></span></td>
                        <td><?= e($operation['label']) ?></td>
                        <td>
                            <?php foreach ($operation['changes'] as $field => [$before, $after]): ?>
                                <small><?= e($field) ?> : <?= e($before ?? '∅') ?> → <strong><?= e($after) ?></strong></small>
                            <?php endforeach; ?>
                            <?php foreach ($operation['messages'] as $message): ?>
                                <small><?= e($message) ?></small>
                            <?php endforeach; ?>
                        </td>
                        <td><small><?= e($operation['source']) ?></small></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php
}

/**
 * Formulaire de résolution des identités, des valeurs et des conflits.
 *
 * @param array<string, mixed> $run
 * @param array<string, array<string, mixed>> $issues
 * @param list<array<string, mixed>> $operations
 */
function render_exchange_resolution_form(array $run, array $issues, array $operations): void
{
    $labels = adult_field_labels() + ['registration_number' => 'INE', 'gender' => 'Sexe'];
    $conflicts = array_filter($operations, fn (array $operation): bool => $operation['action'] === 'conflict');
    ?>
    <?php $fieldIssues = count(array_filter($issues, fn (array $issue): bool => $issue['type'] !== 'identity')); ?>
    <form method="post" class="panel resolution-panel" data-resolution-form>
        <div class="panel-head">
            <div>
                <p class="eyebrow">Étape 2 · décisions de l’opérateur</p>
                <h2>Points à résoudre <span class="badge"><?= count($issues) + count($conflicts) ?></span></h2>
            </div>
            <?php if ($fieldIssues): ?>
                <div class="bulk-choices" role="group" aria-label="Choix groupé pour les valeurs différentes">
                    <span class="muted small-text">Pour toutes les différences :</span>
                    <button type="button" class="secondary small" data-bulk-choice="keep">Conserver l’existant</button>
                    <button type="button" class="secondary small" data-bulk-choice="source">Prendre le fichier</button>
                </div>
            <?php endif; ?>
        </div>
        <?= form_action_fields('exchange_resolve') ?>
        <input type="hidden" name="run_id" value="<?= (int) $run['id'] ?>">
        <?php foreach ($issues as $key => $issue): ?>
            <fieldset class="issue">
                <legend><?= e($issue['label']) ?> <small>— <?= e($issue['entity'] === 'student' ? 'élève' : 'adulte') ?></small></legend>
                <p class="muted"><?= e($issue['message']) ?></p>
                <?php if ($issue['type'] === 'identity'): ?>
                    <p><small>Fichier : <?= e(implode(' · ', array_map(fn (string $field, string $value): string => ($labels[$field] ?? $field) . ' ' . $value, array_keys($issue['source_values']), $issue['source_values']))) ?></small></p>
                    <?php foreach ($issue['candidates'] as $candidate): ?>
                        <label class="check candidate">
                            <input type="radio" name="identity[<?= e($key) ?>]" value="<?= (int) $candidate['id'] ?>">
                            <span>
                                <strong>Rapprocher de <?= e($candidate['label']) ?></strong> <span class="tag">score <?= (int) $candidate['score'] ?></span>
                                <small><?= e(implode(', ', $candidate['reasons'])) ?></small>
                                <?php foreach ($candidate['differences'] as $field => $values): ?>
                                    <small><?= e($labels[$field] ?? $field) ?> : <?= e($values['existing']) ?> ≠ <?= e($values['source']) ?></small>
                                <?php endforeach; ?>
                            </span>
                        </label>
                    <?php endforeach; ?>
                    <label class="check"><input type="radio" name="identity[<?= e($key) ?>]" value="new"> Créer une nouvelle fiche</label>
                    <label class="check"><input type="radio" name="identity[<?= e($key) ?>]" value="skip"> Ignorer cette ligne</label>
                <?php else: ?>
                    <p><small>Fiche existante : <a href="?page=<?= $issue['entity'] === 'student' ? 'student-detail' : 'adult' ?>&amp;id=<?= (int) $issue['target_id'] ?>" target="_blank"><?= e($issue['target_label']) ?></a></small></p>
                    <table class="field-choices">
                        <thead><tr><th>Champ</th><th>Conserver l’existant</th><th>Prendre le fichier</th></tr></thead>
                        <tbody>
                        <?php foreach ($issue['fields'] as $field => $values): ?>
                            <tr>
                                <td><?= e($labels[$field] ?? $field) ?><?= in_array($field, EXCHANGE_SENSITIVE_FIELDS, true) ? ' <span class="tag">sensible</span>' : '' ?></td>
                                <td><label class="choice-pill"><input type="radio" name="fields[<?= e($key) ?>][<?= e($field) ?>]" value="keep" checked> <?= e($values['existing'] !== '' ? $values['existing'] : '(vide)') ?></label></td>
                                <td><label class="choice-pill"><input type="radio" name="fields[<?= e($key) ?>][<?= e($field) ?>]" value="source"> <?= e($values['source'] !== '' ? $values['source'] : '(vide)') ?></label></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </fieldset>
        <?php endforeach; ?>
        <?php if ($conflicts): ?>
            <fieldset class="issue">
                <legend>Conflits</legend>
                <?php if (count($conflicts) > 1): ?>
                    <label class="check bulk-skip"><input type="checkbox" data-check-all="skip"> Ignorer toutes les lignes en conflit</label>
                <?php endif; ?>
                <p class="muted">Corrigez la donnée source ou la base puis réanalysez, ou ignorez la ligne concernée.</p>
                <?php foreach ($conflicts as $operation): ?>
                    <div class="list-row">
                        <span><strong><?= e($operation['label']) ?></strong><small><?= e(implode(' ', $operation['messages'])) ?> · <?= e($operation['source']) ?></small></span>
                        <?php if ($operation['key'] !== '__run__'): ?>
                            <label class="check"><input type="checkbox" name="skip[<?= e($operation['key']) ?>]" value="1" data-check-group="skip"> Ignorer</label>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </fieldset>
        <?php endif; ?>
        <div class="sticky-actions">
            <span class="muted small-text">Les décisions sont enregistrées, puis le plan est recalculé. Rien n’est encore appliqué.</span>
            <button>Enregistrer les décisions et recalculer</button>
        </div>
    </form>
    <?php
}
