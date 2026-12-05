<?php

declare(strict_types=1);

require __DIR__ . '/harness.php';

$school = seed_school();
$roles = association_roles();
$positions = [];
foreach (association_positions() as $position) {
    $positions[$position['code']] = $position;
}

// Responsable légal créé via la famille.
$parent = family_guardian_save($school['family'], null, ['title' => 'Mme', 'first_name' => 'Claire', 'last_name' => 'martin', 'email' => 'CLAIRE@EXEMPLE.FR', 'phone' => '06 12 34 56 78', 'relationship' => 'Mère', 'legal_guardian' => 1, 'receives_bulletin' => 1]);
$adult = adult_find($parent);
check($adult['last_name'] === 'MARTIN' && $adult['email'] === 'claire@exemple.fr' && $adult['phone'] === '+33612345678', 'normalisation de la fiche');
check($adult['address_line1'] === '1 rue des Écoles', 'adresse reprise de la famille');
check(family_addressee($school['family']) === 'Mme Claire MARTIN', 'formule d’adressage');

$statuses = association_statuses([$parent], '2026-10-01')[$parent];
check(isset($statuses['legal_representative'], $statuses['member']), 'représentant légal et adhérent pendant la scolarité');
check(str_contains($statuses['legal_representative'][0], 'Famille MARTIN'), 'justification du statut');
check(association_statuses([$parent], '2027-09-15')[$parent] === [], 'aucun statut après l’année scolaire');

// Membre actif + président.
$president = adult_save(null, adult_normalize(['title' => 'M.', 'first_name' => 'Paul', 'last_name' => 'Durand']));
check_throws(fn () => association_save_position_assignment(null, [
    'guardian_id' => $president, 'association_position_id' => (int) $positions['president']['id'],
    'starts_on' => '2026-09-01', 'ends_on' => '2027-08-31',
]), 'Membre actif', 'président refusé sans rôle prérequis');
association_save_role_assignment(null, ['guardian_id' => $president, 'association_role_id' => (int) $roles['active_member']['id'], 'starts_on' => '2026-09-02', 'ends_on' => '2027-08-31']);
check_throws(fn () => association_save_position_assignment(null, [
    'guardian_id' => $president, 'association_position_id' => (int) $positions['president']['id'],
    'starts_on' => '2026-09-01', 'ends_on' => '2027-08-31',
]), '01/09/2026', 'prérequis commençant un jour après refusé (CA-05)');
$mandate = association_save_position_assignment(null, [
    'guardian_id' => $president, 'association_position_id' => (int) $positions['president']['id'],
    'starts_on' => '2026-09-02', 'ends_on' => '2027-06-30', 'decision_reference' => 'AG 2026',
]);
$statuses = association_statuses([$president], '2026-12-01')[$president];
check(isset($statuses['executive_board_member'], $statuses['board_member'], $statuses['member']), 'bureau et CA via le mandat (CA-01)');
check(association_statuses([$president], '2026-09-01')[$president] === [], 'aucun statut avant le mandat (CA-02)');

// Un second président chevauchant est refusé.
$other = adult_save(null, adult_normalize(['first_name' => 'Jean', 'last_name' => 'Petit']));
association_save_role_assignment(null, ['guardian_id' => $other, 'association_role_id' => (int) $roles['active_member']['id'], 'starts_on' => '2026-09-01', 'ends_on' => null]);
check_throws(fn () => association_save_position_assignment(null, [
    'guardian_id' => $other, 'association_position_id' => (int) $positions['president']['id'],
    'starts_on' => '2027-01-01', 'ends_on' => null,
]), 'déjà occupée', 'second président refusé (CA-03)');
$successor = association_save_position_assignment(null, [
    'guardian_id' => $other, 'association_position_id' => (int) $positions['president']['id'],
    'starts_on' => '2027-07-01', 'ends_on' => null,
]);
check($successor > 0, 'périodes contiguës acceptées (PU-07)');

// Représentants des parents multiples.
association_save_position_assignment(null, ['guardian_id' => $parent, 'association_position_id' => (int) $positions['parent_representative']['id'], 'starts_on' => '2026-09-15', 'ends_on' => '2027-06-30']);
check_throws(fn () => association_save_position_assignment(null, ['guardian_id' => $president, 'association_position_id' => (int) $positions['parent_representative']['id'], 'starts_on' => '2026-09-15', 'ends_on' => '2027-06-30']), 'Représentant légal', 'représentant des parents exige le rôle dérivé');

// Raccourcir le rôle prérequis est refusé (CA-06).
$roleId = (int) one('SELECT id FROM association_role_assignments WHERE guardian_id=?', [$president])['id'];
check_throws(fn () => association_save_role_assignment($roleId, ['starts_on' => '2026-09-02', 'ends_on' => '2027-01-31', 'decision_reference' => null, 'notes' => null]), 'Mandat impacté', 'raccourcissement du prérequis refusé');
check_throws(fn () => association_delete_role_assignment($roleId), 'Président', 'suppression du prérequis refusée');

// Retirer le parent de la famille invaliderait son mandat de représentant des parents.
check_throws(fn () => family_link_remove($school['family'], $parent), 'mandat invalide', 'modification indirecte protégée (§ 6.6)');
check_throws(fn () => family_link_save($school['family'], $parent, ['relationship' => 'Mère', 'legal_guardian' => 0]), 'mandat invalide', 'retrait du statut légal protégé');

// Intervenant seul : pas adhérent (CA-08).
$speaker = adult_save(null, adult_normalize(['first_name' => 'Iris', 'last_name' => 'Conte']));
association_save_role_assignment(null, ['guardian_id' => $speaker, 'association_role_id' => (int) $roles['intervenant']['id'], 'starts_on' => '2026-09-01', 'ends_on' => null]);
$statuses = association_statuses([$speaker], '2026-10-01')[$speaker];
check(isset($statuses['intervenant']) && !isset($statuses['member']), 'intervenant non adhérent');

// Civilité exigée.
$priest = adult_save(null, adult_normalize(['title' => 'M.', 'first_name' => 'Louis', 'last_name' => 'Bon']));
check_throws(fn () => association_save_position_assignment(null, ['guardian_id' => $priest, 'association_position_id' => (int) $positions['parish_priest']['id'], 'starts_on' => '2026-09-01', 'ends_on' => null]), 'Abbé', 'civilité exigée pour le curé');
adult_save($priest, adult_normalize(['title' => 'abbé', 'first_name' => 'Louis', 'last_name' => 'Bon']));
association_save_position_assignment(null, ['guardian_id' => $priest, 'association_position_id' => (int) $positions['parish_priest']['id'], 'starts_on' => '2026-09-01', 'ends_on' => null]);
check(isset(association_statuses([$priest], '2026-10-01')[$priest]['statutory_member']), 'curé membre de droit');
check_throws(fn () => adult_save($priest, adult_normalize(['title' => 'M.', 'first_name' => 'Louis', 'last_name' => 'Bon'])), 'Abbé', 'changement de civilité protégé');

// Archivage : refusé avec attributions en cours.
check_throws(fn () => adult_set_active($speaker, false), 'Clôturez', 'archivage refusé avec rôle en cours');

// Rapport de cohérence vide puis doublon détecté.
check(array_filter(association_consistency_report(), fn (array $p): bool => $p['domain'] === 'Association') === [], 'aucune anomalie associative');
$duplicate = adult_save(null, adult_normalize(['first_name' => 'Paul', 'last_name' => 'DURAND', 'email' => 'paul@exemple.fr']));
check(count(adult_probable_duplicates()) === 1, 'doublon probable détecté');
adult_merge($president, $duplicate);
check(adult_find($president)['email'] === 'paul@exemple.fr' && (int) adult_find($duplicate)['active'] === 0, 'fusion complète la fiche et archive le doublon');

// Un adulte dans deux familles.
$family2 = insert_row('families', ['family_label' => 'Famille DURAND']);
family_link_save($family2, $parent, ['relationship' => 'Tutrice', 'legal_guardian' => 1, 'receives_bulletin' => 0]);
check(count(adult_family_links($parent)) === 2, 'un adulte peut appartenir à plusieurs familles');

finish_tests();
