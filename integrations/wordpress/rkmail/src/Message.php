<?php
declare(strict_types=1);

namespace RKMail\WordPress;

final class Message
{
    public static function normalize(array $attributes): array
    {
        $headers = self::headers($attributes['headers'] ?? []);
        if (!empty($attributes['embeds'])) {
            throw new \InvalidArgumentException('Inline-Anhänge werden von der RKMail-API nicht unterstützt. Bitte normale Dateianhänge verwenden.');
        }
        foreach (['in-reply-to', 'references'] as $name) {
            if (isset($headers[$name])) {
                throw new \InvalidArgumentException('Thread-Header werden von diesem RKMail-Versandweg nicht unterstützt.');
            }
        }
        $recipients = self::addresses($attributes['to'] ?? []);
        foreach (['cc', 'bcc'] as $name) {
            foreach ($headers[$name] ?? [] as $value) {
                $recipients += self::addresses($value);
            }
        }
        if ($recipients === []) {
            throw new \InvalidArgumentException('Die E-Mail enthält keine gültigen Empfänger.');
        }
        $replyTo = [];
        foreach ($headers['reply-to'] ?? [] as $value) {
            $replyTo += self::addresses($value);
        }
        if (count($replyTo) > 10) {
            throw new \InvalidArgumentException('Höchstens zehn Reply-To-Adressen sind möglich.');
        }

        $contentType = 'text/plain';
        $charset = (string)get_bloginfo('charset');
        foreach ($headers['content-type'] ?? [] as $value) {
            $contentType = trim(explode(';', $value, 2)[0]);
            if (preg_match('/;\s*charset\s*=\s*"?([^;"\s]+)/i', $value, $match)) {
                $charset = $match[1];
            }
        }
        $contentType = strtolower((string)apply_filters('wp_mail_content_type', $contentType));
        $charset = (string)apply_filters('wp_mail_charset', $charset);
        if (!in_array($contentType, ['text/plain', 'text/html'], true)) {
            throw new \InvalidArgumentException('Die E-Mail muss Text oder HTML enthalten; zusammengesetzte MIME-Nachrichten werden nicht unterstützt.');
        }
        if (!is_string($attributes['subject'] ?? null) || !is_string($attributes['message'] ?? null)) {
            throw new \InvalidArgumentException('Betreff und Nachricht müssen Text sein.');
        }
        $subject = self::utf8($attributes['subject'], $charset);
        $body = self::utf8($attributes['message'], $charset);
        if (trim($subject) === '' || trim($body) === '' || preg_match('/[\r\n\x00]/', $subject)) {
            throw new \InvalidArgumentException('Betreff und Nachricht dürfen nicht leer sein; der Betreff darf keine Zeilenumbrüche enthalten.');
        }
        if ($contentType === 'text/plain') {
            $body = '<pre style="white-space:pre-wrap;overflow-wrap:anywhere;font-family:inherit">'
                . htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';
        }
        $paths = $attributes['attachments'] ?? [];
        if (is_string($paths)) {
            $paths = preg_split('/\r?\n/', $paths, -1, PREG_SPLIT_NO_EMPTY);
        }
        if (!is_array($paths)) {
            throw new \InvalidArgumentException('Ungültige Anhangsliste.');
        }
        return ['recipients' => $recipients, 'subject' => $subject, 'content' => $body, 'paths' => $paths, 'reply_to' => $replyTo];
    }

    private static function headers($input): array
    {
        if (is_string($input)) {
            $input = preg_split('/\r?\n/', preg_replace('/\r?\n[\t ]+/', ' ', $input));
        }
        if (!is_array($input)) {
            throw new \InvalidArgumentException('Ungültige Mail-Header.');
        }
        $result = [];
        foreach ($input as $line) {
            if (!is_string($line) || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $line)) {
                throw new \InvalidArgumentException('Ein Mail-Header enthält ungültige Zeichen.');
            }
            if (trim($line) === '') {
                continue;
            }
            if (!str_contains($line, ':')) {
                throw new \InvalidArgumentException('Ungültiger Mail-Header.');
            }
            [$name, $value] = explode(':', $line, 2);
            $name = strtolower(trim($name));
            $result[$name][] = trim($value);
        }
        return $result;
    }

    private static function addresses($input): array
    {
        if (is_string($input)) {
            $input = [$input];
        }
        if (!is_array($input)) {
            throw new \InvalidArgumentException('Ungültige Empfängerliste.');
        }
        $result = [];
        foreach ($input as $line) {
            if (!is_string($line) || preg_match('/[\x00-\x1F\x7F]/', $line)) {
                throw new \InvalidArgumentException('Ungültige Empfängeradresse.');
            }
            foreach (str_getcsv($line, ',', '"', '\\') as $address) {
                $address = trim((string)$address);
                if ($address === '') {
                    continue;
                }
                $name = null;
                if (preg_match('/\A(.*?)<([^<>]+)>\z/s', $address, $match)) {
                    $name = trim($match[1], " \t\"'");
                    $address = trim($match[2]);
                }
                if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                    throw new \InvalidArgumentException('Ungültige Empfängeradresse.');
                }
                if ($name !== null && preg_match('//u', $name) !== 1) {
                    throw new \InvalidArgumentException('Ein Empfängername ist kein gültiger UTF-8-Text.');
                }
                $result[strtolower($address)] = $name === '' ? null : $name;
            }
        }
        return $result;
    }

    private static function utf8(string $value, string $charset): string
    {
        if (!in_array(strtolower($charset), ['utf-8', 'utf8'], true)) {
            if (!function_exists('iconv')) {
                throw new \InvalidArgumentException('Für den verwendeten Zeichensatz wird die PHP-Erweiterung iconv benötigt.');
            }
            try {
                $converted = @iconv($charset, 'UTF-8', $value);
            } catch (\Throwable $error) {
                $converted = false;
            }
            if ($converted === false) {
                throw new \InvalidArgumentException('Der Mailtext konnte nicht in UTF-8 umgewandelt werden.');
            }
            $value = $converted;
        }
        if (preg_match('//u', $value) !== 1) {
            throw new \InvalidArgumentException('Die E-Mail enthält ungültigen UTF-8-Text.');
        }
        return $value;
    }
}
