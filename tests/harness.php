<?php

declare(strict_types=1);

/**
 * Harnais de tests automatisés (CLI uniquement) : base SQLite temporaire
 * construite à partir de database/schema.sql. Ne jamais déployer pour l'exécuter
 * sur un serveur web.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$databasePath = sys_get_temp_dir() . '/lgs-ecsc-tests-' . getmypid() . '.sqlite';
@unlink($databasePath);
putenv('APP_ENV=testing');
putenv('DB_CONNECTION=sqlite');
putenv('DB_DATABASE=' . $databasePath);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

$root = dirname(__DIR__);
require $root . '/app/bootstrap.php';
require $root . '/app/query.php';
require $root . '/app/authorization.php';
require $root . '/app/layout.php';
foreach (glob($root . '/app/*.php') ?: [] as $file) {
    require_once $file;
}
require __DIR__ . '/sqlite_schema.php';

foreach (sqlite_schema_statements((string) file_get_contents($root . '/database/schema.sql')) as $statement) {
    db()->exec($statement);
}
db()->exec("INSERT INTO users(id,first_name,last_name,name,login_identifier,password,role,must_change_password) VALUES(1,'Ada','ADMIN','Ada ADMIN','admin','x','admin',0)");
$_SESSION['user'] = one('SELECT * FROM users WHERE id=1');

$GLOBALS['test_failures'] = 0;
$GLOBALS['test_count'] = 0;

function check(bool $condition, string $label): void
{
    $GLOBALS['test_count']++;
    if (!$condition) {
        $GLOBALS['test_failures']++;
        fwrite(STDERR, "ÉCHEC : {$label}\n");
    }
}

function check_throws(callable $operation, string $expected, string $label): void
{
    try {
        $operation();
        check(false, $label . ' (aucune exception)');
    } catch (Throwable $exception) {
        check(str_contains($exception->getMessage(), $expected), $label . ' — message : ' . $exception->getMessage());
    }
}

function finish_tests(): never
{
    global $databasePath;
    @unlink($databasePath);
    printf("%d vérifications, %d échec(s)\n", $GLOBALS['test_count'], $GLOBALS['test_failures']);
    exit($GLOBALS['test_failures'] > 0 ? 1 : 0);
}

/**
 * Jeu de données de base : une année, deux classes, une famille et ses élèves.
 *
 * @return array<string, int>
 */
function seed_school(): array
{
    $year = insert_row('school_years', ['name' => '2026-2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-08-31', 'active' => 1]);
    $cp = insert_row('classes', ['school_year_id' => $year, 'name' => 'CP', 'level' => 'CP', 'education_stage' => 'primary', 'sort_order' => 1]);
    $sixth = insert_row('classes', ['school_year_id' => $year, 'name' => '6e', 'level' => '6E', 'education_stage' => 'middle', 'sort_order' => 2]);
    $family = insert_row('families', ['family_label' => 'Famille MARTIN', 'address_line1' => '1 rue des Écoles', 'postal_code' => '75005', 'city' => 'PARIS']);
    $student = insert_row('students', ['last_name' => 'MARTIN', 'first_name' => 'Léa', 'birth_date' => '2019-04-02', 'family_id' => $family, 'registration_number' => '123456789AB']);
    insert_row('enrollments', ['student_id' => $student, 'class_id' => $cp, 'entered_on' => '2026-09-01']);

    return compact('year', 'cp', 'sixth', 'family', 'student');
}
