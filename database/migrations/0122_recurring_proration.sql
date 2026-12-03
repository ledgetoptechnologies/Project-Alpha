-- Upgrade prorations are recorded as coverage beside the period they top up,
-- so the same span cannot be prorated twice. Queued changes say what they are,
-- keep a staff override until approval, and remember the charge they billed.
-- Each step checks first: an early draft of this change ran as 0121 on test databases.
SET @proration_sql=IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='recurring_invoice_coverage' AND column_name='source')=0,'ALTER TABLE recurring_invoice_coverage ADD COLUMN source ENUM(''period'',''proration'') NOT NULL DEFAULT ''period'', DROP INDEX uq_ric_service_period, ADD UNIQUE KEY uq_ric_service_period (recurring_service_id,coverage_start,source)','SELECT 1');
PREPARE proration_stmt FROM @proration_sql; EXECUTE proration_stmt; DEALLOCATE PREPARE proration_stmt;
SET @proration_sql=IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='contract_recurring_service_changes' AND column_name='kind')=0,'ALTER TABLE contract_recurring_service_changes ADD COLUMN kind ENUM(''upgrade'',''downgrade'',''interval'') NULL','SELECT 1');
PREPARE proration_stmt FROM @proration_sql; EXECUTE proration_stmt; DEALLOCATE PREPARE proration_stmt;
SET @proration_sql=IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='contract_recurring_service_changes' AND column_name='proration_override')=0,'ALTER TABLE contract_recurring_service_changes ADD COLUMN proration_override DECIMAL(12,2) NULL','SELECT 1');
PREPARE proration_stmt FROM @proration_sql; EXECUTE proration_stmt; DEALLOCATE PREPARE proration_stmt;
SET @proration_sql=IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='contract_recurring_service_changes' AND column_name='proration_invoice_id')=0,'ALTER TABLE contract_recurring_service_changes ADD COLUMN proration_invoice_id INT NULL','SELECT 1');
PREPARE proration_stmt FROM @proration_sql; EXECUTE proration_stmt; DEALLOCATE PREPARE proration_stmt;
