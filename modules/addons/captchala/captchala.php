<?php
/**
 * CaptchaLa — WHMCS addon module.
 *
 * Privacy-first CAPTCHA + anti-spam for the WHMCS client area: login,
 * registration, password reset, contact form, ticket submission and
 * cart checkout.
 *
 * Configuration lives in the WHMCS admin UI (Setup → Addon Modules →
 * CaptchaLa → Configure); the companion hooks.php reads these settings,
 * issues a server-side sct_ token per page render, injects the widget,
 * and validates the returned pt_ token on submit.
 *
 * @package    captchala-whmcs
 * @author     CaptchaLa <supply@captcha.la>
 * @link       https://captcha.la/integrations/whmcs
 * @license    MIT
 */

declare(strict_types=1);

if (! defined('WHMCS')) {
    die('This file cannot be accessed directly.');
}

/**
 * Module meta + admin settings fields.
 *
 * @return array<string,mixed>
 */
function captchala_config(): array
{
    return [
        'name'        => 'CaptchaLa',
        'description' => 'Privacy-first CAPTCHA + anti-spam for the WHMCS client area. '
                       . 'Server-issued, single-use tokens — no third-party trackers.',
        'author'      => 'CaptchaLa',
        'language'    => 'english',
        'version'     => '1.1.0',
        'fields'      => [
            'app_key' => [
                'FriendlyName' => 'App Key',
                'Type'         => 'text',
                'Size'         => '40',
                'Description'  => 'From your CaptchaLa dashboard (Application → Keys).',
            ],
            'app_secret' => [
                'FriendlyName' => 'App Secret',
                'Type'         => 'password',
                'Size'         => '40',
                'Description'  => 'Kept server-side only; used to issue and validate tokens.',
            ],
            'product' => [
                'FriendlyName' => 'Widget mode',
                'Type'         => 'dropdown',
                'Options'      => 'popup,float,embed,bind',
                'Default'      => 'popup',
                'Description'  => 'popup = trigger bar → fullscreen challenge (recommended). '
                                . 'float = inline panel. embed = inline checkbox. '
                                . 'bind = invisible, intercepts the submit button.',
            ],
            'theme' => [
                'FriendlyName' => 'Theme',
                'Type'         => 'dropdown',
                'Options'      => 'default,dark,slate,emerald,amber,rose',
                'Default'      => 'default',
                'Description'  => 'Widget colour preset.',
            ],
            'lang' => [
                'FriendlyName' => 'Language',
                'Type'         => 'text',
                'Size'         => '8',
                'Default'      => 'auto',
                'Description'  => 'BCP-47 code (e.g. en, zh, de) or "auto" to follow the browser.',
            ],
            'loc_login' => [
                'FriendlyName' => 'Protect login',
                'Type'         => 'yesno',
                'Default'      => 'on',
            ],
            'loc_register' => [
                'FriendlyName' => 'Protect registration',
                'Type'         => 'yesno',
                'Default'      => 'on',
            ],
            'loc_reset' => [
                'FriendlyName' => 'Protect password reset',
                'Type'         => 'yesno',
                'Default'      => 'on',
            ],
            'loc_contact' => [
                'FriendlyName' => 'Protect contact form',
                'Type'         => 'yesno',
                'Default'      => '',
            ],
            'loc_ticket' => [
                'FriendlyName' => 'Protect ticket submission',
                'Type'         => 'yesno',
                'Default'      => '',
            ],
            'loc_checkout' => [
                'FriendlyName' => 'Protect cart checkout',
                'Type'         => 'yesno',
                'Default'      => '',
            ],
            'exclude_loggedin' => [
                'FriendlyName' => 'Skip for logged-in users',
                'Type'         => 'yesno',
                'Default'      => 'on',
                'Description'  => 'Don\'t challenge visitors who already have a client session.',
            ],
            'error_message' => [
                'FriendlyName' => 'Failure message',
                'Type'         => 'text',
                'Size'         => '60',
                'Default'      => 'CAPTCHA verification failed. Please try again.',
            ],
        ],
    ];
}

/**
 * Activation hook — nothing to provision; settings live in tbladdonmodules.
 *
 * @return array{status:string,description:string}
 */
function captchala_activate(): array
{
    return [
        'status'      => 'success',
        'description' => 'CaptchaLa is active. Configure your App Key / App Secret and the '
                       . 'forms to protect above, then save.',
    ];
}

/**
 * Deactivation hook.
 *
 * @return array{status:string,description:string}
 */
function captchala_deactivate(): array
{
    return [
        'status'      => 'success',
        'description' => 'CaptchaLa deactivated. Client-area forms are no longer challenged.',
    ];
}

/**
 * Admin area status page — connection test + setup summary.
 *
 * @param array<string,mixed> $vars Module settings + WHMCS context.
 */
function captchala_output(array $vars): void
{
    require_once __DIR__ . '/lib/autoload.php';

    $appKey    = (string) ($vars['app_key'] ?? '');
    $appSecret = (string) ($vars['app_secret'] ?? '');

    echo '<h2>CaptchaLa</h2>';

    if ($appKey === '' || $appSecret === '') {
        echo '<div class="errorbox">Enter your <strong>App Key</strong> and '
            . '<strong>App Secret</strong> in the Configure tab, then save.</div>';
        return;
    }

    // Live connection test: issue a throwaway server token. If the dashboard
    // accepts our credentials we get an sct_ back.
    $client = new \Captchala\Client($appKey, $appSecret, 8);
    $result = $client->issueServerToken(\Captchala\Cms\Action::LOGIN, null, 60, 1, null);

    if ($result->isOk()) {
        echo '<div class="successbox">Connected. Credentials verified against the '
            . 'CaptchaLa dashboard.</div>';
    } else {
        echo '<div class="errorbox">Connection failed: '
            . htmlspecialchars((string) ($result->getError() ?: 'unknown_error'), ENT_QUOTES)
            . '. Double-check your App Key / App Secret.</div>';
    }

    $enabled = [];
    foreach ([
        'loc_login'    => 'Login',
        'loc_register' => 'Registration',
        'loc_reset'    => 'Password reset',
        'loc_contact'  => 'Contact form',
        'loc_ticket'   => 'Ticket submission',
        'loc_checkout' => 'Cart checkout',
    ] as $key => $label) {
        if (! empty($vars[$key])) {
            $enabled[] = $label;
        }
    }

    echo '<p><strong>Protected forms:</strong> '
        . ($enabled ? htmlspecialchars(implode(', ', $enabled), ENT_QUOTES) : '<em>none selected yet</em>')
        . '</p>';
    echo '<p><strong>Widget mode:</strong> '
        . htmlspecialchars((string) ($vars['product'] ?? 'popup'), ENT_QUOTES) . '</p>';
    echo '<p>Need keys or docs? Visit '
        . '<a href="https://captcha.la/integrations/whmcs" target="_blank" rel="noopener">'
        . 'captcha.la/integrations/whmcs</a>.</p>';
}
