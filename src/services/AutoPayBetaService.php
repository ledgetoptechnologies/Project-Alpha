<?php

require_once __DIR__ . '/../utils/autopay_beta.php';

/**
 * Older internal interface, kept for its tests. The AutoPay feature itself lives in
 * src/utils/autopay_*.php; see docs/admin/autopay.md.
 */
interface AutoPayBetaProcessorInterface
{
    public function schedule(array $authorization, array $invoice): string;
}

/**
 * Every public method is protected by the AutoPay guard.
 */
final class AutoPayBetaService
{
    private AutoPayBetaProcessorInterface $processor;

    public function __construct(AutoPayBetaProcessorInterface $processor)
    {
        require_autopay_beta();
        $this->processor = $processor;
    }

    public function schedule(array $authorization, array $invoice): string
    {
        require_autopay_beta();
        return $this->processor->schedule($authorization, $invoice);
    }
}
