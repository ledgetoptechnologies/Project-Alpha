<?php

/**
 * AutoPay is off unless an installation turns it on (AUTOPAY_ENABLED=true).
 *
 * Test mode (the default) runs only outside production, with a Stripe test key.
 * Live mode needs AUTOPAY_MODE=live and a live Stripe key. Both modes are bound
 * to one AUTOPAY_INSTALLATION_ID and one AUTOPAY_STRIPE_ACCOUNT_ID, and only see
 * authorizations made in the same mode.
 */
function pa_autopay_livemode(): bool
{
    return strtolower(trim((string)getenv('AUTOPAY_MODE'))) === 'live';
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

/** Live mode may run in production; test mode never does. */
function pa_autopay_environment_allowed(): bool
{
    $environment = strtolower(trim((string)(getenv('APP_ENV') ?: 'production')));
    // Live charges only from production, so a restored copy elsewhere can never charge.
    if (pa_autopay_livemode()) return $environment === 'production';
    return in_array($environment, ['staging', 'development', 'dev', 'test', 'testing'], true);
}

function autopay_beta_enabled(): bool
{
    // AUTOPAY_BETA_ENABLED is the older name of the same switch.
    $flag = getenv('AUTOPAY_ENABLED');
    if ($flag === false || $flag === '') $flag = getenv('AUTOPAY_BETA_ENABLED');
    return filter_var($flag ?: 'false', FILTER_VALIDATE_BOOLEAN) && pa_autopay_environment_allowed();
}

function pa_autopay_enabled(array $config): bool
{
    return autopay_beta_enabled() && pa_autopay_context_enabled($config);
}

/** Existing reservations may settle, and clients may revoke, after new collection is switched off. */
function pa_autopay_context_enabled(array $config): bool
{
    require_once __DIR__ . '/../services/StripeService.php';
    return pa_autopay_environment_allowed() && StripeService::hasAutoPayKey($config)
        && preg_match('/^[a-zA-Z0-9_-]{8,64}$/D', (string)getenv('AUTOPAY_INSTALLATION_ID'))
        && preg_match('/^acct_[a-zA-Z0-9]+$/D', (string)getenv('AUTOPAY_STRIPE_ACCOUNT_ID'));
}

/**
 * @throws RuntimeException When AutoPay is not turned on for this installation.
 */
function require_autopay_beta(): void
{
    if (!autopay_beta_enabled()) {
        throw new RuntimeException('AutoPay is not enabled for this installation.');
    }
}
