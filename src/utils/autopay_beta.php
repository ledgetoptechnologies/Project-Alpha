<?php

require_once __DIR__ . '/../services/StripeService.php';

/**
 * AutoPay is on wherever Stripe is set up; nothing needs configuring.
 *
 * - The saved Stripe secret key decides the mode: a live key charges for real,
 *   a test key runs in Stripe test mode. A live key runs only when APP_ENV is
 *   production (the default), so a restored copy on staging can never charge;
 *   a test key runs only outside production.
 * - The Stripe account ID is read from the key once and stored.
 * - The installation ID is generated once and stored in the database.
 *
 * Optional overrides: AUTOPAY_ENABLED=false turns AutoPay off; AUTOPAY_MODE,
 * AUTOPAY_INSTALLATION_ID and AUTOPAY_STRIPE_ACCOUNT_ID replace the derived values.
 */

/**
 * The config a caller last checked AutoPay with. Later checks without one (SQL
 * filters, Stripe calls) then use the same key even where $appConfig is not global.
 */
function pa_autopay_config(?array $config = null): array
{
    static $last = null;
    if ($config !== null && StripeService::secretKeyFromConfig($config)) $last = $config;
    return $config ?? $last ?? ($GLOBALS['appConfig'] ?? []);
}

function pa_autopay_secret_key(?array $config = null): string
{
    static $cache = [];
    $config = pa_autopay_config($config);
    $slot = hash('sha256', (string)($config['_stripe_secret_key'] ?? '') . '|' . (string)($config['stripe_secret_key_enc'] ?? ''));
    return $cache[$slot] ??= (string)StripeService::secretKeyFromConfig($config);
}

/** Only the explicit off switch; safe to check before any config is loaded. */
function pa_autopay_switched_off(): bool
{
    $flag = getenv('AUTOPAY_ENABLED');
    if ($flag === false || $flag === '') $flag = getenv('AUTOPAY_BETA_ENABLED');
    return !($flag === false || $flag === '' || filter_var($flag, FILTER_VALIDATE_BOOLEAN));
}

function pa_autopay_livemode(?array $config = null): bool
{
    $mode = strtolower(trim((string)getenv('AUTOPAY_MODE')));
    if ($mode === 'live' || $mode === 'test') return $mode === 'live';
    return (bool)preg_match('/^(sk|rk)_live_/', pa_autopay_secret_key($config));
}

/** For SQL: authorizations are stored with the mode they were made in. */
function pa_autopay_livemode_flag(): string
{
    return pa_autopay_livemode() ? '1' : '0';
}

function pa_autopay_mode_label(): string
{
    return pa_autopay_livemode() ? 'AutoPay' : 'AutoPay — test mode';
}

/** A live key runs only in production; a test key only outside it. */
function pa_autopay_environment_allowed(?array $config = null): bool
{
    $environment = strtolower(trim((string)(getenv('APP_ENV') ?: 'production')));
    if (pa_autopay_livemode($config)) return $environment === 'production';
    return in_array($environment, ['staging', 'development', 'dev', 'test', 'testing'], true);
}

function autopay_beta_enabled(?array $config = null): bool
{
    return !pa_autopay_switched_off() && pa_autopay_environment_allowed($config);
}

function pa_autopay_enabled(array $config): bool
{
    return autopay_beta_enabled($config) && pa_autopay_context_enabled($config);
}

/** Existing reservations may settle, and clients may revoke, after new collection is switched off. */
function pa_autopay_context_enabled(array $config): bool
{
    require_once __DIR__ . '/../services/StripeService.php';
    pa_autopay_config($config);
    return pa_autopay_environment_allowed($config) && StripeService::hasAutoPayKey($config)
        && pa_autopay_installation_id() !== '' && pa_autopay_account_id($config) !== '';
}

/** A stored value in app_config, created once when missing. */
function pa_autopay_stored(string $key, ?callable $create = null): string
{
    $pdo = $GLOBALS['pdo'] ?? null;
    if (!$pdo instanceof PDO) return '';
    try {
        $read = $pdo->prepare('SELECT config_value FROM app_config WHERE organization_id=0 AND config_key=?');
        $read->execute([$key]);
        $value = $read->fetchColumn();
        if ($value === false && $create) {
            $new = $create();
            if ($new === '') return '';
            // INSERT IGNORE keeps the first value if two requests race.
            $pdo->prepare('INSERT IGNORE INTO app_config (organization_id,config_key,config_value) VALUES (0,?,?)')->execute([$key, $new]);
            $read->execute([$key]);
            $value = $read->fetchColumn();
        }
        return $value === false ? '' : (string)$value;
    } catch (Throwable $error) {
        return '';
    }
}

function pa_autopay_installation_id(): string
{
    static $stored = '';
    $id = (string)getenv('AUTOPAY_INSTALLATION_ID');
    if ($id === '') $id = $stored !== '' ? $stored : ($stored = pa_autopay_stored('autopay_installation_id', fn() => 'pa-' . bin2hex(random_bytes(12))));
    return preg_match('/^[a-zA-Z0-9_-]{8,64}$/D', $id) ? $id : '';
}

/** The Stripe account the saved key belongs to, looked up once per key. */
function pa_autopay_account_id(?array $config = null): string
{
    $id = (string)getenv('AUTOPAY_STRIPE_ACCOUNT_ID');
    if ($id === '') {
        static $cache = [];
        $key = pa_autopay_secret_key($config);
        if ($key === '') return '';
        $slot = 'autopay_stripe_account_' . substr(hash('sha256', $key), 0, 16);
        if (!isset($cache[$slot])) {
            $stored = pa_autopay_stored($slot);
            // A failed lookup is retried after 10 minutes, not on every page view.
            if ($stored === '' || (str_starts_with($stored, 'retry:') && (int)substr($stored, 6) < time())) {
                try {
                    $stored = StripeService::accountForKey($key);
                } catch (Throwable $error) {
                    error_log('[autopay] Stripe account lookup failed.');
                    $stored = '';
                }
                if (!preg_match('/^acct_[a-zA-Z0-9]+$/D', $stored)) $stored = 'retry:' . (time() + 600);
                $pdo = $GLOBALS['pdo'] ?? null;
                if ($pdo instanceof PDO) {
                    try {
                        $pdo->prepare('INSERT INTO app_config (organization_id,config_key,config_value) VALUES (0,?,?) ON DUPLICATE KEY UPDATE config_value=IF(LEFT(config_value,5)=?,config_value,VALUES(config_value))')->execute([$slot, $stored, 'acct_']);
                    } catch (Throwable $error) {
                    }
                }
            }
            $cache[$slot] = $stored;
        }
        $id = $cache[$slot];
    }
    return preg_match('/^acct_[a-zA-Z0-9]+$/D', $id) ? $id : '';
}

/**
 * @throws RuntimeException When AutoPay is turned off for this installation.
 */
function require_autopay_beta(): void
{
    if (!autopay_beta_enabled()) {
        throw new RuntimeException('AutoPay is not enabled for this installation.');
    }
}
