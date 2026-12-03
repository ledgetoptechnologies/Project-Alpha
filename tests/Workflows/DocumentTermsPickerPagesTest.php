<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Every editor that renders the Terms card also loads its script, New invoices included. */
final class DocumentTermsPickerPagesTest extends TestCase
{
    public function testEditorsLoadThePickerWhereverTheCardRenders(): void
    {
        $root = dirname(__DIR__, 2) . '/src/views/pages/';
        $new = (string)file_get_contents($root . 'document/new.php');
        $scripts = substr($new, strrpos($new, '<?php endif; ?>', strpos($new, 'document-new.js')));
        self::assertStringContainsString('terms-picker.js', $scripts, 'loaded after the invoice/other branch closes, so New invoices get it too');
        foreach (['quote/quotes-edit.php', 'contract/contracts-edit.php', 'invoice/invoices-edit.php'] as $page) {
            $source = (string)file_get_contents($root . $page);
            self::assertStringContainsString('components/terms_picker.php', $source, $page);
            self::assertStringContainsString('terms-picker.js', $source, $page);
            self::assertStringNotContainsString('name="project_terms"', $source, $page . ' no longer edits project terms');
        }
    }
}
