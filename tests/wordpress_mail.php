<?php
declare(strict_types=1);

use RKMail\WordPress\Admin;
use RKMail\WordPress\MailTransport;
use RKMail\WordPress\Message;
use RKMail\WordPress\Settings;

// An isolated hook harness: no WordPress installation, persistent DB, SMTP or live API.
define('ABSPATH', __DIR__ . '/fixtures/wordpress/');
$GLOBALS['wp_options'] = [];
$GLOBALS['wp_hooks'] = [];
$GLOBALS['wp_actions'] = [];
$GLOBALS['wp_errors'] = [];
$GLOBALS['wp_admin'] = true;
$GLOBALS['wp_environment'] = 'development';
function add_action($name, $callback, $priority = 10, $accepted = 1) { $GLOBALS['wp_hooks'][$name][$priority][] = [$callback,$accepted]; }
function add_filter($name, $callback, $priority = 10, $accepted = 1) { add_action($name,$callback,$priority,$accepted); }
function apply_filters($name, $value, ...$args) {
    $hooks = $GLOBALS['wp_hooks'][$name] ?? []; ksort($hooks);
    foreach ($hooks as $callbacks) foreach ($callbacks as [$callback,$accepted]) $value = $callback(...array_slice([$value,...$args],0,$accepted));
    return $value;
}
function do_action($name, ...$args) {
    $GLOBALS['wp_actions'][$name][] = $args;
    $hooks = $GLOBALS['wp_hooks'][$name] ?? []; ksort($hooks);
    foreach ($hooks as $callbacks) foreach ($callbacks as [$callback,$accepted]) $callback(...array_slice($args,0,$accepted));
}
function get_option($name, $default = false) { return $GLOBALS['wp_options'][$name] ?? $default; }
function add_option($name, $value, $deprecated = '', $autoload = null) { $GLOBALS['wp_options'][$name] = $value; $GLOBALS['autoload'] = $autoload; }
function register_activation_hook($file, $callback) { $GLOBALS['activation'] = $callback; }
function is_admin() { return true; }
function current_user_can($capability) { return $GLOBALS['wp_admin'] && $capability === 'manage_options'; }
function wp_get_environment_type() { return $GLOBALS['wp_environment']; }
function get_bloginfo($name) { return $name === 'charset' ? 'UTF-8' : 'Fixture'; }
function sanitize_text_field($value) { return trim(strip_tags($value)); }
function add_settings_error($option, $code, $message) { $GLOBALS['wp_errors'][] = $message; }
function add_options_page(...$args) { $GLOBALS['admin_page'] = $args; }
function register_setting(...$args) { $GLOBALS['registered_setting'] = $args; }
function settings_errors(...$args) {}
function settings_fields($group) { echo '<input name="_wpnonce" value="fixture-nonce">'; }
function checked($value) { if ($value) echo 'checked'; }
function esc_attr($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function esc_html($value) { return esc_attr($value); }
function esc_textarea($value) { return esc_attr($value); }
function esc_url($value) { return esc_attr($value); }
function submit_button($title, ...$args) { echo '<button>' . esc_html($title) . '</button>'; }
function wp_nonce_field($name) { echo '<input name="_wpnonce" value="testmail-nonce">'; }
function admin_url($path) { return 'https://wordpress.example.org/wp-admin/' . $path; }
function wp_die($message) { throw new RuntimeException($message); }
class WP_Error {
    public function __construct(public string $code, public string $message, public array $data = []) {}
}
require dirname(__DIR__) . '/integrations/wordpress/rkmail/rkmail.php';
$GLOBALS['activation']();
do_action('plugins_loaded');
do_action('admin_menu');
do_action('admin_init');
$checks = 0;
function check(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}
function rejects(callable $callback, string $message): void {
    try { $callback(); } catch (InvalidArgumentException $error) { check(true,$message); return; }
    throw new RuntimeException($message);
}
check($GLOBALS['autoload'] === false, 'Settings option is not autoloaded on every WordPress request');
check($GLOBALS['admin_page'][2] === 'manage_options', 'Settings page requires the manage_options capability');
check($GLOBALS['registered_setting'][2]['show_in_rest'] === false, 'Settings option is not exposed via REST');
check(isset($GLOBALS['wp_hooks']['admin_post_rkmail_test']), 'Test mail POST handler is registered');
check(apply_filters('pre_wp_mail',null,[]) === null, 'Unconfigured redirect leaves wp_mail unchanged');
$settings = new Settings();
$config = array_replace(Settings::defaults(), ['enabled' => true, 'api_url' => 'https://fixture.example.org/email-api', 'auth_key' => 'fixture-auth',
    'adapter_key' => 'fixture-adapter', 'adapter_name' => 'Global adapter', 'filter_context' => 'General website context', 'allow_http' => false]);
$GLOBALS['wp_options'][Settings::OPTION] = $settings->sanitize($config);
check($settings->get() === $config, 'Complete configuration is stored');
$cleared = $config; $cleared['auth_key'] = ''; $cleared['adapter_key'] = '';
check($settings->sanitize($cleared)['auth_key'] === 'fixture-auth' && $settings->sanitize($cleared)['adapter_key'] === 'fixture-adapter', 'Empty keys keep the stored values');
$masked = array_replace($config,['auth_key'=>Settings::KEY_MASK,'adapter_key'=>Settings::KEY_MASK]);
check($settings->sanitize($masked) === $config, 'Unchanged key masks do not overwrite stored keys');
foreach (['auth_key','adapter_key'] as $field) {
    $replacement = $masked; $replacement[$field] = 'fixture-replacement';
    $expected = $config; $expected[$field] = 'fixture-replacement';
    check($settings->sanitize($replacement) === $expected, 'A new key replaces only the edited field');
    $replacement = $masked; $replacement['enabled'] = false; $replacement['clear_'.$field] = true;
    check($settings->sanitize($replacement)[$field] === '', 'Explicit clearing takes precedence over the key mask');
}
$GLOBALS['wp_options'][Settings::OPTION] = Settings::defaults();
check($settings->sanitize(['auth_key'=>Settings::KEY_MASK,'adapter_key'=>Settings::KEY_MASK])['auth_key'] === ''
    && $settings->sanitize(['auth_key'=>Settings::KEY_MASK,'adapter_key'=>Settings::KEY_MASK])['adapter_key'] === '', 'A mask without a stored key is not saved as a real key');
$GLOBALS['wp_options'][Settings::OPTION] = $config;
$cleared['enabled'] = false; $cleared['clear_auth_key'] = true;
check($settings->sanitize($cleared)['auth_key'] === '', 'Keys can be cleared explicitly');
$bad = $config; $bad['filter_context'] = str_repeat('ä',1001);
check($settings->sanitize($bad) === $config && $GLOBALS['wp_errors'] !== [], 'Overlong Unicode context is rejected atomically');
$good = $config; $good['filter_context'] = str_repeat('ä',1000);
check($settings->sanitize($good)['filter_context'] === $good['filter_context'], '1000 Unicode characters are accepted');
$bad['filter_context'] = "A\x00B";
check($settings->sanitize($bad) === $config, 'Control characters in the context are rejected');
$GLOBALS['wp_admin'] = false;
check($settings->sanitize($good) === $config, 'Unauthorized users cannot change settings');
$GLOBALS['wp_admin'] = true;
foreach (['ftp://fixture.example.org', 'https://user:secret@fixture.example.org', 'https://fixture.example.org/#fragment'] as $url) {
    $bad = $config; $bad['api_url'] = $url;
    check($settings->sanitize($bad) === $config, 'Invalid API URLs are rejected');
}
$http = $config; $http['api_url'] = 'http://127.0.0.1:9911'; $http['allow_http'] = true;
check($settings->sanitize($http)['api_url'] === $http['api_url'], 'HTTP is allowed explicitly in development');
$GLOBALS['wp_environment'] = 'production';
check($settings->sanitize($http) === $config, 'Production sites do not allow HTTP transport');
$GLOBALS['wp_environment'] = 'development';

$attributes = ['to' => ['"Doe, Jane" <JANE@example.org>', 'second@example.org'],
    'subject' => 'Request with umlauts: Grüße', 'message' => "A < B\nSecond line",
    'headers' => ["Cc: Copy <copy@example.org>, jane@example.org", 'Bcc: hidden@example.org', 'Reply-To: Visitor <reply@example.org>'], 'attachments' => []];
$message = Message::normalize($attributes);
check(count($message['recipients']) === 4 && $message['recipients']['jane@example.org'] === 'Doe, Jane', 'To, Cc and Bcc addresses are deduplicated with names');
check($message['reply_to'] === ['reply@example.org' => 'Visitor'], 'Reply-To stays separate from recipients');
check(str_contains($message['content'], 'A &lt; B') && str_contains($message['content'], "\nSecond line"), 'Plain text is wrapped without HTML execution and keeps line breaks');
$html = $attributes; $html['headers'] = "Content-Type: text/html; charset=UTF-8\r\nReply-To: reply@example.org"; $html['message'] = '<h1>Hello</h1>';
check(Message::normalize($html)['content'] === '<h1>Hello</h1>', 'HTML content is preserved');
$GLOBALS['wp_hooks']['wp_mail_content_type'][10] = [[static fn($type) => 'text/html', 1]];
check(Message::normalize($attributes)['content'] === $attributes['message'], 'WordPress content type filter stays effective');
unset($GLOBALS['wp_hooks']['wp_mail_content_type']);
$legacy = $attributes; $legacy['headers'] = ['Content-Type: text/plain; charset=ISO-8859-1']; $legacy['subject'] = "Gr\xfc\xdfe"; $legacy['message'] = "Gr\xfc\xdfe";
check(Message::normalize($legacy)['subject'] === 'Grüße', 'Other charsets are converted to UTF-8');
foreach ([['to' => ['invalid']], ['headers' => ["Reply-To: a@example.org\r\nBcc: hidden@example.org"]],
    ['headers' => ['Content-Type: multipart/alternative']], ['headers' => ['In-Reply-To: <x@example.org>']],
    ['headers' => ['References: <x@example.org>']], ['embeds' => ['logo.png']], ['subject' => "Injection\r\nHeader"],
    ['message' => "\xff"], ['attachments' => new stdClass()]] as $invalid) {
    rejects(static fn() => Message::normalize(array_replace($attributes,$invalid)), 'Unsupported or invalid mail data is rejected');
}
$spy = new class {
    public array $calls = [];
    public array $response = [];
    public bool $throw = false;
    public function createAttachments(array $paths): array { return (new Reikem\RKMail_Client\EmailAPIClient('https://fixture.example.org','fixture','fixture'))->createAttachments($paths); }
    public function sendMailList($to,$subject,$content,$attachments,$delay,$context,$replyTo): array {
        $this->calls[] = compact('to','subject','content','attachments','delay','context','replyTo');
        if ($this->throw) throw new RuntimeException('DO_NOT_EXPOSE_SECRET_OR_BODY');
        return $this->response;
    }
};
$factorySettings = null;
$transport = new MailTransport($settings, static function ($data) use ($spy,&$factorySettings) { $factorySettings = $data; return $spy; });
$okRows = [];
for ($i=1; $i<=4; $i++) $okRows[] = ['queueId' => $i, 'status' => $i === 1 ? 'filtering' : 'queued'];
$spy->response = ['httpCode' => 200,'status' => 200,'data' => ['success' => true,'statuses' => $okRows,'queueIds' => [1,2,3,4]]];
check($transport->intercept(true,$attributes) === true && $transport->intercept(false,$attributes) === false && $spy->calls === [], 'Transports that already decided are not executed twice');
check($transport->intercept(null,$attributes) === true && count($spy->calls) === 1, 'Active redirect sends through the client');
check($factorySettings['adapter_key'] === 'fixture-adapter' && $factorySettings['auth_key'] === 'fixture-auth', 'Global adapter and auth key are passed to the client');
$call = $spy->calls[0];
check($call['context'] === $config['filter_context'] && $call['replyTo'] === $message['reply_to'], 'Global context and Reply-To are passed to the client');
check(count($GLOBALS['wp_actions']['wp_mail_succeeded'] ?? []) === 1, 'Acceptance fires the WordPress success event');
$GLOBALS['wp_options'][Settings::OPTION]['enabled'] = false;
check($transport->intercept(null,$attributes) === null && count($spy->calls) === 1, 'Disabling returns control to WordPress');
$GLOBALS['wp_options'][Settings::OPTION]['enabled'] = true;
foreach (['review','rejected','failed','preparing'] as $status) {
    $spy->response['data']['statuses'][0]['status'] = $status;
    check($transport->send($attributes) === false, 'Partial acceptance or a non-sendable status is not a full success');
}
$spy->response['data']['statuses'] = array_fill(0,4,['queueId'=>1,'status'=>'queued']);
check($transport->send($attributes) === false, 'Duplicate queue IDs are not a complete acceptance');
$spy->response['data']['statuses'] = [];
check($transport->send($attributes) === false, 'An incomplete API response is not a success');
$spy->throw = true;
check($transport->intercept(null,$attributes) === false, 'A timeout does not trigger a fallback send');
$error = end($GLOBALS['wp_actions']['wp_mail_failed'])[0];
check($error instanceof WP_Error && !str_contains($error->message,'DO_NOT_EXPOSE'), 'Transport diagnostics do not expose foreign exception messages');
$spy->throw = false;
$spy->response['data']['statuses'] = $okRows;
$failedBefore = count($GLOBALS['wp_actions']['wp_mail_failed'] ?? []);
foreach (['rkmail_wp_result','wp_mail_succeeded'] as $event) {
    $GLOBALS['wp_hooks'][$event][10] = [[static function () { throw new LogicException('Fixture notification listener failed'); },1]];
    try { $transport->send($attributes); throw new RuntimeException('Listener exception was swallowed'); }
    catch (LogicException $expected) { check(count($GLOBALS['wp_actions']['wp_mail_failed'] ?? []) === $failedBefore, 'Notification hook errors do not cause a false send failure'); }
    unset($GLOBALS['wp_hooks'][$event]);
}
ob_start(); (new Admin($settings,$transport))->render(); $adminHtml = ob_get_clean();
check(!str_contains($adminHtml,'fixture-auth') && !str_contains($adminHtml,'fixture-adapter'), 'Keys are not printed in the settings form');
check(str_contains($adminHtml,'fixture-nonce') && str_contains($adminHtml,'testmail-nonce'), 'Settings and test mail forms include nonce fields');
$form = new DOMDocument();
$form->loadHTML('<?xml encoding="UTF-8">'.$adminHtml);
foreach (['auth_key','adapter_key'] as $field) {
    $input = $form->getElementById('rkmail-'.$field);
    check($input !== null && $input->getAttribute('type') === 'password' && $input->getAttribute('value') === Settings::KEY_MASK, 'Stored keys are shown as a fixed mask');
    $GLOBALS['wp_options'][Settings::OPTION][$field] = '';
    ob_start(); (new Admin($settings,$transport))->render(); $emptyHtml = ob_get_clean();
    $emptyForm = new DOMDocument(); $emptyForm->loadHTML('<?xml encoding="UTF-8">'.$emptyHtml);
    check($emptyForm->getElementById('rkmail-'.$field)->getAttribute('value') === '', 'A missing key is shown as empty');
    $other = $field === 'auth_key' ? 'adapter_key' : 'auth_key';
    check($emptyForm->getElementById('rkmail-'.$other)->getAttribute('value') === Settings::KEY_MASK, 'Masks are shown independently per key field');
    $GLOBALS['wp_options'][Settings::OPTION] = $config;
}

// Real bundled RKMail client and multipart HTTP, against a disposable loopback fixture only.
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if (!$socket) throw new RuntimeException('Cannot allocate a local test port.');
$address = stream_socket_get_name($socket,false); fclose($socket);
$log = tmpfile();
$process = proc_open([PHP_BINARY,'-S',$address,__DIR__.'/fixtures/wordpress_api.php'], [0=>['pipe','r'],1=>$log,2=>$log], $pipes, dirname(__DIR__));
$attachment = tempnam(sys_get_temp_dir(),'rkmail-wp-');
file_put_contents($attachment,'Synthetic WordPress attachment');
try {
    if (!is_resource($process)) throw new RuntimeException('HTTP test server did not start.');
    $ready = false;
    for ($attempt=0; $attempt<60; $attempt++) {
        $probe = @stream_socket_client('tcp://'.$address,$errno,$error,0.05);
        if ($probe) { fclose($probe); $ready=true; break; }
        usleep(50000);
    }
    if (!$ready) throw new RuntimeException('HTTP test server is not ready.');
    $GLOBALS['wp_options'][Settings::OPTION] = array_replace($config,['api_url'=>'http://'.$address.'/email-api','allow_http'=>true]);
    $wire = $attributes; $wire['attachments'] = ['Custom name.txt' => $attachment];
    check(apply_filters('pre_wp_mail',null,$wire) === true, 'Real pre_wp_mail hook uses the bundled client over HTTP');
    $result = end($GLOBALS['wp_actions']['rkmail_wp_result']);
    $received = $result[1]['statuses'][0]['fixture'];
    check($received['filter_context'] === $config['filter_context'], 'Real HTTP request contains filter_context');
    check($received['reply_to'] === $message['reply_to'], 'Real HTTP request contains reply_to');
    check(array_keys($received['recipients']) === array_keys($message['recipients']), 'All unique recipients reach the API request');
    check($received['content'] === $message['content'] && $received['attachments'] === ['Custom name.txt'], 'Content and named file upload reach the API');
    $GLOBALS['wp_options'][Settings::OPTION]['api_url'] = 'http://'.$address.'/rejected';
    check(apply_filters('pre_wp_mail',null,$wire) === false, 'HTTP 200 partial acceptance is not reported as full success');
} finally {
    if (is_resource($process)) { proc_terminate($process); foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe); proc_close($process); }
    fclose($log); unlink($attachment);
}
$plugin = dirname(__DIR__) . '/integrations/wordpress/rkmail';
$manifest = json_decode(file_get_contents($plugin.'/client/manifest.json'),true,512,JSON_THROW_ON_ERROR);
check($manifest['package'] === 'reikem/mail-client', 'Manifest names the bundled package');
foreach ($manifest['sha256'] as $file => $sha) check(hash_file('sha256',$plugin.'/client/'.$file) === $sha, 'Client checksums match the bundled sources');
$versionHeader = '/^([ \t\/*#@]*Version:[ \t]*)(\S+)(?=[ \t]*\r?$)/m';
$archives = glob(dirname($plugin) . '/dist/rkmail-wordpress-*.zip') ?: [];
check(count($archives) <= 1, 'The build keeps exactly one installation package');
foreach ($archives as $archivePath) {
    check(preg_match('/rkmail-wordpress-(\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?)\.zip$/D', $archivePath, $match) === 1, 'Installation package name contains a semantic version');
    $version = $match[1];
    $archive = new ZipArchive();
    check($archive->open($archivePath) === true, 'Installation package opens as ZIP');
    for ($index=0; $index<$archive->numFiles; $index++) {
        $name = $archive->getNameIndex($index);
        $sourcePath = is_string($name) ? $plugin.'/'.substr($name,7) : '';
        check(is_string($name) && str_starts_with($name,'rkmail/') && !str_contains($name,'..') && is_file($sourcePath),
            'ZIP entries live under rkmail/ and have a plugin source file');
        $expected = (string)file_get_contents($sourcePath);
        if ($name === 'rkmail/rkmail.php') {
            $expected = (string)preg_replace($versionHeader, '${1}'.$version, $expected, 1);
        }
        check(hash('sha256',(string)$archive->getFromIndex($index)) === hash('sha256',$expected),
            'ZIP files match the verified plugin sources');
    }
    $packagedMain = (string)$archive->getFromName('rkmail/rkmail.php');
    check(str_contains($packagedMain,'Plugin Name: RKMail'), 'Plugin main file is at the WordPress-compatible location');
    check(preg_match($versionHeader,$packagedMain,$header) === 1 && $header[2] === $version, 'Packaged plugin header carries the package version');
    $archive->close();
}
echo $checks, " WordPress mail checks passed. No real mail was sent.\n";
