<?php
/**
 * Minimal PSR-4 autoloader for the bundled CaptchaLa PHP SDK.
 *
 * WHMCS addon modules don't run `composer install`, so we ship the SDK
 * source under lib/captchala-php-src/ and register a tiny autoloader that
 * maps the `Captchala\` namespace onto it. Idempotent — safe to require
 * from both the addon module and the hook file.
 */

declare(strict_types=1);

if (! defined('WHMCS')) {
    die('This file cannot be accessed directly.');
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'Captchala\\';
    $len = strlen($prefix);
    if (strncmp($class, $prefix, $len) !== 0) {
        return;
    }
    $relative = substr($class, $len);
    $file = __DIR__ . '/captchala-php-src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
