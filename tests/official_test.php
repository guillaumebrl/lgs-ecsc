<?php

declare(strict_types=1);

require __DIR__ . '/harness.php';

$school = seed_school();
$year = one('SELECT * FROM school_years WHERE id=?', [$school['year']]);
db()->prepare("UPDATE settings SET official_name='École Sainte-Charlotte',rne_uai='0690000X' WHERE id=1")->execute();
family_guardian_save($school['family'], null, ['title' => 'Mme', 'first_name' => 'Claire', 'last_name' => 'Martin', 'phone' => '0601020304', 'relationship' => 'Mère', 'legal_guardian' => 1, 'receives_bulletin' => 1]);
family_guardian_save($school['family'], null, ['title' => 'M.', 'first_name' => 'Luc', 'last_name' => 'Martin', 'relationship' => 'Père', 'legal_guardian' => 1, 'receives_bulletin' => 1]);

check(official_reference_date($year, '2026-11') === '2026-11-30', 'date de référence = dernier jour du mois');
check(official_reference_date($year, '2027-09') === '2027-08-31', 'date bornée par la fin d’année');
$register = official_register_build($year, '2026-11-30');
check(count($register['rows']) === 1 && $register['blockers'] === [], 'registre sans bloqueur');
$row = $register['rows'][0];
check($row['representative_names'] === "MARTIN Claire\nMARTIN Luc" && $row['municipality_key'] === '75005|PARIS', 'responsables multi-lignes et commune');
check($row['entered_at'] === '01/09/2026', 'date d’entrée');
check(in_array('MARTIN Léa : établissement précédent non renseigné.', $register['warnings'], true), 'avertissement établissement précédent');

// Présentation standard puis trame officielle.
$path = sys_get_temp_dir() . '/registre-test.xlsx';
official_register_write($year, '2026-11', $register['rows'], $path);
$rows = spreadsheet_read_rows($path);
check(str_contains($rows[0]['values'][0], 'École Sainte-Charlotte') && $rows[2]['values'][1] === 'Nom', 'présentation standard avec titre et en-têtes');
check($rows[3]['values'][1] === 'MARTIN', 'données écrites');

spreadsheet_boot();
$workbook = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
$sheet = $workbook->getActiveSheet();
$sheet->setCellValue('A1', 'Effectifs {school_name} — RNE {rne} — {month}');
$sheet->fromArray(array_column(OFFICIAL_REGISTER_COLUMNS, 0), null, 'A3');
$sheet->fromArray(['1', 'EXEMPLE', 'Jean'], null, 'A4');
$sheet->setCellValue('A6', 'Fait à {school_name}');
$templatePath = sys_get_temp_dir() . '/trame-test.xlsx';
(new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($workbook))->save($templatePath);
check(spreadsheet_template_missing_headers($templatePath, official_header_aliases()) === [], 'trame valide reconnue');
$templateRelative = 'test-trame.xlsx';
copy($templatePath, storage_path($templateRelative));
official_register_write($year, '2026-11', $register['rows'], $path, ['file_path' => $templateRelative, 'id' => 1]);
$rows = spreadsheet_read_rows($path);
check($rows[0]['values'][0] === 'Effectifs École Sainte-Charlotte — RNE 0690000X — Novembre 2026', 'marqueurs remplacés');
check($rows[2]['values'][1] === 'MARTIN' && $rows[2]['values'][0] === '1', 'ligne d’exemple remplacée');
check(str_starts_with($rows[3]['values'][0], 'Fait à'), 'pied de page conservé');
storage_delete($templateRelative);

// Trame incomplète refusée.
$sheet->setCellValue('B3', 'Autre');
(new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($workbook))->save($templatePath);
check(spreadsheet_template_missing_headers($templatePath, official_header_aliases()) !== [], 'trame incomplète refusée (CA-ECH-10)');

// Bloqueur : commune manquante.
db()->prepare('UPDATE families SET postal_code=NULL')->execute();
check(official_register_build($year, '2026-11-30')['blockers'] !== [], 'commune manquante bloquante');
db()->prepare("UPDATE families SET postal_code='75005'")->execute();

// Préparation d'un envoi.
$rectorat = insert_row('official_organizations', ['type' => 'rectorate', 'name' => 'Rectorat de Paris', 'active' => 1]);
insert_row('official_contacts', ['organization_id' => $rectorat, 'last_name' => 'DUPONT', 'email' => 'dsden@exemple.fr', 'active' => 1]);
$mairie = insert_row('official_organizations', ['type' => 'municipality', 'name' => 'Mairie du 5e', 'municipality_postal_code' => '75005', 'municipality_city' => 'PARIS', 'active' => 1]);
insert_row('official_contacts', ['organization_id' => $mairie, 'last_name' => 'MAIRE', 'email' => 'scolaire@exemple.fr', 'active' => 1]);
insert_row('official_document_templates', ['school_year_id' => $year['id'], 'name' => 'Suivi', 'body_template' => 'Bonjour {organization}, {student_count} élève(s) en {month}.', 'active' => 1, 'uploaded_at' => '2026-10-01 10:00:00']);
$dispatchId = official_dispatch_create((int) $year['id'], '2026-11');
official_dispatch_prepare($dispatchId);
$recipients = rows('SELECT * FROM official_dispatch_recipients WHERE dispatch_id=?', [$dispatchId]);
check(count($recipients) === 2, 'un destinataire rectorat et un par mairie');
check($recipients[1]['body'] === 'Bonjour Mairie du 5e, 1 élève(s) en Novembre 2026.' || $recipients[0]['body'] === 'Bonjour Mairie du 5e, 1 élève(s) en Novembre 2026.', 'message personnalisé');
check(json_decode_array(one('SELECT blockers_json FROM official_dispatches WHERE id=?', [$dispatchId])['blockers_json']) === [], 'envoi sans bloqueur');
check(is_file(storage_path($recipients[0]['attachment_path'])), 'pièce jointe générée en stockage privé');
db()->prepare("UPDATE students SET birth_place='Paris'")->execute();
check_throws(fn () => official_dispatch_send($dispatchId), 'ont changé', 'données modifiées après préparation : envoi refusé');
putenv('MAIL_FROM_ADDRESS=secretariat@exemple.fr');
$message = mail_build_message(['dsden@exemple.fr'], 'Suivi – École', 'Corps', [['path' => storage_path($recipients[0]['attachment_path']), 'name' => 'registre.xlsx', 'type' => 'application/octet-stream']]);
check(str_contains($message, 'Content-Disposition: attachment') && str_contains($message, '=?UTF-8?B?'), 'message MIME avec pièce jointe');
foreach ($recipients as $recipient) {
    storage_delete($recipient['attachment_path']);
}
foreach (glob(storage_path('official/dispatch-' . $dispatchId . '/*')) ?: [] as $directory) {
    @rmdir($directory);
}
@rmdir(storage_path('official/dispatch-' . $dispatchId));

finish_tests();
