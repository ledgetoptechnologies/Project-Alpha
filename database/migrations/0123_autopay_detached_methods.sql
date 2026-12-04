-- AutoPay removes a client's saved Stripe payment method once no authorization
-- or unfinished payment uses it. This records when that happened, so it is done once.
SET @autopay_sql=IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='autopay_enrollments' AND column_name='payment_method_detached_at')=0,'ALTER TABLE autopay_enrollments ADD COLUMN payment_method_detached_at DATETIME NULL','SELECT 1');
PREPARE autopay_stmt FROM @autopay_sql; EXECUTE autopay_stmt; DEALLOCATE PREPARE autopay_stmt;
