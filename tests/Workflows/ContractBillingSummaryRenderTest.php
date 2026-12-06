<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ContractBillingSummaryRenderTest extends TestCase
{
    private function render(array $contractOverrides = [], array $config = ['cron_enabled' => 1]): string
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE contract_recurring_services (id INTEGER PRIMARY KEY, contract_id INT, is_base INT, name TEXT, amount TEXT, billing_interval_count INT, billing_interval_unit TEXT, rate_basis TEXT, effective_from TEXT, effective_until TEXT, billing_anchor_date TEXT, next_invoice_date TEXT, status TEXT, approval_status TEXT)');
        $pdo->exec('CREATE TABLE invoices (id INTEGER PRIMARY KEY, contract_id INT, invoice_type TEXT, doc_number INT, status TEXT, total TEXT, balance_due TEXT, due_date TEXT, created_at TEXT, sent_at TEXT)');
        $pdo->exec('CREATE TABLE recurring_invoice_coverage (invoice_id INT, coverage_start TEXT, coverage_end TEXT)');
        $pdo->exec("INSERT INTO contract_recurring_services VALUES (1,4,1,'Recurring service','350.00',1,'month','per_period','2026-10-25',NULL,'2026-11-14','2026-11-14','active','approved')");
        $pdo->exec("INSERT INTO invoices VALUES (10,4,'long_term',8,'unpaid','369.25','369.25','2027-01-05','2026-12-06 18:47:00','2026-12-06 19:00:00')");
        $pdo->exec("INSERT INTO recurring_invoice_coverage VALUES (10,'2026-10-25','2026-11-14')");
        $id = 4;
        $appConfig = $config;
        $contract = array_replace(['id' => 4, 'client_id' => 1, 'status' => 'active', 'pricing_type' => 'per_invoice', 'price_per_invoice' => '350.00',
            'next_invoice_date' => '2026-11-14', 'start_date' => '2026-10-25', 'total_invoiced' => '369.25', 'invoices_generated' => 1], $contractOverrides);
        ob_start();
        require dirname(__DIR__, 2) . '/src/views/components/contract_billing_summary.php';
        return (string)ob_get_clean();
    }

    public function testOverdueScheduleShowsNextPeriodLastInvoiceAndHistory(): void
    {
        $html = $this->render();
        self::assertStringContainsString('Covers Nov 14, 2026 – Dec 13, 2026', $html);
        self::assertStringContainsString('The nightly billing run will create it.', $html);
        self::assertStringContainsString('bill-tile is-late', $html);
        self::assertStringContainsString('LTI-8</a> · Unpaid', $html);
        self::assertStringContainsString('Sent Dec 6, 2026 · Due Jan 5, 2027', $html);
        self::assertStringContainsString('Oct 25, 2026 – Nov 13, 2026', $html);
        self::assertStringContainsString('$369.25', $html);
    }

    public function testPausedAndDisabledGenerationAreExplained(): void
    {
        self::assertStringContainsString('Billing is paused.', $this->render(['status' => 'paused']));
        self::assertStringContainsString('automatic invoice generation is off', $this->render([], ['cron_enabled' => 0]));
        $future = $this->render(['next_invoice_date' => '2999-01-01']);
        self::assertStringNotContainsString('bill-tile is-late', $future);
        self::assertStringContainsString('You email it from the invoice.', $future);
    }
}
