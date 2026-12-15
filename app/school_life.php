<?php

declare(strict_types=1);

function handle_school_life_actions(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }$action = $_POST['action'] ?? '';
    if (!in_array($action, ['add_attendance', 'update_attendance', 'delete_attendance'], true)) {
        return;
    }
    require_school_life_mode();
    if ($action === 'delete_attendance') {
        $id = (int) $_POST['attendance_id'];
        $before = one('SELECT * FROM attendance WHERE id=?', [$id]);
        if ($before) {
            db()->prepare('DELETE FROM attendance WHERE id=?')->execute([$id]);
            audit('delete', 'attendance', $id, $before);
            flash('Événement supprimé.');
        }
        $focusStudentId = (int) ($before['student_id'] ?? 0);
        redirect('index.php?page=school-life&section=history' . ($focusStudentId ? '&student_id=' . $focusStudentId : ''));
    }
    $id = post_int('attendance_id');
    $before = $action === 'update_attendance' ? one('SELECT * FROM attendance WHERE id=?', [$id]) : null;
    if ($action === 'update_attendance' && !$before) {
        flash('Événement introuvable.', 'error');
        redirect('index.php?page=school-life&section=history');
    }
    $studentId = $before ? (int) $before['student_id'] : post_int('student_id');
    $periodId = post_int('period_id');
    $occurredAt = post_string('occurred_at');
    $timestamp = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $occurredAt);
    if (!$studentId || (!$before && !one('SELECT id FROM students WHERE id=? AND active=1', [$studentId]))
        || !$periodId || !one('SELECT id FROM periods WHERE id=?', [$periodId])
        || !$timestamp || $timestamp->format('Y-m-d\TH:i') !== $occurredAt) {
        flash('Vérifiez l’élève, la période, la date et l’heure.', 'error');
        redirect($before ? 'index.php?page=school-life&section=history&edit_event=' . $id . '#attendance-edit' : 'index.php?page=school-life');
    }
    $kind = ($_POST['quick_attendance'] ?? $_POST['kind'] ?? '') === 'late' ? 'late' : 'absence';
    $duration = $kind === 'late' ? ($before['duration_minutes'] ?? null) : null;
    $values = [$studentId, $periodId, $kind, $timestamp->format('Y-m-d H:i:s'), $duration, isset($_POST['justified']) ? 1 : 0, trim($_POST['reason'] ?? '') ?: null];
    if ($action === 'update_attendance') {
        db()->prepare('UPDATE attendance SET student_id=?,period_id=?,kind=?,occurred_at=?,duration_minutes=?,justified=?,reason=? WHERE id=?')->execute([...$values, $id]);
        audit('update', 'attendance', $id, $before, $values);
        flash('Événement modifié.');
    } else {
        db()->prepare('INSERT INTO attendance(student_id,period_id,kind,occurred_at,duration_minutes,justified,reason,author_id) VALUES(?,?,?,?,?,?,?,?)')->execute([...$values, user()['id']]);
        audit('create', 'attendance', (int) db()->lastInsertId());
        flash('Événement enregistré.');
    }
    $section = $action === 'update_attendance' ? 'history' : 'entry';
    redirect('index.php?page=school-life&section=' . $section . '&student_id=' . $studentId . ($section === 'entry' ? '#student-' . $studentId : ''));
}
function render_school_life_page(): never
{
    require_school_life_mode();
    $section = ($_GET['section'] ?? 'entry') === 'history' ? 'history' : 'entry';
    $yearId = (int) (db()->query('SELECT COALESCE((SELECT id FROM school_years WHERE active=1 ORDER BY starts_on DESC LIMIT 1),(SELECT id FROM school_years ORDER BY starts_on DESC LIMIT 1),0)')->fetchColumn() ?: 0);
    $students = $yearId ? rows('SELECT DISTINCT s.id,s.last_name,s.first_name,c.level,c.sort_order FROM students s JOIN enrollments e ON e.student_id=s.id JOIN classes c ON c.id=e.class_id WHERE s.active=1 AND c.school_year_id=? ORDER BY c.sort_order,s.last_name,s.first_name', [$yearId]) : [];
    $periods = $yearId ? rows('SELECT id,name label,starts_on,ends_on FROM periods WHERE school_year_id=? ORDER BY sort_order', [$yearId]) : [];
    $currentPeriodId = (int) ($periods[0]['id'] ?? 0);
    foreach ($periods as $period) {
        if ($period['starts_on'] <= date('Y-m-d') && $period['ends_on'] >= date('Y-m-d')) {
            $currentPeriodId = (int) $period['id'];
            break;
        }
    }
    $eventStatus = in_array($_GET['status'] ?? '', ['all', 'pending', 'justified'], true) ? $_GET['status'] : 'all';
    $eventKind = in_array($_GET['event_kind'] ?? '', ['all', 'absence', 'late'], true) ? $_GET['event_kind'] : 'all';
    $events = rows('SELECT a.*,s.last_name,s.first_name,c.level FROM attendance a JOIN students s ON s.id=a.student_id JOIN periods p ON p.id=a.period_id LEFT JOIN enrollments e ON e.student_id=s.id LEFT JOIN classes c ON c.id=e.class_id AND c.school_year_id=p.school_year_id ORDER BY a.occurred_at DESC LIMIT 100');
    $events = array_values(array_filter($events, fn (array $event): bool => ($eventStatus === 'all' || ($eventStatus === 'pending' && !$event['justified']) || ($eventStatus === 'justified' && $event['justified'])) && ($eventKind === 'all' || $event['kind'] === $eventKind)));
    $studentId = (int) ($_GET['student_id'] ?? 0);
    $kind = in_array($_GET['kind'] ?? '', ['absence', 'late'], true) ? $_GET['kind'] : '';
    $editId = (int) ($_GET['edit_event'] ?? 0);
    $edit = $editId ? one('SELECT a.*,s.first_name,s.last_name FROM attendance a JOIN students s ON s.id=a.student_id WHERE a.id=?', [$editId]) : null;
    header_html('Vie scolaire');?><link rel="stylesheet" href="assets/school-life.css?v=102">
    <?php render_workspace_tabs('Vie scolaire', [
        'entry' => ['Saisie rapide', ['page' => 'school-life', 'section' => 'entry']],
        'history' => ['Suivi des événements', ['page' => 'school-life', 'section' => 'history']],
    ], $section); ?>
    <?php if ($section === 'entry'):?><section class="panel school-life-students"><div class="panel-head"><div><p class="eyebrow">Saisie rapide</p><h2>Choisir un élève</h2></div><input class="search" type="search" placeholder="Rechercher par nom ou niveau…" data-filter-table></div><div class="table-wrap"><table data-table data-sortable-table><thead><tr><th><button type="button" class="table-sort" data-sort-column="0">Élève <span aria-hidden="true">↕</span></button></th><th><button type="button" class="table-sort" data-sort-column="1" data-sort-type="number">Niveau <span aria-hidden="true">↕</span></button></th><th>Enregistrer maintenant</th><th>Détails</th></tr></thead><tbody><?php foreach ($students as $s):$open = $studentId === (int) $s['id'] && $kind;
        $focused = $studentId === (int) $s['id'];?><tr id="student-<?=$s['id']?>" class="<?=$focused ? 'attendance-student-focus' : ''?>"><td data-sort-value="<?=e($s['last_name'] . ' ' . $s['first_name'])?>"><strong><a href="?page=student-profile&amp;id=<?=$s['id']?>"><?=e($s['last_name'] . ' ' . $s['first_name'])?></a></strong></td><td data-sort-value="<?=e($s['sort_order'])?>"><?=e($s['level'])?></td><td><form class="quick-attendance" method="post"><input type="hidden" name="_token" value="<?=csrf()?>"><input type="hidden" name="action" value="add_attendance"><input type="hidden" name="student_id" value="<?=$s['id']?>"><input type="hidden" name="period_id" value="<?=$currentPeriodId?>"><input type="hidden" name="occurred_at" value="<?=date('Y-m-d\TH:i')?>"><input type="hidden" name="reason" value=""><button name="quick_attendance" value="absence" title="Enregistrer une absence" aria-label="Enregistrer une absence" <?= !$currentPeriodId ? 'disabled' : '' ?>><i class="bi bi-calendar2-x" aria-hidden="true"></i></button><button name="quick_attendance" value="late" title="Enregistrer un retard" aria-label="Enregistrer un retard" <?= !$currentPeriodId ? 'disabled' : '' ?>><i class="bi bi-clock-history" aria-hidden="true"></i></button></form></td><td><div class="quick-actions"><a class="button secondary compact" href="?page=school-life&amp;section=entry&amp;student_id=<?=$s['id']?>&amp;kind=absence#student-<?=$s['id']?>">Compléter</a></div></td></tr><?php if ($open):?><tr class="attendance-entry-row"><td colspan="4"><?php render_attendance_form(null, $s, $kind, $periods)?></td></tr><?php endif?><?php endforeach?></tbody></table></div></section>
    <?php else: ?>
        <?php if ($edit): ?>
            <section class="panel" id="attendance-edit">
                <h2>Modifier l’événement · <?= e($edit['first_name'] . ' ' . $edit['last_name']) ?></h2>
                <?php
                $editPeriods = rows('SELECT id,name label FROM periods WHERE school_year_id=(SELECT school_year_id FROM periods WHERE id=?) ORDER BY sort_order', [$edit['period_id']]);
                render_attendance_form($edit, ['id' => $edit['student_id']], $edit['kind'], $editPeriods);
                ?>
            </section>
        <?php endif; ?>
        <section class="panel"><div class="panel-head"><div><p class="eyebrow">Suivi récent</p><h2>Absences et retards</h2></div><form class="event-filters" method="get"><input type="hidden" name="page" value="school-life"><input type="hidden" name="section" value="history"><input class="search" type="search" placeholder="Rechercher un élève…" aria-label="Rechercher un élève" data-filter-table><select name="event_kind" aria-label="Type d’événement"><option value="all">Tous les événements</option><option value="absence" <?=$eventKind === 'absence' ? 'selected' : ''?>>Absences</option><option value="late" <?=$eventKind === 'late' ? 'selected' : ''?>>Retards</option></select><select name="status" aria-label="État"><option value="all">Tous les états</option><option value="pending" <?=$eventStatus === 'pending' ? 'selected' : ''?>>À justifier</option><option value="justified" <?=$eventStatus === 'justified' ? 'selected' : ''?>>Justifiés</option></select><button>Filtrer</button></form></div><div class="table-wrap"><table data-table><thead><tr><th>Date</th><th>Élève</th><th>Événement</th><th>État</th><th>Actions</th></tr></thead><tbody><?php foreach ($events as $event):?><tr><td><?=date('d/m/Y H:i', strtotime($event['occurred_at']))?></td><td><strong><a href="?page=student-profile&amp;id=<?=$event['student_id']?>"><?=e($event['last_name'] . ' ' . $event['first_name'])?></a></strong><small><?=e($event['level'])?></small></td><td><?=e($event['kind'] === 'late' ? 'Retard' : 'Absence')?><small><?=e($event['reason'])?></small></td><td><span class="tag"><?=$event['justified'] ? 'Justifié' : 'À justifier'?></span></td><td><span class="table-actions"><a class="icon-button" title="Modifier" aria-label="Modifier" href="?page=school-life&amp;section=history&amp;edit_event=<?=$event['id']?>#attendance-edit"><i class="bi bi-pencil-square"></i></a><form method="post" onsubmit="return confirm('Supprimer cet événement ?')"><input type="hidden" name="_token" value="<?=csrf()?>"><input type="hidden" name="action" value="delete_attendance"><input type="hidden" name="attendance_id" value="<?=$event['id']?>"><button class="icon-button danger" title="Supprimer" aria-label="Supprimer"><i class="bi bi-trash"></i></button></form></span></td></tr><?php endforeach?><?php if (!$events):?><tr><td colspan="5" class="empty">Aucun événement pour ces filtres.</td></tr><?php endif?></tbody></table></div></section><?php endif?><?php footer_html();
    exit;
}
function render_attendance_form(?array $event, array $student, string $kind, array $periods): void
{?>
<form class="attendance-inline-form" method="post"><input type="hidden" name="_token" value="<?=csrf()?>"><input type="hidden" name="action" value="<?=$event ? 'update_attendance' : 'add_attendance'?>"><?php if ($event):?><input type="hidden" name="attendance_id" value="<?=$event['id']?>"><?php endif?><input type="hidden" name="student_id" value="<?=$student['id']?>"><label>Événement<select name="kind"><option value="absence" <?=$kind === 'absence' ? 'selected' : ''?>>Absence</option><option value="late" <?=$kind === 'late' ? 'selected' : ''?>>Retard</option></select></label><label>Période<select required name="period_id"><?php foreach ($periods as $p):?><option value="<?=$p['id']?>" <?=(int) ($event['period_id'] ?? 0) === (int) $p['id'] ? 'selected' : ''?>><?=e($p['label'])?></option><?php endforeach?></select></label><label>Date et heure<input required type="datetime-local" name="occurred_at" value="<?=e($event ? date('Y-m-d\TH:i', strtotime($event['occurred_at'])) : date('Y-m-d\TH:i'))?>"></label><label>Motif<input name="reason" value="<?=e($event['reason'] ?? '')?>"></label><label class="check"><input type="checkbox" name="justified" value="1" <?=($event['justified'] ?? 0) ? 'checked' : ''?>> Justifié</label><div class="quick-actions"><button>Enregistrer</button><a class="button secondary" href="?page=school-life&amp;section=<?=$event ? 'history' : 'entry'?>">Annuler</a></div></form><?php }
