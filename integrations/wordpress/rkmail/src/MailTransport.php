<?php
declare(strict_types=1);

namespace RKMail\WordPress;

use Reikem\RKMail_Client\EmailAPIClient;

final class MailTransport
{
    private Settings $settings;
    private \Closure $clientFactory;

    public function __construct(Settings $settings, ?callable $clientFactory = null)
    {
        $this->settings = $settings;
        $this->clientFactory = $clientFactory === null
            ? static fn(array $data): EmailAPIClient => new EmailAPIClient($data['api_url'], $data['auth_key'], $data['adapter_key'], 5, 30)
            : \Closure::fromCallable($clientFactory);
    }

    public function intercept($previous, array $attributes)
    {
        // Another transport may already have handled the message. Never send it twice.
        if ($previous !== null || !$this->settings->get()['enabled']) {
            return $previous;
        }
        return $this->send($attributes);
    }

    public function send(array $attributes): bool
    {
        $failure = null;
        try {
            $settings = $this->settings->get();
            Settings::validate($settings);
            if (!extension_loaded('curl')) {
                throw new \InvalidArgumentException('Die PHP-Erweiterung cURL fehlt.');
            }
            if (!class_exists(EmailAPIClient::class)
                || (new \ReflectionMethod(EmailAPIClient::class, 'sendMailList'))->getNumberOfParameters() < 7) {
                throw new \InvalidArgumentException('Der mitgelieferte RKMail-Client fehlt oder eine ältere Client-Version wurde bereits von einem anderen Plugin geladen.');
            }
            $message = Message::normalize($attributes);
            $client = ($this->clientFactory)($settings);
            $attachments = $client->createAttachments(array_values($message['paths']));
            $index = 0;
            foreach ($message['paths'] as $name => $path) {
                if (is_string($name)) {
                    $name = basename(str_replace('\\', '/', $name));
                    if ($name === '' || preg_match('/[\x00-\x1F\x7F]/', $name)) {
                        throw new \InvalidArgumentException('Ungültiger Anhangsname.');
                    }
                    $attachments[$index]->filename = $name;
                }
                $index++;
            }
            $response = $client->sendMailList($message['recipients'], $message['subject'], $message['content'], $attachments,
                null, $settings['filter_context'] === '' ? null : $settings['filter_context'], $message['reply_to']);
            $data = $response['data'] ?? [];
            $rows = $data['statuses'] ?? [];
            $accepted = ($response['httpCode'] ?? 0) === 200 && ($response['status'] ?? 0) === 200
                && ($data['success'] ?? false) === true && is_array($rows) && count($rows) === count($message['recipients']);
            $seen = [];
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (!is_array($row) || !in_array($row['status'] ?? null, ['queued', 'filtering', 'sending', 'sent'], true)
                    || !is_int($row['queueId'] ?? null) || $row['queueId'] <= 0) {
                    $accepted = false;
                    continue;
                }
                if (isset($seen[$row['queueId']])) $accepted = false;
                $seen[$row['queueId']] = true;
            }
            $receipt = ['queueIds' => array_values(array_filter($data['queueIds'] ?? [], 'is_int')),
                'statuses' => $rows, 'adapter_name' => $settings['adapter_name']];
        } catch (\InvalidArgumentException $error) {
            $failure = 'RKMail: ' . $error->getMessage();
        } catch (\Throwable $error) {
            // Never retry via PHP mail(): a timed-out request may already have been stored.
            $failure = 'RKMail konnte die E-Mail nicht bestätigen. Es erfolgt kein automatischer Ersatzversand. Bitte die API-Historie prüfen.';
        }
        if ($failure !== null) return $this->failed($failure);
        // Notification listeners cannot turn an already accepted message into a transport failure.
        do_action('rkmail_wp_result', $accepted, $receipt);
        if (!$accepted) {
            return $this->failed('Die RKMail-API hat nicht alle Empfänger für die Verarbeitung angenommen. Bereits gespeicherte Nachrichten werden nicht erneut gesendet.', $receipt);
        }
        do_action('wp_mail_succeeded', $attributes);
        return true;
    }

    private function failed(string $message, array $data = []): bool
    {
        do_action('wp_mail_failed', new \WP_Error('rkmail_send_failed', $message, $data));
        return false;
    }
}
