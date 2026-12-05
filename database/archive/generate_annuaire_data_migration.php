<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("CLI uniquement.\n");
}

$socket = $argv[1] ?? '/tmp/lgs-dump-analysis.sock';
$pdo = new PDO('mysql:unix_socket=' . $socket . ';dbname=annuaire;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$people = $pdo->query(
    'SELECT p.*,sp.ine
     FROM people p LEFT JOIN student_profiles sp ON sp.person_id=p.id
     ORDER BY p.id'
)->fetchAll();
$relationships = $pdo->query('SELECT from_person_id,to_person_id FROM person_relationships')->fetchAll();

$parents = [];
$find = static function (int $id) use (&$parents, &$find): int {
    $parents[$id] ??= $id;
    if ($parents[$id] !== $id) $parents[$id] = $find($parents[$id]);
    return $parents[$id];
};
$union = static function (int $a, int $b) use (&$parents, $find): void {
    $ra = $find($a); $rb = $find($b);
    if ($ra !== $rb) $parents[max($ra, $rb)] = min($ra, $rb);
};
foreach ($people as $person) $parents[(int) $person['id']] = (int) $person['id'];
foreach ($relationships as $relationship) $union((int) $relationship['from_person_id'], (int) $relationship['to_person_id']);

$components = [];
foreach ($people as $person) $components[$find((int) $person['id'])][] = $person;
$households = [];
foreach ($components as $component) {
    $children = array_values(array_filter($component, static fn(array $person): bool => $person['person_type'] === 'child'));
    if (!$children) continue;
    $key = min(array_map(static fn(array $person): int => (int) $person['id'], $children));
    foreach ($component as $person) $households[(int) $person['id']] = $key;
}

$q = static fn(mixed $value): string => $value === null || $value === '' ? 'NULL' : $pdo->quote((string) $value);
$rows = [];
foreach ($people as $person) {
    $rows[] = '(' . implode(',', [
        (int) $person['id'], $q($person['person_type']), $households[(int) $person['id']] ?? 'NULL',
        $q($person['title']), $q($person['last_name']), $q($person['birth_name']), $q($person['first_name']),
        $q($person['other_first_names']), $q($person['birth_date']), $q($person['birth_place']), $q($person['email']),
        $q($person['phone']), $q($person['address_line_1']), $q($person['address_line_2']), $q($person['postal_code']),
        $q($person['city']), $q($person['departement']), $q($person['country']), $q($person['notes']),
        $q($person['ine']), $person['deleted_at'] === null ? '1' : '0',
    ]) . ')';
}

$roleRows = [];
foreach ($pdo->query('SELECT ara.person_id,ar.code,DATE(ara.starts_at) starts_on,DATE(ara.ends_at) ends_on,ara.notes FROM association_role_assignments ara JOIN association_roles ar ON ar.id=ara.association_role_id ORDER BY ara.id') as $row) {
    $roleRows[] = '(' . implode(',', [(int) $row['person_id'], $q($row['code']), $q($row['starts_on']), $q($row['ends_on']), $q($row['notes'])]) . ')';
}
$positionRows = [];
foreach ($pdo->query('SELECT apa.person_id,ap.code,DATE(apa.starts_at) starts_on,DATE(apa.ends_at) ends_on,apa.notes FROM association_position_assignments apa JOIN association_positions ap ON ap.id=apa.association_position_id ORDER BY apa.id') as $row) {
    $positionRows[] = '(' . implode(',', [(int) $row['person_id'], $q($row['code']), $q($row['starts_on']), $q($row['ends_on']), $q($row['notes'])]) . ')';
}
$enrollmentRows = [];
foreach ($pdo->query('SELECT sp.person_id,sy.name school_year,gl.code level_code FROM student_assignments sa JOIN student_enrollments se ON se.id=sa.student_enrollment_id JOIN student_profiles sp ON sp.id=se.student_profile_id JOIN school_years sy ON sy.id=se.school_year_id JOIN grade_levels gl ON gl.id=sa.grade_level_id ORDER BY se.school_year_id,sp.person_id') as $row) {
    $enrollmentRows[] = '(' . implode(',', [(int) $row['person_id'], $q($row['school_year']), $q($row['level_code'])]) . ')';
}

echo "-- Migration idempotente générée depuis u738017606_annuaire.sql.\n";
echo "-- Sauvegarder la base avant exécution. Conçue pour u738017606_LGSECSC_V4-2.sql.\n";
echo "START TRANSACTION;\n";
echo "ALTER TABLE guardians ADD COLUMN IF NOT EXISTS legacy_annuaire_person_id BIGINT UNSIGNED NULL, ADD UNIQUE INDEX IF NOT EXISTS uq_guardian_annuaire_person(legacy_annuaire_person_id);\n";
echo "ALTER TABLE students ADD COLUMN IF NOT EXISTS legacy_annuaire_person_id BIGINT UNSIGNED NULL, ADD UNIQUE INDEX IF NOT EXISTS uq_student_annuaire_person(legacy_annuaire_person_id);\n";
echo "ALTER TABLE families ADD COLUMN IF NOT EXISTS legacy_annuaire_household_key BIGINT UNSIGNED NULL, ADD UNIQUE INDEX IF NOT EXISTS uq_family_annuaire_household(legacy_annuaire_household_key);\n";
echo "CREATE TEMPORARY TABLE tmp_annuaire_people(person_id BIGINT UNSIGNED PRIMARY KEY,person_type VARCHAR(10),household_key BIGINT UNSIGNED NULL,title VARCHAR(50),last_name VARCHAR(100),birth_name VARCHAR(100),first_name VARCHAR(100),other_first_names VARCHAR(255),birth_date DATE,birth_place VARCHAR(150),email VARCHAR(190),phone VARCHAR(40),address_line1 VARCHAR(255),address_line2 VARCHAR(255),postal_code VARCHAR(20),city VARCHAR(120),departement VARCHAR(100),country VARCHAR(100),notes TEXT,ine VARCHAR(50),active BOOLEAN);\n";
echo "INSERT INTO tmp_annuaire_people VALUES\n" . implode(",\n", $rows) . ";\n";
echo <<<'SQL'
UPDATE guardians g JOIN tmp_annuaire_people p ON p.person_type='adult' AND UPPER(TRIM(g.last_name))=UPPER(TRIM(p.last_name)) AND UPPER(TRIM(g.first_name))=UPPER(TRIM(p.first_name)) SET g.legacy_annuaire_person_id=p.person_id WHERE g.legacy_annuaire_person_id IS NULL;
INSERT INTO guardians(family_id,title,first_name,last_name,birth_name,birth_date,relationship,email,phone,address_line1,address_line2,postal_code,city,country,notes,legal_guardian,receives_bulletin,display_order,active,legacy_annuaire_person_id)
SELECT NULL,COALESCE(NULLIF(p.title,''),'Autre'),p.first_name,p.last_name,p.birth_name,p.birth_date,'Annuaire',p.email,p.phone,p.address_line1,p.address_line2,p.postal_code,p.city,COALESCE(p.country,'France'),CONCAT_WS('\n',p.notes,IF(p.other_first_names IS NULL,NULL,CONCAT('Autres prénoms : ',p.other_first_names)),IF(p.birth_place IS NULL,NULL,CONCAT('Lieu de naissance : ',p.birth_place)),IF(p.departement IS NULL,NULL,CONCAT('Département : ',p.departement))),0,0,1,p.active,p.person_id
FROM tmp_annuaire_people p LEFT JOIN guardians g ON g.legacy_annuaire_person_id=p.person_id WHERE p.person_type='adult' AND g.id IS NULL;
UPDATE guardians g JOIN tmp_annuaire_people p ON p.person_id=g.legacy_annuaire_person_id SET g.birth_name=COALESCE(g.birth_name,p.birth_name),g.birth_date=COALESCE(g.birth_date,p.birth_date),g.email=COALESCE(g.email,p.email),g.phone=COALESCE(g.phone,p.phone),g.address_line1=COALESCE(g.address_line1,p.address_line1),g.address_line2=COALESCE(g.address_line2,p.address_line2),g.postal_code=COALESCE(g.postal_code,p.postal_code),g.city=COALESCE(g.city,p.city),g.country=COALESCE(g.country,p.country),g.active=p.active;
UPDATE students s JOIN tmp_annuaire_people p ON p.person_type='child' AND ((p.ine IS NOT NULL AND p.ine<>'' AND s.registration_number=p.ine) OR (UPPER(TRIM(s.last_name))=UPPER(TRIM(p.last_name)) AND UPPER(TRIM(s.first_name))=UPPER(TRIM(p.first_name)) AND s.birth_date <=> p.birth_date)) SET s.legacy_annuaire_person_id=p.person_id WHERE s.legacy_annuaire_person_id IS NULL;
INSERT INTO students(registration_number,last_name,first_name,birth_date,family_id,active,legacy_annuaire_person_id)
SELECT p.ine,p.last_name,p.first_name,p.birth_date,NULL,p.active,p.person_id FROM tmp_annuaire_people p LEFT JOIN students s ON s.legacy_annuaire_person_id=p.person_id WHERE p.person_type='child' AND s.id IS NULL;
CREATE TEMPORARY TABLE tmp_annuaire_household_candidates(family_id BIGINT UNSIGNED,household_key BIGINT UNSIGNED);
INSERT INTO tmp_annuaire_household_candidates SELECT g.family_id,p.household_key FROM guardians g JOIN tmp_annuaire_people p ON p.person_id=g.legacy_annuaire_person_id WHERE g.family_id IS NOT NULL AND p.household_key IS NOT NULL;
INSERT INTO tmp_annuaire_household_candidates SELECT s.family_id,p.household_key FROM students s JOIN tmp_annuaire_people p ON p.person_id=s.legacy_annuaire_person_id WHERE s.family_id IS NOT NULL AND p.household_key IS NOT NULL;
UPDATE families f JOIN (SELECT family_id,MIN(household_key) household_key FROM tmp_annuaire_household_candidates GROUP BY family_id) mapped ON mapped.family_id=f.id SET f.legacy_annuaire_household_key=mapped.household_key WHERE f.legacy_annuaire_household_key IS NULL;
INSERT INTO families(family_label,family_situation,addressee_mode,legacy_annuaire_household_key)
SELECT CONCAT('Famille ',GROUP_CONCAT(DISTINCT p.last_name ORDER BY p.last_name SEPARATOR ' / ')),'other','individual_names',p.household_key FROM tmp_annuaire_people p LEFT JOIN families f ON f.legacy_annuaire_household_key=p.household_key WHERE p.household_key IS NOT NULL AND f.id IS NULL GROUP BY p.household_key;
CREATE TEMPORARY TABLE tmp_annuaire_household_addresses AS SELECT household_key,NULLIF(SUBSTRING_INDEX(GROUP_CONCAT(COALESCE(address_line1,'') ORDER BY (address_line1 IS NULL AND postal_code IS NULL AND city IS NULL),person_id SEPARATOR 0x1F),0x1F,1),'') address_line1,NULLIF(SUBSTRING_INDEX(GROUP_CONCAT(COALESCE(address_line2,'') ORDER BY (address_line1 IS NULL AND postal_code IS NULL AND city IS NULL),person_id SEPARATOR 0x1F),0x1F,1),'') address_line2,NULLIF(SUBSTRING_INDEX(GROUP_CONCAT(COALESCE(postal_code,'') ORDER BY (address_line1 IS NULL AND postal_code IS NULL AND city IS NULL),person_id SEPARATOR 0x1F),0x1F,1),'') postal_code,NULLIF(SUBSTRING_INDEX(GROUP_CONCAT(COALESCE(city,'') ORDER BY (address_line1 IS NULL AND postal_code IS NULL AND city IS NULL),person_id SEPARATOR 0x1F),0x1F,1),'') city FROM tmp_annuaire_people WHERE person_type='adult' AND household_key IS NOT NULL GROUP BY household_key;
UPDATE families f JOIN tmp_annuaire_household_addresses a ON a.household_key=f.legacy_annuaire_household_key SET f.address_line1=COALESCE(f.address_line1,a.address_line1),f.address_line2=COALESCE(f.address_line2,a.address_line2),f.postal_code=COALESCE(f.postal_code,a.postal_code),f.city=COALESCE(f.city,a.city);
UPDATE guardians g JOIN tmp_annuaire_people p ON p.person_id=g.legacy_annuaire_person_id JOIN families f ON f.legacy_annuaire_household_key=p.household_key SET g.family_id=COALESCE(g.family_id,f.id),g.legal_guardian=IF(p.household_key IS NULL,g.legal_guardian,1),g.receives_bulletin=IF(p.household_key IS NULL,g.receives_bulletin,1);
UPDATE students s JOIN tmp_annuaire_people p ON p.person_id=s.legacy_annuaire_person_id JOIN families f ON f.legacy_annuaire_household_key=p.household_key SET s.family_id=COALESCE(s.family_id,f.id);
SQL;
echo "\nCREATE TEMPORARY TABLE tmp_annuaire_roles(person_id BIGINT UNSIGNED,role_code VARCHAR(50),starts_on DATE,ends_on DATE,notes TEXT);\nINSERT INTO tmp_annuaire_roles VALUES\n" . implode(",\n", $roleRows) . ";\n";
echo <<<'SQL'
UPDATE association_role_assignments old JOIN guardians g ON g.id=old.guardian_id JOIN tmp_annuaire_roles t ON t.person_id=g.legacy_annuaire_person_id JOIN association_roles ar ON ar.id=old.association_role_id AND ar.code=t.role_code SET old.starts_on=LEAST(old.starts_on,t.starts_on),old.ends_on=IF(old.ends_on IS NULL OR t.ends_on IS NULL,NULL,GREATEST(old.ends_on,t.ends_on)) WHERE (old.ends_on IS NULL OR old.ends_on>=t.starts_on) AND (t.ends_on IS NULL OR t.ends_on>=old.starts_on);
INSERT INTO association_role_assignments(guardian_id,association_role_id,starts_on,ends_on,source,notes)
SELECT g.id,ar.id,t.starts_on,t.ends_on,'migration',t.notes FROM tmp_annuaire_roles t JOIN guardians g ON g.legacy_annuaire_person_id=t.person_id JOIN association_roles ar ON ar.code=t.role_code LEFT JOIN association_role_assignments old ON old.guardian_id=g.id AND old.association_role_id=ar.id AND old.starts_on=t.starts_on AND old.ends_on<=>t.ends_on WHERE old.id IS NULL;
SQL;
echo "\nCREATE TEMPORARY TABLE tmp_annuaire_positions(person_id BIGINT UNSIGNED,position_code VARCHAR(60),starts_on DATE,ends_on DATE,notes TEXT);\nINSERT INTO tmp_annuaire_positions VALUES\n" . implode(",\n", $positionRows) . ";\n";
echo <<<'SQL'
UPDATE association_position_assignments old JOIN guardians g ON g.id=old.guardian_id JOIN tmp_annuaire_positions t ON t.person_id=g.legacy_annuaire_person_id JOIN association_positions ap ON ap.id=old.association_position_id AND ap.code=t.position_code SET old.starts_on=LEAST(old.starts_on,t.starts_on),old.ends_on=IF(old.ends_on IS NULL OR t.ends_on IS NULL,NULL,GREATEST(old.ends_on,t.ends_on)) WHERE (old.ends_on IS NULL OR old.ends_on>=t.starts_on) AND (t.ends_on IS NULL OR t.ends_on>=old.starts_on);
INSERT INTO association_position_assignments(guardian_id,association_position_id,starts_on,ends_on,notes)
SELECT g.id,ap.id,t.starts_on,t.ends_on,t.notes FROM tmp_annuaire_positions t JOIN guardians g ON g.legacy_annuaire_person_id=t.person_id JOIN association_positions ap ON ap.code=t.position_code LEFT JOIN association_position_assignments old ON old.guardian_id=g.id AND old.association_position_id=ap.id AND old.starts_on=t.starts_on AND old.ends_on<=>t.ends_on WHERE old.id IS NULL;
SQL;
echo "\nCREATE TEMPORARY TABLE tmp_annuaire_enrollments(person_id BIGINT UNSIGNED,school_year VARCHAR(20),level_code VARCHAR(20));\nINSERT INTO tmp_annuaire_enrollments VALUES\n" . implode(",\n", $enrollmentRows) . ";\n";
echo <<<'SQL'
INSERT IGNORE INTO enrollments(student_id,class_id)
SELECT s.id,c.id FROM tmp_annuaire_enrollments t JOIN students s ON s.legacy_annuaire_person_id=t.person_id JOIN school_years sy ON sy.name=t.school_year JOIN classes c ON c.school_year_id=sy.id AND UPPER(c.level)=UPPER(t.level_code);
DROP TEMPORARY TABLE tmp_annuaire_enrollments;
DROP TEMPORARY TABLE tmp_annuaire_household_candidates;
DROP TEMPORARY TABLE tmp_annuaire_household_addresses;
DROP TEMPORARY TABLE tmp_annuaire_positions;
DROP TEMPORARY TABLE tmp_annuaire_roles;
DROP TEMPORARY TABLE tmp_annuaire_people;
COMMIT;
SQL;
