<?php
/**
 * CaptchaLa WHMCS hooks — widget injection + server-side validation.
 *
 * Auto-loaded by WHMCS on every page load once the addon module is active.
 *
 * Flow (mandatory server-token / anti-replay contract, same as every other
 * CaptchaLa CMS plugin):
 *   1. On a protected client-area form page, ClientAreaFooterOutput issues a
 *      fresh server token (sct_) from the dashboard, scoped to the form's
 *      action, and renders the widget bound to it.
 *   2. The browser solves the challenge and the SDK writes a single-use pass
 *      token (pt_) into the form's hidden `captchala_token` field.
 *   3. On POST, this file validates that pt_ server-side before WHMCS
 *      processes the submission. A spoofed POST with no/invalid token is
 *      rejected.
 *
 * The client IP is deliberately NOT forwarded to validate(): under
 * Cloudflare / dual-stack the challenge-solve path and the form-submit path
 * can present different IP families for the same visitor, which would trip
 * binding_mismatch. Single-use pt_ + short TTL + action match already
 * guarantee anti-replay.
 *
 * @package captchala-whmcs
 */

declare(strict_types=1);

if (! defined('WHMCS')) {
    die('This file cannot be accessed directly.');
}

require_once __DIR__ . '/lib/autoload.php';

use WHMCS\Database\Capsule;
use Captchala\Client;
use Captchala\Cms\Action;
use Captchala\Cms\Widget;

/**
 * Read this module's saved settings from tbladdonmodules.
 *
 * @return array<string,string>
 */
function captchala_whmcs_settings(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = [];
    try {
        $rows = Capsule::table('tbladdonmodules')
            ->where('module', 'captchala')
            ->get(['setting', 'value']);
        foreach ($rows as $row) {
            $cache[$row->setting] = (string) $row->value;
        }
    } catch (\Throwable $e) {
        $cache = [];
    }
    return $cache;
}

/** Build a configured SDK client, or null if credentials are missing. */
function captchala_whmcs_client(): ?Client
{
    $s = captchala_whmcs_settings();
    $appKey    = $s['app_key'] ?? '';
    $appSecret = $s['app_secret'] ?? '';
    if ($appKey === '' || $appSecret === '') {
        return null;
    }
    return new Client($appKey, $appSecret, 8);
}

/**
 * Detect which protected form (if any) the current request maps to.
 *
 * @return array{loc:string,action:string}|null
 */
function captchala_whmcs_detect_page(): ?array
{
    $script = isset($_SERVER['SCRIPT_NAME']) ? (string) $_SERVER['SCRIPT_NAME'] : '';
    $page   = basename($script, '.php');
    $a      = isset($_GET['a']) ? (string) $_GET['a'] : '';

    // Routed pages (index.php?rp=/login, or /login with Friendly URLs, where
    // SCRIPT_NAME is the index.php front controller).
    $route = isset($_GET['rp']) ? (string) $_GET['rp'] : '';
    if ($route === '' && ($page === 'index' || $page === '')) {
        $route = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    }
    $route = '/' . trim(strtolower($route), '/');
    $routes = [
        '/login'          => ['loc' => 'login', 'action' => Action::LOGIN],
        '/password/reset' => ['loc' => 'reset', 'action' => Action::LOST_PASSWORD],
        '/register'       => ['loc' => 'register', 'action' => Action::REGISTER],
        '/contact'        => ['loc' => 'contact', 'action' => Action::CONTACT_FORM],
    ];
    foreach ($routes as $suffix => $match) {
        if (substr($route, -strlen($suffix)) === $suffix) {
            return $match;
        }
    }

    // Login posts to index.php in some WHMCS versions and dologin.php in
    // others — match both. index.php also carries password-reset; disambiguate
    // on the submitted fields.
    if ($page === 'dologin') {
        return ['loc' => 'login', 'action' => Action::LOGIN];
    }
    if ($page === 'index' || $page === '') {
        if (isset($_POST['username']) && isset($_POST['password'])) {
            return ['loc' => 'login', 'action' => Action::LOGIN];
        }
    }
    if ($page === 'login') {
        return ['loc' => 'login', 'action' => Action::LOGIN];
    }
    if ($page === 'register') {
        return ['loc' => 'register', 'action' => Action::REGISTER];
    }
    if ($page === 'pwreset') {
        return ['loc' => 'reset', 'action' => Action::LOST_PASSWORD];
    }
    if ($page === 'contact') {
        return ['loc' => 'contact', 'action' => Action::CONTACT_FORM];
    }
    if ($page === 'submitticket') {
        // submitticket.php is multi-step: step 1 picks a department, step 2
        // shows the form, the final POST (step=3) carries `subject`. Only the
        // final submit gets a widget, so only validate when `subject` is
        // present — otherwise intermediate steps would be blocked for lacking
        // a token. Matches the reference Turnstile hook's guard.
        if (isset($_POST['subject'])) {
            return ['loc' => 'ticket', 'action' => Action::GENERIC_FORM];
        }
        return null;
    }
    if ($page === 'cart' && $a === 'checkout') {
        return ['loc' => 'checkout', 'action' => Action::CHECKOUT];
    }
    return null;
}

/** Is a given location enabled in settings? */
function captchala_whmcs_loc_enabled(string $loc): bool
{
    $s = captchala_whmcs_settings();
    return ! empty($s['loc_' . $loc]);
}

/** Should this visitor be skipped (admin, or logged-in when configured)? */
function captchala_whmcs_should_skip(): bool
{
    if (isset($_SESSION['adminid'])) {
        return true;
    }
    $s = captchala_whmcs_settings();
    if (! empty($s['exclude_loggedin']) && ! empty($_SESSION['uid'])) {
        return true;
    }
    return false;
}

/* ---------------------------------------------------------------------------
 * 1. VALIDATION — intercept the POST before WHMCS processes the form.
 *
 * Runs at include time (this file is loaded on every request). We only act
 * on a protected form's POST; everything else falls through untouched.
 * ------------------------------------------------------------------------- */
if (! empty($_POST) && ! captchala_whmcs_should_skip()) {
    $page = captchala_whmcs_detect_page();
    if ($page !== null && captchala_whmcs_loc_enabled($page['loc'])) {
        $client = captchala_whmcs_client();
        if ($client !== null) {
            $settings = captchala_whmcs_settings();
            $errorMsg = ($settings['error_message'] ?? '') !== ''
                ? $settings['error_message']
                : 'CAPTCHA verification failed. Please try again.';

            $token = isset($_POST['captchala_token']) ? trim((string) $_POST['captchala_token']) : '';

            if ($token === '') {
                unset($_SESSION['uid']);
                die(htmlspecialchars($errorMsg, ENT_QUOTES));
            }

            // One validate per request; no client IP forwarded — see file header.
            $result = $client->validate($token, false, null);

            // Accept genuine passes (including offline_ tokens the backup
            // service confirmed) and tokens the service marks as issued under
            // quota degradation. isOffline() alone only says which service
            // was asked, not that the token is valid, so it is not accepted.
            $accept = $result->isValid() || $result->isDegraded();
            if ($accept && $result->isValid()) {
                // The token must have been solved for this form. The public
                // test keys answer with the action "test" for pt_test_ tokens.
                $solvedFor = (string) $result->getAction();
                $isTestToken = $solvedFor === 'test' && strncmp($token, 'pt_test_', 8) === 0;
                if ($solvedFor !== '' && $solvedFor !== $page['action'] && ! $isTestToken) {
                    $accept = false;
                }
            }
            if (! $accept) {
                unset($_SESSION['uid']);
                die(htmlspecialchars($errorMsg, ENT_QUOTES));
            }
        }
    }
}

/* ---------------------------------------------------------------------------
 * 2. INJECTION — render the widget into the footer of protected form pages.
 * ------------------------------------------------------------------------- */
add_hook('ClientAreaFooterOutput', 1, function ($vars) {
    if (captchala_whmcs_should_skip()) {
        return '';
    }

    // Page detection for GET render. The PRIMARY signal is WHMCS's own
    // `templatefile` var: it names the template being rendered (e.g.
    // 'login', 'clientregister', 'contact', 'supportticketsubmit-steptwo',
    // 'checkout') and is the same on WHMCS 8.x and 9.x regardless of theme
    // (six / twenty-one) and regardless of how the URL was routed. That last
    // point matters on 9.x with Friendly URLs, where every client-area page
    // is served by the index.php front controller, so SCRIPT_NAME is no
    // longer register.php / contact.php / cart.php. SCRIPT_NAME + pagetitle
    // are kept as fallbacks for non-standard themes/setups.
    $script   = isset($_SERVER['SCRIPT_NAME']) ? (string) $_SERVER['SCRIPT_NAME'] : '';
    $page     = basename($script, '.php');
    $a        = isset($_GET['a']) ? (string) $_GET['a'] : '';
    $title    = (string) ($vars['pagetitle'] ?? '');
    $lang     = is_array($vars['LANG'] ?? null) ? $vars['LANG'] : [];
    $tpl      = (string) ($vars['templatefile'] ?? '');

    $match = null;
    if (captchala_whmcs_loc_enabled('login')
        && ($tpl === 'login' || ($lang['login'] ?? null) === $title || $page === 'login')) {
        $match = ['loc' => 'login', 'action' => Action::LOGIN];
    } elseif (captchala_whmcs_loc_enabled('register')
        && ($tpl === 'clientregister' || $page === 'register')) {
        $match = ['loc' => 'register', 'action' => Action::REGISTER];
    } elseif (captchala_whmcs_loc_enabled('reset')
        && ($tpl === 'pwreset' || $tpl === 'password-reset-email-prompt'
            || ($lang['pwreset'] ?? null) === $title || $page === 'pwreset')) {
        $match = ['loc' => 'reset', 'action' => Action::LOST_PASSWORD];
    } elseif (captchala_whmcs_loc_enabled('contact')
        && ($tpl === 'contact' || $page === 'contact')) {
        $match = ['loc' => 'contact', 'action' => Action::CONTACT_FORM];
    } elseif (captchala_whmcs_loc_enabled('ticket')
        && ($tpl === 'supportticketsubmit-steptwo'
            || ($page === 'submitticket' && $tpl !== 'supportticketsubmit-stepone'))) {
        $match = ['loc' => 'ticket', 'action' => Action::GENERIC_FORM];
    } elseif (captchala_whmcs_loc_enabled('checkout')
        && ($tpl === 'checkout' || ($page === 'cart' && $a === 'checkout'))) {
        $match = ['loc' => 'checkout', 'action' => Action::CHECKOUT];
    }

    if ($match === null) {
        return '';
    }

    $client = captchala_whmcs_client();
    if ($client === null) {
        return '';
    }

    // MANDATORY: issue a server token (sct_) for this action. No IP binding
    // (dual-stack). Single use.
    $issued = $client->issueServerToken($match['action'], null, 900);
    if (! $issued->isOk() || ! $issued->getToken()) {
        return '';
    }

    $settings = captchala_whmcs_settings();
    $widget   = Widget::renderHtml(
        (string) ($settings['app_key'] ?? ''),
        (string) $issued->getToken(),
        $match['action'],
        [
            'product'      => (string) ($settings['product'] ?? 'popup'),
            'theme'        => (string) ($settings['theme'] ?? 'default'),
            'lang'         => (string) ($settings['lang'] ?? 'auto'),
            'hidden_input' => true,
        ]
    );

    // The widget renders in the footer; relocate it into the ACTIVE form,
    // just before that form's submit control, so the hidden captchala_token
    // field posts with the right form (and, in bind/popup modes, the SDK
    // binds the right button). The SDK boot polls for its async loader, so
    // this synchronous move always completes before the widget binds.
    //
    // IMPORTANT: a naive `document.querySelector('button[type=submit]')`
    // returns the FIRST match in DOM order, which on the stock six /
    // twenty-one themes is the header's domain/knowledgebase SEARCH submit
    // (it sits above the page form). That would drop the token into the
    // search form and leave the real form unprotected. So we (a) target the
    // known submit per page first, and (b) skip any candidate inside a
    // header/nav/search context.
    $locSelectors = [
        'login'    => ['#login'],
        'register' => ['#frmCheckout input[type=submit]', '#frmCheckout button[type=submit]'],
        'reset'    => ["form[action*='password-reset'] button[type=submit]", "form[action*='pwreset'] button[type=submit]"],
        'contact'  => ["form[action*='contact'] button[type=submit]", "form[action*='contact'] input[type=submit]"],
        'ticket'   => ['#openTicketSubmit'],
        'checkout' => ['#frmCheckout button[type=submit]', '#frmCheckout input[type=submit]'],
    ];
    $selsJson = json_encode(
        $locSelectors[$match['loc']] ?? [],
        JSON_UNESCAPED_SLASHES
    );

    $relocate = '<script>(function(){'
        . 'var host=document.getElementById("captchala-whmcs-host");'
        . 'if(!host){return;}'
        . 'var sels=' . $selsJson . ';'
        // A candidate is "bad" if it lives in a header/nav/search region or
        // looks like a domain/search/transfer control — never bind there.
        . 'function bad(el){'
        .   'if(!el){return true;}'
        .   "if(el.closest(\"header,nav,.navbar,.header,[role='search']\")){return true;}"
        .   'var tag=(el.id||"")+" "+(el.name||"");'
        .   'return /search|transfer|domain/i.test(tag);'
        . '}'
        . 'function pick(list){'
        .   'for(var j=0;j<list.length;j++){if(!bad(list[j])){return list[j];}}'
        .   'return null;'
        . '}'
        // 1) Try the page-specific selectors in priority order.
        . 'var btn=null;'
        . 'for(var i=0;i<sels.length;i++){btn=pick(document.querySelectorAll(sels[i]));if(btn){break;}}'
        // 2) Fallback for custom themes: first form submit that is not in a
        //    header/nav/search region.
        . 'if(!btn){btn=pick(document.querySelectorAll("form button[type=submit],form input[type=submit]"));}'
        . 'if(btn){var f=btn.form||btn.closest("form");if(f){host.style.display="";'
        . 'btn.parentNode.insertBefore(host,btn);}}'
        . '})();</script>';

    return '<div id="captchala-whmcs-host" style="display:none;margin:12px 0;">'
        . $widget
        . '</div>'
        . $relocate;
});
