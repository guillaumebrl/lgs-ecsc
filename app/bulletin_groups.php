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
    if (!can_manage_council_scope($classId, $studentId, $periodId)) {
        http_response_code(403);
        exit('Accès interdit');
    }
    $url = 'index.php?page=council&class_id=' . $classId . '&period_id=' . $periodId . '&student_id=' . $studentId . '#bulletin-group-comments';
    try {
        transaction(function () use ($classId, $studentId, $periodId): void {
            one('SELECT id FROM classes WHERE id=? FOR UPDATE', [$classId]);
            $council = one('SELECT validated_at FROM councils WHERE class_id=? AND student_id=? AND period_id=? FOR UPDATE', [$classId, $studentId, $periodId]);
            if (!empty($council['validated_at']) && !is_admin()) {
                throw new InvalidArgumentException('Déverrouillez le bulletin pour modifier ses appréciations.');
            }
            $groups = array_column(bulletin_group_members($classId, $studentId, $periodId), null, 'id');
            foreach ((array) ($_POST['group_comments'] ?? []) as $groupId => $value) {
                if (!isset($groups[$groupId]) || !is_string($value) || mb_strlen(trim($value)) > 300) {
                    throw new InvalidArgumentException('Vérifiez les groupes et la limite de 300 caractères par appréciation.');
                }
                $comment = trim($value);
                $previous = (string) $groups[$groupId]['comment'];
                if ($comment === $previous) {
                    continue;
                }
                if ($comment === '') {
                    db()->prepare('DELETE FROM bulletin_subject_group_comments WHERE group_id=? AND student_id=? AND period_id=?')
                        ->execute([$groupId, $studentId, $periodId]);
                } else {
                    db()->prepare('INSERT INTO bulletin_subject_group_comments(group_id,student_id,period_id,comment) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE comment=VALUES(comment)')
                        ->execute([$groupId, $studentId, $periodId, $comment]);
                }
                audit('update', 'bulletin_group_comment', $studentId, ['comment' => $previous], [
                    'group_id' => (int) $groupId, 'period_id' => $periodId, 'comment' => $comment,
                ]);
            }
        });
        flash('Appréciations des groupes enregistrées.');
    } catch (InvalidArgumentException $exception) {
        flash($exception->getMessage(), 'error');
    }
    redirect($url);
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
    $groups = rows('SELECT id,name FROM bulletin_subject_groups WHERE class_id=? ORDER BY name', [$classId]);
    $selectedId = (int) ($_GET['bulletin_group_id'] ?? 0);
    $selected = array_column($groups, null, 'id')[$selectedId] ?? null;
    $url = '?page=structure&section=bulletin-groups&class_id=' . $classId;
    ?>
    <section class="panel">
        <h2>Groupes de matières du primaire</h2>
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
                <label>Nom du groupe<input required maxlength="100" name="name" value="<?= e($selected['name'] ?? '') ?>" placeholder="Français"></label>
                <fieldset>
                    <legend>Matières du groupe</legend>
                    <?php foreach ($subjects as $subject): ?>
                        <?php $checked = $selected && (int) $subject['group_id'] === (int) $selected['id']; ?>
                        <label class="check">
                            <input type="checkbox" name="subject_ids[]" value="<?= (int) $subject['id'] ?>" <?= $checked ? 'checked' : '' ?> <?= $subject['group_id'] && !$checked ? 'disabled' : '' ?>>
                            <?= e($subject['name']) ?>
                        </label>
                    <?php endforeach; ?>
                    <?php if (!$subjects): ?><p>Ajoutez d’abord les enseignements depuis les affectations.</p><?php endif; ?>
                </fieldset>
                <button>Enregistrer le groupe</button>
            </form>
            <?php if ($selected && !one('SELECT group_id FROM bulletin_subject_group_comments WHERE group_id=? LIMIT 1', [$selected['id']])): ?>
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
}

function render_bulletin_group_comments(int $classId, int $studentId, int $periodId, bool $locked): void
{
    $groups = array_column(bulletin_group_members($classId, $studentId, $periodId), null, 'id');
    if (!$groups) {
        return;
    }
    ?>
    <section class="panel council-group-comments" id="bulletin-group-comments">
        <h2>Appréciations des groupes de matières</h2>
        <form method="post" data-dirty-guard>
            <?= form_action_fields('save_bulletin_group_comments') ?>
            <input type="hidden" name="class_id" value="<?= $classId ?>">
            <input type="hidden" name="student_id" value="<?= $studentId ?>">
            <input type="hidden" name="period_id" value="<?= $periodId ?>">
            <?php foreach ($groups as $group): ?>
                <?php $groupId = (int) $group['id']; ?>
                <div>
                    <label for="bulletin-group-comment-<?= $groupId ?>"><?= e($group['name']) ?></label>
                    <textarea id="bulletin-group-comment-<?= $groupId ?>" name="group_comments[<?= $groupId ?>]" maxlength="300" rows="3" data-character-count <?= $locked ? 'readonly' : '' ?>><?= e($group['comment'] ?? '') ?></textarea>
                </div>
            <?php endforeach; ?>
            <?php if ($locked): ?><p>Déverrouillez le bulletin pour modifier ces appréciations.</p>
            <?php else: ?><button>Enregistrer les appréciations des groupes</button><?php endif; ?>
        </form>
    </section>
    <?php
}
