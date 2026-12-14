<?php

declare(strict_types=1);

function nav_active(string $name): string
{
    global $page;
    $groups = [
        'grades' => ['grades', 'gradebook', 'grade-notebook', 'comments'],
        'students' => ['students', 'student-detail', 'student-profile', 'student-management', 'families'],
        'documents' => ['documents', 'bulletin', 'bulletin-batch', 'report', 'report-batch'],
        'association' => ['association', 'adult'],
        'exchange' => ['administrative-exchange'],
    ];
    $activePages = $groups[$name] ?? [$name];

    return in_array($page, $activePages, true) ? 'active' : '';
}

function render_workspace_nav_group(string $title, array $items): void
{
    global $page;
    $items = array_filter($items, static fn (array $item): bool => $item[2]);
    if (!$items) {
        return;
    }
    ?>
    <div class="workspace-nav-group">
        <p><?= e($title) ?></p>
        <?php foreach ($items as $route => [$label, $icon]): ?>
            <?php
            $destination = $route === 'exchange' ? 'administrative-exchange' : $route;
            $active = nav_active($route) === 'active';
            ?>
            <a href="<?= $route === 'dashboard' ? 'index.php' : '?page=' . e($destination) ?>"
                <?php if ($active): ?>class="active" aria-current="<?= $page === $destination ? 'page' : 'location' ?>"<?php endif; ?>>
                <i class="bi bi-<?= e($icon) ?>" aria-hidden="true"></i><span><?= e($label) ?></span>
            </a>
        <?php endforeach; ?>
    </div>
    <?php
}

function render_workspace_tabs(string $label, array $links, string $active): void
{
    ?>
    <nav class="workspace-tabs" aria-label="<?= e($label) ?>">
        <?php foreach ($links as $key => [$text, $params]): ?>
            <a href="?<?= e(http_build_query($params, '', '&', PHP_QUERY_RFC3986)) ?>"
                <?= $key === $active ? 'aria-current="page"' : '' ?>><?= e($text) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php
}

function header_html(string $title): void
{
    global $settings, $flash;
    $modeLabel = match (active_work_mode()) {
        'admin' => 'Administration',
        'direction' => 'Direction',
        'principal' => 'Professeur principal / instituteur',
        default => has_capability('can_teach') ? 'Enseignement' : account_qualifications(user()),
    };
    ?>
    <!doctype html>
    <html lang="fr">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width,initial-scale=1">
        <title><?= e($title) ?> — lgs-ecsc</title>
        <link rel="stylesheet" href="assets/app.css?v=25">
        <link rel="stylesheet" href="assets/branding.css?v=93">
        <link rel="stylesheet" href="assets/accounts.css?v=25">
        <link rel="stylesheet" href="assets/structure.css?v=25">
        <link rel="stylesheet" href="assets/icons.css?v=110">
        <link rel="stylesheet" href="assets/unified-ui.css?v=111">
        <link rel="stylesheet" href="assets/password-toggle.css?v=110">
        <link rel="stylesheet" href="assets/association.css?v=3">
        <link rel="stylesheet" href="assets/registre.css?v=2" media="screen">
    </head>
    <body class="registre">
    <a class="workspace-skip" href="#workspace-main">Aller au contenu</a>
    <aside class="sidebar">
        <div class="workspace-brand-row">
            <a class="brand" href="index.php">
                <img class="brand-logo" src="assets/logo-sainte-charlotte.png" alt="" width="44" height="44">
                <strong><?= e($settings['school_name'] ?: 'Sainte Charlotte') ?></strong>
            </a>
            <button type="button" class="workspace-menu-toggle" aria-controls="workspace-menu" aria-expanded="false" hidden>
                <i class="bi bi-list" aria-hidden="true"></i> Menu
            </button>
        </div>
        <div id="workspace-menu" class="workspace-menu">
            <nav aria-label="Navigation principale">
                <?php render_workspace_nav_group('Scolarité', [
                    'dashboard' => ['Tableau de bord', 'house', true],
                    'students' => ['Élèves', 'people', management_mode_active()],
                    'my-students' => ['Mes élèves', 'person-lines-fill', true],
                    'grades' => ['Évaluations', 'journal-check', true],
                    'council' => ['Conseil', 'clipboard-check', principal_mode_active() || direction_mode_active()],
                    'documents' => ['Documents', 'file-earmark-text', principal_mode_active() || direction_mode_active()],
                    'school-life' => ['Vie scolaire', 'clock-history', school_life_mode_active()],
                ]); ?>
                <?php render_workspace_nav_group('Établissement', [
                    'structure' => ['Organisation', 'diagram-3', management_mode_active()],
                    'association' => ['Association', 'people-fill', can_view_association()],
                    'exchange' => ['Échanges administratifs', 'arrow-left-right', can_manage_exchanges()],
                    'users' => ['Comptes', 'person-gear', is_admin()],
                    'settings' => ['Réglages', 'gear', is_admin()],
                ]); ?>
            </nav>
            <details class="workspace-account">
                <summary><strong><?= e(user()['name']) ?></strong><span><?= e($modeLabel) ?></span></summary>
                <a href="?page=change-password">Changer mon mot de passe</a>
                <a href="?page=logout">Se déconnecter</a>
            </details>
        </div>
    </aside>
    <main class="main" id="workspace-main" tabindex="-1">
        <header class="topbar">
            <h1><?= e($title) ?></h1>
            <div class="topbar-tools">
                <a class="global-search-link" href="?page=search"><i class="bi bi-search" aria-hidden="true"></i><span>Rechercher</span></a>
                <div class="today"><?= date('d/m/Y') ?></div>
            </div>
        </header>
        <?php if ($flash): ?>
            <div class="alert <?= e($flash['type']) ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>"><?= e($flash['message']) ?></div>
        <?php endif; ?>
    <?php
}

function footer_html(): void
{
    global $settings;
    ?>
        <span class="settings-marker" data-comment-limit="<?= e($settings['comment_max_length'] ?? 500) ?>" hidden></span>
        <footer>lgs-ecsc · gestion scolaire sécurisée</footer>
    </main>
    <script src="assets/app.js?v=108"></script>
    <script src="assets/association.js?v=3"></script>
    </body>
    </html>
    <?php
}
