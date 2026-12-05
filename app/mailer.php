<?php

declare(strict_types=1);

/**
 * Envoi de courriels par SMTP (SSL ou STARTTLS) et copie IMAP dans les
 * « Éléments envoyés », sans dépendance externe. Paramètres lus dans .env :
 *
 * MAIL_HOST, MAIL_PORT, MAIL_ENCRYPTION (ssl|tls|none), MAIL_USERNAME, MAIL_PASSWORD,
 * MAIL_FROM_ADDRESS, MAIL_FROM_NAME, MAIL_SENT_COPY_ENABLED (true|false),
 * MAIL_IMAP_HOST, MAIL_IMAP_PORT, MAIL_IMAP_ENCRYPTION, MAIL_IMAP_SENT_FOLDER.
 */

function mail_is_configured(): bool
{
    return (string) env('MAIL_HOST', '') !== '' && (string) env('MAIL_FROM_ADDRESS', '') !== '';
}

function mail_sent_copy_enabled(): bool
{
    return in_array(strtolower((string) env('MAIL_SENT_COPY_ENABLED', 'false')), ['1', 'true', 'yes', 'oui'], true);
}

/**
 * Encode un en-tête en UTF-8 (RFC 2047).
 */
function mail_encode_header(string $value): string
{
    return preg_match('/[^\x20-\x7E]/', $value) === 1 ? '=?UTF-8?B?' . base64_encode($value) . '?=' : $value;
}

function mail_clean_address(string $address): string
{
    $address = trim(str_replace(["\r", "\n"], '', $address));
    if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
        throw new InvalidArgumentException("Adresse e-mail invalide : {$address}.");
    }

    return $address;
}

/**
 * Construit un message MIME texte avec pièces jointes.
 *
 * @param list<string> $recipients
 * @param list<array{path: string, name: string, type: string}> $attachments
 */
function mail_build_message(array $recipients, string $subject, string $body, array $attachments = []): string
{
    $from = mail_clean_address((string) env('MAIL_FROM_ADDRESS', ''));
    $fromName = (string) env('MAIL_FROM_NAME', 'lgs-ecsc');
    $boundary = 'lgs-' . bin2hex(random_bytes(12));
    $domain = substr((string) strrchr($from, '@'), 1) ?: 'localhost';
    $headers = [
        'Date: ' . date(DATE_RFC2822),
        'From: ' . mail_encode_header($fromName) . ' <' . $from . '>',
        'To: ' . implode(', ', array_map('mail_clean_address', $recipients)),
        'Subject: ' . mail_encode_header(str_replace(["\r", "\n"], ' ', $subject)),
        'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $domain . '>',
        'MIME-Version: 1.0',
        'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
    ];
    $parts = "--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode(str_replace("\r\n", "\n", $body)));
    foreach ($attachments as $attachment) {
        $name = str_replace(['"', "\r", "\n"], '', $attachment['name']);
        $parts .= "--{$boundary}\r\nContent-Type: {$attachment['type']}; name=\"" . mail_encode_header($name) . "\"\r\n"
            . "Content-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"" . mail_encode_header($name) . "\"\r\n\r\n"
            . chunk_split(base64_encode((string) file_get_contents($attachment['path'])));
    }

    return implode("\r\n", $headers) . "\r\n\r\n" . $parts . "--{$boundary}--\r\n";
}

/**
 * Ouvre une connexion réseau chiffrée ou non.
 *
 * @return resource
 */
function mail_open_socket(string $host, int $port, string $encryption)
{
    $address = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);
    $socket = @stream_socket_client($address, $errno, $error, 20, STREAM_CLIENT_CONNECT, $context);
    if ($socket === false) {
        throw new RuntimeException("Connexion impossible au serveur {$host}:{$port} ({$error}).");
    }
    stream_set_timeout($socket, 30);

    return $socket;
}

/**
 * Lit une réponse SMTP et vérifie son code.
 *
 * @param resource $socket
 */
function smtp_expect($socket, int $expected): string
{
    $response = '';
    while (($line = fgets($socket, 1024)) !== false) {
        $response .= $line;
        if (strlen($line) < 4 || $line[3] === ' ') {
            break;
        }
    }
    if ((int) substr($response, 0, 3) !== $expected) {
        throw new RuntimeException('Réponse SMTP inattendue : ' . trim($response));
    }

    return $response;
}

/**
 * @param resource $socket
 */
function smtp_command($socket, string $command, int $expected): string
{
    fwrite($socket, $command . "\r\n");

    return smtp_expect($socket, $expected);
}

/**
 * Envoie un message MIME déjà construit.
 *
 * @param list<string> $recipients
 */
function mail_send_raw(array $recipients, string $message): void
{
    if (!mail_is_configured()) {
        throw new RuntimeException('L’envoi de courriels n’est pas configuré (MAIL_HOST et MAIL_FROM_ADDRESS dans .env).');
    }
    $host = (string) env('MAIL_HOST');
    $encryption = strtolower((string) env('MAIL_ENCRYPTION', 'ssl'));
    $port = (int) env('MAIL_PORT', $encryption === 'ssl' ? '465' : '587');
    $socket = mail_open_socket($host, $port, $encryption);
    try {
        smtp_expect($socket, 220);
        $hostname = gethostname() ?: 'localhost';
        smtp_command($socket, 'EHLO ' . $hostname, 250);
        if ($encryption === 'tls') {
            smtp_command($socket, 'STARTTLS', 220);
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('Impossible d’activer le chiffrement TLS.');
            }
            smtp_command($socket, 'EHLO ' . $hostname, 250);
        }
        $username = (string) env('MAIL_USERNAME', '');
        if ($username !== '') {
            smtp_command($socket, 'AUTH LOGIN', 334);
            smtp_command($socket, base64_encode($username), 334);
            smtp_command($socket, base64_encode((string) env('MAIL_PASSWORD', '')), 235);
        }
        smtp_command($socket, 'MAIL FROM:<' . mail_clean_address((string) env('MAIL_FROM_ADDRESS')) . '>', 250);
        foreach ($recipients as $recipient) {
            smtp_command($socket, 'RCPT TO:<' . mail_clean_address($recipient) . '>', 250);
        }
        smtp_command($socket, 'DATA', 354);
        $escaped = preg_replace('/^\./m', '..', str_replace("\n", "\r\n", str_replace("\r\n", "\n", $message))) ?? $message;
        fwrite($socket, $escaped . "\r\n.\r\n");
        smtp_expect($socket, 250);
        smtp_command($socket, 'QUIT', 221);
    } finally {
        fclose($socket);
    }
}

/**
 * Dépose une copie du message dans le dossier des éléments envoyés (IMAP APPEND).
 */
function mail_store_sent_copy(string $message): void
{
    $host = (string) env('MAIL_IMAP_HOST', '');
    if ($host === '') {
        throw new RuntimeException('MAIL_IMAP_HOST n’est pas configuré.');
    }
    $encryption = strtolower((string) env('MAIL_IMAP_ENCRYPTION', 'ssl'));
    $socket = mail_open_socket($host, (int) env('MAIL_IMAP_PORT', '993'), $encryption === 'none' ? 'tcp' : $encryption);
    $tag = 0;
    $command = function (string $line, ?string $literal = null) use ($socket, &$tag): string {
        $tag++;
        $prefix = 'A' . $tag;
        fwrite($socket, $prefix . ' ' . $line . "\r\n");
        if ($literal !== null) {
            $continuation = fgets($socket, 1024);
            if ($continuation === false || !str_starts_with($continuation, '+')) {
                throw new RuntimeException('Le serveur IMAP refuse le dépôt du message.');
            }
            fwrite($socket, $literal . "\r\n");
        }
        $response = '';
        while (($row = fgets($socket, 8192)) !== false) {
            $response .= $row;
            if (str_starts_with($row, $prefix . ' ')) {
                if (!str_starts_with($row, $prefix . ' OK')) {
                    throw new RuntimeException('Réponse IMAP : ' . trim($row));
                }
                break;
            }
        }

        return $response;
    };
    $quote = fn (string $value): string => '"' . addcslashes($value, '"\\') . '"';
    try {
        fgets($socket, 1024);
        $command('LOGIN ' . $quote((string) env('MAIL_IMAP_USERNAME', (string) env('MAIL_USERNAME', ''))) . ' ' . $quote((string) env('MAIL_IMAP_PASSWORD', (string) env('MAIL_PASSWORD', ''))));
        $folder = (string) env('MAIL_IMAP_SENT_FOLDER', '');
        if ($folder === '') {
            $list = $command('LIST "" "*"');
            $folder = preg_match('/\\\\Sent[^\r\n]*"([^"]+)"\r?$/mi', $list, $match) === 1 ? $match[1] : 'INBOX.Sent';
        }
        $message = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $message));
        $command('APPEND ' . $quote($folder) . ' (\Seen) {' . strlen($message) . '}', $message);
        $command('LOGOUT');
    } finally {
        fclose($socket);
    }
}
