<?php
/**
 * Plugin Name: RKMail für WordPress
 * Description: Leitet den WordPress-Mailversand über einen festen RKMail-Adapter und den RKMail-PHP-Client um.
 * Version: 1.0.0
 * Requires at least: 5.7
 * Requires PHP: 8.0
 * Author: Reikem IT Systemhaus GmbH
 * Author URI: https://reikem.de
 * Plugin URI: https://github.com/rkstraessler/ReikemMailClient_PHP
 * License: MIT
 * License URI: https://opensource.org/license/mit
 * Text Domain: rkmail
 */

namespace RKMail\WordPress;

if (!defined('ABSPATH')) {
    exit;
}

spl_autoload_register(static function (string $class): void {
    $roots = [__NAMESPACE__ . '\\' => __DIR__ . '/src/', 'Reikem\\RKMail_Client\\' => __DIR__ . '/client/src/'];
    foreach ($roots as $prefix => $root) {
        if (str_starts_with($class, $prefix)) {
            $path = $root . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($path)) {
                require_once $path;
            }
        }
    }
});

register_activation_hook(__FILE__, static function (): void {
    add_option(Settings::OPTION, Settings::defaults(), '', false);
});

add_action('plugins_loaded', static function (): void {
    $settings = new Settings();
    $transport = new MailTransport($settings);
    add_filter('pre_wp_mail', [$transport, 'intercept'], PHP_INT_MAX, 2);
    if (is_admin()) {
        (new Admin($settings, $transport))->register();
    }
});
