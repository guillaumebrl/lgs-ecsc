<?php

declare(strict_types=1);

/**
 * Rend un écran en CLI et signale toute erreur PHP : php tests/render_smoke.php "page=association&tab=board"
 */

require __DIR__ . '/harness.php';

set_error_handler(function (int $level, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $level)) {
        return false;
    }
    fwrite(STDERR, "ERREUR PHP : {$message} ({$file}:{$line})\n");
    exit(2);
});

$school = seed_school();
$parent = family_guardian_save($school['family'], null, ['title' => 'Mme', 'first_name' => 'Claire', 'last_name' => 'Martin', 'email' => 'claire@exemple.fr', 'relationship' => 'Mère', 'legal_guardian' => 1, 'receives_bulletin' => 1]);
$roles = association_roles();
$positions = array_column(association_positions(), null, 'code');
association_save_role_assignment(null, ['guardian_id' => $parent, 'association_role_id' => (int) $roles['active_member']['id'], 'starts_on' => '2026-09-01', 'ends_on' => null]);
association_save_position_assignment(null, ['guardian_id' => $parent, 'association_position_id' => (int) $positions['president']['id'], 'starts_on' => '2026-09-01', 'ends_on' => date('Y-m-d', strtotime('+30 days'))]);
adult_save(null, adult_normalize(['first_name' => 'Claire', 'last_name' => 'MARTIN']));
$stored = store_local_file(__DIR__ . '/fixtures/onde_eleves.csv', 'eleves.csv', 'exchanges/smoke', ['csv']);
$storedGuardians = store_local_file(__DIR__ . '/fixtures/onde_responsables.csv', 'responsables.csv', 'exchanges/smoke', ['csv']);
$runId = insert_row('data_exchange_runs', [
    'connector_code' => 'primary_csv', 'direction' => 'inbound', 'school_year_id' => $school['year'], 'reference_date' => '2026-10-01',
    'user_id' => 1, 'status' => 'uploaded', 'filenames_json' => json_encode_safe(['students' => 'eleves.csv', 'guardians' => 'responsables.csv']),
    'file_checksums_json' => json_encode_safe(['students' => $stored['checksum'], 'guardians' => $storedGuardians['checksum']]),
    'stored_files_json' => json_encode_safe(['students' => $stored['path'], 'guardians' => $storedGuardians['path']]),
    'options_json' => json_encode_safe(['policy' => 'ask']), 'started_at' => now_datetime(),
]);
exchange_run_analyze($runId);
$generic = store_local_file(__DIR__ . '/fixtures/annuaire.csv', 'annuaire.csv', 'exchanges/smoke', ['csv']);
$genericRun = insert_row('data_exchange_runs', [
    'connector_code' => 'generic_tabular', 'direction' => 'inbound', 'user_id' => 1, 'status' => 'mapping', 'reference_date' => '2026-10-01',
    'filenames_json' => '{"source":"annuaire.csv"}', 'file_checksums_json' => '{}', 'stored_files_json' => json_encode_safe(['source' => $generic['path']]),
    'options_json' => '{"policy":"ask"}', 'started_at' => now_datetime(),
]);
db()->prepare("UPDATE guardians SET email='autre@exemple.fr' WHERE id=?")->execute([$parent]);
$organization = insert_row('official_organizations', ['type' => 'rectorate', 'name' => 'Rectorat', 'active' => 1]);
insert_row('official_contacts', ['organization_id' => $organization, 'last_name' => 'X', 'email' => 'x@exemple.fr', 'active' => 1]);
insert_row('official_document_templates', ['school_year_id' => $school['year'], 'name' => 'Suivi', 'body_template' => 'Bonjour', 'active' => 1, 'uploaded_at' => now_datetime()]);
$dispatch = official_dispatch_create($school['year'], '2026-11');
official_dispatch_prepare($dispatch);

parse_str((string) ($argv[1] ?? 'page=association'), $query);
$query = array_map(fn ($value) => str_replace(['{run}', '{generic}', '{adult}', '{student}', '{family}', '{dispatch}'], [(string) $runId, (string) $genericRun, (string) $parent, (string) $school['student'], (string) $school['family'], (string) $dispatch], $value), $query);
$_GET = $query;
$page = $query['page'];
$settings = one('SELECT * FROM settings WHERE id=1');
$flash = null;
$renderers = [
    'association' => 'render_association_page',
    'adult' => 'render_adult_page',
    'administrative-exchange' => 'render_administrative_exchange_page',
    'families' => 'render_families_page',
    'student-detail' => 'render_student_detail_page',
    'students' => 'render_students_page_with_birthdate',
    'student-management' => 'render_student_management_page',
    'settings' => 'render_settings_page',
    'users' => 'render_accounts_page',
];
register_shutdown_function(function (): void {
    $output = (string) ob_get_clean();
    foreach (glob(storage_path('exchanges/smoke/*')) ?: [] as $file) {
        @unlink($file);
    }
    @rmdir(storage_path('exchanges/smoke'));
    foreach (glob(storage_path('official/dispatch-*/*/*')) ?: [] as $file) {
        @unlink($file);
    }
    foreach (glob(storage_path('official/dispatch-*/*')) ?: [] as $dir) {
        @rmdir($dir);
    }
    foreach (glob(storage_path('official/dispatch-*')) ?: [] as $dir) {
        @rmdir($dir);
    }
    if (str_contains($output, 'Fatal error') || str_contains($output, 'Warning:')) {
        fwrite(STDERR, "Sortie suspecte\n");
    }
    file_put_contents(sys_get_temp_dir() . '/smoke.html', $output);
    echo strlen($output) . " octets\n";
});
ob_start();
$renderers[$page]();
