<?php
// Staff-only billing overview for a long-term contract: next invoice, last invoice, totals, AutoPay and invoice history.
// Caller supplies $pdo, $appConfig, $contract and $id.
require_once __DIR__ . '/../../utils/recurring_services.php';
require_once __DIR__ . '/../../utils/recurring_schedule_changes.php';
$billEscape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$billDate = static fn($value): string => $value ? date('M j, Y', strtotime((string)$value)) : '';
$billToday = date('Y-m-d');
$billStatus = strtolower((string)($contract['status'] ?? ''));
$billNext = (string)($contract['next_invoice_date'] ?? '');

// Period the next invoice covers, using the same rule the generator uses.
$billNextPeriodEnd = '';
$billNextAmount = 0.0;
if ($billNext !== '') {
    try {
        $dueStmt = $pdo->prepare('SELECT * FROM contract_recurring_services WHERE contract_id=? AND status IN ("active","paused") AND approval_status="approved" AND next_invoice_date=? ORDER BY is_base DESC,id');
        $dueStmt->execute([$id, $billNext]);
        foreach ($dueStmt->fetchAll(PDO::FETCH_ASSOC) as $dueService) {
            $billNextAmount += (float)$dueService['amount'];
            if ($billNextPeriodEnd === '') {
                try {
                    $billNextPeriodEnd = (new DateTimeImmutable(pa_recurring_service_period_end($dueService, $billNext)))->modify('-1 day')->format('Y-m-d');
                } catch (Throwable $periodError) { /* Period that cannot be billed is explained in the services panel. */ }
            }
        }
    } catch (Throwable $e) { /* Older schema without service schedules: show the date only. */ }
}
if ($billNextAmount <= 0 && ($contract['pricing_type'] ?? '') === 'per_invoice') {
    $billNextAmount = (float)($contract['price_per_invoice'] ?? 0);
}

$billInvoices = [];
try {
    $historyStmt = $pdo->prepare('SELECT i.id,i.doc_number,i.status,i.total,i.balance_due,i.due_date,i.created_at,i.sent_at,
            (SELECT MIN(c.coverage_start) FROM recurring_invoice_coverage c WHERE c.invoice_id=i.id) AS coverage_start,
            (SELECT MAX(c.coverage_end) FROM recurring_invoice_coverage c WHERE c.invoice_id=i.id) AS coverage_end
        FROM invoices i WHERE i.contract_id=? AND i.invoice_type="long_term" ORDER BY i.created_at DESC,i.id DESC LIMIT 12');
    $historyStmt->execute([$id]);
    $billInvoices = $historyStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $billInvoices = [];
}
$billLast = $billInvoices[0] ?? null;
$billNumber = static fn(array $invoice): string => 'LTI-' . (int)($invoice['doc_number'] ?: $invoice['id']);

$billAutoPay = null;
try {
    require_once __DIR__ . '/../../utils/autopay_collection.php';
    if (pa_autopay_enabled($appConfig)) {
        $billAutoPay = pa_autopay_authorization_for_invoice($pdo, ['client_id' => (int)$contract['client_id'], 'contract_id' => $id], $appConfig) ?: false;
    }
} catch (Throwable $e) {
    $billAutoPay = null;
}

if ($billStatus === 'paused') {
    $billNextNote = 'Billing is paused. No invoices are created until it resumes.';
} elseif ($billNext === '') {
    $billNextNote = $billStatus === 'active' ? 'Not scheduled. Use Start Billing or add a service.' : 'Billing has not started.';
} elseif ($billNext <= $billToday && $billStatus === 'active') {
    $billNextNote = empty($appConfig['cron_enabled'])
        ? 'This invoice is due to be created, but automatic invoice generation is off in Settings.'
        : 'This invoice is due to be created. The nightly billing run will create it.';
} else {
    $billNextNote = empty($appConfig['invoice_auto_email_on_generate'])
        ? 'Created automatically on this date. You email it from the invoice.'
        : 'Created and emailed automatically on this date.';
}
$billLate = $billNext !== '' && $billNext <= $billToday && $billStatus === 'active';
?>
<section class="no-print billing-summary" aria-labelledby="billing-summary-title">
  <style>
    section.billing-summary.no-print{display:block}
    .billing-summary{margin:16px 0;padding:16px 18px;background:#fff;border:1px solid #dbe2ea;border-radius:10px}
    .billing-summary h3{margin:0 0 12px;font-size:16px}
    .billing-summary .bill-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,200px),1fr));gap:12px}
    .billing-summary .bill-tile{padding:12px;border:1px solid #e5e7eb;border-radius:8px;background:#f9fafb}
    .billing-summary .bill-tile.is-late{border-color:#fdba74;background:#fff7ed}
    .billing-summary .bill-label{font-size:12px;color:#6b7280;text-transform:uppercase;letter-spacing:.03em}
    .billing-summary .bill-value{font-size:18px;font-weight:700;color:#111827;margin-top:2px}
    .billing-summary .bill-note{font-size:13px;color:#475569;margin-top:4px;line-height:1.4}
    .billing-summary .bill-history{margin-top:16px}
    .billing-summary .bill-history summary{cursor:pointer;font-weight:600}
    .billing-summary table{width:100%;border-collapse:collapse;margin-top:8px;font-size:14px}
    .billing-summary th,.billing-summary td{padding:8px;border-bottom:1px solid #eef2f7;text-align:left;vertical-align:top}
    .billing-summary th{font-size:12px;color:#6b7280;font-weight:600}
    .billing-summary td.num,.billing-summary th.num{text-align:right}
  </style>
  <h3 id="billing-summary-title">Billing</h3>
  <div class="bill-grid">
    <div class="bill-tile<?= $billLate ? ' is-late' : '' ?>" data-billing-next>
      <div class="bill-label">Next invoice</div>
      <div class="bill-value"><?= $billNext !== '' ? $billEscape($billDate($billNext)) : '—' ?></div>
      <?php if ($billNext !== '' && $billNextPeriodEnd !== ''): ?>
        <div class="bill-note">Covers <?= $billEscape($billDate($billNext)) ?> – <?= $billEscape($billDate($billNextPeriodEnd)) ?><?= $billNextAmount > 0 ? ' · $' . number_format($billNextAmount, 2) . ' before tax' : '' ?></div>
      <?php endif; ?>
      <div class="bill-note"><?= $billEscape($billNextNote) ?></div>
    </div>
    <div class="bill-tile" data-billing-last>
      <div class="bill-label">Last invoice</div>
      <?php if ($billLast): ?>
        <div class="bill-value"><a href="/?page=invoice/invoice-details&amp;id=<?= (int)$billLast['id'] ?>"><?= $billEscape($billNumber($billLast)) ?></a> · <?= $billEscape(ucfirst((string)$billLast['status'])) ?></div>
        <div class="bill-note">Created <?= $billEscape($billDate($billLast['created_at'])) ?> · <?= !empty($billLast['sent_at']) ? 'Sent ' . $billEscape($billDate($billLast['sent_at'])) : 'Not sent yet' ?><?= !empty($billLast['due_date']) ? ' · Due ' . $billEscape($billDate($billLast['due_date'])) : '' ?></div>
      <?php else: ?>
        <div class="bill-value">—</div>
        <div class="bill-note">No invoices yet.</div>
      <?php endif; ?>
    </div>
    <div class="bill-tile" data-billing-total>
      <div class="bill-label">Billed so far</div>
      <div class="bill-value">$<?= number_format((float)($contract['total_invoiced'] ?? 0), 2) ?></div>
      <div class="bill-note"><?= (int)($contract['invoices_generated'] ?? 0) ?> invoice<?= (int)($contract['invoices_generated'] ?? 0) === 1 ? '' : 's' ?> since <?= $billEscape($billDate($contract['start_date'] ?? '')) ?></div>
    </div>
    <?php if ($billAutoPay !== null): ?>
      <div class="bill-tile" data-billing-autopay>
        <div class="bill-label">AutoPay</div>
        <?php if ($billAutoPay): ?>
          <div class="bill-value">On</div>
          <div class="bill-note"><?= $billEscape(($billAutoPay['method_type'] ?? '') === 'us_bank_account' ? 'Bank account' : 'Card') ?><?= !empty($billAutoPay['last4']) ? ' ending ' . $billEscape($billAutoPay['last4']) : '' ?></div>
        <?php else: ?>
          <div class="bill-value">Off</div>
          <div class="bill-note">The client can set it up from any invoice link.</div>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>
  <details class="bill-history" <?= $billInvoices ? 'open' : '' ?>>
    <summary>Invoice history</summary>
    <?php if ($billInvoices): ?>
      <div class="pa-table-wrap">
        <table>
          <thead><tr><th>Invoice</th><th>Service period</th><th>Created</th><th>Sent</th><th>Due</th><th>Status</th><th class="num">Amount</th></tr></thead>
          <tbody>
            <?php foreach ($billInvoices as $invoice): ?>
              <tr>
                <td><a href="/?page=invoice/invoice-details&amp;id=<?= (int)$invoice['id'] ?>"><?= $billEscape($billNumber($invoice)) ?></a></td>
                <td><?= !empty($invoice['coverage_start']) ? $billEscape($billDate($invoice['coverage_start'])) . ' – ' . $billEscape($billDate((new DateTimeImmutable((string)$invoice['coverage_end']))->modify('-1 day')->format('Y-m-d'))) : '—' ?></td>
                <td><?= $billEscape($billDate($invoice['created_at'])) ?></td>
                <td><?= !empty($invoice['sent_at']) ? $billEscape($billDate($invoice['sent_at'])) : 'Not sent' ?></td>
                <td><?= $billEscape($billDate($invoice['due_date'])) ?></td>
                <td><?= $billEscape(ucfirst((string)$invoice['status'])) ?></td>
                <td class="num">$<?= number_format((float)$invoice['total'], 2) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <p class="bill-note"><a href="/?page=invoice/invoices-list&amp;kind=recurring&amp;contract_id=<?= (int)$id ?>">All invoices and payments for this contract</a></p>
    <?php else: ?>
      <p class="bill-note">Invoices appear here once billing starts.</p>
    <?php endif; ?>
  </details>
</section>
