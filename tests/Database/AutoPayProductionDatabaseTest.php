<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/migrations/migration_lib.php';
require_once dirname(__DIR__, 2) . '/src/utils/autopay_enrollment.php';
require_once dirname(__DIR__, 2) . '/src/services/StripeService.php';

/** Live-mode gate, the client's authorization terms, change records and payment method cleanup. */
final class AutoPayProductionDatabaseTest extends TestCase
{
    private PDO $pdo;
    private int $client = 0;
    private array $enrollments = [];
    private array $collections = [];
    private array $env = [];
    private array $config = ['_stripe_secret_key' => 'sk_test_synthetic', 'from_company' => 'Synthetic Lawn Care', 'from_email' => 'billing@example.invalid', 'from_phone' => '555-0100'];

    protected function setUp(): void
    {
        foreach (['APP_ENV' => 'test', 'AUTOPAY_ENABLED' => 'true', 'AUTOPAY_MODE' => '', 'AUTOPAY_INSTALLATION_ID' => 'synthetic-production', 'AUTOPAY_STRIPE_ACCOUNT_ID' => 'acct_PRODUCTION'] as $key => $value) {
            $this->env[$key] = getenv($key);
            putenv($value === '' ? $key : $key . '=' . $value);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            foreach ($this->collections as $id) $this->pdo->prepare('DELETE FROM autopay_collections WHERE id=?')->execute([$id]);
            foreach ($this->enrollments as $id) $this->pdo->prepare('DELETE FROM autopay_enrollments WHERE id=?')->execute([$id]);
            if ($this->client) {
                $this->pdo->prepare('DELETE FROM system_audit WHERE entity_type="client" AND entity_id=?')->execute([$this->client]);
                $this->pdo->prepare('DELETE FROM clients WHERE id=?')->execute([$this->client]);
            }
        }
        foreach ($this->env as $key => $value) putenv($value === false ? $key : $key . '=' . $value);
    }

    public function testOnByDefaultWithTheKeyDecidingTheMode(): void
    {
        $live = ['_stripe_secret_key' => 'sk_live_synthetic'];
        putenv('AUTOPAY_ENABLED');
        putenv('AUTOPAY_BETA_ENABLED');
        putenv('APP_ENV=production');
        self::assertTrue(pa_autopay_livemode($live));
        self::assertTrue(pa_autopay_enabled($live), 'A live key turns AutoPay on in production with no settings.');
        self::assertFalse(pa_autopay_switched_off(), 'The cron scripts do not stop before the key is loaded.');
        self::assertTrue(pa_autopay_livemode(), 'Later checks without a config use the key last checked.');
        self::assertFalse(pa_autopay_enabled($this->config), 'A test key never runs in production.');

        putenv('AUTOPAY_ENABLED=false');
        self::assertFalse(pa_autopay_enabled($live), 'AUTOPAY_ENABLED=false still turns it off.');
        self::assertTrue(pa_autopay_switched_off());
        putenv('AUTOPAY_ENABLED');
        putenv('AUTOPAY_STRIPE_ACCOUNT_ID=not-an-account');
        self::assertFalse(pa_autopay_enabled($live), 'The Stripe account binding is still required.');
        putenv('AUTOPAY_STRIPE_ACCOUNT_ID=acct_PRODUCTION');

        putenv('APP_ENV=staging');
        self::assertFalse(pa_autopay_enabled($live), 'A live key never charges outside production.');
        self::assertTrue(pa_autopay_enabled($this->config));
        self::assertFalse(pa_autopay_livemode($this->config));

        putenv('AUTOPAY_MODE=live');
        self::assertFalse(StripeService::hasAutoPayKey($this->config), 'A forced live mode rejects a test key.');
        putenv('AUTOPAY_MODE');
    }

    public function testInstallationAndAccountAreDerivedAndStoredOnce(): void
    {
        $this->database();
        $previous = $GLOBALS['pdo'] ?? null;
        $GLOBALS['pdo'] = $this->pdo;
        $saved = $this->pdo->query('SELECT config_value FROM app_config WHERE organization_id=0 AND config_key="autopay_installation_id"')->fetchColumn();
        $this->pdo->exec('DELETE FROM app_config WHERE organization_id=0 AND config_key="autopay_installation_id"');
        try {
            putenv('AUTOPAY_INSTALLATION_ID');
            // Ask the stored-value helper directly: the installation ID is cached per process.
            $first = pa_autopay_stored('autopay_installation_id', fn() => 'pa-' . bin2hex(random_bytes(12)));
            self::assertMatchesRegularExpression('/^pa-[a-f0-9]{24}$/D', $first);
            self::assertSame($first, pa_autopay_stored('autopay_installation_id', fn() => 'pa-other'));

            putenv('AUTOPAY_STRIPE_ACCOUNT_ID');
            $slot = 'autopay_stripe_account_' . substr(hash('sha256', 'sk_test_stored'), 0, 16);
            $this->pdo->prepare('INSERT INTO app_config (organization_id,config_key,config_value) VALUES (0,?,"acct_STORED") ON DUPLICATE KEY UPDATE config_value="acct_STORED"')->execute([$slot]);
            self::assertSame('acct_STORED', pa_autopay_account_id(['_stripe_secret_key' => 'sk_test_stored']));
            self::assertSame('', pa_autopay_account_id([]), 'No key, no account.');
            // A recent failed lookup waits instead of calling Stripe again.
            $waiting = 'autopay_stripe_account_' . substr(hash('sha256', 'sk_test_waiting'), 0, 16);
            $this->pdo->prepare('INSERT INTO app_config (organization_id,config_key,config_value) VALUES (0,?,?) ON DUPLICATE KEY UPDATE config_value=VALUES(config_value)')->execute([$waiting, 'retry:' . (time() + 600)]);
            self::assertSame('', pa_autopay_account_id(['_stripe_secret_key' => 'sk_test_waiting']));
            $this->pdo->prepare('DELETE FROM app_config WHERE organization_id=0 AND config_key=?')->execute([$waiting]);
            $this->pdo->prepare('DELETE FROM app_config WHERE organization_id=0 AND config_key=?')->execute([$slot]);
        } finally {
            $this->pdo->exec('DELETE FROM app_config WHERE organization_id=0 AND config_key="autopay_installation_id"');
            if ($saved !== false) $this->pdo->prepare('INSERT INTO app_config (organization_id,config_key,config_value) VALUES (0,"autopay_installation_id",?)')->execute([$saved]);
            $GLOBALS['pdo'] = $previous;
        }
    }

    public function testTermsNameTheBusinessNoticeAndEveryWayToCancel(): void
    {
        $terms = pa_autopay_consent_terms($this->config);
        foreach (['I authorize Synthetic Lawn Care', 'at least 10 calendar days before the charge', 'no charge is made before the invoice due date', 'skip that payment',
            'turn off AutoPay at any time', 'contacting Synthetic Lawn Care at billing@example.invalid or 555-0100', 'already submitted may still complete', 'at least 3 business days'] as $part) {
            self::assertStringContainsString($part, $terms);
        }
        self::assertStringContainsString('I authorize the business ', pa_autopay_consent_terms(['brand_name' => 'Project Alpha']));
        self::assertStringContainsString('I authorize Pat Lawn ', pa_autopay_consent_terms(['brand_name' => 'Project Alpha', 'from_name' => 'Pat Lawn']));
    }

    public function testChangeConfirmationIsSentAndNeverBlocksTheChange(): void
    {
        $sent = [];
        pa_autopay_notify_change(['name' => 'Pat <b>', 'email' => 'pat@example.invalid'], 'AutoPay turned off', 'AutoPay is off.', $this->config, function (...$args) use (&$sent) {
            $sent[] = $args;
            return [true, null];
        });
        self::assertSame('pat@example.invalid', $sent[0][0]);
        self::assertSame('AutoPay turned off', $sent[0][1]);
        self::assertStringContainsString('Pat &lt;b&gt;', $sent[0][2]);
        self::assertStringContainsString('billing@example.invalid', $sent[0][2]);

        pa_autopay_notify_change(['name' => 'Pat', 'email' => 'pat@example.invalid'], 'S', 'M', $this->config, function () { throw new RuntimeException('mail down'); });
        pa_autopay_notify_change(['name' => 'Pat', 'email' => 'pat@example.invalid'], 'S', 'M', $this->config, fn() => [false, 'rejected']);
        self::assertCount(1, $sent);
    }

    public function testClientRevokeIsAuditedAndUnusedMethodsAreDetachedOnce(): void
    {
        $this->database();
        $revoked = $this->enrollment('revoked', 'pm_ONLY_REVOKED');
        $shared = $this->enrollment('revoked', 'pm_SHARED');
        $busy = $this->enrollment('revoked', 'pm_BUSY');
        $this->collection($busy, 'pm_BUSY');
        $active = $this->enrollment('active', 'pm_REVOKE_ME');

        $client = ['id' => $this->client, 'email' => 'never@example.invalid'];
        pa_autopay_revoke($this->pdo, $client, ['autopay_verified' => ['client_id' => $this->client, 'email' => 'never@example.invalid', 'until' => time() + 600]], $active);
        $audit = $this->pdo->prepare('SELECT details FROM system_audit WHERE action="autopay.revoked_by_client" AND entity_type="client" AND entity_id=?');
        $audit->execute([$this->client]);
        self::assertStringContainsString((string)$active, (string)$audit->fetchColumn());
        // Revoking ends the whole scope, so the method that stays in use is saved afterwards.
        $this->enrollment('active', 'pm_SHARED');

        $calls = [];
        $transport = function (string $method, string $endpoint, array $data, ?string $key) use (&$calls) {
            $calls[] = $method . ' ' . $endpoint;
            if ($endpoint === 'payment_methods/pm_REVOKE_ME/detach') throw new RuntimeException('The payment method is not attached to a customer.');
            return ['id' => explode('/', $endpoint)[1]];
        };
        self::assertSame(2, pa_autopay_detach_unused_methods($this->pdo, $this->config, $transport));
        sort($calls);
        self::assertSame(['POST payment_methods/pm_ONLY_REVOKED/detach', 'POST payment_methods/pm_REVOKE_ME/detach'], $calls);
        self::assertNotNull($this->detachedAt($revoked));
        self::assertNull($this->detachedAt($shared), 'Still used by an active authorization.');
        self::assertNull($this->detachedAt($busy), 'Still used by an unfinished payment.');
        self::assertSame(0, pa_autopay_detach_unused_methods($this->pdo, $this->config, $transport));

        // A Stripe failure leaves the method for the next run.
        $this->pdo->prepare('UPDATE autopay_collections SET state="succeeded" WHERE authorization_id=?')->execute([$busy]);
        self::assertSame(0, pa_autopay_detach_unused_methods($this->pdo, $this->config, function () { throw new RuntimeException('Stripe is unavailable.'); }));
        self::assertNull($this->detachedAt($busy));
    }

    private function database(): void
    {
        try {
            $this->pdo = migration_connection();
            $this->pdo->query('SELECT payment_method_detached_at FROM autopay_enrollments LIMIT 0');
        } catch (Throwable) {
            self::markTestSkipped('MySQL migration 123 required.');
        }
        $this->pdo->exec("INSERT INTO clients(name,email) VALUES('Synthetic AutoPay production','never@example.invalid')");
        $this->client = (int)$this->pdo->lastInsertId();
    }

    private function enrollment(string $status, string $method): int
    {
        $this->pdo->prepare('INSERT INTO autopay_enrollments(client_id,scope,status,processor_account_id,installation_id,stripe_customer_id,payment_method_id,method_type,currency,consent_version,consent_text,verified_email,consent_at,consent_proof,verified_at,effective_from) VALUES (?,"business",?,"acct_PRODUCTION","synthetic-production","cus_PRODUCTION",?,"card","usd","test","Synthetic consent","never@example.invalid",NOW(),REPEAT("a",64),NOW(),NOW())')
            ->execute([$this->client, $status, $method]);
        return $this->enrollments[] = (int)$this->pdo->lastInsertId();
    }

    private function collection(int $authorization, string $method): void
    {
        $this->pdo->prepare('INSERT INTO autopay_collections(document_type,document_id,authorization_id,client_id,amount_cents,currency,processor_account_id,installation_id,stripe_customer_id,payment_method_id,method_type,idempotency_key,source,state) VALUES ("invoice",0,?,?,100,"usd","acct_PRODUCTION","synthetic-production","cus_PRODUCTION",?,"card",?,"manual_finalize","processing")')
            ->execute([$authorization, $this->client, $method, 'pa-autopay-test-' . bin2hex(random_bytes(8))]);
        $this->collections[] = (int)$this->pdo->lastInsertId();
    }

    private function detachedAt(int $id): ?string
    {
        $s = $this->pdo->prepare('SELECT payment_method_detached_at FROM autopay_enrollments WHERE id=?');
        $s->execute([$id]);
        return $s->fetchColumn() ?: null;
    }
}
