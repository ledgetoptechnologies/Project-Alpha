<?php
declare(strict_types=1);

/** Exact decimal arithmetic bounded to the existing DECIMAL(12,2) columns. */
function pa_recurring_rate_minor(string $amount): int
{
    if (!preg_match('/^(\d{1,10})(?:\.(\d{1,2}))?$/', trim($amount), $match)) {
        throw new DomainException('Enter a positive amount with at most two decimal places.');
    }
    $minor = (int)$match[1] * 100 + (int)str_pad($match[2] ?? '', 2, '0');
    if ($minor <= 0) throw new DomainException('The recurring rate must be positive.');
    return $minor;
}

function pa_recurring_rate_money(int $minor): string
{
    if ($minor <= 0 || $minor > 999999999999) throw new DomainException('The recurring charge exceeds the supported amount.');
    return intdiv($minor, 100) . '.' . str_pad((string)($minor % 100), 2, '0', STR_PAD_LEFT);
}

function pa_recurring_service_period_amount(string $monthlyRate, int $count, string $unit): string
{
    if ($count !== 1 || !in_array($unit, ['month', 'year'], true)) {
        throw new DomainException('A monthly rate supports monthly or annual billing.');
    }
    return pa_recurring_rate_money(pa_recurring_rate_minor($monthlyRate) * ($unit === 'year' ? 12 : 1));
}

function pa_recurring_valid_date(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

/** No caller can shorten a period that has already been invoiced. */
function pa_recurring_change_boundary(array $service, string $today): string
{
    $boundary = (string)($service['next_invoice_date'] ?? '');
    if (!pa_recurring_valid_date($boundary) || $boundary < $today) {
        throw new DomainException('Generate outstanding scheduled invoices before changing this service, or set up a new service if it has no renewal date.');
    }
    if (($service['status'] ?? '') === 'ended') throw new DomainException('An ended service cannot be changed.');
    return $boundary;
}

/** Caller holds the contract and service row locks in a transaction. */
function pa_recurring_service_queue_change(PDO $pdo, array $service, array $values, bool $approved, ?string $signedDocument, ?int $actor, ?string $today = null, ?string $prorationOverride = null): int
{
    if (!$pdo->inTransaction()) throw new LogicException('Schedule changes require a transaction.');
    $boundary = pa_recurring_change_boundary($service, $today ?? date('Y-m-d'));
    $existing = $pdo->prepare("SELECT id FROM contract_recurring_service_changes WHERE recurring_service_id=? AND state IN ('pending','approved')");
    $existing->execute([$service['id']]);
    if ($existing->fetchColumn()) throw new DomainException('Cancel the existing scheduled change before replacing it.');
    // Renewal is the amendment's effective date. Its calendar anniversary is
    // independent: preserve it for rate-only changes, restart it for cadence changes.
    $sameCadence = (int)$values['billing_interval_count'] === (int)$service['billing_interval_count']
        && (string)$values['billing_interval_unit'] === (string)$service['billing_interval_unit']
        && (string)($values['rate_basis'] ?? 'per_period') === (string)($service['rate_basis'] ?? 'per_period');
    $values['billing_anchor_date'] = $sameCadence ? (string)($service['billing_anchor_date'] ?? $service['effective_from']) : $boundary;
    $values['effective_from'] = $boundary;
    $values['next_invoice_date'] = $boundary;
    if (!empty($values['effective_until']) && $values['effective_until'] < $boundary) {
        throw new DomainException('The service end date precedes the next renewal.');
    }
    pa_recurring_service_period_end($values, $boundary);
    $stmt = $pdo->prepare('INSERT INTO contract_recurring_service_changes (contract_id,recurring_service_id,effective_date,state,kind,old_values,new_values,signed_document_path,created_by,approved_at,proration_override) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute([(int)$service['contract_id'], (int)$service['id'], $boundary, $approved ? 'approved' : 'pending', pa_recurring_change_kind($service, $values),
        json_encode(pa_recurring_service_snapshot($service), JSON_THROW_ON_ERROR), json_encode($values, JSON_THROW_ON_ERROR),
        $signedDocument, $actor, $approved ? date('Y-m-d H:i:s') : null, $prorationOverride]);
    return (int)$pdo->lastInsertId();
}

/** Apply only at a service's next unbilled boundary, never on the edit date. */
function pa_recurring_service_apply_change(PDO $pdo, array $service): array
{
    if (!$pdo->inTransaction()) throw new LogicException('Schedule changes require a transaction.');
    $stmt = $pdo->prepare("SELECT * FROM contract_recurring_service_changes WHERE recurring_service_id=? AND state='approved' AND effective_date<=? ORDER BY effective_date,id LIMIT 1");
    $stmt->execute([$service['id'], $service['next_invoice_date']]);
    $change = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$change) return $service;
    if ($change['effective_date'] !== $service['next_invoice_date']) {
        throw new DomainException('The approved schedule change no longer matches the renewal date. Review the service before billing.');
    }
    $values = json_decode($change['new_values'], true, 32, JSON_THROW_ON_ERROR);
    $sameCadence = (int)$values['billing_interval_count'] === (int)$service['billing_interval_count']
        && (string)$values['billing_interval_unit'] === (string)$service['billing_interval_unit']
        && (string)($values['rate_basis'] ?? 'per_period') === (string)($service['rate_basis'] ?? 'per_period');
    $anchor = (string)($values['billing_anchor_date'] ?? ($sameCadence ? ($service['billing_anchor_date'] ?? $service['effective_from']) : $change['effective_date']));
    if (!pa_recurring_valid_date($anchor) || $anchor > $change['effective_date']) throw new DomainException('The approved schedule has an invalid calendar anchor.');
    $update = $pdo->prepare('UPDATE contract_recurring_services SET name=?,description=?,amount=?,billing_interval_count=?,billing_interval_unit=?,effective_from=?,effective_until=?,rate_basis=?,monthly_rate=?,billing_anchor_date=? WHERE id=? AND contract_id=?');
    $update->execute([$values['name'], $values['description'], $values['amount'], $values['billing_interval_count'], $values['billing_interval_unit'],
        $change['effective_date'], $values['effective_until'], $values['rate_basis'], $values['monthly_rate'], $anchor, $service['id'], $service['contract_id']]);
    $pdo->prepare("UPDATE contract_recurring_service_changes SET state='applied',applied_at=CURRENT_TIMESTAMP WHERE id=? AND state='approved'")->execute([$change['id']]);
    // Lifecycle/approval are current service state, not stale values from the proposal.
    $values['effective_from'] = $change['effective_date'];
    $values['billing_anchor_date'] = $anchor;
    return array_replace($service, array_intersect_key($values, array_flip(['name','description','amount','billing_interval_count','billing_interval_unit','effective_from','effective_until','rate_basis','monthly_rate','billing_anchor_date'])));
}

function pa_recurring_service_change_action(PDO $pdo, array $service, int $changeId, string $action, ?string $today = null): array
{
    if (!$pdo->inTransaction()) throw new LogicException('Schedule changes require a transaction.');
    $stmt = $pdo->prepare("SELECT * FROM contract_recurring_service_changes WHERE id=? AND recurring_service_id=? AND contract_id=? AND state IN ('pending','approved')");
    $stmt->execute([$changeId, $service['id'], $service['contract_id']]);
    $change = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$change) throw new DomainException('Scheduled change not found or already applied.');
    if ($action === 'approve_change') {
        if (pa_recurring_change_boundary($service, $today ?? date('Y-m-d')) !== $change['effective_date']) throw new DomainException('The renewal date has changed. Cancel this change and submit a new one.');
        $pdo->prepare("UPDATE contract_recurring_service_changes SET state='approved',approved_at=CURRENT_TIMESTAMP WHERE id=?")->execute([$changeId]);
    } elseif ($action === 'cancel_change') {
        $pdo->prepare("UPDATE contract_recurring_service_changes SET state='cancelled' WHERE id=?")->execute([$changeId]);
    } else {
        throw new DomainException('Invalid schedule change action.');
    }
    return $change;
}

/** Calendar coverage for one complete charge; no implicit proration or overrun. */
function pa_recurring_service_period_end(array $service, string $start): string
{
    $anchor = (string)($service['billing_anchor_date'] ?? $service['effective_from'] ?? $start);
    $end = pa_recurring_service_next_date($start, (int)$service['billing_interval_count'], (string)$service['billing_interval_unit'], $anchor);
    if (($service['rate_basis'] ?? 'per_period') === 'monthly' && !empty($service['effective_until'])) {
        $lastCoveredDay = (new DateTimeImmutable($end))->modify('-1 day')->format('Y-m-d');
        if ((string)$service['effective_until'] < $lastCoveredDay) {
            throw new DomainException('This billing period extends beyond the service end date. Extend the end date or choose a shorter billing frequency; no automatic proration is applied.');
        }
    }
    return $end;
}

/** What a queued change does at renewal: a higher amount on the same cadence is an upgrade. */
function pa_recurring_change_kind(array $service, array $values): string
{
    $sameCadence = (int)$values['billing_interval_count'] === (int)$service['billing_interval_count']
        && (string)$values['billing_interval_unit'] === (string)$service['billing_interval_unit']
        && (string)($values['rate_basis'] ?? 'per_period') === (string)($service['rate_basis'] ?? 'per_period');
    if (!$sameCadence) return 'interval';
    return pa_recurring_rate_minor((string)$values['amount']) > pa_recurring_rate_minor((string)$service['amount']) ? 'upgrade' : 'downgrade';
}

/** (new - old) x days remaining / days in the period, counting the change day as remaining; half-up to the cent. */
function pa_recurring_proration_minor(int $oldMinor, int $newMinor, string $periodStart, string $periodEnd, string $changeDate): int
{
    $days = static fn (string $from, string $to): int => (int)(new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->format('%r%a');
    $period = $days($periodStart, $periodEnd);
    $remaining = $days($changeDate, $periodEnd);
    if ($newMinor <= $oldMinor || $period <= 0 || $remaining <= 0 || $remaining > $period) return 0;
    return intdiv(2 * ($newMinor - $oldMinor) * $remaining + $period, 2 * $period);
}

/**
 * The span [today, renewal) of the current billed period that a proration may cover.
 * Null when that period was never billed (nothing to top up). Caller holds the service lock.
 * @return array{start:string,end:string,period_start:string}|null
 */
function pa_recurring_proration_span(PDO $pdo, array $service, string $today): ?array
{
    $end = (string)($service['next_invoice_date'] ?? '');
    $stmt = $pdo->prepare("SELECT c.coverage_start FROM recurring_invoice_coverage c JOIN invoices i ON i.id=c.invoice_id WHERE c.recurring_service_id=? AND c.source='period' AND c.coverage_end=? AND i.status<>'void' ORDER BY c.id DESC LIMIT 1");
    $stmt->execute([(int)$service['id'], $end]);
    $periodStart = $stmt->fetchColumn();
    if ($periodStart === false || $today >= $end) return null; // unbilled, or renewal day: nothing left to top up
    if ($today < (string)$periodStart) {
        throw new DomainException('Today falls outside the last billed period, so it cannot be prorated. Enter 0 as the prorated charge, or make the change once that period starts.');
    }
    $prorated = $pdo->prepare("SELECT c.id FROM recurring_invoice_coverage c JOIN invoices i ON i.id=c.invoice_id WHERE c.recurring_service_id=? AND c.source='proration' AND c.coverage_start<? AND c.coverage_end>? AND i.status<>'void' LIMIT 1");
    $prorated->execute([(int)$service['id'], $end, $today]);
    if ($prorated->fetchColumn()) {
        throw new DomainException('Part of this period already has a prorated charge. Void it, or enter 0 as the prorated charge.');
    }
    return ['start' => $today, 'end' => $end, 'period_start' => (string)$periodStart];
}

/** The charge owed now for an upgrade, or null. @return array{amount:string,start:string,end:string,description:string}|null */
function pa_recurring_upgrade_proration(PDO $pdo, array $service, array $values, string $today): ?array
{
    if (pa_recurring_change_kind($service, $values) !== 'upgrade') return null;
    $span = pa_recurring_proration_span($pdo, $service, $today);
    if ($span === null) return null;
    $minor = pa_recurring_proration_minor(pa_recurring_rate_minor((string)$service['amount']), pa_recurring_rate_minor((string)$values['amount']), $span['period_start'], $span['end'], $today);
    if ($minor <= 0) return null;
    $lastDay = (new DateTimeImmutable($span['end']))->modify('-1 day')->format('Y-m-d');
    return ['amount' => pa_recurring_rate_money($minor), 'start' => $span['start'], 'end' => $span['end'],
        'description' => 'Prorated upgrade ' . $service['amount'] . ' to ' . $values['amount'] . ' | Service period: ' . $span['start'] . ' through ' . $lastDay];
}

/** Records a proration as coverage so the same span is never charged twice. */
function pa_recurring_record_proration_coverage(PDO $pdo, array $service, int $invoiceId, string $amount, string $start, string $end): void
{
    $pdo->prepare("INSERT INTO recurring_invoice_coverage (recurring_service_id,invoice_id,coverage_start,coverage_end,rate_basis,monthly_rate,amount,schedule_snapshot,source) VALUES (?,?,?,?,?,?,?,?,'proration')")
        ->execute([(int)$service['id'], $invoiceId, $start, $end, (string)($service['rate_basis'] ?? 'per_period'), $service['monthly_rate'] ?? null, $amount, json_encode(pa_recurring_service_snapshot($service), JSON_THROW_ON_ERROR)]);
}

/** Money typed by staff: '' means calculate, otherwise a non-negative amount (0 skips the charge). */
function pa_recurring_proration_override(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') return null;
    if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $raw)) throw new DomainException('Enter the prorated charge as an amount with at most two decimal places, or 0 to skip it.');
    return number_format((float)$raw, 2, '.', '');
}

/**
 * Bills the proration for an approved change once: the typed override (or the one stored with
 * the change), else the calculated upgrade when the policy allows. A void earlier charge is
 * treated as absent. Returns the live proration invoice, or null when nothing is owed.
 */
function pa_recurring_bill_change_proration(PDO $pdo, array $service, array $change, array $appConfig, ?string $override, string $today, string $description = ''): ?int
{
    $previous = (int)($change['proration_invoice_id'] ?? 0);
    if ($previous > 0) {
        $status = $pdo->prepare('SELECT status FROM invoices WHERE id=?');
        $status->execute([$previous]);
        $current = $status->fetchColumn();
        if ($current !== false && $current !== 'void') return $previous;
    }
    $override ??= isset($change['proration_override']) ? (string)$change['proration_override'] : null;
    if ($override === null) {
        if (($appConfig['recurring_proration_policy'] ?? 'immediate_upgrade') !== 'immediate_upgrade') return null;
        $proration = pa_recurring_upgrade_proration($pdo, $service, json_decode((string)$change['new_values'], true, 32, JSON_THROW_ON_ERROR), $today);
        if ($proration === null) return null;
    } else {
        if (pricing_money_to_minor($override) <= 0) return null;
        $span = pa_recurring_proration_span($pdo, $service, $today);
        if ($span === null) {
            if ($today < (string)$service['next_invoice_date']) throw new DomainException('The current period has not been billed, so there is nothing to prorate.');
            return null;
        }
        $lastDay = (new DateTimeImmutable($span['end']))->modify('-1 day')->format('Y-m-d');
        $proration = ['amount' => pricing_minor_to_money(pricing_money_to_minor($override)), 'start' => $span['start'], 'end' => $span['end'],
            'description' => 'Prorated charge | Service period: ' . $span['start'] . ' through ' . $lastDay];
    }
    // The live charge owns the span; coverage of a voided charge goes with it.
    $pdo->prepare("DELETE c FROM recurring_invoice_coverage c JOIN invoices i ON i.id=c.invoice_id WHERE c.recurring_service_id=? AND c.source='proration' AND i.status='void'")->execute([(int)$service['id']]);
    $invoiceId = (int)generate_recurring_proration_invoice($pdo, (int)$service['contract_id'], (int)$service['id'], (float)$proration['amount'],
        trim($description) !== '' ? $description : $proration['description'], $appConfig, hash('sha256', 'recurring-proration-change:' . (int)$change['id'] . ':' . $previous));
    pa_recurring_record_proration_coverage($pdo, $service, $invoiceId, $proration['amount'], $proration['start'], $proration['end']);
    $pdo->prepare('UPDATE contract_recurring_service_changes SET proration_invoice_id=? WHERE id=?')->execute([$invoiceId, (int)$change['id']]);
    return $invoiceId;
}

/** A change cancelled before it takes effect takes its charge back: void it when unpaid, credit it when paid. */
function pa_recurring_undo_change_proration(PDO $pdo, array $change, array $appConfig, ?int $actor): void
{
    $invoiceId = (int)($change['proration_invoice_id'] ?? 0);
    if ($invoiceId <= 0) return;
    $stmt = $pdo->prepare('SELECT status,amount_paid,balance_due,currency FROM invoices WHERE id=? FOR UPDATE');
    $stmt->execute([$invoiceId]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
    $reason = 'Scheduled service change cancelled before it took effect';
    if ($invoice && $invoice['status'] !== 'void') {
        // amount_paid is already net of refunds; credits issued from this invoice are already given back.
        $paid = pricing_money_to_minor(number_format((float)$invoice['amount_paid'], 2, '.', ''));
        if ($paid > 0 && (float)$invoice['balance_due'] > 0.005) {
            throw new DomainException('The prorated invoice for this change is partly paid. Settle or refund it before cancelling the change.');
        }
        $credited = $pdo->prepare("SELECT COALESCE(SUM(original_amount),0) FROM client_credits WHERE source_invoice_id=? AND status<>'voided'");
        $credited->execute([$invoiceId]);
        $owed = $paid - pricing_money_to_minor(number_format((float)$credited->fetchColumn(), 2, '.', ''));
        if ($paid > 0 && $owed > 0) {
            $role = $pdo->prepare('SELECT role FROM users WHERE id=? AND is_disabled=0');
            $role->execute([(int)$actor]);
            if (!user_can($pdo, (int)$actor, 'billing.client_credits.manage', 0) && !in_array((string)$role->fetchColumn(), ['admin', 'owner'], true)) {
                throw new DomainException('Cancelling this change issues a credit for its paid prorated charge. Ask someone with client credit permission to cancel it.');
            }
            (new App\Services\ClientCreditLedgerService($pdo))->issueFromInvoice($invoiceId, pricing_minor_to_money($owed), (string)($invoice['currency'] ?: 'USD'), $reason, (int)$actor);
        } elseif ($paid <= 0) {
            invoice_void($pdo, $invoiceId, $appConfig, $reason, $actor);
        }
    }
    $pdo->prepare("DELETE FROM recurring_invoice_coverage WHERE invoice_id=? AND source='proration'")->execute([$invoiceId]);
}
