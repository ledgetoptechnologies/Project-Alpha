-- Upgrade prorations are recorded as coverage beside the period they top up,
-- so the same span cannot be prorated twice. Queued changes say what they are.
ALTER TABLE recurring_invoice_coverage
    ADD COLUMN source ENUM('period','proration') NOT NULL DEFAULT 'period',
    DROP INDEX uq_ric_service_period,
    ADD UNIQUE KEY uq_ric_service_period (recurring_service_id,coverage_start,source);

ALTER TABLE contract_recurring_service_changes
    ADD COLUMN kind ENUM('upgrade','downgrade','interval') NULL;
