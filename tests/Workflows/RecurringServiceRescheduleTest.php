<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/utils/recurring_services.php';

final class RecurringServiceRescheduleTest extends TestCase
{
    private PDO $pdo;
    private array $service = [
        'id' => 7, 'status' => 'active', 'approval_status' => 'approved', 'rate_basis' => 'per_period',
        'billing_interval_count' => 1, 'billing_interval_unit' => 'month', 'effective_from' => '2026-10-14',
        'effective_until' => null, 'billing_anchor_date' => null, 'next_invoice_date' => '2026-11-14',
    ];

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('CREATE TABLE contract_recurring_service_changes (recurring_service_id INT, state TEXT)');
        $this->pdo->exec('CREATE TABLE recurring_invoice_coverage (recurring_service_id INT, coverage_end TEXT)');
        $this->pdo->exec("INSERT INTO recurring_invoice_coverage VALUES (7,'2026-11-14')");
    }

    private function reschedule(string $date, array $overrides = []): string
    {
        return pa_recurring_service_reschedule_date($this->pdo, array_replace($this->service, $overrides), $date, '2026-12-06');
    }

    public function testMovesPastAnOverdueDateWithoutBillingSkippedDays(): void
    {
        self::assertSame('2027-01-06', $this->reschedule('2027-01-06'));
        self::assertSame('2026-12-06', $this->reschedule('2026-12-06'));
        // The new date anchors later invoices on the same day of the month.
        self::assertSame('2027-02-06', pa_recurring_service_next_date('2027-01-06', 1, 'month', '2027-01-06'));
    }

    public function testRejectsUnsafeDates(): void
    {
        $cases = [
            ['2026-12-05', [], 'in the past'],
            ['2027-02-30', [], 'valid next invoice date'],
            ['2027-03-01', ['effective_until' => '2027-02-01'], 'after the service end date'],
            ['2027-01-06', ['status' => 'ended'], 'Only an approved'],
            ['2027-01-06', ['approval_status' => 'pending'], 'Only an approved'],
        ];
        foreach ($cases as [$date, $overrides, $message]) {
            try {
                $this->reschedule($date, $overrides);
                self::fail("Expected $date to be rejected.");
            } catch (DomainException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testCannotRebillAnInvoicedPeriodOrSkipAQueuedChange(): void
    {
        $this->pdo->exec("UPDATE recurring_invoice_coverage SET coverage_end='2027-01-06'");
        try {
            $this->reschedule('2026-12-20');
            self::fail('A period already invoiced must not be billed again.');
        } catch (DomainException $e) {
            self::assertStringContainsString('through Jan 5, 2027', $e->getMessage());
        }
        $this->pdo->exec("INSERT INTO contract_recurring_service_changes VALUES (7,'approved')");
        $this->expectExceptionMessage('Cancel the scheduled rate change');
        $this->reschedule('2027-02-06');
    }
}
