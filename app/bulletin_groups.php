<?php

declare(strict_types=1);

function bulletin_group_members(int $classId, int $studentId, int $periodId): array
{
    return rows(
        "SELECT g.id,g.name,m.subject_id,bc.comment
         FROM bulletin_subject_group_members m
         JOIN bulletin_subject_groups g ON g.id=m.group_id AND g.class_id=m.class_id
         JOIN classes c ON c.id=m.class_id AND c.education_stage='primary'
         LEFT JOIN bulletin_subject_group_comments bc ON bc.group_id=g.id AND bc.student_id=? AND bc.period_id=?
         WHERE m.class_id=? AND EXISTS (
             SELECT 1 FROM courses co WHERE co.class_id=m.class_id AND co.subject_id=m.subject_id
             AND (co.class_group_id IS NULL OR EXISTS (
                 SELECT 1 FROM group_students gs WHERE gs.group_id=co.class_group_id AND gs.student_id=?
             ))
         )",
        [$studentId, $periodId, $classId, $studentId]
    );
}

function handle_bulletin_group_actions(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    $action = post_string('action');
    if ($action === 'save_bulletin_group_comments') {
        save_bulletin_group_comments();
    }
    if ($action === 'save_bulletin_layout') {
        save_bulletin_layout();
    }
    if (!in_array($action, ['save_bulletin_group', 'delete_bulletin_group'], true)) {
        return;
    }
    require_management_mode();
    $classId = post_int('class_id');
    $groupId = post_int('group_id');
    $url = 'index.php?page=structure&section=bulletin-groups&class_id=' . $classId;
    $name = post_string('name');
    $subjectIds = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['subject_ids'] ?? [])))));
    try {
        transaction(function () use ($action, $classId, $groupId, $name, $subjectIds): void {
            if (!one("SELECT id FROM classes WHERE id=? AND education_stage='primary' FOR UPDATE", [$classId])) {
                throw new InvalidArgumentException('Sélectionnez un niveau du primaire.');
            }
            require_editable_bulletin_layout($classId);
            if ($groupId && !one('SELECT id FROM bulletin_subject_groups WHERE id=? AND class_id=?', [$groupId, $classId])) {
                throw new InvalidArgumentException('Groupe introuvable pour ce niveau.');
            }
            if ($action === 'delete_bulletin_group') {
                if (!$groupId || one('SELECT group_id FROM bulletin_subject_group_comments WHERE group_id=? LIMIT 1', [$groupId])) {
                    throw new InvalidArgumentException('Un groupe qui contient des appréciations doit être conservé.');
                }
                db()->prepare('DELETE FROM bulletin_subject_groups WHERE id=?')->execute([$groupId]);
                audit('delete', 'bulletin_subject_group', $groupId);
                return;
            }
            if ($name === '' || mb_strlen($name) > 100 || !$subjectIds) {
                throw new InvalidArgumentException('Indiquez un nom de 100 caractères maximum et sélectionnez au moins une matière.');
            }
            if (one('SELECT id FROM bulletin_subject_groups WHERE class_id=? AND name=? AND id<>?', [$classId, $name, $groupId])) {
                throw new InvalidArgumentException('Ce nom de groupe est déjà utilisé pour ce niveau.');
            }
            $available = array_map('intval', array_column(rows(
                'SELECT DISTINCT co.subject_id FROM courses co
                 LEFT JOIN bulletin_subject_group_members m ON m.class_id=co.class_id AND m.subject_id=co.subject_id
                 WHERE co.class_id=? AND (m.group_id IS NULL OR m.group_id=?)',
                [$classId, $groupId]
            ), 'subject_id'));
            if (array_diff($subjectIds, $available)) {
                throw new InvalidArgumentException('Une matière est déjà rattachée à un autre groupe ou n’est pas enseignée dans ce niveau.');
            }
            if ($groupId) {
                db()->prepare('UPDATE bulletin_subject_groups SET name=? WHERE id=?')->execute([$name, $groupId]);
                db()->prepare('DELETE FROM bulletin_subject_group_members WHERE group_id=?')->execute([$groupId]);
            } else {
                $groupId = insert_row('bulletin_subject_groups', ['class_id' => $classId, 'name' => $name]);
            }
            $insert = db()->prepare('INSERT INTO bulletin_subject_group_members(class_id,subject_id,group_id) VALUES(?,?,?)');
            foreach ($subjectIds as $subjectId) {
                $insert->execute([$classId, $subjectId, $groupId]);
            }
            audit('update', 'bulletin_subject_group', $groupId, null, ['name' => $name, 'subject_ids' => $subjectIds]);
        });
        flash($action === 'delete_bulletin_group' ? 'Groupe supprimé.' : 'Groupe enregistré.');
    } catch (InvalidArgumentException $exception) {
        flash($exception->getMessage(), 'error');
    }
    redirect($url);
}

function save_bulletin_group_comments(): never
{
    $classId = post_int('class_id');
    $studentId = post_int('student_id');
    $periodId = post_int('period_id');
    $bulkGroupId = post_int('bulletin_group_id');
    if (!can_manage_class($classId)) {
        http_response_code(403);
        exit('Accès interdit');
    }
    $url = $bulkGroupId
        ? 'index.php?page=comments&bulletin_group_id=' . $bulkGroupId . '&period_id=' . $periodId
        : 'index.php?page=council&class_id=' . $classId . '&period_id=' . $periodId . '&student_id=' . $studentId . '#bulletin-group-comments';
    try {
        transaction(function () use ($classId, $studentId, $periodId, $bulkGroupId): void {
            lock_bulletin_level($classId);
            $versions = (array) ($_POST['comment_versions'] ?? []);
            foreach ((array) ($_POST['group_comments'] ?? []) as $key => $value) {
                $targetStudent = $bulkGroupId ? (int) $key : $studentId;
                $groupId = $bulkGroupId ?: (int) $key;
                if (!can_manage_council_scope($classId, $targetStudent, $periodId)
                    || !is_string($value) || mb_strlen(trim($value)) > 300) {
                    throw new InvalidArgumentException('Vérifiez les élèves et la limite de 300 caractères par appréciation.');
                }
                $groups = array_column(bulletin_group_members($classId, $targetStudent, $periodId), null, 'id');
                if (!isset($groups[$groupId])) {
                    throw new InvalidArgumentException('Ce groupe ne figure pas sur le bulletin de cet élève.');
                }
                $comment = trim($value);
                $previous = (string) $groups[$groupId]['comment'];
                $version = $versions[$key] ?? null;
                if (!is_string($version)) {
                    throw new InvalidArgumentException('Rechargez la page avant d’enregistrer.');
                }
                if ($version === hash('sha256', $comment) || $comment === $previous) {
                    continue;
                }
                if ($version !== hash('sha256', $previous)) {
                    throw new InvalidArgumentException('Une appréciation a changé depuis l’ouverture de la page. Rechargez-la avant de corriger le texte.');
                }
                require_unlocked_bulletin($classId, $targetStudent, $periodId);
                if ($comment === '') {
                    db()->prepare('DELETE FROM bulletin_subject_group_comments WHERE group_id=? AND student_id=? AND period_id=?')
                        ->execute([$groupId, $targetStudent, $periodId]);
                } else {
                    db()->prepare('INSERT INTO bulletin_subject_group_comments(group_id,student_id,period_id,comment) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE comment=VALUES(comment)')
                        ->execute([$groupId, $targetStudent, $periodId, $comment]);
                }
                audit('update', 'bulletin_group_comment', $targetStudent, ['comment' => $previous], [
                    'group_id' => $groupId, 'period_id' => $periodId, 'comment' => $comment,
                ]);
            }
        });
        flash('Appréciations des groupes enregistrées.');
    } catch (InvalidArgumentException $exception) {
        flash($exception->getMessage(), 'error');
    }
    redirect($url);
}

function lock_bulletin_level(int $classId): void
{
    one('SELECT id FROM classes WHERE id=? FOR UPDATE', [$classId]);
}

function require_unlocked_bulletin(int $classId, int $studentId, int $periodId): void
{
    if (one('SELECT id FROM councils WHERE class_id=? AND student_id=? AND period_id=? AND validated_at IS NOT NULL FOR UPDATE', [$classId, $studentId, $periodId])) {
        throw new InvalidArgumentException('Déverrouillez le bulletin pour modifier ses appréciations.');
    }
}

function render_bulletin_groups_section(array $classes, int $classId): void
{
    $primary = array_filter($classes, static fn (array $class): bool => $class['education_stage'] === 'primary');
    $levels = array_column($primary, null, 'id');
    $classId = isset($levels[$classId]) ? $classId : (int) (array_key_first($levels) ?? 0);
    $class = $levels[$classId] ?? null;
    if (!$class) {
        echo '<p class="panel">Aucun niveau du primaire.</p>';
        return;
    }
    $subjects = rows(
        'SELECT DISTINCT s.id,s.name,m.group_id FROM courses co JOIN subjects s ON s.id=co.subject_id
         LEFT JOIN bulletin_subject_group_members m ON m.class_id=co.class_id AND m.subject_id=s.id
         WHERE co.class_id=? ORDER BY s.name',
        [$classId]
    );
    $locked = (bool) one('SELECT id FROM councils WHERE class_id=? AND validated_at IS NOT NULL LIMIT 1', [$classId]);
    $groups = rows('SELECT id,name FROM bulletin_subject_groups WHERE class_id=? ORDER BY name', [$classId]);
    $selectedId = (int) ($_GET['bulletin_group_id'] ?? 0);
    $selected = array_column($groups, null, 'id')[$selectedId] ?? null;
    $url = '?page=structure&section=bulletin-groups&class_id=' . $classId;
    ?>
    <section class="panel">
        <h2>Groupes de matières du primaire</h2>
        <?php if ($locked): ?><p>Ce niveau comporte des bulletins validés. Déverrouillez-les pour modifier les groupes ou leur ordre.</p><?php endif; ?>
        <form method="get">
            <input type="hidden" name="page" value="structure">
            <input type="hidden" name="section" value="bulletin-groups">
            <label>Niveau et année scolaire
                <select name="class_id">
                    <?php foreach ($levels as $id => $level): ?>
                        <option value="<?= (int) $id ?>" <?= $classId === (int) $id ? 'selected' : '' ?>><?= e($level['year_name'] . ' · ' . $level['level']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button>Afficher</button>
        </form>
    </section>
    <div class="two-col">
        <section class="panel">
            <h2>Groupes de <?= e($class['level']) ?></h2>
            <?php foreach ($groups as $group): ?>
                <p><a href="<?= e($url . '&bulletin_group_id=' . $group['id']) ?>"><?= e($group['name']) ?></a></p>
            <?php endforeach; ?>
            <?php if (!$groups): ?><p>Aucun groupe pour ce niveau.</p><?php endif; ?>
            <?php if ($selected): ?><a href="<?= e($url) ?>">Nouveau groupe</a><?php endif; ?>
        </section>
        <section class="panel">
            <form method="post">
                <h2><?= $selected ? 'Modifier le groupe' : 'Créer un groupe' ?></h2>
                <?= form_action_fields('save_bulletin_group') ?>
                <input type="hidden" name="class_id" value="<?= $classId ?>">
                <input type="hidden" name="group_id" value="<?= (int) ($selected['id'] ?? 0) ?>">
                <label>Nom du groupe<input required maxlength="100" name="name" value="<?= e($selected['name'] ?? '') ?>" placeholder="Français" <?= $locked ? 'readonly' : '' ?>></label>
                <fieldset>
                    <legend>Matières du groupe</legend>
                    <?php foreach ($subjects as $subject): ?>
                        <?php $checked = $selected && (int) $subject['group_id'] === (int) $selected['id']; ?>
                        <label class="check">
                            <input type="checkbox" name="subject_ids[]" value="<?= (int) $subject['id'] ?>" <?= $checked ? 'checked' : '' ?> <?= $locked || ($subject['group_id'] && !$checked) ? 'disabled' : '' ?>>
                            <?= e($subject['name']) ?>
                        </label>
                    <?php endforeach; ?>
                    <?php if (!$subjects): ?><p>Ajoutez d’abord les enseignements depuis les affectations.</p><?php endif; ?>
                </fieldset>
                <?php if (!$locked): ?><button>Enregistrer le groupe</button><?php endif; ?>
            </form>
            <?php if (!$locked && $selected && !one('SELECT group_id FROM bulletin_subject_group_comments WHERE group_id=? LIMIT 1', [$selected['id']])): ?>
                <form method="post" class="actions" onsubmit="return confirm('Supprimer ce groupe de matières ?')">
                    <?= form_action_fields('delete_bulletin_group') ?>
                    <input type="hidden" name="class_id" value="<?= $classId ?>">
                    <input type="hidden" name="group_id" value="<?= (int) $selected['id'] ?>">
                    <button class="secondary">Supprimer le groupe</button>
                </form>
            <?php endif; ?>
        </section>
    </div>
    <?php
    render_bulletin_layout($classId, $locked);
}

function bulletin_layout_sections(array $subjects, array $members, array $positions): array
{
    $groupsBySubject = array_column($members, null, 'subject_id');
    $sections = [];
    foreach ($subjects as $subject) {
        $group = $groupsBySubject[$subject['subject_id']] ?? null;
        $key = $group ? 'group-' . $group['id'] : 'course-' . $subject['course_id'];
        $sections[$key]['group'] = $group;
        $sections[$key]['subjects'][] = $subject;
    }
    uksort($sections, static fn (string $left, string $right): int =>
        ($positions[$left] ?? PHP_INT_MAX) <=> ($positions[$right] ?? PHP_INT_MAX));
    foreach ($sections as &$section) {
        usort($section['subjects'], static fn (array $left, array $right): int =>
            ($positions['course-' . $left['course_id']] ?? PHP_INT_MAX)
                <=> ($positions['course-' . $right['course_id']] ?? PHP_INT_MAX));
    }
    unset($section);
    return $sections;
}

function bulletin_layout_positions(int $classId): array
{
    return array_column(rows('SELECT item_key,position FROM bulletin_layout_positions WHERE class_id=?', [$classId]), 'position', 'item_key');
}

function primary_bulletin_sections(int $classId): array
{
    $subjects = rows(
        'SELECT co.id course_id,co.subject_id,s.name subject,cg.name student_group
         FROM courses co JOIN subjects s ON s.id=co.subject_id
         LEFT JOIN class_groups cg ON cg.id=co.class_group_id
         WHERE co.class_id=? ORDER BY co.display_order,s.name,co.id',
        [$classId]
    );
    $members = rows(
        'SELECT g.id,g.name,m.subject_id FROM bulletin_subject_group_members m
         JOIN bulletin_subject_groups g ON g.id=m.group_id AND g.class_id=m.class_id WHERE m.class_id=?',
        [$classId]
    );
    return bulletin_layout_sections($subjects, $members, bulletin_layout_positions($classId));
}

function require_editable_bulletin_layout(int $classId): void
{
    if (one('SELECT id FROM councils WHERE class_id=? AND validated_at IS NOT NULL LIMIT 1 FOR UPDATE', [$classId])) {
        throw new InvalidArgumentException('Ce niveau comporte des bulletins validés. Déverrouillez les bulletins concernés pour modifier leur présentation.');
    }
}

function save_bulletin_layout(): never
{
    require_management_mode();
    $classId = post_int('class_id');
    try {
        transaction(function () use ($classId): void {
            if (!one("SELECT id FROM classes WHERE id=? AND education_stage='primary' FOR UPDATE", [$classId])) {
                throw new InvalidArgumentException('Sélectionnez un niveau du primaire.');
            }
            require_editable_bulletin_layout($classId);
            $sections = primary_bulletin_sections($classId);
            $positions = (array) ($_POST['positions'] ?? []);
            $keys = array_keys($sections);
            foreach ($sections as $section) {
                if ($section['group']) {
                    foreach ($section['subjects'] as $subject) {
                        $keys[] = 'course-' . $subject['course_id'];
                    }
                }
            }
            if (array_diff($keys, array_keys($positions)) || array_diff(array_keys($positions), $keys)) {
                throw new InvalidArgumentException('La liste des matières a changé. Rechargez la page.');
            }
            foreach ($positions as $position) {
                if (filter_var($position, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999]]) === false) {
                    throw new InvalidArgumentException('Chaque position doit être comprise entre 1 et 999.');
                }
            }
            db()->prepare('DELETE FROM bulletin_layout_positions WHERE class_id=?')->execute([$classId]);
            $insert = db()->prepare('INSERT INTO bulletin_layout_positions(class_id,item_key,position) VALUES(?,?,?)');
            foreach ($positions as $key => $position) {
                $insert->execute([$classId, $key, $position]);
            }
            audit('update', 'bulletin_layout', $classId, null, $positions);
        });
        flash('Ordre du bulletin enregistré.');
    } catch (InvalidArgumentException $exception) {
        flash($exception->getMessage(), 'error');
    }
    redirect('index.php?page=structure&section=bulletin-groups&class_id=' . $classId . '#bulletin-layout');
}

function render_bulletin_layout(int $classId, bool $locked): void
{
    $sections = primary_bulletin_sections($classId);
    if (!$sections) {
        return;
    }
    $positions = bulletin_layout_positions($classId);
    $students = rows('SELECT DISTINCT s.id,s.first_name,s.last_name FROM enrollments e JOIN students s ON s.id=e.student_id WHERE e.class_id=? AND s.active=1 ORDER BY s.last_name,s.first_name', [$classId]);
    $periods = rows('SELECT p.id,p.name FROM periods p JOIN classes c ON c.school_year_id=p.school_year_id WHERE c.id=? ORDER BY p.sort_order,p.id', [$classId]);
    ?>
    <section class="panel" id="bulletin-layout">
        <h2>Ordre d’affichage dans le bulletin</h2>
        <p>Les positions les plus basses apparaissent en premier. Les matières d’un groupe se règlent à l’intérieur de ce groupe.</p>
        <?php if ($locked): ?><p>Ce niveau comporte des bulletins validés. Déverrouillez-les pour modifier leur présentation.</p><?php endif; ?>
        <form method="post" data-dirty-guard>
            <?= form_action_fields('save_bulletin_layout') ?>
            <input type="hidden" name="class_id" value="<?= $classId ?>">
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Groupe ou matière</th><th>Position</th></tr></thead>
                    <tbody>
                    <?php $index = 0; foreach ($sections as $key => $section): ?>
                        <?php $index++; $group = $section['group']; $subject = $section['subjects'][0]; ?>
                        <?php $label = $group['name'] ?? bulletin_layout_course_label($subject); ?>
                        <tr><td><strong><?= e($label) ?></strong></td><td>
                            <input type="number" min="1" max="999" required aria-label="Position de <?= e($label) ?>" name="positions[<?= e($key) ?>]" value="<?= (int) ($positions[$key] ?? $index * 10) ?>" <?= $locked ? 'readonly' : '' ?>>
                        </td></tr>
                        <?php if ($group): foreach ($section['subjects'] as $internalIndex => $item): ?>
                            <?php $itemKey = 'course-' . $item['course_id']; $itemLabel = bulletin_layout_course_label($item); ?>
                            <tr><td><?= e($group['name'] . ' · ' . $itemLabel) ?></td><td>
                                <input type="number" min="1" max="999" required aria-label="Position de <?= e($itemLabel . ' dans ' . $group['name']) ?>" name="positions[<?= e($itemKey) ?>]" value="<?= (int) ($positions[$itemKey] ?? ($internalIndex + 1) * 10) ?>" <?= $locked ? 'readonly' : '' ?>>
                            </td></tr>
                        <?php endforeach; endif; ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if (!$locked): ?><button>Enregistrer l’ordre</button><?php endif; ?>
        </form>
        <?php if ($students && $periods): ?>
            <form method="get" class="comment-filters">
                <input type="hidden" name="page" value="bulletin">
                <input type="hidden" name="class_id" value="<?= $classId ?>">
                <label>Élève<select name="student_id"><?= select_options(array_column(array_map(
                    static fn (array $student): array => ['id' => $student['id'], 'name' => $student['last_name'] . ' ' . $student['first_name']],
                    $students
                ), 'name', 'id'), '') ?></select></label>
                <label>Période<select name="period_id"><?= select_options(array_column($periods, 'name', 'id'), '') ?></select></label>
                <button>Voir le bulletin avec l’ordre enregistré</button>
            </form>
        <?php endif; ?>
    </section>
    <?php
}

function bulletin_layout_course_label(array $subject): string
{
    return $subject['subject'] . ($subject['student_group'] ? ' · ' . $subject['student_group'] : '');
}

function copy_primary_bulletin_layouts(array $classMap, array $courseMap): void
{
    $insertMember = db()->prepare('INSERT INTO bulletin_subject_group_members(class_id,subject_id,group_id) VALUES(?,?,?)');
    $insertPosition = db()->prepare('INSERT INTO bulletin_layout_positions(class_id,item_key,position) VALUES(?,?,?)');
    foreach ($classMap as $oldClassId => $newClassId) {
        lock_bulletin_level($oldClassId);
        $groups = rows("SELECT g.id,g.name FROM bulletin_subject_groups g JOIN classes c ON c.id=g.class_id AND c.education_stage='primary' WHERE g.class_id=?", [$oldClassId]);
        $newKeys = [];
        foreach ($groups as $group) {
            $newGroupId = insert_row('bulletin_subject_groups', ['class_id' => $newClassId, 'name' => $group['name']]);
            $newKeys['group-' . $group['id']] = 'group-' . $newGroupId;
            foreach (rows('SELECT subject_id FROM bulletin_subject_group_members WHERE group_id=?', [$group['id']]) as $member) {
                $insertMember->execute([$newClassId, $member['subject_id'], $newGroupId]);
            }
        }
        foreach (bulletin_layout_positions($oldClassId) as $key => $position) {
            if (str_starts_with($key, 'course-') && isset($courseMap[(int) substr($key, 7)])) {
                $newKeys[$key] = 'course-' . $courseMap[(int) substr($key, 7)];
            }
            if (isset($newKeys[$key])) {
                $insertPosition->execute([$newClassId, $newKeys[$key], $position]);
            }
        }
    }
}
