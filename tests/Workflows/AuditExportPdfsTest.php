<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/utils/document_pdf.php';

/** Income audit export: "Document PDFs" puts one PDF per document under pdfs/ and lists them in the MANIFEST. */
final class AuditExportPdfsTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        if (!class_exists(ZipArchive::class)) {
            self::markTestSkipped('zip extension required.');
        }
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'audit_pdf_test_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->tmpDir . '/*') ?: []);
        @rmdir($this->tmpDir);
    }

    /** @return array{0:list<string>,1:string,2:string|false} zip entry names, MANIFEST section, pdfs/I-9002.pdf */
    private function export(array $documents): array
    {
        $zipPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'audit.zip';
        $zip = new ZipArchive();
        self::assertTrue($zip->open($zipPath, ZipArchive::CREATE));
        $zip->addFromString('audit_report.csv', "csv\n");
        // Stub renderer (no Dompdf): one document is broken.
        $section = document_pdf_add_to_zip($zip, $this->tmpDir, $documents, static function (string $type, int $id, string $label): string {
            if ($id === 13) {
                throw new RuntimeException('view failed');
            }
            return "%PDF-1.7 {$type} {$id} {$label}";
        });
        self::assertTrue($zip->close());
        $zip->open($zipPath);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $first = $zip->getFromName('pdfs/I-9002.pdf');
        $zip->close();
        return [$names, $section, $first];
    }

    public function testPdfsRequestedAddsOneEntryPerDocumentAndManifestLines(): void
    {
        [$names, $section, $first] = $this->export([
            ['type' => 'invoice', 'id' => 11, 'label' => 'I-9002'],
            ['type' => 'contract', 'id' => 12, 'label' => 'LTC-9005'],
            ['type' => 'invoice', 'id' => 13, 'label' => 'LTI-9007'],
            ['type' => 'contract', 'id' => 14, 'label' => 'LTC-9005'],
        ]);

        self::assertSame(['audit_report.csv', 'pdfs/I-9002.pdf', 'pdfs/LTC-9005.pdf', 'pdfs/LTC-9005_contract14.pdf'], $names);
        self::assertSame('%PDF-1.7 invoice 11 I-9002', $first);
        self::assertStringContainsString("DOCUMENT PDFS (3 of 4):\n- pdfs/I-9002.pdf\n- pdfs/LTC-9005.pdf\n- pdfs/LTC-9005_contract14.pdf\n", $section);
        self::assertStringContainsString("SKIPPED PDFS (not in this zip):\n- LTI-9007: view failed\n", $section);
    }

    public function testPdfsNotRequestedAddsNothing(): void
    {
        [$names, $section] = $this->export([]);

        self::assertSame(['audit_report.csv'], $names);
        self::assertSame('', $section);
        $controller = (string)file_get_contents(dirname(__DIR__, 2) . '/src/controllers/financial/audit_export.php');
        self::assertStringContainsString('if ($includePdfs) {', $controller);
        self::assertStringContainsString('document_pdf_attachment($pdo, $appConfig, $type, $id, $label)', $controller);
    }
}
