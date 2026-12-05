<?php

declare(strict_types=1);

/**
 * Familles, responsables légaux et rattachement des élèves.
 *
 * Les responsables sont des fiches de l'annuaire adulte (guardians) liées
 * à la famille par family_guardians : supprimer une famille ne supprime
 * jamais un adulte ni son historique associatif.
 */

/**
 * @return array<string, string>
 */
function family_situations(): array
{
    return [
        'married' => 'Mariés',
        'civil_union' => 'Pacsés / union civile',
        'cohabiting' => 'Vie commune',
        'separated' => 'Séparés',
        'divorced' => 'Divorcés',
        'single_parent' => 'Famille monoparentale',
        'widowed' => 'Veuf / veuve',
        'other' => 'Autre situation',
    ];
}

function family_situation_label(string $value): string
{
    return family_situations()[$value] ?? 'Autre situation';
}

/**
 * @return array<string, string>
 */
function family_addressee_modes(): array
{
    return [
        'shared_couple' => 'M. et Mme Prénom Nom commun',
        'individual_names' => 'Noms complets distincts',
        'custom' => 'Formule personnalisée',
    ];
}

/**
 * Données d'une famille saisies dans un formulaire.
 *
 * @return array<string, string|null>
 */
function family_form_values(): array
{
    $label = post_string('family_label');
    if ($label === '') {
        throw new InvalidArgumentException('Le nom interne de la famille est obligatoire.');
    }
    $situation = post_string('family_situation');
    $mode = post_string('addressee_mode');

    return [
        'family_label' => $label,
        'family_situation' => array_key_exists($situation, family_situations()) ? $situation : 'other',
        'addressee_mode' => array_key_exists($mode, family_addressee_modes()) ? $mode : 'individual_names',
        'custom_addressee' => post_nullable('custom_addressee'),
        'address_line1' => post_nullable('address_line1'),
        'address_line2' => post_nullable('address_line2'),
        'postal_code' => post_nullable('postal_code'),
        'city' => post_nullable('city') === null ? null : mb_strtoupper(post_string('city')),
    ];
}

function handle_family_actions(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    $action = $_POST['action'] ?? '';
    $handled = ['add_family', 'update_family', 'delete_family', 'save_family_guardian', 'link_family_adult', 'add_family_student', 'attach_student_family'];
    if (!in_array($action, $handled, true)) {
        return;
    }
    require_management_mode();
    $familyId = post_int('family_id');
    $back = 'index.php?page=families' . ($familyId ? '&family_id=' . $familyId : '');
    try {
        switch ($action) {
            case 'delete_family':
                $family = one('SELECT * FROM families WHERE id=?', [$familyId]);
                if (!$family) {
                    throw new InvalidArgumentException('Famille introuvable.');
                }
                association_preserving_mandates(association_guardians_of_families([$familyId]), function () use ($familyId, $family): void {
                    db()->prepare('DELETE FROM families WHERE id=?')->execute([$familyId]);
                    audit('delete', 'family', $familyId, $family);
                });
                flash('Famille supprimée. Les élèves et les fiches adultes sont conservés.');
                $back = 'index.php?page=families';
                break;
            case 'update_family':
                $before = one('SELECT * FROM families WHERE id=?', [$familyId]);
                $values = family_form_values();
                update_row('families', $familyId, $values);
                audit('update', 'family', $familyId, $before, $values);
                flash('Données de la famille mises à jour.');
                break;
            case 'save_family_guardian':
                family_guardian_save($familyId, post_int('guardian_id') ?: null, $_POST);
                flash('Responsable enregistré.');
                break;
            case 'link_family_adult':
                family_link_save($familyId, post_int('guardian_id'), $_POST + ['legal_guardian' => 1, 'receives_bulletin' => 1]);
                flash('Adulte rattaché à la famille.');
                break;
            case 'add_family':
                $familyId = transaction(function (): int {
                    $id = insert_row('families', family_form_values());
                    foreach ($_POST['guardians'] ?? [] as $index => $guardian) {
                        if (!is_array($guardian) || trim((string) ($guardian['first_name'] ?? '')) === '' || trim((string) ($guardian['last_name'] ?? '')) === '') {
                            continue;
                        }
                        family_guardian_save($id, null, $guardian + ['display_order' => $index + 1]);
                    }
                    audit('create', 'family', $id);

                    return $id;
                });
                flash('Famille et responsables enregistrés.');
                $back = 'index.php?page=families&family_id=' . $familyId;
                break;
            case 'add_family_student':
                transaction(function () use ($familyId): void {
                    $identity = student_normalize($_POST + ['family_id' => $familyId]);
                    if ($identity['last_name'] === '' || $identity['first_name'] === '') {
                        throw new InvalidArgumentException('Le nom et le prénom sont obligatoires.');
                    }
                    $studentId = insert_row('students', array_intersect_key($identity, array_flip(['registration_number', 'last_name', 'first_name', 'birth_date', 'family_id'])));
                    insert_row('enrollments', ['student_id' => $studentId, 'class_id' => post_int('class_id')]);
                    audit('create', 'student', $studentId, null, ['family_id' => $familyId]);
                });
                flash('Élève ajouté à la famille.');
                break;
            case 'attach_student_family':
                $studentId = post_int('student_id');
                $before = one('SELECT id,family_id FROM students WHERE id=?', [$studentId]);
                update_row('students', $studentId, ['family_id' => $familyId]);
                audit('update', 'student', $studentId, $before, ['family_id' => $familyId]);
                flash('Élève rattaché à la famille.');
                break;
        }
    } catch (InvalidArgumentException $exception) {
        flash($exception->getMessage(), 'error');
    }
    redirect($back);
}

/**
 * Formulaire d'un responsable (identité + lien familial).
 *
 * @param array<string, mixed>|null $guardian
 */
function render_family_guardian_form(int $familyId, ?array $guardian, int $order): void
{
    $titles = array_unique([...ADULT_TITLES, (string) ($guardian['title'] ?? 'M.')]);
    ?>
    <form class="guardian-edit-form" method="post">
        <h3>Responsable <?= $order ?><?php if ($guardian): ?> <a class="small-link" href="?page=adult&amp;id=<?= (int) $guardian['id'] ?>">fiche adulte →</a><?php endif; ?></h3>
        <?= form_action_fields('save_family_guardian') ?>
        <input type="hidden" name="family_id" value="<?= $familyId ?>">
        <input type="hidden" name="guardian_id" value="<?= e($guardian['id'] ?? '') ?>">
        <input type="hidden" name="display_order" value="<?= $order ?>">
        <div class="guardian-fields">
            <label>Civilité<select name="title"><?= select_options(array_combine($titles, $titles), $guardian['title'] ?? 'M.') ?></select></label>
            <label>Prénom<input required name="first_name" value="<?= e($guardian['first_name'] ?? '') ?>"></label>
            <label>Nom<input required name="last_name" value="<?= e($guardian['last_name'] ?? '') ?>"></label>
        </div>
        <div class="guardian-fields">
            <label>Lien<input required name="relationship" value="<?= e($guardian['relationship_label'] ?? 'Parent') ?>" list="relationship-labels"></label>
            <label>E-mail<input type="email" name="email" value="<?= e($guardian['email'] ?? '') ?>"></label>
            <label>Téléphone<input name="phone" value="<?= e(phone_display($guardian['phone'] ?? null)) ?>"></label>
        </div>
        <div class="inline-checks">
            <label class="check"><input type="checkbox" name="legal_guardian" value="1" <?= !$guardian || $guardian['legal_guardian'] ? 'checked' : '' ?>> Responsable légal</label>
            <label class="check"><input type="checkbox" name="receives_bulletin" value="1" <?= !$guardian || $guardian['receives_bulletin'] ? 'checked' : '' ?>> Reçoit le bulletin</label>
        </div>
        <button>Enregistrer ce responsable</button>
    </form>
    <?php if ($guardian): ?>
        <form method="post" class="unlink-form" onsubmit="return confirm('Retirer cet adulte de la famille ? Sa fiche et son historique sont conservés.');">
            <?= form_action_fields('unlink_adult_family') ?>
            <input type="hidden" name="family_id" value="<?= $familyId ?>">
            <input type="hidden" name="guardian_id" value="<?= (int) $guardian['id'] ?>">
            <button class="danger-link">Retirer de la famille</button>
        </form>
    <?php endif; ?>
    <?php
}

/**
 * Champs communs de la fiche famille.
 *
 * @param array<string, mixed> $family
 */
function render_family_fields(array $family): void
{
    ?>
    <label>Nom interne de la famille<input required name="family_label" value="<?= e($family['family_label'] ?? '') ?>" placeholder="Famille Martin-Durand"></label>
    <label>Situation familiale<select name="family_situation"><?= select_options(family_situations(), $family['family_situation'] ?? 'married') ?></select></label>
    <label>Formule du bulletin<select name="addressee_mode" data-addressee-mode><?= select_options(family_addressee_modes(), $family['addressee_mode'] ?? 'shared_couple') ?></select></label>
    <label data-custom-addressee>Formule personnalisée<input name="custom_addressee" value="<?= e($family['custom_addressee'] ?? '') ?>"></label>
    <label>Adresse<input name="address_line1" value="<?= e($family['address_line1'] ?? '') ?>"></label>
    <label>Complément<input name="address_line2" value="<?= e($family['address_line2'] ?? '') ?>"></label>
    <div class="form-row">
        <label>Code postal<input name="postal_code" value="<?= e($family['postal_code'] ?? '') ?>"></label>
        <label>Ville<input name="city" value="<?= e($family['city'] ?? '') ?>"></label>
    </div>
    <?php
}

function render_families_page(): never
{
    require_management_mode();
    $currentYearId = current_school_year_id();
    $families = rows(
        'SELECT f.*,(SELECT COUNT(*) FROM students s WHERE s.family_id=f.id AND s.active=1) children_count,
                (SELECT COUNT(*) FROM family_guardians fg WHERE fg.family_id=f.id) guardians_count
         FROM families f ORDER BY f.family_label'
    );
    $familyId = (int) ($_GET['family_id'] ?? 0);
    $family = $familyId ? one('SELECT * FROM families WHERE id=?', [$familyId]) : null;
    $guardians = $family ? family_guardian_links($familyId) : [];
    $levelSql = '(SELECT c.level FROM enrollments e JOIN classes c ON c.id=e.class_id WHERE e.student_id=s.id AND c.school_year_id=? LIMIT 1)';
    $children = $family ? rows("SELECT s.*,{$levelSql} class_name FROM students s WHERE s.family_id=? AND s.active=1 ORDER BY s.last_name,s.first_name", [$currentYearId, $familyId]) : [];
    $unattached = $family ? rows("SELECT s.id,s.last_name,s.first_name,{$levelSql} class_name FROM students s WHERE s.family_id IS NULL AND s.active=1 ORDER BY s.last_name,s.first_name", [$currentYearId]) : [];
    $linkedIds = array_map(fn (array $guardian): int => (int) $guardian['id'], $guardians);
    $adults = $family ? array_filter(rows('SELECT id,title,last_name,first_name FROM guardians WHERE active=1 ORDER BY last_name,first_name'), fn (array $adult): bool => !in_array((int) $adult['id'], $linkedIds, true)) : [];
    $classes = rows('SELECT c.id,c.name,y.name year_name FROM classes c JOIN school_years y ON y.id=c.school_year_id ORDER BY y.starts_on DESC,c.sort_order,c.name');
    header_html('Familles et responsables légaux');
    ?>
    <link rel="stylesheet" href="assets/families.css?v=84">
    <link rel="stylesheet" href="assets/student-management.css?v=25">
    <?php render_student_section_nav('families'); ?>
    <datalist id="relationship-labels"><option value="Mère"><option value="Père"><option value="Parent"><option value="Tuteur"><option value="Tutrice"><option value="Tiers digne de confiance"></datalist>
    <div class="family-layout">
        <section class="panel family-list">
            <div class="panel-head"><div><p class="eyebrow">Répertoire familial</p><h2><?= count($families) ?> familles</h2></div></div>
            <a class="button secondary" href="?page=families">+ Nouvelle famille</a>
            <?php foreach ($families as $item): ?>
                <div class="family-card <?= $familyId === (int) $item['id'] ? 'selected' : '' ?>">
                    <a class="family-card-link" href="?page=families&amp;family_id=<?= (int) $item['id'] ?>">
                        <span><strong><?= e($item['family_label']) ?></strong></span>
                        <span><?= (int) $item['children_count'] ?> élève(s) · <?= (int) $item['guardians_count'] ?> adulte(s)</span>
                    </a>
                    <form method="post" onsubmit="return confirm('Supprimer cette famille ? Les élèves et les fiches adultes seront conservés.');">
                        <?= form_action_fields('delete_family') ?>
                        <input type="hidden" name="family_id" value="<?= (int) $item['id'] ?>">
                        <button class="icon-button danger" title="Supprimer la famille" aria-label="Supprimer la famille"><i class="bi bi-trash"></i></button>
                    </form>
                </div>
            <?php endforeach; ?>
            <?php if (!$families): ?><p class="empty">Aucune famille enregistrée.</p><?php endif; ?>
        </section>
        <?php if ($family): ?>
            <section>
                <article class="panel">
                    <p class="eyebrow"><?= e(family_situation_label($family['family_situation'])) ?></p>
                    <h2><?= e($family['family_label']) ?></h2>
                    <div class="addressee-preview"><small>Formule portée sur le bulletin</small><strong><?= e(family_addressee($familyId) ?: 'Aucun destinataire défini') ?></strong></div>
                    <?php foreach ($guardians as $guardian): ?>
                        <div class="guardian-row">
                            <span>
                                <strong><a href="?page=adult&amp;id=<?= (int) $guardian['id'] ?>"><?= e(adult_display_name($guardian, true)) ?></a></strong>
                                <small><?= e($guardian['relationship_label']) ?> · <?= e($guardian['email'] ?: 'sans e-mail') ?> · <?= e(phone_display($guardian['phone']) ?: 'sans téléphone') ?></small>
                            </span>
                            <span class="tag"><?= $guardian['legal_guardian'] ? 'Responsable légal' : 'Contact' ?><?= $guardian['receives_bulletin'] ? ' · bulletin' : '' ?></span>
                        </div>
                    <?php endforeach; ?>
                    <?php if ($family['address_line1']): ?>
                        <p class="postal-address"><?= e($family['address_line1']) ?><br><?= e($family['address_line2']) ?><br><?= e(trim($family['postal_code'] . ' ' . $family['city'])) ?></p>
                    <?php endif; ?>
                </article>
                <details class="panel family-edit-panel">
                    <summary>Modifier les données de la famille</summary>
                    <form class="family-edit-form" method="post">
                        <?= form_action_fields('update_family') ?>
                        <input type="hidden" name="family_id" value="<?= $familyId ?>">
                        <?php render_family_fields($family); ?>
                        <button>Enregistrer la famille</button>
                    </form>
                </details>
                <details class="panel family-edit-panel" <?= $guardians ? '' : 'open' ?>>
                    <summary>Modifier les responsables</summary>
                    <div class="guardian-edit-list">
                        <?php for ($index = 0; $index < max(2, count($guardians)); $index++): ?>
                            <?php render_family_guardian_form($familyId, $guardians[$index] ?? null, $index + 1); ?>
                        <?php endfor; ?>
                    </div>
                    <?php if ($adults): ?>
                        <form method="post" class="link-adult-form">
                            <h3>Rattacher un adulte déjà présent dans l’annuaire</h3>
                            <?= form_action_fields('link_family_adult') ?>
                            <input type="hidden" name="family_id" value="<?= $familyId ?>">
                            <input type="hidden" name="display_order" value="<?= count($guardians) + 1 ?>">
                            <div class="guardian-fields">
                                <label>Adulte<select name="guardian_id" required><?= select_options(array_combine(array_column($adults, 'id'), array_map(fn (array $adult): string => adult_display_name($adult, true), $adults)), '', true, 'Choisir…') ?></select></label>
                                <label>Lien<input name="relationship" value="Parent" list="relationship-labels"></label>
                            </div>
                            <button class="secondary">Rattacher</button>
                        </form>
                    <?php endif; ?>
                </details>
                <article class="panel">
                    <h2>Enfants de la famille</h2>
                    <?php foreach ($children as $child): ?>
                        <p class="list-row"><strong><a href="?page=student-detail&amp;id=<?= (int) $child['id'] ?>"><?= e($child['first_name'] . ' ' . $child['last_name']) ?></a></strong><span><?= e($child['class_name'] ?: 'Sans classe') ?></span></p>
                    <?php endforeach; ?>
                    <?php if (!$children): ?><p class="muted">Aucun élève lié à cette famille.</p><?php endif; ?>
                </article>
                <form class="panel" method="post">
                    <h2>Rattacher un élève existant</h2>
                    <?= form_action_fields('attach_student_family') ?>
                    <input type="hidden" name="family_id" value="<?= $familyId ?>">
                    <label>Élève sans famille
                        <select required name="student_id">
                            <option value="">Sélectionner…</option>
                            <?php foreach ($unattached as $student): ?>
                                <option value="<?= (int) $student['id'] ?>"><?= e($student['last_name'] . ' ' . $student['first_name'] . ' · ' . ($student['class_name'] ?: 'sans classe')) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <?php if ($unattached): ?><button>Rattacher à cette famille</button><?php else: ?><p class="muted">Tous les élèves sont déjà rattachés à une famille.</p><?php endif; ?>
                </form>
                <form class="panel" method="post">
                    <h2>Ajouter un élève à cette famille</h2>
                    <?= form_action_fields('add_family_student') ?>
                    <input type="hidden" name="family_id" value="<?= $familyId ?>">
                    <label>N° INE<input name="registration_number"></label>
                    <div class="form-row">
                        <label><span>Nom <span class="required-marker" aria-hidden="true">*</span></span><input required name="last_name"></label>
                        <label><span>Prénom <span class="required-marker" aria-hidden="true">*</span></span><input required name="first_name"></label>
                    </div>
                    <div class="form-row">
                        <label>Date de naissance <small>(facultative)</small><input type="date" name="birth_date"></label>
                        <label><span>Niveau <span class="required-marker" aria-hidden="true">*</span></span>
                            <select required name="class_id"><?= select_options(array_combine(array_column($classes, 'id'), array_map(fn (array $class): string => $class['name'] . ' · ' . $class['year_name'], $classes)), '') ?></select>
                        </label>
                    </div>
                    <button>Ajouter l’élève</button>
                </form>
            </section>
        <?php else: ?>
            <form class="panel family-form" method="post">
                <p class="eyebrow">Nouvelle fiche</p>
                <h2>Créer une famille</h2>
                <?= form_action_fields('add_family') ?>
                <?php render_family_fields([]); ?>
                <?php for ($index = 0; $index < 2; $index++): ?>
                    <fieldset>
                        <legend>Responsable légal <?= $index + 1 ?></legend>
                        <div class="guardian-fields">
                            <label>Civilité<select name="guardians[<?= $index ?>][title]"><?= select_options(array_combine(ADULT_TITLES, ADULT_TITLES), $index === 0 ? 'Mme' : 'M.') ?></select></label>
                            <label>Prénom<input <?= $index === 0 ? 'required' : '' ?> name="guardians[<?= $index ?>][first_name]"></label>
                            <label>Nom<input <?= $index === 0 ? 'required' : '' ?> name="guardians[<?= $index ?>][last_name]"></label>
                        </div>
                        <div class="guardian-fields">
                            <label>Lien avec l’élève<input name="guardians[<?= $index ?>][relationship]" value="Parent" list="relationship-labels"></label>
                            <label>E-mail<input type="email" name="guardians[<?= $index ?>][email]"></label>
                            <label>Téléphone<input type="tel" name="guardians[<?= $index ?>][phone]"></label>
                        </div>
                        <div class="inline-checks">
                            <label class="check"><input type="checkbox" name="guardians[<?= $index ?>][legal_guardian]" value="1" checked> Responsable légal</label>
                            <label class="check"><input type="checkbox" name="guardians[<?= $index ?>][receives_bulletin]" value="1" checked> Destinataire du bulletin</label>
                        </div>
                    </fieldset>
                <?php endfor; ?>
                <p class="muted">Un responsable déjà présent dans l’annuaire pourra être rattaché depuis la fiche de la famille.</p>
                <button>Enregistrer la famille</button>
            </form>
        <?php endif; ?>
    </div>
    <?php
    footer_html();
    exit;
}
