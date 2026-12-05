<?php

declare(strict_types=1);

/**
 * Fonctions utilitaires partagées par l'annuaire, l'association,
 * les imports et les envois officiels.
 */

/**
 * Retourne une valeur POST nettoyée, ou une chaîne vide.
 */
function post_string(string $key): string
{
    $value = $_POST[$key] ?? '';

    return is_string($value) ? trim($value) : '';
}

/**
 * Retourne une valeur POST nettoyée, ou null lorsqu'elle est vide.
 */
function post_nullable(string $key): ?string
{
    $value = post_string($key);

    return $value === '' ? null : $value;
}

function post_int(string $key): int
{
    return (int) ($_POST[$key] ?? 0);
}

function post_bool(string $key): int
{
    return empty($_POST[$key]) ? 0 : 1;
}

function get_string(string $key): string
{
    $value = $_GET[$key] ?? '';

    return is_string($value) ? trim($value) : '';
}

function is_iso_date(?string $value): bool
{
    if ($value === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) !== 1) {
        return false;
    }

    return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
}

function today(): string
{
    return date('Y-m-d');
}

function now_datetime(): string
{
    return date('Y-m-d H:i:s');
}

/**
 * Formate une date ISO en jj/mm/aaaa.
 */
function fr_date(?string $value): string
{
    if ($value === null || $value === '') {
        return '';
    }
    $timestamp = strtotime($value);

    return $timestamp === false ? $value : date('d/m/Y', $timestamp);
}

function fr_datetime(?string $value): string
{
    if ($value === null || $value === '') {
        return '';
    }
    $timestamp = strtotime($value);

    return $timestamp === false ? $value : date('d/m/Y H:i', $timestamp);
}

/**
 * Libellé « Novembre 2026 » d'une date.
 */
function fr_month_label(string $date): string
{
    $months = [
        1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin',
        'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre',
    ];
    $timestamp = strtotime($date);
    if ($timestamp === false) {
        return $date;
    }

    return ucfirst($months[(int) date('n', $timestamp)]) . ' ' . date('Y', $timestamp);
}

function add_days(string $date, int $days): string
{
    return date('Y-m-d', (int) strtotime($date . ' ' . sprintf('%+d', $days) . ' day'));
}

/**
 * Exécute une opération dans une transaction, avec annulation en cas d'erreur.
 *
 * @template T
 * @param callable(): T $operation
 * @return T
 */
function transaction(callable $operation): mixed
{
    $pdo = db();
    if ($pdo->inTransaction()) {
        return $operation();
    }
    $pdo->beginTransaction();
    try {
        $result = $operation();
        $pdo->commit();

        return $result;
    } catch (Throwable $exception) {
        $pdo->rollBack();
        throw $exception;
    }
}

/**
 * Insère une ligne et retourne son identifiant.
 *
 * @param array<string, mixed> $values
 */
function insert_row(string $table, array $values): int
{
    $columns = array_keys($values);
    $sql = sprintf(
        'INSERT INTO %s(%s) VALUES(%s)',
        $table,
        implode(',', $columns),
        implode(',', array_fill(0, count($columns), '?'))
    );
    db()->prepare($sql)->execute(array_values($values));

    return (int) db()->lastInsertId();
}

/**
 * Met à jour une ligne identifiée par sa clé primaire.
 *
 * @param array<string, mixed> $values
 */
function update_row(string $table, int $id, array $values): void
{
    if ($values === []) {
        return;
    }
    $assignments = implode(',', array_map(fn (string $column): string => $column . '=?', array_keys($values)));
    db()->prepare(sprintf('UPDATE %s SET %s WHERE id=?', $table, $assignments))
        ->execute([...array_values($values), $id]);
}

/**
 * Normalise les espaces d'un texte destiné à l'affichage.
 */
function text_display(?string $value): string
{
    return trim(preg_replace('/[\x{00A0}\s]+/u', ' ', (string) $value) ?? '');
}

function text_nullable(?string $value): ?string
{
    $value = text_display($value);

    return $value === '' ? null : $value;
}

/**
 * Translittère un texte en ASCII.
 */
function text_ascii(string $value): string
{
    if (function_exists('transliterator_transliterate')) {
        $converted = transliterator_transliterate('Any-Latin; Latin-ASCII', $value);
        if (is_string($converted)) {
            return $converted;
        }
    }
    $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);

    return is_string($converted) ? $converted : $value;
}

/**
 * Forme de comparaison : minuscules, sans accents ni ponctuation.
 */
function text_comparison(?string $value): string
{
    $value = mb_strtolower(text_display($value));
    $value = str_replace(['’', "'", '‐', '‑', '–', '—', '-'], ' ', $value);
    $value = strtolower(text_ascii($value));

    return trim(preg_replace('/[^a-z0-9]+/', ' ', $value) ?? '');
}

function same_text(?string $left, ?string $right): bool
{
    return text_comparison($left) === text_comparison($right);
}

function email_normalize(?string $value): ?string
{
    $value = text_nullable($value);

    return $value === null ? null : mb_strtolower($value);
}

/**
 * Normalise un numéro de téléphone au format international (+33…).
 */
function phone_normalize(?string $value): ?string
{
    $display = text_display($value);
    if ($display === '') {
        return null;
    }
    $digits = preg_replace('/\D+/', '', $display) ?? '';
    if (preg_match('/^0[1-9]\d{8}$/', $digits) === 1) {
        return '+33' . substr($digits, 1);
    }
    if (preg_match('/^33[1-9]\d{8}$/', $digits) === 1) {
        return '+' . $digits;
    }
    if (str_starts_with($display, '00') && preg_match('/^00([1-9]\d{6,14})$/', $digits, $matches) === 1) {
        return '+' . $matches[1];
    }
    if (str_starts_with($display, '+') && preg_match('/^\+[1-9]\d{6,14}$/', '+' . $digits) === 1) {
        return '+' . $digits;
    }

    return $display;
}

/**
 * Affiche un numéro français sous la forme 06 12 34 56 78.
 */
function phone_display(?string $value): string
{
    $canonical = phone_normalize($value);
    if ($canonical === null) {
        return '';
    }
    if (preg_match('/^\+33([1-9]\d{8})$/', $canonical, $matches) === 1) {
        return implode(' ', str_split('0' . $matches[1], 2));
    }

    return $canonical;
}

/**
 * Normalise une civilité vers les formes utilisées par l'application.
 */
function title_normalize(?string $value): ?string
{
    $display = text_display($value);

    return match (mb_strtoupper(rtrim($display, '.'))) {
        '' => null,
        'M', 'MR', 'MONSIEUR' => 'M.',
        'MME', 'MADAME', 'MLLE', 'MADEMOISELLE' => 'Mme',
        'ABBE', 'ABBÉ' => 'Abbé',
        'MGR', 'MONSEIGNEUR' => 'Monseigneur',
        default => $display,
    };
}

/**
 * Normalise un sexe saisi librement.
 *
 * @throws InvalidArgumentException lorsque la valeur est inconnue.
 */
function gender_normalize(?string $value): ?string
{
    $value = mb_strtoupper(text_display($value));

    return match ($value) {
        '' => null,
        'M', 'H', '1', 'GARÇON', 'GARCON', 'MASCULIN', 'MALE' => 'male',
        'F', '2', 'FILLE', 'FÉMININ', 'FEMININ', 'FEMALE' => 'female',
        default => throw new InvalidArgumentException("Sexe inconnu « {$value} »."),
    };
}

function gender_label(?string $gender): string
{
    return match ($gender) {
        'male' => 'Masculin',
        'female' => 'Féminin',
        default => '',
    };
}

function country_normalize(?string $value): ?string
{
    $value = text_nullable($value);

    return $value === null ? null : mb_convert_case(mb_strtolower($value), MB_CASE_TITLE);
}

/**
 * Convertit une date jj/mm/aaaa, aaaa-mm-jj ou un numéro de série Excel.
 *
 * @throws InvalidArgumentException lorsque la date ne peut pas être lue.
 */
function date_from_input(mixed $value, string $context = ''): ?string
{
    $display = text_display(is_scalar($value) ? (string) $value : '');
    if ($display === '') {
        return null;
    }
    if (preg_match('/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4})$/', $display, $parts) === 1
        && checkdate((int) $parts[2], (int) $parts[1], (int) $parts[3])) {
        return sprintf('%04d-%02d-%02d', $parts[3], $parts[2], $parts[1]);
    }
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T].*)?$/', $display, $parts) === 1
        && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
        return sprintf('%04d-%02d-%02d', $parts[1], $parts[2], $parts[3]);
    }
    if (preg_match('/^\d{4,5}(?:\.\d+)?$/', $display) === 1 && (float) $display > 59) {
        return date('Y-m-d', (int) round(((float) $display - 25569) * 86400));
    }
    $prefix = $context === '' ? '' : $context . ' : ';

    throw new InvalidArgumentException("{$prefix}date invalide « {$display} » (format attendu : jj/mm/aaaa).");
}

/**
 * Chemin absolu dans le dossier privé storage/.
 */
function storage_path(string $relative = ''): string
{
    $base = dirname(__DIR__) . '/storage';

    return $relative === '' ? $base : $base . '/' . ltrim($relative, '/');
}

/**
 * Crée un dossier privé s'il n'existe pas.
 */
function ensure_directory(string $path): void
{
    if (!is_dir($path) && !mkdir($path, 0775, true) && !is_dir($path)) {
        throw new RuntimeException('Impossible de créer le dossier privé ' . basename($path) . '.');
    }
}

/**
 * Supprime un fichier situé dans storage/, sans jamais sortir de ce dossier.
 */
function storage_delete(?string $relative): void
{
    if ($relative === null || $relative === '' || str_contains($relative, '..')) {
        return;
    }
    $path = storage_path($relative);
    if (is_file($path)) {
        unlink($path);
    }
}

/**
 * Enregistre un fichier téléversé dans storage/ après contrôle de son extension.
 *
 * @param array<string, mixed> $file Entrée de $_FILES.
 * @param list<string> $extensions Extensions autorisées, en minuscules.
 * @return array{path: string, original: string, checksum: string, extension: string}
 */
function store_uploaded_file(array $file, string $directory, array $extensions, int $maxBytes = 10485760): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
        throw new InvalidArgumentException('Le fichier n’a pas pu être téléversé.');
    }

    return store_local_file((string) $file['tmp_name'], (string) ($file['name'] ?? 'fichier'), $directory, $extensions, $maxBytes, true);
}

/**
 * Copie un fichier local dans storage/ (utilisé aussi par les tests).
 *
 * @param list<string> $extensions
 * @return array{path: string, original: string, checksum: string, extension: string}
 */
function store_local_file(
    string $source,
    string $originalName,
    string $directory,
    array $extensions,
    int $maxBytes = 10485760,
    bool $move = false
): array {
    $size = filesize($source);
    if ($size === false || $size === 0 || $size > $maxBytes) {
        throw new InvalidArgumentException('Le fichier est vide ou dépasse ' . (int) ($maxBytes / 1048576) . ' Mo.');
    }
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if (!in_array($extension, $extensions, true)) {
        throw new InvalidArgumentException('Format de fichier non accepté (' . implode(', ', $extensions) . ').');
    }
    ensure_directory(storage_path($directory));
    $relative = trim($directory, '/') . '/' . bin2hex(random_bytes(16)) . '.' . $extension;
    $target = storage_path($relative);
    $stored = $move ? move_uploaded_file($source, $target) : copy($source, $target);
    if (!$stored) {
        throw new RuntimeException('Le fichier n’a pas pu être enregistré.');
    }

    return [
        'path' => $relative,
        'original' => mb_substr(basename($originalName), 0, 180),
        'checksum' => (string) hash_file('sha256', $target),
        'extension' => $extension,
    ];
}

/**
 * Envoie un fichier au navigateur puis termine la requête.
 */
function send_download(string $absolutePath, string $filename, string $contentType): never
{
    if (!is_file($absolutePath)) {
        http_response_code(404);
        exit('Fichier introuvable');
    }
    $safeName = str_replace(['"', "\r", "\n"], '', $filename);
    header('Content-Type: ' . $contentType);
    header('Content-Length: ' . (string) filesize($absolutePath));
    header('Content-Disposition: attachment; filename="' . $safeName . '"; filename*=UTF-8\'\'' . rawurlencode($safeName));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($absolutePath);
    exit;
}

/**
 * Transforme un texte en nom de fichier sûr.
 */
function file_slug(string $value, string $separator = '_'): string
{
    $slug = trim(preg_replace('/[^A-Za-z0-9]+/', $separator, text_ascii($value)) ?? '', $separator);

    return $slug === '' ? 'fichier' : $slug;
}

function json_encode_safe(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * @return array<mixed>
 */
function json_decode_array(?string $value): array
{
    if ($value === null || $value === '') {
        return [];
    }
    $decoded = json_decode($value, true);

    return is_array($decoded) ? $decoded : [];
}

/**
 * Formulaire caché standard : jeton CSRF et action.
 */
function form_action_fields(string $action): string
{
    return '<input type="hidden" name="_token" value="' . e(csrf()) . '">'
        . '<input type="hidden" name="action" value="' . e($action) . '">';
}

/**
 * Options HTML d'une liste déroulante.
 *
 * @param array<string|int, string> $options
 */
function select_options(array $options, mixed $selected, bool $withEmpty = false, string $emptyLabel = '—'): string
{
    $html = $withEmpty ? '<option value="">' . e($emptyLabel) . '</option>' : '';
    foreach ($options as $value => $label) {
        $isSelected = (string) $value === (string) $selected ? ' selected' : '';
        $html .= '<option value="' . e($value) . '"' . $isSelected . '>' . e($label) . '</option>';
    }

    return $html;
}

/**
 * Identifiant de l'année scolaire active (ou la plus récente).
 */
function current_school_year_id(): int
{
    $active = one('SELECT id FROM school_years WHERE active=1 ORDER BY starts_on DESC LIMIT 1');
    if ($active) {
        return (int) $active['id'];
    }
    $latest = one('SELECT id FROM school_years ORDER BY starts_on DESC LIMIT 1');

    return $latest ? (int) $latest['id'] : 0;
}

/**
 * Refuse l'accès lorsque la condition n'est pas remplie.
 */
function require_access(bool $allowed): void
{
    require_login();
    if (!$allowed) {
        http_response_code(403);
        exit('Accès interdit');
    }
}

/**
 * Consultation de l'annuaire et de l'association.
 */
function can_view_association(): bool
{
    return is_admin() || direction_mode_active() || has_capability('can_association') || has_capability('can_exchange');
}

/**
 * Attribution des rôles et mandats, création et modification des fiches adultes.
 */
function can_manage_association(): bool
{
    return is_admin() || has_capability('can_association');
}

/**
 * Modification des référentiels de rôles et de fonctions.
 */
function can_manage_association_references(): bool
{
    return is_admin();
}

/**
 * Échanges administratifs : imports, registres et envois officiels.
 */
function can_manage_exchanges(): bool
{
    return is_admin() || direction_mode_active() || has_capability('can_exchange');
}

/**
 * Données personnelles détaillées (date de naissance, adresse, notes).
 */
function can_view_private_contact_data(): bool
{
    return can_manage_association() || can_manage_exchanges();
}
