<?php
/**
 * Plugin Name:       Maven Mails
 * Description:       Sends all WordPress email (wp_mail) through the Maven Mails API.
 * Version:           0.2.0
 * Requires PHP:      8.2
 * Requires at least: 6.0
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       maven-mails
 */

if (!defined('ABSPATH')) {
    exit;
}

$maven_mails_autoload = __DIR__ . '/vendor/autoload.php';
if (!is_readable($maven_mails_autoload)) {
    add_action('admin_notices', static function (): void {
        echo '<div class="notice notice-error"><p>Maven Mails: חסרה התיקייה vendor. יש להריץ <code>composer install --no-dev</code> בתיקיית התוסף.</p></div>';
    });

    return;
}
require_once $maven_mails_autoload;
require_once __DIR__ . '/includes/class-log.php';
require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-mailer.php';
require_once __DIR__ . '/includes/class-updater.php';

add_action('plugins_loaded', static function (): void {
    $settings = new Maven_Mails_Settings();
    $provider = static fn () => $settings->client();
    $log = new Maven_Mails_Log($provider);

    $settings->register();
    $log->register();
    (new Maven_Mails_Mailer($provider, $log, null, static fn () => $settings->get()['from'] ?: null))->register();
    (new Maven_Mails_Updater(__FILE__))->register();
});
