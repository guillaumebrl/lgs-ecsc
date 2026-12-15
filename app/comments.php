<?php

declare(strict_types=1);

function handle_comment_actions(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || post_string('action') !== 'save_subject_comments') {
        return;
    }
    $courseId = post_int('course_id');
    $periodId = post_int('period_id');
    $scope = one(
        'SELECT co.class_id,co.class_group_id,co.subject_id,c.education_stage FROM courses co
         JOIN classes c ON c.id=co.class_id JOIN periods p ON p.school_year_id=c.school_year_id WHERE co.id=? AND p.id=?',
        [$courseId, $periodId]
    );
    if (!$scope || !can_manage_course($courseId)) {
        http_response_code(403);
        exit('Enseignement ou période inaccessible');
    }
    $classId = (int) $scope['class_id'];
    $url = 'index.php?page=comments&course_id=' . $courseId . '&period_id=' . $periodId;
    try {
        transaction(function () use ($scope, $classId, $courseId, $periodId): void {
            lock_bulletin_level($classId);
            if ($scope['education_stage'] === 'primary' && one(
                'SELECT group_id FROM bulletin_subject_group_members WHERE class_id=? AND subject_id=?',
                [$classId, $scope['subject_id']]
            )) {
                throw new InvalidArgumentException('Cette matière appartient à un groupe. Saisissez l’appréciation commune du groupe.');
            }
            $students = array_column(comment_students($scope, $periodId, $courseId), null, 'id');
            $versions = (array) ($_POST['comment_versions'] ?? []);
            foreach ((array) ($_POST['comments'] ?? []) as $studentId => $value) {
                if (!isset($students[$studentId]) || !is_string($value) || mb_strlen(trim($value)) > 300) {
                    throw new InvalidArgumentException('Vérifiez les élèves et la limite de 300 caractères par appréciation.');
                }
                $student = $students[$studentId];
                $text = trim($value);
                $previous = (string) $student['comment'];
                $version = $versions[$studentId] ?? null;
                if (!is_string($version)) {
                    throw new InvalidArgumentException('Rechargez la page avant d’enregistrer.');
                }
                if ($version === hash('sha256', $text) || $text === $previous) {
                    continue;
                }
                if ($version !== hash('sha256', $previous)) {
                    throw new InvalidArgumentException('Une appréciation a changé depuis l’ouverture de la page. Rechargez-la avant de corriger le texte.');
                }
                require_unlocked_bulletin($classId, (int) $studentId, $periodId);
                if ($text === '') {
                    db()->prepare('DELETE FROM subject_comments WHERE student_id=? AND course_id=? AND period_id=?')->execute([$studentId, $courseId, $periodId]);
                } else {
                    $author = direction_mode_active() ? ($student['author_id'] ?? user()['id']) : user()['id'];
                    db()->prepare('INSERT INTO subject_comments(student_id,course_id,period_id,author_id,comment) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE author_id=VALUES(author_id),comment=VALUES(comment),updated_at=CURRENT_TIMESTAMP')
                        ->execute([$studentId, $courseId, $periodId, $author, $text]);
                }
                audit('update', 'subject_comment', (int) $studentId, ['comment' => $previous], [
                    'course_id' => $courseId, 'period_id' => $periodId, 'comment' => $text,
                ]);
            }
        });
        flash('Appréciations enregistrées.');
    } catch (InvalidArgumentException $exception) {
        flash($exception->getMessage(), 'error');
    }
    redirect($url);
}

function comment_students(array $scope, int $periodId, int $courseId, int $groupId = 0): array
{
    $classId = $scope['class_id'];
    if ($groupId) {
        return rows(
            'SELECT DISTINCT s.id,s.first_name,s.last_name,bc.comment,cn.validated_at
             FROM enrollments e JOIN students s ON s.id=e.student_id
             LEFT JOIN bulletin_subject_group_comments bc ON bc.student_id=s.id AND bc.group_id=? AND bc.period_id=?
             LEFT JOIN councils cn ON cn.student_id=s.id AND cn.class_id=e.class_id AND cn.period_id=?
             WHERE e.class_id=? AND s.active=1 AND EXISTS (
                 SELECT 1 FROM bulletin_subject_group_members m JOIN courses co ON co.class_id=m.class_id AND co.subject_id=m.subject_id
                 WHERE m.group_id=? AND m.class_id=e.class_id AND
                 (co.class_group_id IS NULL OR EXISTS (SELECT 1 FROM group_students gs WHERE gs.group_id=co.class_group_id AND gs.student_id=s.id))
             ) ORDER BY s.last_name,s.first_name,s.id',
            [$groupId, $periodId, $periodId, $classId, $groupId]
        );
    }
    return rows(
        'SELECT DISTINCT s.id,s.last_name,s.first_name,sc.comment,sc.author_id,cn.validated_at,
         (SELECT ROUND(SUM((g.score/a.scale*20)*a.coefficient)/NULLIF(SUM(a.coefficient),0),2)
          FROM assessments a JOIN grades g ON g.assessment_id=a.id WHERE a.course_id=? AND a.period_id=? AND g.student_id=s.id AND g.score IS NOT NULL AND g.special_status IS NULL) student_average
         FROM enrollments e JOIN students s ON s.id=e.student_id
         LEFT JOIN subject_comments sc ON sc.student_id=s.id AND sc.course_id=? AND sc.period_id=?
         LEFT JOIN councils cn ON cn.student_id=s.id AND cn.class_id=e.class_id AND cn.period_id=?
         WHERE e.class_id=? AND s.active=1 AND (? IS NULL OR EXISTS(SELECT 1 FROM group_students gs WHERE gs.group_id=? AND gs.student_id=s.id))
         ORDER BY s.last_name,s.first_name,s.id',
        [$courseId, $periodId, $courseId, $periodId, $periodId, $classId, $scope['class_group_id'], $scope['class_group_id']]
    );
}

function render_comments_page(): never
{
    require_login();
    $entries = [];
    $courseGroups = [];
    $classes = rows('SELECT c.id,c.level,c.education_stage,y.name year_name FROM classes c JOIN school_years y ON y.id=c.school_year_id ORDER BY y.active DESC,y.starts_on DESC,c.sort_order,c.id');
    foreach ($classes as $class) {
        $classId = (int) $class['id'];
        $level = $class['year_name'] . ' · ' . $class['level'];
        $sections = $class['education_stage'] === 'primary' ? primary_bulletin_sections($classId) : bulletin_layout_sections(rows(
            'SELECT co.id course_id,co.subject_id,s.name subject,cg.name student_group FROM courses co JOIN subjects s ON s.id=co.subject_id
             LEFT JOIN class_groups cg ON cg.id=co.class_group_id WHERE co.class_id=? ORDER BY co.display_order,s.name,co.id',
            [$classId]
        ), [], []);
        foreach ($sections as $key => $section) {
            $group = $section['group'];
            $subject = $section['subjects'][0];
            if ($group) {
                foreach ($section['subjects'] as $member) {
                    $courseGroups[(int) $member['course_id']] = $key;
                }
                if (can_manage_class($classId)) {
                    $entries[$key] = ['label' => $group['name'], 'level' => $level, 'class_id' => $classId, 'members' => array_unique(array_column($section['subjects'], 'subject'))];
                }
            } elseif (can_manage_course((int) $subject['course_id'])) {
                $entries[$key] = ['label' => bulletin_layout_course_label($subject), 'level' => $level, 'class_id' => $classId, 'members' => []];
            }
        }
    }
    $requestedCourse = (int) ($_GET['course_id'] ?? 0);
    $requestedGroup = (int) ($_GET['bulletin_group_id'] ?? 0);
    $key = get_string('appreciation');
    if ($key === '') {
        $key = $requestedGroup ? 'group-' . $requestedGroup : ($requestedCourse ? ($courseGroups[$requestedCourse] ?? 'course-' . $requestedCourse) : (string) array_key_first($entries));
    }
    $entry = $entries[$key] ?? null;
    $groupId = $entry && str_starts_with($key, 'group-') ? (int) substr($key, 6) : 0;
    $courseId = $entry && !$groupId ? (int) substr($key, 7) : 0;
    $periods = $entry ? rows('SELECT p.id,p.name label FROM periods p JOIN classes c ON c.school_year_id=p.school_year_id WHERE c.id=? ORDER BY p.sort_order,p.id', [$entry['class_id']]) : [];
    $periodIds = array_map('intval', array_column($periods, 'id'));
    $requestedPeriod = (int) ($_GET['period_id'] ?? 0);
    $periodId = in_array($requestedPeriod, $periodIds, true) ? $requestedPeriod : ($periodIds[0] ?? 0);
    $scope = $courseId ? one('SELECT class_id,class_group_id FROM courses WHERE id=?', [$courseId]) : $entry;
    $students = $scope && $periodId ? comment_students($scope, $periodId, $courseId, $groupId) : [];
    $completed = count(array_filter($students, static fn (array $student): bool => trim((string) $student['comment']) !== ''));
    header_html('Appréciations');
    ?>
    <nav class="module-tabs"><a class="button secondary" href="?page=grades">Évaluations et notes</a><a class="button secondary" href="?page=grade-notebook">Carnet de notes</a><a class="button" aria-current="page" href="?page=comments">Appréciations</a></nav>
    <section class="panel">
        <h2>Appréciations des bulletins</h2>
        <?php if ($entries): ?>
            <form class="comment-filters" method="get">
                <input type="hidden" name="page" value="comments">
                <label>Groupe ou matière
                    <select name="appreciation" data-auto-submit>
                        <?php if (!$entry): ?><option value="">Choisir un groupe ou une matière</option><?php endif; ?>
                        <?php foreach ($entries as $option => $item): ?>
                            <option value="<?= e($option) ?>" <?= $option === $key ? 'selected' : '' ?>><?= e($item['level'] . ' · ' . $item['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <?php if ($periods): ?>
                    <label>Période<select name="period_id" data-auto-submit><?= select_options(array_column($periods, 'label', 'id'), $periodId) ?></select></label>
                <?php endif; ?>
                <noscript><button>Afficher</button></noscript>
            </form>
        <?php else: ?><p>Aucun groupe ou matière accessible pour la saisie.</p><?php endif; ?>
        <?php if (!$entry && $key !== ''): ?><p>Cette appréciation relève du responsable du niveau ou de la Direction, ou l’enseignement est hors de votre périmètre.</p><?php endif; ?>
        <?php if ($groupId): ?><p>Matières du groupe · <?= e(implode(', ', $entry['members'])) ?></p><?php endif; ?>
        <?php if ($students): ?><p><?= $completed ?> / <?= count($students) ?> appréciations renseignées</p><?php endif; ?>
    </section>
    <?php if ($students): ?>
        <form class="panel" method="post" data-dirty-guard>
            <?= form_action_fields($groupId ? 'save_bulletin_group_comments' : 'save_subject_comments') ?>
            <input type="hidden" name="course_id" value="<?= $courseId ?>">
            <input type="hidden" name="class_id" value="<?= (int) $entry['class_id'] ?>">
            <input type="hidden" name="bulletin_group_id" value="<?= $groupId ?>">
            <input type="hidden" name="period_id" value="<?= $periodId ?>">
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Élève</th><?php if (!$groupId): ?><th>Moyenne</th><?php endif; ?><th>Appréciation destinée au bulletin</th></tr></thead>
                    <tbody>
                    <?php foreach ($students as $student): ?>
                        <?php $id = (int) $student['id']; $name = $student['first_name'] . ' ' . $student['last_name']; $locked = (bool) $student['validated_at']; ?>
                        <tr>
                            <th scope="row"><?= e($name) ?></th>
                            <?php if (!$groupId): ?><td class="score"><?= $student['student_average'] !== null ? e(display_decimal($student['student_average'])) . ' / 20' : '—' ?></td><?php endif; ?>
                            <td>
                                <?php if (!$locked): ?>
                                    <input type="hidden" name="comment_versions[<?= $id ?>]" value="<?= hash('sha256', (string) $student['comment']) ?>">
                                <?php endif; ?>
                                <textarea id="comment-<?= $id ?>" <?= $locked ? 'readonly' : 'name="' . ($groupId ? 'group_comments' : 'comments') . '[' . $id . ']"' ?>
                                    rows="3" maxlength="300" aria-label="Appréciation de <?= e($name) ?>" data-character-count><?= e($student['comment']) ?></textarea>
                                <?php if ($locked): ?><small>Bulletin validé</small><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="actions sticky-save"><span class="save-state" aria-live="polite"></span><button>Enregistrer les appréciations</button></div>
        </form>
    <?php elseif ($entry && $periodId): ?><p class="panel">Aucun élève concerné pour cette sélection.</p><?php endif; ?>
    <?php
    footer_html();
    exit;
}
