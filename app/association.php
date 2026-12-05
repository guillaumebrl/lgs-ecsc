<?php

declare(strict_types=1);

/**
 * Écrans de l'association : vue d'ensemble, annuaire, CA, bureau, mandats,
 * échéances, contrôle de cohérence et référentiels.
 *
 * Les règles sont dans association_rules.php : ce module ne fait que les appeler.
 */

/**
 * @return array<string, string>
 */
function association_tabs(): array
{
    $tabs = [
        'overview' => 'Vue d’ensemble',
        'directory' => 'Annuaire',
        'board' => 'Conseil d’administration',
        'executive' => 'Bureau',
        'mandates' => 'Mandats',
        'deadlines' => 'Échéances',
        'control' => 'Contrôle',
    ];
    if (can_manage_association_references()) {
        $tabs['references'] = 'Référentiels';
    }

    return $tabs;
}

function render_association_nav(string $active, string $date = ''): void
{
    $suffix = $date !== '' ? '&amp;date=' . e($date) : '';
    ?>
    <nav class="module-tabs" aria-label="Association">
        <?php foreach (association_tabs() as $tab => $label): ?>
            <a class="button <?= $active === $tab ? '' : 'secondary' ?>" href="?page=association&amp;tab=<?= e($tab) . $suffix ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
        <?php if (can_manage_exchanges()): ?>
            <a class="button secondary push-right" href="?page=administrative-exchange">Échanges administratifs</a>
        <?php endif; ?>
    </nav>
    <?php
}

/**
 * Crée ou modifie une attribution de rôle manuel.
 *
 * @param array<string, mixed> $values guardian_id, association_role_id, starts_on, ends_on, decision_reference, notes
 */
function association_save_role_assignment(?int $assignmentId, array $values): int
{
    return transaction(function () use ($assignmentId, $values): int {
        $before = $assignmentId ? one('SELECT * FROM association_role_assignments WHERE id=?' . sql_lock_clause(), [$assignmentId]) : null;
        if ($assignmentId && !$before) {
            throw new InvalidArgumentException('Attribution introuvable.');
        }
        if ($before) {
            $values['guardian_id'] = (int) $before['guardian_id'];
            $values['association_role_id'] = (int) $before['association_role_id'];
        }
        association_throw_errors(validate_role_assignment($values, $assignmentId));
        $values['updated_by'] = user()['id'] ?? null;
        if ($before) {
            update_row('association_role_assignments', (int) $assignmentId, $values);
            audit('update', 'association_role_assignment', $assignmentId, $before, $values);

            return (int) $assignmentId;
        }
        $id = insert_row('association_role_assignments', $values + ['source' => 'manual', 'created_by' => user()['id'] ?? null]);
        audit('create', 'association_role_assignment', $id, null, $values);

        return $id;
    });
}

/**
 * Supprime une attribution de rôle saisie par erreur (RM-SUP-02).
 */
function association_delete_role_assignment(int $assignmentId): void
{
    transaction(function () use ($assignmentId): void {
        $assignment = one(
            'SELECT a.*,r.code FROM association_role_assignments a JOIN association_roles r ON r.id=a.association_role_id WHERE a.id=?',
            [$assignmentId]
        );
        if (!$assignment) {
            throw new InvalidArgumentException('Attribution introuvable.');
        }
        $guardianId = (int) $assignment['guardian_id'];
        $remaining = array_values(array_filter(
            association_role_periods([$guardianId])[$guardianId][$assignment['code']] ?? [],
            fn (array $period): bool => $period['id'] !== $assignmentId
        ));
        $impacts = association_dependent_mandate_errors($guardianId, $assignment['code'], $remaining);
        if ($impacts !== []) {
            throw new InvalidArgumentException(implode(' ', $impacts));
        }
        db()->prepare('DELETE FROM association_role_assignments WHERE id=?')->execute([$assignmentId]);
        audit('delete', 'association_role_assignment', $assignmentId, $assignment);
    });
}

/**
 * Crée ou modifie un mandat. La fonction est verrouillée pendant le contrôle (RM-MAN-06).
 *
 * @param array<string, mixed> $values guardian_id, association_position_id, starts_on, ends_on,
 *                                     elected_on, decision_reference, end_reason, notes
 */
function association_save_position_assignment(?int $assignmentId, array $values): int
{
    return transaction(function () use ($assignmentId, $values): int {
        $before = $assignmentId ? one('SELECT * FROM association_position_assignments WHERE id=?', [$assignmentId]) : null;
        if ($assignmentId && !$before) {
            throw new InvalidArgumentException('Mandat introuvable.');
        }
        if ($before) {
            $values['guardian_id'] = (int) $before['guardian_id'];
            $values['association_position_id'] = (int) $before['association_position_id'];
        }
        one('SELECT id FROM association_positions WHERE id=?' . sql_lock_clause(), [$values['association_position_id']]);
        association_throw_errors(validate_position_assignment($values, $assignmentId));
        if (($values['elected_on'] ?? null) !== null && !is_iso_date($values['elected_on'])) {
            throw new InvalidArgumentException('La date de décision est invalide.');
        }
        $values['updated_by'] = user()['id'] ?? null;
        if ($before) {
            update_row('association_position_assignments', (int) $assignmentId, $values);
            audit('update', 'association_position_assignment', $assignmentId, $before, $values);

            return (int) $assignmentId;
        }
        $id = insert_row('association_position_assignments', $values + ['created_by' => user()['id'] ?? null]);
        audit('create', 'association_position_assignment', $id, null, $values);

        return $id;
    });
}

function association_delete_position_assignment(int $assignmentId): void
{
    $assignment = one('SELECT * FROM association_position_assignments WHERE id=?', [$assignmentId]);
    if (!$assignment) {
        throw new InvalidArgumentException('Mandat introuvable.');
    }
    db()->prepare('DELETE FROM association_position_assignments WHERE id=?')->execute([$assignmentId]);
    audit('delete', 'association_position_assignment', $assignmentId, $assignment);
}

/**
 * Modifie une fonction du référentiel après simulation sur les mandats existants (RM-MAN-05).
 *
 * @param array<string, mixed> $values
 */
function association_save_position_reference(?int $positionId, array $values): int
{
    return transaction(function () use ($positionId, $values): int {
        if ($positionId) {
            $before = one('SELECT * FROM association_positions WHERE id=?', [$positionId]);
            if (!$before) {
                throw new InvalidArgumentException('Fonction introuvable.');
            }
            unset($values['code']);
            update_row('association_positions', $positionId, $values);
            $mandates = rows('SELECT DISTINCT guardian_id FROM association_position_assignments WHERE association_position_id=?', [$positionId]);
            $invalid = association_invalid_mandates(array_map(fn (array $row): int => (int) $row['guardian_id'], $mandates));
            $concerned = rows('SELECT id FROM association_position_assignments WHERE association_position_id=?', [$positionId]);
            foreach ($concerned as $mandate) {
                if (isset($invalid[(int) $mandate['id']])) {
                    throw new InvalidArgumentException('Modification refusée : un mandat existant deviendrait invalide. ' . $invalid[(int) $mandate['id']]);
                }
            }
            if (($values['cardinality'] ?? '') === 'single') {
                foreach (association_consistency_report() as $problem) {
                    if ($problem['type'] === 'Fonction unique' && str_contains($problem['record'], '« ' . $values['name'] . ' »')) {
                        throw new InvalidArgumentException('Modification refusée : plusieurs titulaires simultanés existent déjà pour cette fonction.');
                    }
                }
            }
            audit('update', 'association_position', $positionId, $before, $values);

            return $positionId;
        }
        if (!preg_match('/^[a-z][a-z0-9_]{2,59}$/', (string) ($values['code'] ?? ''))) {
            throw new InvalidArgumentException('Le code doit contenir 3 à 60 caractères : lettres minuscules, chiffres et « _ ».');
        }
        if (one('SELECT id FROM association_positions WHERE code=?', [$values['code']])) {
            throw new InvalidArgumentException('Ce code est déjà utilisé.');
        }
        $id = insert_row('association_positions', $values);
        audit('create', 'association_position', $id, null, $values);

        return $id;
    });
}

/**
 * @param array<string, mixed> $values
 */
function association_save_role_reference(?int $roleId, array $values): int
{
    return transaction(function () use ($roleId, $values): int {
        if ($roleId) {
            $before = one('SELECT * FROM association_roles WHERE id=?', [$roleId]);
            if (!$before) {
                throw new InvalidArgumentException('Rôle introuvable.');
            }
            unset($values['code'], $values['assignment_mode']);
            update_row('association_roles', $roleId, $values);
            audit('update', 'association_role', $roleId, $before, $values);

            return $roleId;
        }
        if (!preg_match('/^[a-z][a-z0-9_]{2,49}$/', (string) ($values['code'] ?? ''))) {
            throw new InvalidArgumentException('Le code doit contenir 3 à 50 caractères : lettres minuscules, chiffres et « _ ».');
        }
        if (one('SELECT id FROM association_roles WHERE code=?', [$values['code']])) {
            throw new InvalidArgumentException('Ce code est déjà utilisé.');
        }
        $id = insert_row('association_roles', $values + ['assignment_mode' => 'manual']);
        audit('create', 'association_role', $id, null, $values);

        return $id;
    });
}

function handle_association_actions(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    $action = $_POST['action'] ?? '';
    $assignmentActions = ['save_role_assignment', 'delete_role_assignment', 'save_position_assignment', 'delete_position_assignment'];
    $referenceActions = ['save_role_reference', 'save_position_reference'];
    if (!in_array($action, [...$assignmentActions, ...$referenceActions], true)) {
        return;
    }
    require_access(in_array($action, $referenceActions, true) ? can_manage_association_references() : can_manage_association());
    $assignmentId = post_int('assignment_id') ?: null;
    $back = post_string('back');
    $back = str_starts_with($back, '?page=') ? 'index.php' . $back : 'index.php?page=adult&id=' . post_int('guardian_id');
    try {
        switch ($action) {
            case 'save_role_assignment':
                association_save_role_assignment($assignmentId, [
                    'guardian_id' => post_int('guardian_id'),
                    'association_role_id' => post_int('association_role_id'),
                    'starts_on' => post_nullable('starts_on'),
                    'ends_on' => post_nullable('ends_on'),
                    'decision_reference' => post_nullable('decision_reference'),
                    'notes' => post_nullable('notes'),
                ]);
                flash('Rôle enregistré.');
                break;
            case 'delete_role_assignment':
                association_delete_role_assignment((int) $assignmentId);
                flash('Attribution supprimée.');
                break;
            case 'save_position_assignment':
                association_save_position_assignment($assignmentId, [
                    'guardian_id' => post_int('guardian_id'),
                    'association_position_id' => post_int('association_position_id'),
                    'starts_on' => post_nullable('starts_on'),
                    'ends_on' => post_nullable('ends_on'),
                    'elected_on' => post_nullable('elected_on'),
                    'decision_reference' => post_nullable('decision_reference'),
                    'end_reason' => post_nullable('end_reason'),
                    'notes' => post_nullable('notes'),
                ]);
                flash('Mandat enregistré.');
                break;
            case 'delete_position_assignment':
                association_delete_position_assignment((int) $assignmentId);
                flash('Mandat supprimé.');
                break;
            case 'save_role_reference':
                association_save_role_reference(post_int('role_id') ?: null, [
                    'code' => post_string('code'),
                    'name' => post_string('name') ?: throw new InvalidArgumentException('Le libellé est obligatoire.'),
                    'grants_membership' => post_bool('grants_membership'),
                    'sort_order' => post_int('sort_order'),
                    'active' => post_bool('active'),
                ]);
                flash('Rôle du référentiel enregistré.');
                break;
            case 'save_position_reference':
                association_save_position_reference(post_int('position_id') ?: null, [
                    'code' => post_string('code'),
                    'name' => post_string('name') ?: throw new InvalidArgumentException('Le libellé est obligatoire.'),
                    'required_role_id' => post_int('required_role_id') ?: null,
                    'cardinality' => post_string('cardinality') === 'multiple' ? 'multiple' : 'single',
                    'grants_statutory_member' => post_bool('grants_statutory_member'),
                    'grants_executive_board_member' => post_bool('grants_executive_board_member'),
                    'grants_board_member' => post_bool('grants_board_member'),
                    'required_title' => post_nullable('required_title'),
                    'sort_order' => post_int('sort_order'),
                    'active' => post_bool('active'),
                ]);
                flash('Fonction du référentiel enregistrée.');
                break;
        }
    } catch (InvalidArgumentException $exception) {
        flash($exception->getMessage(), 'error');
    }
    redirect($back);
}

/**
 * Rôles et mandats d'un adulte, avec formulaires d'attribution guidés.
 *
 * @param array<string, mixed> $adult
 */
function render_adult_assignments_panel(array $adult, string $date): void
{
    $guardianId = (int) $adult['id'];
    $canManage = can_manage_association();
    $roles = rows(
        'SELECT a.*,r.name label FROM association_role_assignments a JOIN association_roles r ON r.id=a.association_role_id
         WHERE a.guardian_id=? ORDER BY (a.ends_on IS NULL) DESC,a.ends_on DESC,a.starts_on DESC',
        [$guardianId]
    );
    $mandates = rows(
        'SELECT a.*,p.name label FROM association_position_assignments a JOIN association_positions p ON p.id=a.association_position_id
         WHERE a.guardian_id=? ORDER BY (a.ends_on IS NULL) DESC,a.ends_on DESC,a.starts_on DESC',
        [$guardianId]
    );
    $back = '?page=adult&id=' . $guardianId . '&date=' . $date;
    ?>
    <section class="panel">
        <div class="panel-head">
            <div><p class="eyebrow">Association</p><h2>Mandats</h2></div>
            <?php if ($canManage && $adult['active']): ?>
                <button type="button" class="secondary" data-dialog-open="dialog-mandate">+ Ajouter un mandat</button>
            <?php endif; ?>
        </div>
        <?php render_assignment_table($mandates, 'position', $date, $canManage, $back); ?>
    </section>
    <section class="panel">
        <div class="panel-head">
            <div><p class="eyebrow">Association</p><h2>Rôles explicites</h2></div>
            <?php if ($canManage && $adult['active']): ?>
                <button type="button" class="secondary" data-dialog-open="dialog-role">+ Attribuer un rôle</button>
            <?php endif; ?>
        </div>
        <?php render_assignment_table($roles, 'role', $date, $canManage, $back); ?>
    </section>
    <?php
    if ($canManage && $adult['active']) {
        render_role_dialog($guardianId, $back);
        render_mandate_dialog($guardianId, $back);
    }
}

/**
 * Tableau historique d'attributions avec état et actions.
 *
 * @param list<array<string, mixed>> $items
 */
function render_assignment_table(array $items, string $kind, string $date, bool $canManage, string $back, bool $showPerson = false): void
{
    if (!$items) {
        echo '<p class="muted">Aucun ' . ($kind === 'role' ? 'rôle explicite.' : 'mandat.') . '</p>';

        return;
    }
    ?>
    <div class="table-wrap">
        <table class="assignment-table">
            <thead>
            <tr>
                <?php if ($showPerson): ?><th>Personne</th><?php endif; ?>
                <th><?= $kind === 'role' ? 'Rôle' : 'Fonction' ?></th>
                <th>Période</th>
                <th>État</th>
                <th>Décision</th>
                <?php if ($canManage): ?><th><span class="sr-only">Actions</span></th><?php endif; ?>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($items as $item): ?>
                <?php $state = association_period_state($item['starts_on'], $item['ends_on'], $date); ?>
                <tr class="state-<?= e(text_comparison($state)) ?>">
                    <?php if ($showPerson): ?>
                        <td><a href="?page=adult&amp;id=<?= (int) $item['guardian_id'] ?>"><?= e(adult_display_name($item, true)) ?></a></td>
                    <?php endif; ?>
                    <td><strong><?= e($item['label']) ?></strong><?php if ($item['notes']): ?><small><?= e($item['notes']) ?></small><?php endif; ?></td>
                    <td><?= e(association_period_label($item['starts_on'], $item['ends_on'])) ?><?php if (!empty($item['end_reason'])): ?><small>Fin : <?= e($item['end_reason']) ?></small><?php endif; ?></td>
                    <td><span class="state-chip"><?= e($state) ?></span></td>
                    <td><?= e(trim(($item['elected_on'] ?? null ? fr_date($item['elected_on']) . ' · ' : '') . ($item['decision_reference'] ?? ''), ' ·')) ?></td>
                    <?php if ($canManage): ?>
                        <td class="row-actions">
                            <?php render_assignment_edit($item, $kind, $back); ?>
                        </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
}

/**
 * Formulaire de clôture, modification et suppression d'une attribution.
 *
 * @param array<string, mixed> $item
 */
function render_assignment_edit(array $item, string $kind, string $back): void
{
    static $datalistDone = false;
    $prefix = $kind === 'role' ? 'role' : 'position';
    $dialogId = 'dialog-assignment-' . $prefix . '-' . (int) $item['id'];
    ?>
    <button type="button" class="row-edit-toggle" data-dialog-open="<?= e($dialogId) ?>">Modifier</button>
    <dialog id="<?= e($dialogId) ?>" class="panel dialog">
        <form method="post">
            <?= form_action_fields('save_' . $prefix . '_assignment') ?>
            <input type="hidden" name="assignment_id" value="<?= (int) $item['id'] ?>">
            <input type="hidden" name="guardian_id" value="<?= (int) $item['guardian_id'] ?>">
            <input type="hidden" name="back" value="<?= e($back) ?>">
            <div class="dialog-head">
                <div>
                    <p class="eyebrow"><?= $kind === 'role' ? 'Rôle' : 'Mandat' ?><?= isset($item['last_name']) ? ' · ' . e(adult_display_name($item, true)) : '' ?></p>
                    <h2><?= e($item['label']) ?></h2>
                </div>
                <button type="button" class="icon-close" data-dialog-close aria-label="Fermer">×</button>
            </div>
            <fieldset class="form-section">
                <legend>Période</legend>
                <div class="form-row">
                    <label>Début<input type="date" name="starts_on" required value="<?= e($item['starts_on']) ?>"></label>
                    <label>Fin <small>(vide = en cours)</small><input type="date" name="ends_on" value="<?= e($item['ends_on']) ?>"></label>
                </div>
                <?php if ($kind === 'position'): ?>
                    <label>Motif de fin<input name="end_reason" value="<?= e($item['end_reason']) ?>" list="end-reasons" placeholder="Échéance, démission…"></label>
                <?php endif; ?>
            </fieldset>
            <fieldset class="form-section">
                <legend>Décision</legend>
                <div class="form-row">
                    <?php if ($kind === 'position'): ?>
                        <label>Date de décision<input type="date" name="elected_on" value="<?= e($item['elected_on']) ?>"></label>
                    <?php endif; ?>
                    <label>Référence<input name="decision_reference" value="<?= e($item['decision_reference']) ?>" placeholder="AG du…, CA du…"></label>
                </div>
                <label>Notes<input name="notes" value="<?= e($item['notes']) ?>"></label>
            </fieldset>
            <div class="dialog-actions">
                <button type="submit" class="danger-link" form="<?= e($dialogId) ?>-delete">Supprimer (erreur de saisie)</button>
                <span class="push-right"></span>
                <button type="button" class="secondary" data-dialog-close>Annuler</button>
                <button>Enregistrer</button>
            </div>
        </form>
        <form method="post" id="<?= e($dialogId) ?>-delete" hidden
              data-confirm="Supprimer cette attribution saisie par erreur ? Pour une fin normale, renseignez plutôt une date de fin.">
            <?= form_action_fields('delete_' . $prefix . '_assignment') ?>
            <input type="hidden" name="assignment_id" value="<?= (int) $item['id'] ?>">
            <input type="hidden" name="guardian_id" value="<?= (int) $item['guardian_id'] ?>">
            <input type="hidden" name="back" value="<?= e($back) ?>">
        </form>
    </dialog>
    <?php
    if (!$datalistDone) {
        $datalistDone = true;
        echo '<datalist id="end-reasons"><option value="Échéance"><option value="Démission"><option value="Révocation"><option value="Départ de l’établissement"></datalist>';
    }
}

function render_role_dialog(int $guardianId, string $back): void
{
    ?>
    <dialog id="dialog-role" class="panel dialog">
        <form method="post">
            <?= form_action_fields('save_role_assignment') ?>
            <input type="hidden" name="guardian_id" value="<?= $guardianId ?>">
            <input type="hidden" name="back" value="<?= e($back) ?>">
            <div class="dialog-head">
                <div><p class="eyebrow">Association</p><h2>Attribuer un rôle</h2></div>
                <button type="button" class="icon-close" data-dialog-close aria-label="Fermer">×</button>
            </div>
            <label>Rôle
                <select name="association_role_id" required>
                    <?php foreach (association_manual_roles() as $role): ?>
                        <option value="<?= (int) $role['id'] ?>"><?= e($role['name'] . ($role['grants_membership'] ? ' — confère l’adhésion' : '')) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <div class="form-row">
                <label>Début<input type="date" name="starts_on" required value="<?= e(today()) ?>"></label>
                <label>Fin <small>(facultative)</small><input type="date" name="ends_on"></label>
            </div>
            <details class="form-more">
                <summary>Référence de décision et notes</summary>
                <label>Référence de décision<input name="decision_reference" placeholder="AG du…, convention…"></label>
                <label>Notes<input name="notes"></label>
            </details>
            <div class="dialog-actions">
                <span class="push-right"></span>
                <button type="button" class="secondary" data-dialog-close>Annuler</button>
                <button>Attribuer</button>
            </div>
        </form>
    </dialog>
    <?php
}

/**
 * Dialogue « Ajouter un mandat » : prérequis, effets et titulaire actuel s'affichent
 * selon la fonction choisie. Sans titulaire imposé, un champ filtre la liste des adultes.
 */
function render_mandate_dialog(?int $guardianId, string $back, ?int $positionId = null): void
{
    static $holders = null;
    static $adults = null;
    if ($holders === null) {
        $holders = [];
        foreach (rows('SELECT a.association_position_id,g.last_name,g.first_name FROM association_position_assignments a
            JOIN guardians g ON g.id=a.guardian_id WHERE a.starts_on<=? AND (a.ends_on IS NULL OR a.ends_on>=?)', [today(), today()]) as $row) {
            $holders[(int) $row['association_position_id']][] = mb_strtoupper($row['last_name']) . ' ' . $row['first_name'];
        }
    }
    if ($adults === null && !$guardianId) {
        $adults = rows('SELECT id,title,last_name,first_name,email FROM guardians WHERE active=1 ORDER BY last_name,first_name');
    }
    $dialogId = 'dialog-mandate' . ($positionId ? '-' . $positionId : '');
    $positions = array_filter(association_positions(true), fn (array $position): bool => !$positionId || (int) $position['id'] === $positionId);
    $single = $positionId ? reset($positions) : null;
    ?>
    <dialog id="<?= e($dialogId) ?>" class="panel dialog">
        <form method="post" data-mandate-form>
            <?= form_action_fields('save_position_assignment') ?>
            <input type="hidden" name="back" value="<?= e($back) ?>">
            <div class="dialog-head">
                <div>
                    <p class="eyebrow"><?= $single ? 'Nommer un titulaire' : 'Association' ?></p>
                    <h2><?= $single ? e($single['name']) : 'Ajouter un mandat' ?></h2>
                </div>
                <button type="button" class="icon-close" data-dialog-close aria-label="Fermer">×</button>
            </div>
            <?php if ($guardianId): ?>
                <input type="hidden" name="guardian_id" value="<?= $guardianId ?>">
            <?php else: ?>
                <div class="person-picker">
                    <label>Titulaire
                        <input type="search" placeholder="Filtrer par nom, prénom ou e-mail…" data-select-filter autocomplete="off">
                    </label>
                    <select name="guardian_id" required size="6" aria-label="Adulte">
                        <?php foreach ($adults as $adult): ?>
                            <option value="<?= (int) $adult['id'] ?>"><?= e(adult_display_name($adult, true) . ($adult['email'] ? ' — ' . $adult['email'] : '')) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="muted">Personne absente ? <a href="?page=adult">Créer la fiche adulte</a>.</small>
                </div>
            <?php endif; ?>
            <label<?= $single ? ' hidden' : '' ?>>Fonction
                <select name="association_position_id" required data-mandate-position>
                    <?php foreach ($positions as $position): ?>
                        <option value="<?= (int) $position['id'] ?>"
                                data-requires="<?= e($position['required_role_name'] ?? '') ?>"
                                data-effects="<?= e(implode(', ', association_position_effects($position))) ?>"
                                data-cardinality="<?= e($position['cardinality']) ?>"
                                data-title="<?= e($position['required_title'] ?? '') ?>"
                                data-holders="<?= e(implode(', ', $holders[(int) $position['id']] ?? [])) ?>">
                            <?= e($position['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <div class="mandate-info" data-mandate-info aria-live="polite"></div>
            <div class="form-row">
                <label>Début<input type="date" name="starts_on" required value="<?= e(today()) ?>"></label>
                <label>Fin prévue <small>(facultative)</small><input type="date" name="ends_on"></label>
            </div>
            <details class="form-more">
                <summary>Décision et notes</summary>
                <div class="form-row">
                    <label>Date de décision<input type="date" name="elected_on"></label>
                    <label>Référence<input name="decision_reference" placeholder="AG du…, PV n°…"></label>
                </div>
                <label>Notes<input name="notes"></label>
            </details>
            <div class="dialog-actions">
                <span class="push-right"></span>
                <button type="button" class="secondary" data-dialog-close>Annuler</button>
                <button>Enregistrer le mandat</button>
            </div>
        </form>
    </dialog>
    <?php
}

/**
 * Point d'entrée de la page « Association ».
 */
function render_association_page(): never
{
    require_access(can_view_association());
    $tab = get_string('tab');
    $tab = array_key_exists($tab, association_tabs()) ? $tab : 'overview';
    $date = is_iso_date(get_string('date')) ? get_string('date') : today();
    if ($tab === 'directory' && in_array(get_string('export'), ['csv', 'xlsx', 'print'], true)) {
        association_directory_export($date, get_string('export'));
    }
    if ($tab === 'deadlines' && get_string('export') === 'csv') {
        association_deadlines_export();
    }
    if (in_array($tab, ['board', 'executive'], true) && in_array(get_string('export'), ['csv', 'print'], true)) {
        association_composition_export($tab, $date, get_string('export'));
    }
    header_html('Association');
    render_association_nav($tab, $date);
    match ($tab) {
        'directory' => render_association_directory($date),
        'board', 'executive' => render_association_composition($tab, $date),
        'mandates' => render_association_mandates($date),
        'deadlines' => render_association_deadlines(),
        'control' => render_association_control(),
        'references' => render_association_references(),
        default => render_association_overview($date),
    };
    footer_html();
    exit;
}

function render_association_date_form(string $tab, string $date, string $extra = ''): void
{
    ?>
    <form method="get" class="panel date-bar">
        <input type="hidden" name="page" value="association">
        <input type="hidden" name="tab" value="<?= e($tab) ?>">
        <label for="association-date">Situation au</label>
        <input type="date" id="association-date" name="date" value="<?= e($date) ?>">
        <?= $extra ?>
        <button>Afficher</button>
        <?php if ($date !== today()): ?>
            <a class="small-link" href="?page=association&amp;tab=<?= e($tab) ?>">Revenir à aujourd’hui</a>
        <?php endif; ?>
    </form>
    <?php
}

function render_association_overview(string $date): void
{
    render_association_date_form('overview', $date);
    $adults = rows('SELECT id FROM guardians WHERE active=1');
    $statuses = association_statuses(array_map(fn (array $row): int => (int) $row['id'], $adults), $date);
    $counts = ['member' => 0, 'legal_representative' => 0, 'board_member' => 0, 'executive_board_member' => 0];
    foreach ($statuses as $status) {
        foreach (array_keys($counts) as $code) {
            $counts[$code] += isset($status[$code]) ? 1 : 0;
        }
    }
    $limit = add_days($date, 60);
    $deadlines = (int) (one(
        'SELECT (SELECT COUNT(*) FROM association_role_assignments WHERE ends_on BETWEEN ? AND ?)
              + (SELECT COUNT(*) FROM association_position_assignments WHERE ends_on BETWEEN ? AND ?) total',
        [$date, $limit, $date, $limit]
    )['total'] ?? 0);
    $vacant = array_filter(association_positions(true), function (array $position) use ($date): bool {
        return !one('SELECT id FROM association_position_assignments WHERE association_position_id=? AND starts_on<=? AND (ends_on IS NULL OR ends_on>=?)', [$position['id'], $date, $date]);
    });
    $labels = association_status_labels();
    $cards = [
        ['member', 'directory', 'status=member'],
        ['legal_representative', 'directory', 'status=legal_representative'],
        ['board_member', 'board', ''],
        ['executive_board_member', 'executive', ''],
    ];
    $canManage = can_manage_association();
    $back = '?page=association&tab=overview&date=' . $date;
    $actions = [
        ['?page=association&tab=directory', 'Rechercher un adulte', 'Annuaire filtrable et exportable', true],
        ['?page=adult', 'Créer une fiche adulte', 'Parent, enseignant, bénévole…', $canManage],
        ['?page=association&tab=mandates', 'Gérer les mandats', 'Nommer, modifier ou clore', true],
        ['?page=association&tab=control', 'Contrôle de cohérence', 'Mandats invalides, doublons', true],
    ];
    ?>
    <section class="overview-stats" aria-label="Indicateurs au <?= e(fr_date($date)) ?>">
        <?php foreach ($cards as [$code, $tab, $query]): ?>
            <a class="task-card" href="?page=association&amp;tab=<?= $tab ?>&amp;date=<?= e($date) ?><?= $query ? '&amp;' . e($query) : '' ?>">
                <span><?= e($labels[$code]) ?></span><strong><?= $counts[$code] ?></strong><b>Voir la liste →</b>
            </a>
        <?php endforeach; ?>
        <a class="task-card<?= $deadlines ? ' task-card-alert' : '' ?>" href="?page=association&amp;tab=deadlines">
            <span>Échéances à 60 jours</span><strong><?= $deadlines ?></strong><b>Préparer →</b>
        </a>
    </section>
    <div class="overview-cols">
        <section class="panel">
            <div class="panel-head">
                <div><p class="eyebrow">Au <?= e(fr_date($date)) ?></p><h2>Fonctions vacantes</h2></div>
                <span class="badge"><?= count($vacant) ?></span>
            </div>
            <?php if ($vacant): ?>
                <table class="compact-table">
                    <tbody>
                    <?php foreach ($vacant as $position): ?>
                        <tr>
                            <td><strong><?= e($position['name']) ?></strong></td>
                            <td class="muted"><?= e($position['required_role_name'] ? 'Requiert : ' . $position['required_role_name'] : 'Sans prérequis') ?></td>
                            <td class="cell-action">
                                <?php if ($canManage): ?>
                                    <button type="button" class="secondary small" data-dialog-open="dialog-mandate-<?= (int) $position['id'] ?>">Nommer</button>
                                    <?php render_mandate_dialog(null, $back, (int) $position['id']); ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p class="muted">Toutes les fonctions sont pourvues.</p>
            <?php endif; ?>
        </section>
        <section class="panel">
            <p class="eyebrow">Actions rapides</p>
            <h2>Gérer l’association</h2>
            <nav class="action-list">
                <?php foreach ($actions as [$href, $label, $hint, $visible]): ?>
                    <?php if ($visible): ?>
                        <a href="<?= e($href) ?>"><span><strong><?= e($label) ?></strong><small><?= e($hint) ?></small></span><b aria-hidden="true">→</b></a>
                    <?php endif; ?>
                <?php endforeach; ?>
            </nav>
        </section>
    </div>
    <?php
}

/**
 * Colonnes disponibles dans l'annuaire selon les droits.
 *
 * @return array<string, string>
 */
function association_directory_columns(string $population): array
{
    if ($population === 'students') {
        return [
            'last_name' => 'Nom', 'first_name' => 'Prénom', 'birth_date' => 'Date de naissance', 'gender' => 'Sexe',
            'ine' => 'INE', 'class' => 'Classe', 'family' => 'Famille', 'guardians' => 'Représentants légaux',
            'guardian_emails' => 'E-mails des responsables', 'guardian_phones' => 'Téléphones des responsables',
            'address' => 'Adresse de résidence',
        ];
    }
    $columns = [
        'title' => 'Civilité', 'last_name' => 'Nom', 'first_name' => 'Prénom', 'email' => 'E-mail', 'phone' => 'Téléphone',
        'families' => 'Familles', 'statuses' => 'Statuts', 'mandates' => 'Mandats en cours',
    ];
    if (can_view_private_contact_data()) {
        $columns += ['birth_name' => 'Nom de naissance', 'birth_date' => 'Date de naissance', 'address' => 'Adresse', 'city' => 'Ville'];
    }

    return $columns;
}

/**
 * Filtres de l'annuaire lus dans la requête.
 *
 * @return array<string, string>
 */
function association_directory_filters(): array
{
    $population = get_string('population') === 'students' && can_manage_exchanges() ? 'students' : 'adults';

    return [
        'population' => $population,
        'q' => get_string('q'),
        'status' => get_string('status'),
        'position' => get_string('position'),
        'family' => get_string('family'),
        'state' => in_array(get_string('state'), ['archived', 'all'], true) ? get_string('state') : 'active',
        'sort' => in_array(get_string('sort'), ['name', 'status', 'mandate'], true) ? get_string('sort') : 'name',
    ];
}

/**
 * Lignes de l'annuaire (valeurs déjà formatées pour l'affichage et l'export).
 *
 * @param array<string, string> $filters
 * @return list<array<string, string>>
 */
function association_directory_rows(string $date, array $filters): array
{
    if ($filters['population'] === 'students') {
        return association_directory_student_rows($date, $filters);
    }
    $where = match ($filters['state']) {
        'archived' => 'WHERE active=0',
        'all' => '',
        default => 'WHERE active=1',
    };
    $adults = rows("SELECT * FROM guardians {$where} ORDER BY last_name,first_name");
    $ids = array_map(fn (array $adult): int => (int) $adult['id'], $adults);
    $statuses = association_statuses($ids, $date);
    $labels = association_status_labels();
    $families = [];
    foreach (rows('SELECT fg.guardian_id,f.family_label FROM family_guardians fg JOIN families f ON f.id=fg.family_id ORDER BY f.family_label') as $row) {
        $families[(int) $row['guardian_id']][] = $row['family_label'];
    }
    $mandates = [];
    foreach (rows('SELECT a.guardian_id,a.association_position_id,p.name,p.sort_order FROM association_position_assignments a
        JOIN association_positions p ON p.id=a.association_position_id
        WHERE a.starts_on<=? AND (a.ends_on IS NULL OR a.ends_on>=?) ORDER BY p.sort_order', [$date, $date]) as $row) {
        $mandates[(int) $row['guardian_id']][(int) $row['association_position_id']] = $row['name'];
    }
    $search = text_comparison($filters['q']);
    $result = [];
    foreach ($adults as $adult) {
        $id = (int) $adult['id'];
        $status = $statuses[$id] ?? [];
        if ($filters['status'] === 'no_mandate') {
            if (!isset($status['member']) || isset($mandates[$id])) {
                continue;
            }
        } elseif ($filters['status'] !== '' && !isset($status[$filters['status']])) {
            continue;
        }
        if ($filters['position'] !== '' && !isset($mandates[$id][(int) $filters['position']])) {
            continue;
        }
        if (($filters['family'] === 'with' && empty($families[$id])) || ($filters['family'] === 'without' && !empty($families[$id]))) {
            continue;
        }
        if ($search !== '') {
            $haystack = text_comparison(implode(' ', [$adult['last_name'], $adult['birth_name'], $adult['first_name'], $adult['email']]))
                . ' ' . preg_replace('/\D+/', '', (string) phone_display($adult['phone']));
            $digits = preg_replace('/\D+/', '', $filters['q']) ?? '';
            if (!str_contains($haystack, $search) && ($digits === '' || !str_contains($haystack, $digits))) {
                continue;
            }
        }
        $result[] = [
            '_id' => (string) $id,
            '_active' => (string) $adult['active'],
            '_rank_status' => (string) count($status),
            'title' => (string) $adult['title'],
            'last_name' => mb_strtoupper((string) $adult['last_name']),
            'first_name' => (string) $adult['first_name'],
            'email' => (string) $adult['email'],
            'phone' => phone_display($adult['phone']),
            'families' => implode("\n", $families[$id] ?? []),
            'statuses' => implode("\n", array_map(fn (string $code): string => $labels[$code] ?? $code, array_keys($status))),
            'mandates' => implode("\n", $mandates[$id] ?? []),
            'birth_name' => (string) $adult['birth_name'],
            'birth_date' => fr_date($adult['birth_date']),
            'address' => trim(implode(', ', array_filter([$adult['address_line1'], $adult['address_line2'], trim($adult['postal_code'] . ' ' . $adult['city'])]))),
            'city' => (string) $adult['city'],
        ];
    }
    if ($filters['sort'] === 'status') {
        usort($result, fn (array $a, array $b): int => [(int) $b['_rank_status'], $a['last_name']] <=> [(int) $a['_rank_status'], $b['last_name']]);
    } elseif ($filters['sort'] === 'mandate') {
        usort($result, fn (array $a, array $b): int => [$a['mandates'] === '', $a['mandates'], $a['last_name']] <=> [$b['mandates'] === '', $b['mandates'], $b['last_name']]);
    }

    return $result;
}

/**
 * Élèves inscrits à la date, avec leurs représentants légaux.
 *
 * @param array<string, string> $filters
 * @return list<array<string, string>>
 */
function association_directory_student_rows(string $date, array $filters): array
{
    $students = rows(
        'SELECT s.*,c.name class_name,c.level,f.family_label,f.address_line1 f_address1,f.address_line2 f_address2,
                f.postal_code f_postal,f.city f_city
         FROM students s
         JOIN enrollments e ON e.student_id=s.id
         JOIN classes c ON c.id=e.class_id
         JOIN school_years y ON y.id=c.school_year_id
         LEFT JOIN families f ON f.id=s.family_id
         WHERE s.active=1 AND y.starts_on<=? AND y.ends_on>=?
           AND (e.entered_on IS NULL OR e.entered_on<=?) AND (e.left_on IS NULL OR e.left_on>=?)
         ORDER BY s.last_name,s.first_name',
        [$date, $date, $date, $date]
    );
    $search = text_comparison($filters['q']);
    $result = [];
    foreach ($students as $student) {
        if ($search !== '' && !str_contains(text_comparison($student['last_name'] . ' ' . $student['first_name'] . ' ' . $student['registration_number']), $search)) {
            continue;
        }
        $guardians = $student['family_id'] ? array_values(array_filter(
            family_guardian_links((int) $student['family_id']),
            fn (array $link): bool => (bool) $link['legal_guardian']
        )) : [];
        $hasOwnAddress = trim((string) $student['postal_code']) !== '';
        $result[] = [
            '_id' => (string) $student['id'],
            'last_name' => mb_strtoupper((string) $student['last_name']),
            'first_name' => (string) $student['first_name'],
            'birth_date' => fr_date($student['birth_date']),
            'gender' => gender_label($student['gender']),
            'ine' => (string) $student['registration_number'],
            'class' => (string) ($student['level'] ?: $student['class_name']),
            'family' => (string) $student['family_label'],
            'guardians' => implode("\n", array_map(fn (array $g): string => adult_display_name($g, true), $guardians)),
            'guardian_emails' => implode("\n", array_filter(array_column($guardians, 'email'))),
            'guardian_phones' => implode("\n", array_filter(array_map(fn (array $g): string => phone_display($g['phone']), $guardians))),
            'address' => trim(implode(', ', array_filter($hasOwnAddress
                ? [$student['address_line1'], $student['address_line2'], trim($student['postal_code'] . ' ' . $student['city'])]
                : [$student['f_address1'], $student['f_address2'], trim($student['f_postal'] . ' ' . $student['f_city'])]))),
        ];
    }

    return $result;
}

/**
 * Colonnes choisies par l'utilisateur.
 *
 * @param array<string, string> $available
 * @return array<string, string>
 */
function association_selected_columns(array $available, string $population): array
{
    $requested = $_GET['columns'] ?? null;
    if (!is_array($requested) || $requested === []) {
        $requested = $population === 'students'
            ? ['last_name', 'first_name', 'birth_date', 'class', 'guardians', 'guardian_emails']
            : ['last_name', 'first_name', 'email', 'phone', 'statuses', 'mandates'];
    }

    return array_intersect_key($available, array_flip(array_filter($requested, 'is_string')));
}

function association_directory_export(string $date, string $format): never
{
    $filters = association_directory_filters();
    $columns = association_selected_columns(association_directory_columns($filters['population']), $filters['population']);
    $rows = association_directory_rows($date, $filters);
    $values = array_map(fn (array $row): array => array_map(fn (string $field): string => $row[$field] ?? '', array_keys($columns)), $rows);
    $title = ($filters['population'] === 'students' ? 'Élèves' : 'Annuaire des adultes') . ' au ' . fr_date($date);
    $meta = 'Filtres : ' . (implode(', ', array_filter([
        $filters['q'] !== '' ? 'recherche « ' . $filters['q'] . ' »' : null,
        $filters['status'] !== '' ? 'statut ' . (association_status_labels()[$filters['status']] ?? 'membres sans mandat') : null,
        $filters['position'] !== '' ? 'fonction ' . (association_positions()[(int) $filters['position']]['name'] ?? '') : null,
        $filters['family'] !== '' ? ($filters['family'] === 'with' ? 'avec famille' : 'sans famille') : null,
        $filters['state'] !== 'active' ? ($filters['state'] === 'archived' ? 'archivés' : 'actifs et archivés') : null,
    ])) ?: 'aucun');
    audit('export', 'directory', null, null, ['format' => $format, 'date' => $date, 'filters' => $filters, 'rows' => count($rows)]);
    if ($format === 'csv') {
        csv_download('annuaire-' . $date . '.csv', array_values($columns), $values);
    }
    if ($format === 'xlsx') {
        $path = (string) tempnam(sys_get_temp_dir(), 'annuaire');
        spreadsheet_write_table($path, 'Annuaire', array_values($columns), $values, [$title, $meta]);
        register_shutdown_function(fn () => @unlink($path));
        send_download($path, 'annuaire-' . $date . '.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }
    render_print_table($title, $meta, array_values($columns), $values);
}

/**
 * Page d'impression autonome (A4 paysage).
 *
 * @param list<string> $headers
 * @param list<list<string>> $rows
 */
function render_print_table(string $title, string $meta, array $headers, array $rows): never
{
    global $settings;
    ?>
    <!doctype html>
    <html lang="fr">
    <head>
        <meta charset="utf-8">
        <title><?= e($title) ?></title>
        <link rel="stylesheet" href="assets/association.css?v=3">
    </head>
    <body class="print-sheet" onload="window.print()">
    <header>
        <p><?= e($settings['school_name'] ?? '') ?></p>
        <h1><?= e($title) ?></h1>
        <p class="muted"><?= e($meta) ?> · <?= count($rows) ?> ligne<?= count($rows) > 1 ? 's' : '' ?> · imprimé le <?= e(date('d/m/Y H:i')) ?></p>
    </header>
    <table>
        <thead><tr><?php foreach ($headers as $header): ?><th><?= e($header) ?></th><?php endforeach; ?></tr></thead>
        <tbody>
        <?php foreach ($rows as $row): ?>
            <tr><?php foreach ($row as $value): ?><td><?= nl2br(e($value)) ?></td><?php endforeach; ?></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </body>
    </html>
    <?php
    exit;
}

function render_association_directory(string $date): void
{
    $filters = association_directory_filters();
    $available = association_directory_columns($filters['population']);
    $columns = association_selected_columns($available, $filters['population']);
    $rows = association_directory_rows($date, $filters);
    $perPage = 50;
    $pages = max(1, (int) ceil(count($rows) / $perPage));
    $pageNumber = max(1, min($pages, (int) ($_GET['p'] ?? 1)));
    $visible = array_slice($rows, ($pageNumber - 1) * $perPage, $perPage);
    $query = $_GET;
    unset($query['p'], $query['export']);
    $labels = association_status_labels();
    $isAdults = $filters['population'] === 'adults';
    ?>
    <form method="get" class="panel directory-filters">
        <input type="hidden" name="page" value="association">
        <input type="hidden" name="tab" value="directory">
        <div class="filter-grid">
            <label>Date de référence<input type="date" name="date" value="<?= e($date) ?>"></label>
            <?php if (can_manage_exchanges()): ?>
                <label>Population
                    <select name="population" onchange="this.form.submit()">
                        <?= select_options(['adults' => 'Adultes', 'students' => 'Élèves inscrits'], $filters['population']) ?>
                    </select>
                </label>
            <?php endif; ?>
            <label class="grow">Recherche<input type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="Nom, prénom, e-mail, téléphone…"></label>
            <?php if ($isAdults): ?>
                <label>Statut
                    <select name="status">
                        <?= select_options(['' => 'Tous'] + $labels + ['no_mandate' => 'Adhérents sans mandat'], $filters['status']) ?>
                    </select>
                </label>
                <label>Mandat
                    <select name="position">
                        <?= select_options(['' => 'Tous'] + array_column(association_positions(), 'name', 'id'), $filters['position']) ?>
                    </select>
                </label>
                <label>Famille
                    <select name="family"><?= select_options(['' => 'Toutes', 'with' => 'Avec famille', 'without' => 'Sans famille'], $filters['family']) ?></select>
                </label>
                <label>Fiches
                    <select name="state"><?= select_options(['active' => 'Actives', 'archived' => 'Archivées', 'all' => 'Toutes'], $filters['state']) ?></select>
                </label>
                <label>Tri
                    <select name="sort"><?= select_options(['name' => 'Nom', 'status' => 'Statuts', 'mandate' => 'Mandat'], $filters['sort']) ?></select>
                </label>
            <?php endif; ?>
        </div>
        <details class="column-picker">
            <summary>Colonnes affichées et exportées</summary>
            <div class="inline-checks">
                <?php foreach ($available as $field => $label): ?>
                    <label class="check"><input type="checkbox" name="columns[]" value="<?= e($field) ?>" <?= isset($columns[$field]) ? 'checked' : '' ?>> <?= e($label) ?></label>
                <?php endforeach; ?>
            </div>
        </details>
        <div class="actions">
            <?php if ($isAdults): ?>
                <div class="quick-filters">
                    <?php foreach (['member' => 'Adhérents', 'board_member' => 'CA', 'executive_board_member' => 'Bureau', 'legal_representative' => 'Représentants légaux', 'teacher' => 'Enseignants', 'no_mandate' => 'Sans mandat'] as $code => $label): ?>
                        <a class="tag <?= $filters['status'] === $code ? 'active' : '' ?>" href="?<?= e(http_build_query(['page' => 'association', 'tab' => 'directory', 'date' => $date, 'status' => $code])) ?>"><?= e($label) ?></a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <button>Filtrer</button>
        </div>
    </form>
    <section class="panel">
        <div class="panel-head">
            <div>
                <p class="eyebrow">Au <?= e(fr_date($date)) ?></p>
                <h2><?= count($rows) ?> <?= $isAdults ? 'adulte' : 'élève' ?><?= count($rows) > 1 ? 's' : '' ?></h2>
            </div>
            <div class="table-actions-bar">
                <?php foreach (['csv' => 'CSV', 'xlsx' => 'Excel', 'print' => 'Imprimer'] as $format => $label): ?>
                    <a class="button secondary" href="?<?= e(http_build_query($query + ['export' => $format])) ?>"<?= $format === 'print' ? ' target="_blank"' : '' ?>><?= e($label) ?></a>
                <?php endforeach; ?>
                <?php if ($isAdults && can_manage_association()): ?>
                    <a class="button" href="?page=adult">+ Fiche adulte</a>
                <?php endif; ?>
            </div>
        </div>
        <div class="table-wrap">
            <table class="directory-table">
                <thead><tr><?php foreach ($columns as $label): ?><th><?= e($label) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach ($visible as $row): ?>
                    <tr class="<?= ($row['_active'] ?? '1') === '0' ? 'archived' : '' ?>">
                        <?php foreach (array_keys($columns) as $field): ?>
                            <td>
                                <?php if ($field === 'last_name'): ?>
                                    <a href="?page=<?= $isAdults ? 'adult' : 'student-profile' ?>&amp;id=<?= e($row['_id']) ?>&amp;date=<?= e($date) ?>"><strong><?= e($row[$field]) ?></strong></a>
                                <?php elseif ($field === 'statuses'): ?>
                                    <?php foreach (array_filter(explode("\n", $row[$field])) as $status): ?>
                                        <span class="tag"><?= e($status) ?></span>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <?= nl2br(e($row[$field] ?? '')) ?>
                                <?php endif; ?>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if (!$rows): ?><p class="empty">Aucun résultat pour ces filtres.</p><?php endif; ?>
        <?php if ($pages > 1): ?>
            <nav class="pagination" aria-label="Pages">
                <?php for ($number = 1; $number <= $pages; $number++): ?>
                    <a class="<?= $number === $pageNumber ? 'active' : '' ?>" href="?<?= e(http_build_query($query + ['p' => $number])) ?>"><?= $number ?></a>
                <?php endfor; ?>
            </nav>
        <?php endif; ?>
    </section>
    <?php
}

/**
 * Membres du CA ou du bureau à une date, avec mandats et justifications.
 *
 * @return list<array<string, mixed>>
 */
function association_composition(string $group, string $date): array
{
    $code = $group === 'executive' ? 'executive_board_member' : 'board_member';
    $adults = rows('SELECT * FROM guardians ORDER BY last_name,first_name');
    $statuses = association_statuses(array_map(fn (array $adult): int => (int) $adult['id'], $adults), $date);
    $positions = association_positions();
    $members = [];
    foreach ($adults as $adult) {
        $status = $statuses[(int) $adult['id']] ?? [];
        if (!isset($status[$code])) {
            continue;
        }
        $mandates = rows(
            'SELECT a.*,p.name,p.sort_order FROM association_position_assignments a JOIN association_positions p ON p.id=a.association_position_id
             WHERE a.guardian_id=? AND a.starts_on<=? AND (a.ends_on IS NULL OR a.ends_on>=?) ORDER BY p.sort_order',
            [$adult['id'], $date, $date]
        );
        $members[] = $adult + [
            'mandates' => $mandates,
            'sort' => $mandates ? (int) $mandates[0]['sort_order'] : 999,
            'eligibility' => implode(' ; ', array_merge(...array_values(array_intersect_key($status, ['member' => 1, 'legal_representative' => 1, 'active_member' => 1, 'teacher' => 1])) ?: [[]])),
        ];
    }
    usort($members, fn (array $a, array $b): int => [$a['sort'], $a['last_name']] <=> [$b['sort'], $b['last_name']]);
    unset($positions);

    return $members;
}

function association_composition_export(string $group, string $date, string $format): never
{
    $title = ($group === 'executive' ? 'Composition du bureau' : 'Composition du conseil d’administration') . ' au ' . fr_date($date);
    $headers = ['Fonction', 'Nom', 'Prénom', 'E-mail', 'Téléphone', 'Mandat', 'Éligibilité'];
    $rows = array_map(fn (array $member): array => [
        implode("\n", array_column($member['mandates'], 'name')),
        mb_strtoupper($member['last_name']),
        $member['first_name'],
        (string) $member['email'],
        phone_display($member['phone']),
        implode("\n", array_map(fn (array $mandate): string => association_period_label($mandate['starts_on'], $mandate['ends_on']), $member['mandates'])),
        $member['eligibility'],
    ], association_composition($group, $date));
    audit('export', 'association_composition', null, null, ['group' => $group, 'date' => $date, 'format' => $format]);
    if ($format === 'csv') {
        csv_download(($group === 'executive' ? 'bureau-' : 'ca-') . $date . '.csv', $headers, $rows);
    }
    render_print_table($title, 'Composition calculée à partir des mandats actifs', $headers, $rows);
}

function render_association_composition(string $group, string $date): void
{
    $members = association_composition($group, $date);
    render_association_date_form($group, $date);
    ?>
    <section class="panel">
        <div class="panel-head">
            <div>
                <p class="eyebrow">Au <?= e(fr_date($date)) ?> · calculé à partir des mandats</p>
                <h2><?= $group === 'executive' ? 'Bureau' : 'Conseil d’administration' ?> — <?= count($members) ?> membre<?= count($members) > 1 ? 's' : '' ?></h2>
            </div>
            <div class="table-actions-bar">
                <a class="button secondary" href="?page=association&amp;tab=<?= e($group) ?>&amp;date=<?= e($date) ?>&amp;export=csv">CSV</a>
                <a class="button secondary" target="_blank" href="?page=association&amp;tab=<?= e($group) ?>&amp;date=<?= e($date) ?>&amp;export=print">Imprimer</a>
            </div>
        </div>
        <div class="composition-grid">
            <?php foreach ($members as $member): ?>
                <article class="member-card">
                    <p class="eyebrow"><?= e(implode(' · ', array_column($member['mandates'], 'name'))) ?></p>
                    <h3><a href="?page=adult&amp;id=<?= (int) $member['id'] ?>&amp;date=<?= e($date) ?>"><?= e(adult_display_name($member, true)) ?></a></h3>
                    <p class="muted"><?= e(implode(' · ', array_filter([$member['email'], phone_display($member['phone'])]))) ?></p>
                    <?php foreach ($member['mandates'] as $mandate): ?>
                        <small><?= e($mandate['name'] . ' ' . association_period_label($mandate['starts_on'], $mandate['ends_on'])) ?></small>
                    <?php endforeach; ?>
                    <?php if ($member['eligibility']): ?><small class="muted">Éligibilité : <?= e($member['eligibility']) ?></small><?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
        <?php if (!$members): ?><p class="empty">Aucun membre à cette date.</p><?php endif; ?>
    </section>
    <?php
}

function render_association_mandates(string $date): void
{
    render_association_date_form('mandates', $date);
    $canManage = can_manage_association();
    $back = '?page=association&tab=mandates&date=' . $date;
    $all = rows(
        'SELECT a.*,p.name label,g.title,g.last_name,g.first_name FROM association_position_assignments a
         JOIN association_positions p ON p.id=a.association_position_id JOIN guardians g ON g.id=a.guardian_id
         ORDER BY p.sort_order,a.starts_on DESC'
    );
    $current = [];
    $history = [];
    foreach ($all as $mandate) {
        if (association_period_active($mandate['starts_on'], $mandate['ends_on'], $date)) {
            $current[(int) $mandate['association_position_id']][] = $mandate;
        } else {
            $history[] = $mandate;
        }
    }
    $positions = association_positions();
    $vacantCount = count(array_filter($positions, fn (array $position): bool => $position['active'] && empty($current[(int) $position['id']])));
    ?>
    <section class="panel">
        <div class="panel-head">
            <div>
                <p class="eyebrow">Au <?= e(fr_date($date)) ?> · <?= $vacantCount ?> fonction<?= $vacantCount > 1 ? 's' : '' ?> vacante<?= $vacantCount > 1 ? 's' : '' ?></p>
                <h2>Mandats</h2>
            </div>
            <?php if ($canManage): ?>
                <button type="button" data-dialog-open="dialog-mandate">+ Ajouter un mandat</button>
            <?php endif; ?>
        </div>
        <div class="table-wrap">
            <table class="mandate-table">
                <thead>
                <tr>
                    <th>Fonction</th>
                    <th>Titulaire(s)</th>
                    <th>Période</th>
                    <th>Règles</th>
                    <th>Confère</th>
                    <?php if ($canManage): ?><th><span class="sr-only">Actions</span></th><?php endif; ?>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($positions as $position): ?>
                    <?php
                    $holders = $current[(int) $position['id']] ?? [];
                    $rules = array_filter([
                        $position['cardinality'] === 'single' ? 'Titulaire unique' : 'Plusieurs titulaires',
                        $position['required_role_name'] ? 'Requiert : ' . $position['required_role_name'] : '',
                        $position['required_title'] ? 'Civilité : ' . $position['required_title'] : '',
                    ]);
                    $canAppoint = $canManage && $position['active'] && (!$holders || $position['cardinality'] === 'multiple');
                    ?>
                    <tr id="position-<?= (int) $position['id'] ?>" class="<?= $position['active'] ? '' : 'archived' ?><?= $holders ? '' : ' vacant' ?>">
                        <td><strong><?= e($position['name']) ?></strong><?php if (!$position['active']): ?><small>Fonction désactivée</small><?php endif; ?></td>
                        <td>
                            <?php if ($holders): ?>
                                <ul class="holder-list">
                                    <?php foreach ($holders as $mandate): ?>
                                        <li>
                                            <a href="?page=adult&amp;id=<?= (int) $mandate['guardian_id'] ?>&amp;date=<?= e($date) ?>"><?= e(adult_display_name($mandate, true)) ?></a>
                                            <?php if ($canManage) {
                                                render_assignment_edit($mandate, 'position', $back);
                                            } ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else: ?>
                                <span class="vacant-label">Vacant</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php foreach ($holders as $mandate): ?>
                                <div><?= e(association_period_label($mandate['starts_on'], $mandate['ends_on'])) ?></div>
                            <?php endforeach; ?>
                        </td>
                        <td class="muted"><?= e(implode(' · ', $rules)) ?></td>
                        <td class="muted"><?= e(implode(', ', association_position_effects($position)) ?: '—') ?></td>
                        <?php if ($canManage): ?>
                            <td class="cell-action">
                                <?php if ($canAppoint): ?>
                                    <button type="button" class="secondary small" data-dialog-open="dialog-mandate-<?= (int) $position['id'] ?>">Nommer</button>
                                    <?php render_mandate_dialog(null, $back, (int) $position['id']); ?>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <section class="panel">
        <details<?= $history && count($history) <= 10 ? ' open' : '' ?>>
            <summary class="section-summary">Mandats terminés ou à venir (<?= count($history) ?>)</summary>
            <?php render_assignment_table($history, 'position', $date, $canManage, $back, true); ?>
        </details>
    </section>
    <?php
    if ($canManage) {
        render_mandate_dialog(null, $back);
    }
}

/**
 * Rôles et mandats arrivant à échéance dans les prochains jours.
 *
 * @return list<array<string, mixed>>
 */
function association_deadline_items(int $days): array
{
    $limit = add_days(today(), $days);
    $items = array_merge(
        rows('SELECT a.*,r.name label,\'role\' kind,g.title,g.last_name,g.first_name FROM association_role_assignments a
              JOIN association_roles r ON r.id=a.association_role_id JOIN guardians g ON g.id=a.guardian_id
              WHERE a.ends_on BETWEEN ? AND ?', [today(), $limit]),
        rows('SELECT a.*,p.name label,\'position\' kind,g.title,g.last_name,g.first_name FROM association_position_assignments a
              JOIN association_positions p ON p.id=a.association_position_id JOIN guardians g ON g.id=a.guardian_id
              WHERE a.ends_on BETWEEN ? AND ?', [today(), $limit])
    );
    usort($items, fn (array $a, array $b): int => [$a['ends_on'], $a['last_name']] <=> [$b['ends_on'], $b['last_name']]);

    return $items;
}

function association_deadline_days(): int
{
    return in_array((int) get_string('days'), [30, 60, 90, 180], true) ? (int) get_string('days') : 60;
}

function association_deadlines_export(): never
{
    $items = association_deadline_items(association_deadline_days());
    csv_download('echeances-' . today() . '.csv', ['Fin', 'Type', 'Intitulé', 'Nom', 'Prénom', 'Début'], array_map(fn (array $item): array => [
        fr_date($item['ends_on']), $item['kind'] === 'role' ? 'Rôle' : 'Mandat', $item['label'], mb_strtoupper($item['last_name']), $item['first_name'], fr_date($item['starts_on']),
    ], $items));
}

function render_association_deadlines(): void
{
    $days = association_deadline_days();
    $items = association_deadline_items($days);
    ?>
    <section class="panel">
        <div class="panel-head">
            <div><p class="eyebrow">Renouvellements</p><h2><?= count($items) ?> échéance<?= count($items) > 1 ? 's' : '' ?> dans les <?= $days ?> jours</h2></div>
            <div class="table-actions-bar">
                <?php foreach ([30, 60, 90, 180] as $option): ?>
                    <a class="button <?= $option === $days ? '' : 'secondary' ?>" href="?page=association&amp;tab=deadlines&amp;days=<?= $option ?>"><?= $option ?> j</a>
                <?php endforeach; ?>
                <a class="button secondary" href="?page=association&amp;tab=deadlines&amp;days=<?= $days ?>&amp;export=csv">CSV</a>
            </div>
        </div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Fin</th><th>Type</th><th>Intitulé</th><th>Personne</th><th>Début</th></tr></thead>
                <tbody>
                <?php foreach ($items as $item): ?>
                    <tr>
                        <td><strong><?= e(fr_date($item['ends_on'])) ?></strong></td>
                        <td><?= $item['kind'] === 'role' ? 'Rôle' : 'Mandat' ?></td>
                        <td><?= e($item['label']) ?></td>
                        <td><a href="?page=adult&amp;id=<?= (int) $item['guardian_id'] ?>"><?= e(adult_display_name($item, true)) ?></a></td>
                        <td><?= e(fr_date($item['starts_on'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if (!$items): ?><p class="empty">Aucune échéance sur cette période.</p><?php endif; ?>
    </section>
    <?php
}

function render_association_control(): void
{
    $problems = association_consistency_report();
    $byDomain = [];
    foreach ($problems as $problem) {
        $byDomain[$problem['domain']][] = $problem;
    }
    $duplicates = adult_probable_duplicates();
    ?>
    <section class="panel">
        <p class="eyebrow">Lecture seule · aucune correction automatique</p>
        <h2>Contrôle de cohérence</h2>
        <?php if (!$problems): ?>
            <div class="alert success">Aucune anomalie détectée.</div>
        <?php endif; ?>
        <?php foreach ($byDomain as $domain => $items): ?>
            <h3><?= e($domain) ?> — <?= count($items) ?> anomalie<?= count($items) > 1 ? 's' : '' ?></h3>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Type</th><th>Enregistrement</th><th>Problème</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($items as $problem): ?>
                        <tr>
                            <td><span class="tag"><?= e($problem['type']) ?></span></td>
                            <td><?= e($problem['record']) ?></td>
                            <td><?= e($problem['message']) ?></td>
                            <td><?php if ($problem['link']): ?><a class="button secondary" href="<?= e($problem['link']) ?>">Corriger</a><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endforeach; ?>
    </section>
    <?php if ($duplicates && (can_manage_association() || can_manage_exchanges())): ?>
        <section class="panel" id="merge">
            <p class="eyebrow">Annuaire</p>
            <h2>Fusionner des doublons</h2>
            <p class="muted">La fiche conservée reçoit les familles, rôles et mandats du doublon ; ses champs vides sont complétés. Le doublon est archivé.</p>
            <?php foreach ($duplicates as [$left, $right]): ?>
                <form method="post" class="merge-pair" data-confirm="Fusionner ces deux fiches ? Le doublon sera archivé.">
                    <?= form_action_fields('merge_adults') ?>
                    <?php foreach ([[$left, $right], [$right, $left]] as $index => [$kept, $other]): ?>
                        <label class="choice-card">
                            <input type="radio" name="pair" value="<?= (int) $kept['id'] ?>:<?= (int) $other['id'] ?>" <?= $index === 0 ? 'checked' : '' ?>>
                            <span>
                                <small>Conserver la fiche #<?= (int) $kept['id'] ?></small>
                                <strong><?= e(adult_display_name($kept, true)) ?></strong>
                                <small><?= e(implode(' · ', array_filter([$kept['email'], phone_display($kept['phone']), $kept['birth_date'] ? 'né(e) le ' . fr_date($kept['birth_date']) : null])) ?: 'Aucune coordonnée') ?></small>
                                <a class="small-link" href="?page=adult&amp;id=<?= (int) $kept['id'] ?>" target="_blank">Ouvrir la fiche</a>
                            </span>
                        </label>
                    <?php endforeach; ?>
                    <button class="secondary">Fusionner</button>
                </form>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
    <?php
}

function render_association_references(): void
{
    require_access(can_manage_association_references());
    $roles = association_roles();
    $roleOptions = array_column($roles, 'name', 'id');
    ?>
    <section class="panel">
        <div class="panel-head">
            <div><p class="eyebrow">Réservé à l’administrateur · le code est stable et ne peut pas être modifié</p><h2>Fonctions et mandats</h2></div>
            <button type="button" data-dialog-open="dialog-position-new">+ Créer une fonction</button>
        </div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Ordre</th><th>Fonction</th><th>Prérequis</th><th>Titulaires</th><th>Confère</th><th>Civilité</th><th>État</th><th><span class="sr-only">Actions</span></th></tr></thead>
                <tbody>
                <?php foreach (association_positions() as $position): ?>
                    <tr class="<?= $position['active'] ? '' : 'archived' ?>">
                        <td class="muted"><?= (int) $position['sort_order'] ?></td>
                        <td><strong><?= e($position['name']) ?></strong><small><?= e($position['code']) ?></small></td>
                        <td><?= e($position['required_role_name'] ?: '—') ?></td>
                        <td><?= $position['cardinality'] === 'single' ? 'Unique' : 'Multiple' ?></td>
                        <td><?= e(implode(', ', association_position_effects($position)) ?: '—') ?></td>
                        <td><?= e($position['required_title'] ?: '—') ?></td>
                        <td><span class="state-chip"><?= $position['active'] ? 'Active' : 'Inactive' ?></span></td>
                        <td class="cell-action">
                            <button type="button" class="row-edit-toggle" data-dialog-open="dialog-position-<?= (int) $position['id'] ?>">Modifier</button>
                            <?php render_position_reference_dialog($position, $roleOptions); ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php render_position_reference_dialog(null, $roleOptions); ?>
        <datalist id="adult-titles-ref"><?php foreach (ADULT_TITLES as $title): ?><option value="<?= e($title) ?>"><?php endforeach; ?></datalist>
    </section>
    <section class="panel">
        <div class="panel-head">
            <div><p class="eyebrow">Statuts attribués explicitement ou calculés</p><h2>Rôles</h2></div>
            <button type="button" data-dialog-open="dialog-role-new">+ Créer un rôle manuel</button>
        </div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Ordre</th><th>Rôle</th><th>Mode</th><th>Adhésion</th><th>État</th><th><span class="sr-only">Actions</span></th></tr></thead>
                <tbody>
                <?php foreach ($roles as $role): ?>
                    <tr class="<?= $role['active'] ? '' : 'archived' ?>">
                        <td class="muted"><?= (int) $role['sort_order'] ?></td>
                        <td><strong><?= e($role['name']) ?></strong><small><?= e($role['code']) ?></small></td>
                        <td><?= $role['assignment_mode'] === 'derived' ? 'Calculé' : 'Manuel' ?></td>
                        <td><?= $role['grants_membership'] ? 'Confère l’adhésion' : '—' ?></td>
                        <td><span class="state-chip"><?= $role['active'] ? 'Actif' : 'Inactif' ?></span></td>
                        <td class="cell-action">
                            <button type="button" class="row-edit-toggle" data-dialog-open="dialog-role-ref-<?= (int) $role['id'] ?>">Modifier</button>
                            <?php render_role_reference_dialog($role); ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php render_role_reference_dialog(null); ?>
    </section>
    <?php
}

/**
 * Dialogue de création ou de modification d'une fonction.
 *
 * @param array<string, mixed>|null $position
 * @param array<int|string, string> $roleOptions
 */
function render_position_reference_dialog(?array $position, array $roleOptions): void
{
    $id = $position ? 'dialog-position-' . (int) $position['id'] : 'dialog-position-new';
    $value = fn (string $key, mixed $default = ''): mixed => $position[$key] ?? $default;
    ?>
    <dialog id="<?= e($id) ?>" class="panel dialog">
        <form method="post"<?= $position ? ' data-confirm="Les mandats existants seront revalidés. Continuer ?"' : '' ?>>
            <?= form_action_fields('save_position_reference') ?>
            <?php if ($position): ?><input type="hidden" name="position_id" value="<?= (int) $position['id'] ?>"><?php endif; ?>
            <input type="hidden" name="back" value="?page=association&tab=references">
            <div class="dialog-head">
                <div><p class="eyebrow"><?= $position ? e($position['code']) : 'Nouvelle fonction' ?></p><h2><?= $position ? 'Modifier la fonction' : 'Créer une fonction' ?></h2></div>
                <button type="button" class="icon-close" data-dialog-close aria-label="Fermer">×</button>
            </div>
            <div class="form-row">
                <?php if (!$position): ?>
                    <label>Code <small>(minuscules, stable)</small><input name="code" required pattern="[a-z][a-z0-9_]{2,59}" placeholder="secretaire"></label>
                <?php endif; ?>
                <label>Libellé<input name="name" required value="<?= e($value('name')) ?>"></label>
            </div>
            <fieldset class="form-section">
                <legend>Conditions</legend>
                <div class="form-row">
                    <label>Prérequis<select name="required_role_id"><?= select_options($roleOptions, $value('required_role_id'), true, 'Aucun') ?></select></label>
                    <label>Titulaires<select name="cardinality"><?= select_options(['single' => 'Un seul à la fois', 'multiple' => 'Plusieurs possibles'], $value('cardinality', 'single')) ?></select></label>
                </div>
                <label>Civilité exigée <small>(facultative)</small><input name="required_title" value="<?= e($value('required_title')) ?>" list="adult-titles-ref"></label>
            </fieldset>
            <fieldset class="form-section">
                <legend>Statuts conférés</legend>
                <div class="check-row">
                    <label class="check"><input type="checkbox" name="grants_executive_board_member" value="1" <?= $value('grants_executive_board_member') ? 'checked' : '' ?>> Membre du bureau</label>
                    <label class="check"><input type="checkbox" name="grants_board_member" value="1" <?= $value('grants_board_member') ? 'checked' : '' ?>> Membre du CA</label>
                    <label class="check"><input type="checkbox" name="grants_statutory_member" value="1" <?= $value('grants_statutory_member') ? 'checked' : '' ?>> Membre de droit</label>
                </div>
            </fieldset>
            <div class="form-row">
                <label>Ordre d’affichage<input type="number" name="sort_order" min="0" max="999" value="<?= (int) $value('sort_order', 200) ?>"></label>
                <label class="check align-end"><input type="checkbox" name="active" value="1" <?= $value('active', 1) ? 'checked' : '' ?>> Fonction active</label>
            </div>
            <div class="dialog-actions">
                <span class="push-right"></span>
                <button type="button" class="secondary" data-dialog-close>Annuler</button>
                <button><?= $position ? 'Enregistrer' : 'Créer la fonction' ?></button>
            </div>
        </form>
    </dialog>
    <?php
}

/**
 * Dialogue de création ou de modification d'un rôle.
 *
 * @param array<string, mixed>|null $role
 */
function render_role_reference_dialog(?array $role): void
{
    $id = $role ? 'dialog-role-ref-' . (int) $role['id'] : 'dialog-role-new';
    ?>
    <dialog id="<?= e($id) ?>" class="panel dialog">
        <form method="post">
            <?= form_action_fields('save_role_reference') ?>
            <?php if ($role): ?><input type="hidden" name="role_id" value="<?= (int) $role['id'] ?>"><?php endif; ?>
            <input type="hidden" name="back" value="?page=association&tab=references">
            <div class="dialog-head">
                <div>
                    <p class="eyebrow"><?= $role ? e($role['code']) . ' · ' . ($role['assignment_mode'] === 'derived' ? 'calculé' : 'manuel') : 'Nouveau rôle manuel' ?></p>
                    <h2><?= $role ? 'Modifier le rôle' : 'Créer un rôle' ?></h2>
                </div>
                <button type="button" class="icon-close" data-dialog-close aria-label="Fermer">×</button>
            </div>
            <div class="form-row">
                <?php if (!$role): ?>
                    <label>Code <small>(minuscules, stable)</small><input name="code" required pattern="[a-z][a-z0-9_]{2,49}"></label>
                <?php endif; ?>
                <label>Libellé<input name="name" required value="<?= e($role['name'] ?? '') ?>"></label>
            </div>
            <div class="form-row">
                <label>Ordre d’affichage<input type="number" name="sort_order" value="<?= (int) ($role['sort_order'] ?? 200) ?>"></label>
                <div class="check-row align-end">
                    <label class="check"><input type="checkbox" name="grants_membership" value="1" <?= !empty($role['grants_membership']) ? 'checked' : '' ?>> Confère l’adhésion</label>
                    <label class="check"><input type="checkbox" name="active" value="1" <?= ($role['active'] ?? 1) ? 'checked' : '' ?>> Actif</label>
                </div>
            </div>
            <div class="dialog-actions">
                <span class="push-right"></span>
                <button type="button" class="secondary" data-dialog-close>Annuler</button>
                <button><?= $role ? 'Enregistrer' : 'Créer le rôle' ?></button>
            </div>
        </form>
    </dialog>
    <?php
}
