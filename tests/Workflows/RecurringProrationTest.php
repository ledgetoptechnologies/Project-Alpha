<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/migrations/migration_lib.php';
require_once dirname(__DIR__, 2) . '/src/utils/recurring_billing.php';
require_once dirname(__DIR__, 2) . '/src/utils/acl.php';

use PHPUnit\Framework\TestCase;

final class RecurringProrationTest extends TestCase
{
    public function testUpgradeIsProratedFromTheChangeDayToRenewal(): void
    {
        // $75 -> $350 on the 14th of a 30-day month: 275 x 17/30.
        self::assertSame(15583, pa_recurring_proration_minor(7500, 35000, '2026-11-01', '2026-12-01', '2026-11-14'));
        self::assertSame(27500, pa_recurring_proration_minor(7500, 35000, '2026-11-01', '2026-12-01', '2026-11-01'), 'the whole period');
        self::assertSame(917, pa_recurring_proration_minor(7500, 35000, '2026-11-01', '2026-12-01', '2026-11-30'), 'the last day, half-up');
        self::assertSame(0, pa_recurring_proration_minor(35000, 7500, '2026-11-01', '2026-12-01', '2026-11-14'), 'downgrades are never charged');
        self::assertSame(0, pa_recurring_proration_minor(7500, 35000, '2026-11-01', '2026-12-01', '2026-12-01'), 'nothing left of the period');
        self::assertSame(0, pa_recurring_proration_minor(7500, 35000, '2026-11-01', '2026-12-01', '2026-10-31'), 'never before the billed period');
    }

    public function testFebruaryLeapYearsAndYearlyPeriodsUseTheirOwnLength(): void
    {
        self::assertSame(13750, pa_recurring_proration_minor(7500, 35000, '2027-02-01', '2027-03-01', '2027-02-15'), '275 x 14/28');
        self::assertSame(14224, pa_recurring_proration_minor(7500, 35000, '2028-02-01', '2028-03-01', '2028-02-15'), '275 x 15/29');
        self::assertSame(50411, pa_recurring_proration_minor(90000, 190000, '2026-01-01', '2027-01-01', '2026-07-01'), '1000 x 184/365');
        self::assertSame(50273, pa_recurring_proration_minor(90000, 190000, '2028-01-01', '2029-01-01', '2028-07-01'), '1000 x 184/366');
    }

    public function testChangesAreClassifiedForRenewal(): void
    {
        $monthly = ['amount' => '75.00', 'billing_interval_count' => 1, 'billing_interval_unit' => 'month', 'rate_basis' => 'per_period'];
        self::assertSame('upgrade', pa_recurring_change_kind($monthly, ['amount' => '350.00'] + $monthly));
        self::assertSame('downgrade', pa_recurring_change_kind($monthly, ['amount' => '50.00'] + $monthly));
        self::assertSame('downgrade', pa_recurring_change_kind($monthly, $monthly), 'a same-price change is never charged');
        self::assertSame('interval', pa_recurring_change_kind($monthly, ['amount' => '900.00', 'billing_interval_unit' => 'year'] + $monthly));
    }

    public function testAProrationIsBilledOnceAndOnlyAgainstABilledPeriod(): void
    {
        try {
            $pdo = migration_connection();
            $pdo->query('SELECT source FROM recurring_invoice_coverage LIMIT 0');
        } catch (Throwable) {
            self::markTestSkipped('Migrated MySQL is required.');
        }
        $pdo->beginTransaction();
        try {
            $insert = static function (string $sql, array $params) use ($pdo): int { $pdo->prepare($sql)->execute($params); return (int)$pdo->lastInsertId(); };
            $clientId = $insert('INSERT INTO clients (name,email) VALUES (?,?)', ['Synthetic proration client', 'never-send@example.invalid']);
            $contractId = $insert('INSERT INTO contracts (client_id,status,contract_type,pricing_type,price_per_invoice,billing_interval_count,billing_interval_unit,start_date,next_invoice_date,total_invoiced,invoices_generated,subtotal,total)
                VALUES (?,"active","long_term","per_invoice",75,1,"month","2026-11-01","2026-12-01",75,1,75,75)', [$clientId]);
            $serviceId = $insert('INSERT INTO contract_recurring_services (contract_id,name,amount,billing_interval_count,billing_interval_unit,effective_from,next_invoice_date,status,approval_status,is_base)
                VALUES (?,"Hosting",75,1,"month","2026-11-01","2026-12-01","active","approved",1)', [$contractId]);
            $periodInvoice = $insert('INSERT INTO invoices (contract_id,client_id,invoice_type,subtotal,total,balance_due,status) VALUES (?,?,"long_term",75,75,75,"unpaid")', [$contractId, $clientId]);
            $insert('INSERT INTO recurring_invoice_coverage (recurring_service_id,invoice_id,coverage_start,coverage_end,rate_basis,amount,schedule_snapshot) VALUES (?,?,"2026-11-01","2026-12-01","per_period",75,"{}")', [$serviceId, $periodInvoice]);
            $service = $pdo->query('SELECT * FROM contract_recurring_services WHERE id=' . $serviceId)->fetch(PDO::FETCH_ASSOC);
            $upgrade = ['amount' => '350.00'] + pa_recurring_service_snapshot($service);

            $proration = pa_recurring_upgrade_proration($pdo, $service, $upgrade, '2026-11-14');
            self::assertSame(['155.83', '2026-11-14', '2026-12-01'], [$proration['amount'], $proration['start'], $proration['end']]);
            $invoiceId = generate_recurring_proration_invoice($pdo, $contractId, $serviceId, (float)$proration['amount'], $proration['description'], ['net_terms_days' => 14], 'synthetic-proration-' . $serviceId);
            pa_recurring_record_proration_coverage($pdo, $service, $invoiceId, $proration['amount'], $proration['start'], $proration['end']);
            self::assertSame('155.83', $pdo->query('SELECT subtotal FROM invoices WHERE id=' . $invoiceId)->fetchColumn());

            // A fixed per-invoice discount stays on period invoices; a percentage scales.
            $pdo->exec("UPDATE contracts SET discount_type='fixed',discount_value=50 WHERE id=" . $contractId);
            $fixed = generate_recurring_proration_invoice($pdo, $contractId, $serviceId, 155.83, 'Fixed discount', ['net_terms_days' => 14], 'synthetic-fixed-' . $serviceId);
            self::assertSame(['155.83', '155.83', 'none'], array_values($pdo->query('SELECT subtotal,total,discount_type FROM invoices WHERE id=' . $fixed)->fetch(PDO::FETCH_ASSOC)));
            $pdo->exec("UPDATE contracts SET discount_type='percent',discount_value=10 WHERE id=" . $contractId);
            $percent = generate_recurring_proration_invoice($pdo, $contractId, $serviceId, 155.83, 'Percent discount', ['net_terms_days' => 14], 'synthetic-percent-' . $serviceId);
            self::assertSame('140.25', $pdo->query('SELECT total FROM invoices WHERE id=' . $percent)->fetchColumn());
            $pdo->exec("UPDATE invoices SET status='void' WHERE id IN ($fixed,$percent)");

            try {
                pa_recurring_upgrade_proration($pdo, $service, $upgrade, '2026-11-20');
                self::fail('a second proration of the same period must be refused');
            } catch (DomainException) {
            }
            $pdo->exec("UPDATE invoices SET status='void' WHERE id=" . $invoiceId);
            self::assertNotNull(pa_recurring_upgrade_proration($pdo, $service, $upgrade, '2026-11-20'), 'a voided proration no longer blocks');

            self::assertNull(pa_recurring_upgrade_proration($pdo, $service, ['amount' => '50.00'] + $upgrade, '2026-11-20'), 'downgrades wait for renewal');
            $pdo->exec("UPDATE invoices SET status='void' WHERE id=" . $periodInvoice);
            self::assertNull(pa_recurring_upgrade_proration($pdo, $service, $upgrade, '2026-11-20'), 'an unbilled period has nothing to top up');
        } finally {
            $pdo->rollBack();
        }
    }

    public function testCancellingAPaidChargeCreditsWhatIsStillOwedInItsCurrencyAndNeedsCreditPermission(): void
    {
        try {
            $pdo = migration_connection();
            $pdo->query('SELECT proration_invoice_id FROM contract_recurring_service_changes LIMIT 0');
        } catch (Throwable) {
            self::markTestSkipped('Migrated MySQL is required.');
        }
        $pdo->beginTransaction();
        try {
            $insert = static function (string $sql, array $params) use ($pdo): int { $pdo->prepare($sql)->execute($params); return (int)$pdo->lastInsertId(); };
            $user = static fn (string $role): int => $insert('INSERT INTO users (username,email,password_hash,role,is_disabled) VALUES (?,?,?,?,0)', ['Synthetic credit ' . bin2hex(random_bytes(4)), bin2hex(random_bytes(8)) . '@example.invalid', 'x', $role]);
            $admin = $user('admin');
            $employee = $user('employee');
            $clientId = $insert('INSERT INTO clients (name,email) VALUES (?,?)', ['Synthetic credit client', 'never-send@example.invalid']);
            $invoiceId = $insert('INSERT INTO invoices (client_id,invoice_type,subtotal,total,amount_paid,balance_due,status,currency) VALUES (?,"long_term",155.83,155.83,155.83,0,"paid","CAD")', [$clientId]);
            $change = ['proration_invoice_id' => $invoiceId];

            try {
                pa_recurring_undo_change_proration($pdo, $change, [], $employee);
                self::fail('an employee cannot issue the credit');
            } catch (DomainException $error) {
                self::assertStringContainsString('client credit permission', $error->getMessage());
            }

            // 50.00 was already credited from this invoice; only the rest is owed back.
            (new App\Services\ClientCreditLedgerService($pdo))->issueFromInvoice($invoiceId, '50.00', 'CAD', 'Earlier goodwill credit', $admin);
            pa_recurring_undo_change_proration($pdo, $change, ['workforce_currency' => 'USD'], $admin);
            $credits = $pdo->prepare('SELECT original_amount,currency FROM client_credits WHERE source_invoice_id=? ORDER BY created_at,original_amount');
            $credits->execute([$invoiceId]);
            self::assertEqualsCanonicalizing([['50.00', 'CAD'], ['105.83', 'CAD']], array_map('array_values', $credits->fetchAll(PDO::FETCH_ASSOC)));

            pa_recurring_undo_change_proration($pdo, $change, [], $admin);
            $credits->execute([$invoiceId]);
            self::assertCount(2, $credits->fetchAll(), 'nothing more is owed, so nothing more is credited');
        } finally {
            $pdo->rollBack();
        }
    }
}
