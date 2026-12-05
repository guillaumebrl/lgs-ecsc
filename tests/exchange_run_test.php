<?php

declare(strict_types=1);

require __DIR__ . '/harness.php';

$school = seed_school();
insert_row('classes', ['school_year_id' => $school['year'], 'name' => 'CE2', 'level' => 'CE2', 'education_stage' => 'primary', 'sort_order' => 3]);

/**
 * Crée un traitement comme le ferait un téléversement.
 */
function create_test_run(int $yearId): int
{
    $students = store_local_file(__DIR__ . '/fixtures/onde_eleves.csv', 'eleves.csv', 'exchanges/test', ['csv']);
    $guardians = store_local_file(__DIR__ . '/fixtures/onde_responsables.csv', 'responsables.csv', 'exchanges/test', ['csv']);
    exchange_check_file_type(storage_path($students['path']), 'csv');

    return insert_row('data_exchange_runs', [
        'connector_code' => 'primary_csv', 'direction' => 'inbound', 'school_year_id' => $yearId, 'reference_date' => '2026-10-01',
        'user_id' => 1, 'status' => 'uploaded',
        'filenames_json' => json_encode_safe(['students' => 'eleves.csv', 'guardians' => 'responsables.csv']),
        'file_checksums_json' => json_encode_safe(['students' => $students['checksum'], 'guardians' => $guardians['checksum']]),
        'stored_files_json' => json_encode_safe(['students' => $students['path'], 'guardians' => $guardians['path']]),
        'options_json' => json_encode_safe(['policy' => 'ask']), 'started_at' => now_datetime(),
    ]);
}

$runId = create_test_run($school['year']);
exchange_run_analyze($runId);
check(exchange_run_find($runId)['status'] === 'ready', 'analyse : prêt à appliquer');
$message = exchange_run_apply($runId, false);
check(str_contains($message, 'Import appliqué'), 'application via le contrôleur');
$run = exchange_run_find($runId);
check($run['status'] === 'completed' && $run['stored_files'] === [], 'traitement terminé et fichiers supprimés');

// Réimport des mêmes fichiers : confirmation exigée.
$second = create_test_run($school['year']);
exchange_run_analyze($second);
check_throws(fn () => exchange_run_apply($second, false), 'déjà été importés', 'réimport identique : confirmation exigée (CA-ECH-09)');
check(str_contains(exchange_run_apply($second, true), 'Import appliqué'), 'réimport confirmé');

// Résolution : différence de valeur puis décision enregistrée.
db()->prepare("UPDATE guardians SET email='autre@exemple.fr' WHERE first_name='Sophie'")->execute();
$third = create_test_run($school['year']);
exchange_run_analyze($third);
$run = exchange_run_find($third);
check($run['status'] === 'needs_resolution', 'différence → à résoudre');
$key = array_key_first($run['plan']['issues']);
exchange_save_decisions($third, ['fields' => [$key => ['email' => 'source']]]);
exchange_run_analyze($third);
check(exchange_run_find($third)['status'] === 'ready', 'décision enregistrée → prêt');
$resolution = one('SELECT * FROM data_exchange_resolutions WHERE run_id=?', [$third]);
check((int) $resolution['resolved_by'] === 1 && $resolution['resolved_at'] !== null, 'décision tracée (opérateur, date) (CA-ECH-08)');

// Plan périmé : la base change entre l'analyse et l'application.
db()->prepare("UPDATE guardians SET phone=NULL WHERE first_name='Marc'")->execute();
check_throws(fn () => exchange_run_apply($third, true), 'ont changé', 'plan périmé refusé et recalculé');
check(exchange_run_find($third)['status'] === 'ready', 'plan recalculé après refus');
exchange_run_apply($third, true);
check(one("SELECT email FROM guardians WHERE first_name='Sophie'")['email'] === 'sophie.bernard@exemple.fr', 'valeur du fichier appliquée');

// Type réel des fichiers.
$fake = sys_get_temp_dir() . '/faux.xlsx';
file_put_contents($fake, 'pas un classeur');
check_throws(fn () => exchange_check_file_type($fake, 'xlsx'), 'ne correspond pas', 'extension usurpée refusée');
@rmdir(storage_path('exchanges/test'));
@rmdir(storage_path('exchanges/run-0'));

finish_tests();
