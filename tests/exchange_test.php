<?php

declare(strict_types=1);

require __DIR__ . '/harness.php';

$school = seed_school();
insert_row('classes', ['school_year_id' => $school['year'], 'name' => 'CE2', 'level' => 'CE2', 'education_stage' => 'primary', 'sort_order' => 3]);
$year = one('SELECT * FROM school_years WHERE id=?', [$school['year']]);
$fixtures = __DIR__ . '/fixtures';
$context = ['connector' => 'primary_csv', 'school_year' => $year, 'reference_date' => '2026-10-01', 'policy' => 'ask'];

// ONDE : paire CSV.
$dataset = exchange_parse('primary_csv', ['students' => "{$fixtures}/onde_eleves.csv", 'guardians' => "{$fixtures}/onde_responsables.csv"]);
check(count($dataset['students']) === 2 && count($dataset['adults']) === 2 && count($dataset['links']) === 3, 'lecture ONDE (encodage Windows-1252)');
check($dataset['students'][1]['first_name'] === 'Inès', 'accents convertis');
check($dataset['adults'][0]['phone'] === '+33611223344' && $dataset['adults'][0]['title'] === 'Mme', 'normalisation responsable ONDE');
$plan = exchange_plan($dataset, $context);
check(!$plan['blocked'], 'plan ONDE applicable');
check(($plan['statistics']['student']['create'] ?? 0) === 2 && ($plan['statistics']['family']['create'] ?? 0) === 1, 'création de 2 élèves et d’une famille commune');
check(($plan['statistics']['link']['create'] ?? 0) === 2, 'deux liens familiaux (pas de doublon pour la fratrie)');
check(($plan['statistics']['enrollment']['create'] ?? 0) === 2, 'inscriptions CP et CE2');
check((int) one('SELECT COUNT(*) n FROM students')['n'] === 1, 'l’analyse n’écrit rien (CA-ECH-04)');
$summary = exchange_apply_plan($plan, 'primary_csv');
check((int) one('SELECT COUNT(*) n FROM students')['n'] === 3 && (int) one('SELECT COUNT(*) n FROM guardians')['n'] === 2, 'application ONDE');
$hugo = one("SELECT * FROM students WHERE first_name='Hugo'");
check($hugo['family_id'] !== null && family_addressee((int) $hugo['family_id']) !== '', 'élève rattaché à sa famille');
$replan = exchange_plan($dataset, $context);
check(!$replan['blocked'] && !isset($replan['statistics']['_total']['create']) && !isset($replan['statistics']['_total']['update']), 'réimport identique : aucune modification');

// Différence de coordonnées : choix explicite.
db()->prepare("UPDATE guardians SET email='autre@exemple.fr' WHERE first_name='Sophie'")->execute();
$plan = exchange_plan($dataset, $context);
check($plan['blocked'] && count($plan['issues']) === 1, 'valeur différente → résolution demandée');
$key = array_key_first($plan['issues']);
check(isset($plan['issues'][$key]['fields']['email']), 'champ e-mail signalé');
$plan = exchange_plan($dataset, $context, [$key => ['fields' => ['email' => 'source']]]);
check(!$plan['blocked'] && ($plan['statistics']['adult']['update'] ?? 0) === 1, 'décision « prendre la source »');
$plan = exchange_plan($dataset, ['policy' => 'keep'] + $context);
check(!$plan['blocked'], 'politique « conserver l’existant »');

// Plan périmé : empreinte différente après modification.
$before = exchange_plan($dataset, ['policy' => 'keep'] + $context);
db()->prepare("UPDATE students SET birth_place='Lyon' WHERE first_name='Hugo'")->execute();
$after = exchange_plan($dataset, ['policy' => 'keep'] + $context);
check($before['fingerprint'] === $after['fingerprint'], 'champ non concerné : empreinte stable');
db()->prepare("UPDATE guardians SET phone=NULL WHERE first_name='Marc'")->execute();
$after = exchange_plan($dataset, ['policy' => 'keep'] + $context);
check($before['fingerprint'] !== $after['fingerprint'], 'modification concernée : plan périmé (CA-ECH-06)');

// Niveau inexistant : conflit ignorable.
db()->prepare("DELETE FROM enrollments WHERE class_id IN (SELECT id FROM classes WHERE level='CE2')")->execute();
db()->prepare("DELETE FROM classes WHERE level='CE2'")->execute();
$plan = exchange_plan($dataset, ['policy' => 'keep'] + $context);
check($plan['blocked'], 'niveau absent → conflit');
$conflictKey = array_values(array_filter($plan['operations'], fn (array $op): bool => $op['action'] === 'conflict'))[0]['key'];
$studentKey = explode('#', $conflictKey)[0];
$plan = exchange_plan($dataset, ['policy' => 'keep'] + $context, [$studentKey => ['enrollment' => 'skip']]);
check(!$plan['blocked'], 'inscription ignorée sur décision');

// BEE : paire XML, versions et sécurité.
$bee = exchange_parse('college_bee_xml', ['students' => "{$fixtures}/bee_eleves.xml", 'guardians' => "{$fixtures}/bee_responsables.xml"]);
check($bee['students'][0]['grade_code'] === '6E' && $bee['adults'][0]['address_line1'] === '12 rue Haute' && $bee['adults'][0]['address_line2'] === 'Bât. B', 'lecture BEE (MEF, adresse)');
check($bee['links'][0]['relationship'] === 'Mère' && $bee['links'][0]['legal'], 'lien BEE mère et représentant légal');
check_throws(fn () => exchange_parse('college_bee_xml', ['students' => "{$fixtures}/bee_doctype.xml", 'guardians' => "{$fixtures}/bee_responsables.xml"]), 'DTD', 'XML avec DOCTYPE refusé');
$beeContext = ['connector' => 'college_bee_xml'] + $context;
$plan = exchange_plan($bee, $beeContext);
check(!$plan['blocked'], 'plan BEE applicable');
exchange_apply_plan($plan, 'college_bee_xml');
$noe = one("SELECT * FROM students WHERE first_name='Noé'");
check($noe['other_first_names'] === 'Jean' && (int) one('SELECT COUNT(*) n FROM data_exchange_identities')['n'] === 2, 'identifiants source mémorisés');
check(one('SELECT entered_on FROM enrollments WHERE student_id=?', [$noe['id']])['entered_on'] === '2026-09-01', 'date d’entrée importée');
db()->prepare("UPDATE students SET last_name='LEROY-MOREAU' WHERE id=?")->execute([$noe['id']]);
$plan = exchange_plan($bee, ['policy' => 'keep'] + $beeContext);
check(($plan['statistics']['student']['create'] ?? 0) === 0, 'identifiant source prioritaire sur le nom');
$wrongYear = exchange_plan($bee, ['school_year' => ['id' => 99, 'name' => '2030-2031', 'starts_on' => '2030-09-01', 'ends_on' => '2031-08-31']] + $beeContext);
check($wrongYear['blocked'], 'année scolaire différente refusée (CA-ECH-01)');

// Tableur libre : rôles et mandats.
$generic = exchange_parse('generic_tabular', ['source' => "{$fixtures}/annuaire.csv"], [
    'mapping' => [0 => 'last_name', 1 => 'first_name', 2 => 'email', 3 => 'role_active_member', 4 => 'position', 5 => 'assignment_start'],
    'population' => 'adults',
]);
check(count($generic['adults']) === 3, 'lecture tableur libre');
$genericContext = ['connector' => 'generic_tabular', 'school_year' => null] + $context;
$plan = exchange_plan($generic, $genericContext);
$positionConflict = array_values(array_filter($plan['operations'], fn (array $op): bool => $op['entity'] === 'position' && $op['action'] === 'conflict'));
check(count($positionConflict) === 1 && str_contains($positionConflict[0]['messages'][0], 'inconnue'), 'fonction inconnue signalée');
$plan = exchange_plan($generic, $genericContext, [$positionConflict[0]['key'] => ['identity' => 'skip']]);
check(!$plan['blocked'], 'conflit ignoré');
exchange_apply_plan($plan, 'generic_tabular');
$claire = one("SELECT * FROM guardians WHERE first_name='Claire'");
$statuses = association_statuses([(int) $claire['id']], '2026-10-01')[(int) $claire['id']];
check(isset($statuses['active_member'], $statuses['executive_board_member']), 'membre actif et vice-présidente importés');
check(one("SELECT source FROM association_role_assignments WHERE guardian_id=?", [$claire['id']])['source'] === 'import', 'origine « import » tracée');
$plan = exchange_plan($generic, $genericContext, [$positionConflict[0]['key'] => ['identity' => 'skip']]);
check(!isset($plan['statistics']['_total']['create']), 'réimport du tableur : rien à créer');

finish_tests();
