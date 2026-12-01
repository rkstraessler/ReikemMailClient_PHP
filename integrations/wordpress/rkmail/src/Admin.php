<?php
declare(strict_types=1);

namespace RKMail\WordPress;

final class Admin
{
    public function __construct(private Settings $settings, private MailTransport $transport) {}

    public function register(): void
    {
        add_action('admin_menu', function (): void {
            add_options_page('RKMail', 'RKMail', 'manage_options', 'rkmail', [$this, 'render']);
        });
        add_action('admin_init', function (): void {
            register_setting(Settings::GROUP, Settings::OPTION, [
                'type' => 'array', 'sanitize_callback' => [$this->settings, 'sanitize'], 'show_in_rest' => false,
            ]);
        });
        add_action('admin_post_rkmail_test', [$this, 'testMail']);
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Keine Berechtigung.');
        }
        $data = $this->settings->get();
        ?>
        <div class="wrap">
            <h1>RKMail für WordPress</h1>
            <p>Alle über <code>wp_mail()</code> versendeten Nachrichten nutzen denselben RKMail-Adapter.
                Das gilt für Systemnachrichten, Formulare, Shops und andere Plugins, sofern sie den WordPress-Mailversand verwenden.</p>
            <?php settings_errors(Settings::OPTION); ?>
            <?php if (isset($_GET['rkmail_test']) && in_array($_GET['rkmail_test'], ['accepted', 'failed'], true)): ?>
                <div class="notice <?php echo $_GET['rkmail_test'] === 'accepted' ? 'notice-success' : 'notice-error'; ?> is-dismissible"><p>
                    <?php echo $_GET['rkmail_test'] === 'accepted'
                        ? 'Die Testmail wurde von der API angenommen. KI-Prüfung und SMTP-Versand erfolgen anschließend; dies ist keine Zustellbestätigung.'
                        : 'Die Testmail konnte nicht vollständig bestätigt werden. Bitte Einstellungen und API-Historie prüfen, bevor Sie erneut senden.'; ?>
                </p></div>
            <?php endif; ?>
            <?php if (!extension_loaded('curl')): ?>
                <div class="notice notice-error"><p>Die PHP-Erweiterung cURL muss für den RKMail-Client installiert sein.</p></div>
            <?php endif; ?>
            <form method="post" action="options.php">
                <?php settings_fields(Settings::GROUP); ?>
                <table class="form-table" role="presentation">
                    <tr><th scope="row">Mailversand</th><td>
                        <label><input type="checkbox" name="rkmail_settings[enabled]" value="1" <?php checked($data['enabled']); ?>> RKMail für den gesamten WordPress-Mailversand aktivieren</label>
                        <p class="description">Wenn RKMail aktiviert ist, gibt es bei Fehlern keinen automatischen Ersatzversand über PHP oder SMTP.</p>
                    </td></tr>
                    <tr><th scope="row"><label for="rkmail-api-url">API-URL</label></th><td>
                        <input class="regular-text code" id="rkmail-api-url" type="url" name="rkmail_settings[api_url]" value="<?php echo esc_attr($data['api_url']); ?>" placeholder="https://mail.example.com/api/send">
                        <p class="description">Vollständiger Versandendpunkt Ihrer EMailAPI, nicht der separate KI-Klassifikationsendpunkt.</p>
                    </td></tr>
                    <?php foreach (['auth_key' => 'Auth-Key', 'adapter_key' => 'Adapter-Key'] as $field => $title): ?>
                        <tr><th scope="row"><label for="rkmail-<?php echo esc_attr($field); ?>"><?php echo esc_html($title); ?></label></th><td>
                            <input class="regular-text" id="rkmail-<?php echo esc_attr($field); ?>" type="password" name="rkmail_settings[<?php echo esc_attr($field); ?>]" value="<?php echo esc_attr($data[$field] !== '' ? Settings::KEY_MASK : ''); ?>" autocomplete="new-password" onfocus="this.select()">
                            <p class="description"><?php echo $data[$field] !== '' ? 'Ein Schlüssel ist hinterlegt. Zum Ändern vollständig ersetzen; unverändert oder leer bleibt der bisherige Schlüssel erhalten.' : 'Noch kein Schlüssel hinterlegt.'; ?></p>
                            <label><input type="checkbox" name="rkmail_settings[clear_<?php echo esc_attr($field); ?>]" value="1"> Hinterlegten Schlüssel löschen</label>
                        </td></tr>
                    <?php endforeach; ?>
                    <tr><th scope="row"><label for="rkmail-adapter-name">Adaptername</label></th><td>
                        <input class="regular-text" id="rkmail-adapter-name" name="rkmail_settings[adapter_name]" value="<?php echo esc_attr($data['adapter_name']); ?>">
                        <p class="description">Bezeichnung für dieses Plugin. Der Adapter-Key bestimmt den tatsächlichen Adapter und dessen Absender auf der API.</p>
                    </td></tr>
                    <tr><th scope="row"><label for="rkmail-context">Allgemeiner KI-Kontext</label></th><td>
                        <textarea class="large-text" id="rkmail-context" name="rkmail_settings[filter_context]" rows="5" maxlength="1000"><?php echo esc_textarea($data['filter_context']); ?></textarea>
                        <p class="description">Optional, höchstens 1000 Zeichen. Wird als <code>filter_context</code> für jede Nachricht übergeben, unabhängig vom Formular.</p>
                        <p class="description">Beschreiben Sie das erwartete Szenario, zum Beispiel: „WordPress-Webseite eines Handwerksbetriebs. Kontaktanfragen, Terminanfragen und technische Systemnachrichten sind zu erwarten.“ Der Kontext schaltet die KI nicht ein und ersetzt keine serverseitigen Prüfregeln.</p>
                    </td></tr>
                    <tr><th scope="row">Entwicklungsumgebung</th><td>
                        <label><input type="checkbox" name="rkmail_settings[allow_http]" value="1" <?php checked($data['allow_http']); ?>> HTTP für eine lokale API erlauben</label>
                        <p class="description">Nur wirksam, wenn WordPress mit einer anderen Umgebung als <code>production</code> konfiguriert ist. Auf Produktivsystemen ist HTTPS erforderlich.</p>
                    </td></tr>
                </table>
                <?php submit_button('Einstellungen speichern'); ?>
            </form>
            <hr>
            <h2>Testmail</h2>
            <p>Verwendet die gespeicherten Einstellungen, auch wenn die globale Umleitung noch deaktiviert ist.
                Die Testmail wird regulär in der API verarbeitet und kann deshalb zunächst in der KI-Prüfung stehen.</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="rkmail_test">
                <?php wp_nonce_field('rkmail_test'); ?>
                <label for="rkmail-test-recipient">Empfänger</label>
                <input class="regular-text" id="rkmail-test-recipient" type="email" name="recipient" required value="<?php echo esc_attr(get_option('admin_email', '')); ?>">
                <?php submit_button('Testmail an die API übergeben', 'secondary'); ?>
            </form>
            <h2>Versandverhalten</h2>
            <p>Absenderadresse und Absendername kommen aus dem RKMail-Adapter. <code>Reply-To</code> wird übernommen.
                An-, Cc- und Bcc-Empfänger erhalten jeweils eine eigene Nachricht; andere Empfänger werden nicht offengelegt.</p>
            <p>KI-Kontext, Anhänge und Nachrichteninhalt werden direkt an Ihre EMailAPI übergeben.
                Dieses Plugin ruft keinen separaten KI-Dienst auf und speichert keine zusätzliche lokale Mailwarteschlange.</p>
        </div>
        <?php
    }

    public function testMail(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Keine Berechtigung.');
        }
        check_admin_referer('rkmail_test');
        $recipient = $_POST['recipient'] ?? '';
        $ok = is_string($recipient) && is_email(wp_unslash($recipient)) && $this->transport->send([
            'to' => wp_unslash($recipient), 'subject' => 'RKMail-Testmail aus WordPress',
            'message' => 'Diese Nachricht wurde vom WordPress-Plugin über den RKMail-Client an die EMailAPI übergeben.',
            'headers' => [], 'attachments' => [],
        ]);
        wp_safe_redirect(add_query_arg(['page' => 'rkmail', 'rkmail_test' => $ok ? 'accepted' : 'failed'], admin_url('options-general.php')));
        exit;
    }
}
