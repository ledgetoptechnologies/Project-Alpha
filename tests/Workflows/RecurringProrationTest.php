<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/migrations/migration_lib.php';
require_once dirname(__DIR__, 2) . '/src/utils/recurring_billing.php';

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
}
