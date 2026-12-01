<?php
declare(strict_types=1);

namespace RKMail\WordPress;

final class Settings
{
    public const OPTION = 'rkmail_settings';
    public const GROUP = 'rkmail_settings_group';
    public const MAX_CONTEXT_LENGTH = 1000;
    public const KEY_MASK = '************';

    public static function defaults(): array
    {
        return [
            'enabled' => false,
            'api_url' => '',
            'auth_key' => '',
            'adapter_name' => 'WordPress',
            'adapter_key' => '',
            'filter_context' => '',
            'allow_http' => false,
        ];
    }

    public function get(): array
    {
        $stored = get_option(self::OPTION, []);
        return array_replace(self::defaults(), is_array($stored) ? $stored : []);
    }

    public function sanitize($input): array
    {
        $previous = $this->get();
        if (!current_user_can('manage_options') || !is_array($input)) {
            return $previous;
        }
        try {
            $data = self::defaults();
            $data['enabled'] = !empty($input['enabled']);
            $data['allow_http'] = !empty($input['allow_http']);
            foreach (['api_url', 'adapter_name', 'filter_context'] as $field) {
                if (isset($input[$field]) && !is_string($input[$field])) {
                    throw new \InvalidArgumentException('Ungültiger Wert in den Einstellungen.');
                }
            }
            $data['api_url'] = trim($input['api_url'] ?? '');
            $data['adapter_name'] = sanitize_text_field($input['adapter_name'] ?? 'WordPress');
            $context = str_replace(["\r\n", "\r"], "\n", $input['filter_context'] ?? '');
            if (preg_match('//u', $context) !== 1 || preg_match('/[\x{0000}-\x{0008}\x{000B}-\x{001F}\x{007F}-\x{009F}]/u', $context)) {
                throw new \InvalidArgumentException('Der KI-Kontext enthält ungültige Zeichen.');
            }
            $data['filter_context'] = trim($context);
            if (preg_match_all('/./us', $data['filter_context']) > self::MAX_CONTEXT_LENGTH) {
                throw new \InvalidArgumentException('Der KI-Kontext darf höchstens 1000 Zeichen enthalten.');
            }
            foreach (['auth_key', 'adapter_key'] as $field) {
                $value = $input[$field] ?? '';
                if (!is_string($value) || preg_match('/[\x00-\x20\x7F]/', $value)) {
                    throw new \InvalidArgumentException('Ein Schlüssel enthält ungültige Zeichen.');
                }
                $unchanged = $value === '' || $value === self::KEY_MASK;
                $data[$field] = !empty($input['clear_' . $field]) ? '' : ($unchanged ? $previous[$field] : $value);
            }
            if ($data['api_url'] !== '') {
                self::validateUrl($data);
            }
            if ($data['enabled']) {
                self::validate($data);
            }
            return $data;
        } catch (\InvalidArgumentException $error) {
            add_settings_error(self::OPTION, 'rkmail_invalid', $error->getMessage());
            return $previous;
        }
    }

    public static function validate(array $data): void
    {
        self::validateUrl($data);
        if (!is_string($data['auth_key']) || $data['auth_key'] === '' || !is_string($data['adapter_key']) || $data['adapter_key'] === '') {
            throw new \InvalidArgumentException('Auth-Key und Adapter-Key müssen hinterlegt sein.');
        }
        if (!is_string($data['filter_context']) || preg_match('//u', $data['filter_context']) !== 1
            || preg_match_all('/./us', $data['filter_context']) > self::MAX_CONTEXT_LENGTH
            || preg_match('/[\x{0000}-\x{0008}\x{000B}-\x{001F}\x{007F}-\x{009F}]/u', $data['filter_context'])) {
            throw new \InvalidArgumentException('Der gespeicherte KI-Kontext ist ungültig.');
        }
    }

    private static function validateUrl(array $data): void
    {
        $url = $data['api_url'];
        if (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL) || preg_match('/[\x00-\x20\x7F]/', $url)) {
            throw new \InvalidArgumentException('Bitte die vollständige URL des RKMail-Versandendpunkts eintragen.');
        }
        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new \InvalidArgumentException('Die API-URL darf keine Zugangsdaten oder Sprungmarke enthalten.');
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme !== 'https' && !($scheme === 'http' && !empty($data['allow_http']) && wp_get_environment_type() !== 'production')) {
            throw new \InvalidArgumentException('Die API-URL muss HTTPS verwenden. HTTP ist nur ausdrücklich in einer Entwicklungsumgebung erlaubt.');
        }
    }
}
