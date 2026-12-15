<?php

declare(strict_types=1);

function require_direction(): void
{
    require_login();
    if (!direction_mode_active() && !principal_mode_active()) {
        flash('Activez le mode Direction ou Professeur principal depuis le tableau de bord.', 'error');
        redirect('index.php?page=dashboard');
    }
}

function handle_direction_actions(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    $action = $_POST['action'] ?? '';
    if (!in_array($action, ['direction_validate_student', 'direction_validate_class', 'direction_unvalidate_student', 'direction_unvalidate_class', 'direction_validate_selected', 'direction_unvalidate_selected'], true)) {
        return;
    }
    require_direction();
    $classId = (int) $_POST['class_id'];
    $periodId = (int) $_POST['period_id'];
    if (!can_manage_class($classId)) {
        http_response_code(403);
        exit('Accès interdit');
    }
    transaction(function () use ($action, $classId, $periodId): void {
        lock_bulletin_level($classId);
        if (in_array($action, ['direction_validate_selected', 'direction_unvalidate_selected'], true)) {
            $studentIds = array_values(array_unique(array_filter(array_map('intval', $_POST['student_ids'] ?? []))));
            $allowedStudents = rows('SELECT student_id FROM enrollments WHERE class_id=?', [$classId]);
            $allowedIds = array_map('intval', array_column($allowedStudents, 'student_id'));
            $studentIds = array_values(array_intersect($studentIds, $allowedIds));
            if (!$studentIds) {
                flash('Sélectionnez au moins un bulletin.', 'error');
            } elseif ($action === 'direction_validate_selected') {
                $statement = db()->prepare('INSERT INTO councils(student_id,class_id,period_id,validated_at,validated_by) VALUES(?,?,?,NOW(),?) ON DUPLICATE KEY UPDATE validated_at=NOW(),validated_by=VALUES(validated_by)');
                foreach ($studentIds as $studentId) {
                    $statement->execute([$studentId, $classId, $periodId, user()['id']]);
                    audit('validate', 'council', $studentId, null, ['class_id' => $classId, 'period_id' => $periodId]);
                }
                flash(count($studentIds) . ' bulletin(s) validé(s).');
            } else {
                $placeholders = implode(',', array_fill(0, count($studentIds), '?'));
                db()->prepare("UPDATE councils SET validated_at=NULL,validated_by=NULL WHERE class_id=? AND period_id=? AND student_id IN ($placeholders)")->execute([$classId, $periodId, ...$studentIds]);
                flash(count($studentIds) . ' bulletin(s) rouvert(s).');
            }
        } elseif ($action === 'direction_unvalidate_student') {
            $studentId = (int) $_POST['student_id'];
            db()->prepare('UPDATE councils SET validated_at=NULL,validated_by=NULL WHERE student_id=? AND class_id=? AND period_id=?')->execute([$studentId, $classId, $periodId]);
            audit('unlock', 'council', $studentId, null, ['class_id' => $classId, 'period_id' => $periodId]);
            flash('Bulletin dévalidé et rouvert aux corrections.');
        } elseif ($action === 'direction_unvalidate_class') {
            db()->prepare('UPDATE councils SET validated_at=NULL,validated_by=NULL WHERE class_id=? AND period_id=?')->execute([$classId, $periodId]);
            audit('unlock_class', 'council', $classId, null, ['period_id' => $periodId]);
            flash('Tous les bulletins du niveau ont été dévalidés.');
        } elseif ($action === 'direction_validate_student') {
            $studentId = (int) $_POST['student_id'];
            db()->prepare('INSERT INTO councils(student_id,class_id,period_id,validated_at,validated_by) VALUES(?,?,?,NOW(),?) ON DUPLICATE KEY UPDATE validated_at=NOW(),validated_by=VALUES(validated_by)')->execute([$studentId, $classId, $periodId, user()['id']]);
            audit('validate', 'council', $studentId, null, ['class_id' => $classId, 'period_id' => $periodId]);
            flash('Bulletin validé.');
        } else {
            $students = rows('SELECT s.id FROM enrollments e JOIN students s ON s.id=e.student_id WHERE e.class_id=? AND s.active=1', [$classId]);
            $stmt = db()->prepare('INSERT INTO councils(student_id,class_id,period_id,validated_at,validated_by) VALUES(?,?,?,NOW(),?) ON DUPLICATE KEY UPDATE validated_at=NOW(),validated_by=VALUES(validated_by)');
            foreach ($students as $student) {
                $stmt->execute([$student['id'], $classId, $periodId, user()['id']]);
                audit('validate', 'council', (int) $student['id'], null, ['class_id' => $classId, 'period_id' => $periodId]);
            }
            flash(count($students) . ' bulletin(s) validé(s).');
        }
    });
    redirect('index.php?page=documents&section=bulletins&class_id=' . $classId . '&period_id=' . $periodId);
}

function render_batch_bulletins(): never
{
    document_no_cache_headers();
    require_direction();
    $classId = (int) ($_GET['class_id'] ?? 0);
    $periodId = (int) ($_GET['period_id'] ?? 0);
    if (!can_manage_class($classId)) {
        http_response_code(403);
        exit('Accès interdit');
    }
    $class = one('SELECT c.*,y.name year_name FROM classes c JOIN school_years y ON y.id=c.school_year_id WHERE c.id=?', [$classId]);
    $period = one('SELECT * FROM periods WHERE id=?', [$periodId]);
    if (!$class || !$period) {
        http_response_code(404);
        exit('Bulletins introuvables');
    }
    $students = rows('SELECT s.id FROM enrollments e JOIN students s ON s.id=e.student_id WHERE e.class_id=? AND s.active=1 ORDER BY s.last_name,s.first_name', [$classId]);
    ?><!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Bulletins — <?=e($class['level'])?></title><link rel="stylesheet" href="assets/app.css?v=70"><link rel="stylesheet" href="assets/branding.css?v=88"><link rel="stylesheet" href="assets/direction.css?v=70"></head><body class="document-body"><div class="print-actions"><a class="button secondary" href="?page=documents&amp;section=bulletins&amp;class_id=<?=$classId?>&amp;period_id=<?=$periodId?>">Retour</a><button onclick="window.print()">Enregistrer le PDF du niveau / Imprimer</button></div><?php foreach ($students as $item):$student = document_student((int) $item['id'], $classId);
        if ($student) {
            render_bulletin_article($student, $period, $classId, true);
        }endforeach?></body></html><?php exit;
}
