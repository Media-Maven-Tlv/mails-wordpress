<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

// No WordPress here: the few core symbols the plugin touches at load time are stubbed.
define('ABSPATH', __DIR__ . '/');

if (!class_exists('WP_Error')) {
    class WP_Error
    {
        public function __construct(public $code = '', public $message = '', public $data = '') {}

        public function get_error_message(): string
        {
            return (string) $this->message;
        }
    }
}

require_once dirname(__DIR__) . '/includes/class-log.php';
require_once dirname(__DIR__) . '/includes/class-settings.php';
require_once dirname(__DIR__) . '/includes/class-mailer.php';
require_once dirname(__DIR__) . '/includes/class-updater.php';
