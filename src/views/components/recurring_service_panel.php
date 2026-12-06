<?php
// Authenticated agreement workspace only; never included in public or PDF output.
require_once __DIR__ . '/../../utils/recurring_services.php';
$serviceEscape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$serviceDate = static fn($value): string => $value ? date('M j, Y', strtotime((string)$value)) : 'Not scheduled';
?>
<section id="recurring-services" class="no-print service-workspace" aria-labelledby="service-workspace-title">
  <style>
    section.service-workspace.no-print{display:block}
    .service-workspace{margin:18px 0;padding:18px;background:#f8fafc;border:1px solid #cbd5e1;border-radius:10px;scroll-margin-top:20px}
    .service-workspace .service-card{padding:14px;margin:12px 0;background:#fff;border:1px solid #dbe2ea;border-radius:8px}
    .service-workspace .service-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,190px),1fr));gap:12px;margin-top:12px}
    .service-workspace label{display:grid;gap:5px;font-size:13px}
    .service-workspace input:not([type=checkbox]),.service-workspace select{width:100%;min-width:0;box-sizing:border-box;padding:9px;border:1px solid #cbd5e1;border-radius:6px}
    .service-workspace .service-wide{grid-column:1/-1}
    .service-workspace .service-help{font-size:13px;color:#475569;line-height:1.5}
    .service-workspace .service-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px}
    .service-workspace summary{cursor:pointer;font-weight:600}
    .service-workspace .service-preview{padding:10px;background:#eff6ff;border-radius:6px}
    .service-workspace .service-head{display:flex;flex-wrap:wrap;align-items:center;gap:8px 12px}
    .service-workspace .service-name{font-size:16px;font-weight:700;color:#0f172a}
    .service-workspace .service-pill{display:inline-block;padding:2px 8px;border-radius:999px;font-size:12px;font-weight:600;background:#e2e8f0;color:#334155}
    .service-workspace .service-pill.is-active{background:#dcfce7;color:#166534}
    .service-workspace .service-pill.is-paused{background:#fef3c7;color:#92400e}
    .service-workspace .service-pill.is-pending{background:#dbeafe;color:#1e40af}
    .service-workspace .service-price{margin-left:auto;font-size:16px;font-weight:700;color:#0f172a}
    .service-workspace .service-facts{display:flex;flex-wrap:wrap;gap:6px 24px;margin-top:10px;font-size:14px;color:#334155}
    .service-workspace .service-facts span{color:#64748b}
    .service-workspace .service-more{display:flex;flex-wrap:wrap;gap:4px 18px;margin-top:10px;padding-top:10px;border-top:1px solid #eef2f7}
    .service-workspace .service-more > details{margin-top:0 !important}
    .service-workspace .service-more > details[open]{flex-basis:100%}
  </style>
  <h3 id="service-workspace-title" style="margin:0">Services &amp; billing schedule</h3>
  <p class="service-help">What is billed and when. Rate or frequency changes start with the next invoice, after the period already billed. The signed agreement and past invoices stay unchanged.</p>
  <?php if (($contract['pricing_type'] ?? '') !== 'per_invoice'): ?>
    <p class="service-card">This agreement uses a fixed total paid in installments. Its existing installment schedule is preserved; monthly service rates apply to recurring service agreements.</p>
  <?php else: ?>
    <?php foreach ($recurringServices as $service): ?>
      <?php $serviceId = (int)$service['id']; $serviceChanges = array_filter($scheduledServiceChanges ?? [], static fn($change) => (int)$change['recurring_service_id'] === $serviceId); ?>
      <article class="service-card">
        <?php
          $serviceEvery = (int)$service['billing_interval_count'] > 1
              ? (int)$service['billing_interval_count'] . ' ' . $service['billing_interval_unit'] . 's'
              : (string)$service['billing_interval_unit'];
          $serviceActions = [];
          if ($service['status'] !== 'ended') {
              if ($service['approval_status'] !== 'approved') $serviceActions['approve'] = 'Record client approval';
              if ($service['status'] === 'active') $serviceActions['pause'] = 'Pause service';
              if ($service['status'] === 'paused' && $contractStatus === 'active') $serviceActions['resume'] = 'Resume service';
              $serviceActions['end'] = 'End service';
          }
        ?>
        <div class="service-head">
          <span class="service-name"><?= $serviceEscape($service['name']) ?></span>
          <span class="service-pill is-<?= $serviceEscape($service['status']) ?>"><?= $serviceEscape(ucfirst($service['status'])) ?></span>
          <?php if ($service['approval_status'] !== 'approved'): ?><span class="service-pill is-pending"><?= $serviceEscape(ucfirst($service['approval_status'])) ?></span><?php endif; ?>
          <span class="service-price">$<?= number_format((float)$service['amount'], 2) ?> / <?= $serviceEscape($serviceEvery) ?></span>
          <?php if ($serviceActions): ?>
            <details class="doc-menu"><summary class="btn btn-sm">Manage</summary>
              <div class="doc-actions">
                <?php foreach ($serviceActions as $action => $label): ?>
                  <form method="post" action="/?page=long-term-recurring-service-action" <?= $action === 'end' ? 'onsubmit="return confirm(\'End this service and stop future charges?\')"' : '' ?>>
                    <input type="hidden" name="csrf" value="<?= $serviceEscape(csrf_token()) ?>"><input type="hidden" name="contract_id" value="<?= (int)$id ?>"><input type="hidden" name="service_id" value="<?= $serviceId ?>"><input type="hidden" name="service_action" value="<?= $action ?>"><button class="btn btn-sm<?= $action === 'end' ? ' btn-danger' : '' ?>" type="submit"><?= $label ?></button>
                  </form>
                <?php endforeach; ?>
              </div>
            </details>
          <?php endif; ?>
        </div>
        <?php if (trim((string)($service['description'] ?? '')) !== ''): ?><p class="service-help" style="margin:4px 0 0"><?= $serviceEscape($service['description']) ?></p><?php endif; ?>
        <div class="service-facts">
          <div><span>Next invoice</span> <strong><?= $serviceEscape($serviceDate($service['next_invoice_date'])) ?></strong></div>
          <?php if (!empty($service['last_invoice_date'])): ?><div><span>Last invoiced</span> <strong><?= $serviceEscape($serviceDate($service['last_invoice_date'])) ?></strong></div><?php endif; ?>
          <div><span>Started</span> <strong><?= $serviceEscape($serviceDate($service['effective_from'] ?? null)) ?></strong></div>
          <?php if (!empty($service['effective_until'])): ?><div><span>Service ends:</span> <strong><?= $serviceEscape($serviceDate($service['effective_until'])) ?></strong></div><?php endif; ?>
          <?php if (($service['rate_basis'] ?? '') === 'monthly'): ?><div><span>Based on</span> <strong>$<?= number_format((float)$service['monthly_rate'], 2) ?> per month</strong></div><?php endif; ?>
        </div>
        <?php
          $periodDoesNotFit = false;
          $renewalService = $service;
          // Preview the same approved terms the generator will apply at this renewal.
          // Pending or later proposals must not hide a warning about the next charge.
          foreach ($serviceChanges as $renewalChange) {
              if ($renewalChange['state'] !== 'approved' || $renewalChange['effective_date'] !== $service['next_invoice_date']) continue;
              $renewalValues = json_decode((string)$renewalChange['new_values'], true) ?: [];
              $renewalService = array_replace($service, array_intersect_key($renewalValues, array_flip(['billing_interval_count','billing_interval_unit','rate_basis','effective_until','billing_anchor_date'])));
              $sameRenewalCadence = (int)$renewalService['billing_interval_count'] === (int)$service['billing_interval_count']
                  && $renewalService['billing_interval_unit'] === $service['billing_interval_unit']
                  && ($renewalService['rate_basis'] ?? 'per_period') === ($service['rate_basis'] ?? 'per_period');
              $renewalService['billing_anchor_date'] = $renewalValues['billing_anchor_date'] ?? ($sameRenewalCadence ? ($service['billing_anchor_date'] ?? $service['effective_from']) : $renewalChange['effective_date']);
              $renewalService['effective_from'] = $renewalChange['effective_date'];
              break;
          }
          if (($renewalService['rate_basis'] ?? '') === 'monthly' && !empty($service['next_invoice_date']) && $service['status'] !== 'ended') {
              try { pa_recurring_service_period_end($renewalService, (string)$service['next_invoice_date']); }
              catch (DomainException $periodError) { $periodDoesNotFit = true; }
          }
        ?>
        <?php if ($periodDoesNotFit): ?>
          <p role="status" class="service-help" style="padding:10px;background:#fff7ed;color:#9a3412;border-radius:6px">The next full billing period exceeds the service end date, so it will not be charged. Before renewal, choose a shorter frequency or an approved later end date. If renewal is overdue, end this service and add the remaining period separately.</p>
        <?php endif; ?>
        <?php foreach ($serviceChanges as $change): ?>
          <?php $proposed = json_decode((string)$change['new_values'], true) ?: []; ?>
          <div class="service-card" style="background:#eff6ff">
            <strong><?= $change['state'] === 'approved' ? 'Takes effect on ' . $serviceEscape($serviceDate($change['effective_date'])) : 'Awaiting client approval, takes effect on ' . $serviceEscape($serviceDate($change['effective_date'])) ?></strong>
            <p>$<?= number_format((float)($proposed['amount'] ?? 0), 2) ?> every <?= (int)($proposed['billing_interval_count'] ?? 1) ?> <?= $serviceEscape($proposed['billing_interval_unit'] ?? '') ?>(s).</p>
            <div class="service-actions">
              <?php foreach (($change['state'] === 'pending' ? ['approve_change' => 'Record client approval', 'cancel_change' => 'Cancel proposed change'] : ['cancel_change' => 'Cancel scheduled change']) as $action => $label): ?>
                <form method="post" action="/?page=long-term-recurring-service-action">
                  <input type="hidden" name="csrf" value="<?= $serviceEscape(csrf_token()) ?>"><input type="hidden" name="contract_id" value="<?= (int)$id ?>"><input type="hidden" name="service_id" value="<?= $serviceId ?>"><input type="hidden" name="change_id" value="<?= (int)$change['id'] ?>"><input type="hidden" name="service_action" value="<?= $action ?>"><?php if ($action === 'approve_change'): ?><label>Prorated charge ($)<input type="number" name="proration_amount" min="0" step="0.01" placeholder="Calculated" value="<?= $serviceEscape($change['proration_override'] ?? '') ?>"></label><?php endif; ?>
                  <button class="btn btn-sm" type="submit"><?= $label ?></button>
                </form>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endforeach; ?>
        <div class="service-more">
        <?php if ($service['status'] !== 'ended'): ?>
          <?php if (!empty($service['next_invoice_date']) && in_array($service['status'], ['active', 'paused'], true) && $service['approval_status'] === 'approved' && !$serviceChanges): ?>
            <details><summary>Change next invoice date</summary>
              <form method="post" action="/?page=long-term-recurring-service-action" class="service-grid" onsubmit="return confirm('Move the next invoice to this date? Later invoices repeat on the same day of each period.')">
                <input type="hidden" name="csrf" value="<?= $serviceEscape(csrf_token()) ?>"><input type="hidden" name="contract_id" value="<?= (int)$id ?>"><input type="hidden" name="service_id" value="<?= $serviceId ?>"><input type="hidden" name="service_action" value="reschedule">
                <label>Next invoice date<input type="date" name="next_invoice_date" required min="<?= $serviceEscape(date('Y-m-d')) ?>" value="<?= $serviceEscape($service['next_invoice_date']) ?>"></label>
                <p class="service-help service-wide">Later invoices repeat on this day of each period. Skipped days are not billed, and periods already invoiced cannot be billed again. The client is not emailed.</p>
                <div class="service-wide"><button type="submit" class="btn btn-sm">Move next invoice</button></div>
              </form>
            </details>
          <?php endif; ?>
          <?php if (empty($service['next_invoice_date'])): ?>
            <p class="service-help">This service has no scheduled invoice. Set its initial terms in the draft agreement before starting billing, or add a new service for a new coverage period.</p>
          <?php elseif (!$serviceChanges): ?>
            <details style="margin-top:14px"><summary>Change rate or billing frequency</summary>
              <?php $serviceFormRow = $service; require __DIR__ . '/recurring_service_form.php'; ?>
            </details>
          <?php else: ?>
            <p class="service-help">Cancel the queued change before replacing it. Current service terms continue until an approved change takes effect.</p>
          <?php endif; ?>
        <?php endif; ?>
        <?php if ((int)$service['billing_interval_count'] === 1 && $service['billing_interval_unit'] === 'month'
            && $service['status'] !== 'ended' && $service['approval_status'] === 'approved' && !$serviceChanges
            && in_array($contractStatus, ['draft', 'pending', 'active', 'paused'], true)): ?>
          <?php require __DIR__ . '/recurring_service_history_form.php'; ?>
        <?php endif; ?>
        </div>
      </article>
    <?php endforeach; ?>
    <details class="service-card" <?= !$recurringServices ? 'open' : '' ?>><summary>Add a recurring service</summary>
      <?php $serviceFormRow = []; require __DIR__ . '/recurring_service_form.php'; ?>
    </details>
  <?php endif; ?>
  <?php if ($contractAmendments): ?>
    <details class="service-card"><summary>Change history</summary>
      <?php foreach ($contractAmendments as $amendment): ?>
        <p><strong><?= $serviceEscape($amendment['summary']) ?></strong><br><span class="service-help"><?= $serviceEscape($serviceDate($amendment['effective_date'])) ?> · <?= $serviceEscape($amendment['approval_status']) ?></span>
          <?php if (!empty($amendment['signed_document_path'])): ?> · <a href="<?= $serviceEscape($amendment['signed_document_path']) ?>" target="_blank" rel="noopener">Signed addendum</a><?php endif; ?>
        </p>
      <?php endforeach; ?>
    </details>
  <?php endif; ?>
</section>
<script src="/assets/js/recurring-service-history.js" defer></script>
