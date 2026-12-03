<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/migrations/migration_lib.php';
require_once dirname(__DIR__, 2) . '/src/utils/document_terms.php';

/** Terms library against migrated MySQL; everything runs in one rolled-back transaction. */
final class DocumentTermsDatabaseTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        try {
            $this->pdo = migration_connection();
            $this->pdo->query('SELECT terms_snapshot FROM quotes LIMIT 0');
        } catch (Throwable) {
            self::markTestSkipped('Migrated MySQL is required for the terms library tests.');
        }
        $this->pdo->beginTransaction();
        $this->pdo->exec('DELETE FROM terms_sets');
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private function quote(int $clientId, ?string $terms = null): int
    {
        $this->pdo->prepare('INSERT INTO quotes (client_id, status, quote_type, terms) VALUES (?, "draft", "regular", ?)')->execute([$clientId, $terms]);
        return (int)$this->pdo->lastInsertId();
    }

    private function row(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM quotes WHERE id=?');
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function testIssuedDocumentsKeepTheirTermsAndClientTermsNeverTouchTheDefault(): void
    {
        $this->pdo->exec("INSERT INTO clients (name,email) VALUES ('Synthetic terms client','never-send@example.invalid')");
        $client = (int)$this->pdo->lastInsertId();
        $old = ['terms' => 'Old standard terms'];
        $issued = $this->quote($client);
        self::assertSame('Old standard terms', pa_terms_document_text($this->pdo, $old, 'quote', $this->row($issued)));

        // Editing the default in Settings freezes what existing documents already show.
        $new = ['terms' => "New standard terms", 'long_term_terms' => ''];
        pa_terms_sync_globals($this->pdo, $old, $new);
        self::assertSame('Old standard terms', pa_terms_document_text($this->pdo, $new, 'quote', $this->row($issued)));
        self::assertSame('New standard terms', pa_terms_global_text($this->pdo, $new, 'long_term'), 'blank recurring terms fall back to Standard');
        self::assertTrue(pa_terms_is_custom($this->pdo, $new, 'quote', $this->row($issued), 'Old standard terms'));

        // A new document starts with the default; once the client has its own set, with that.
        [$setId, $text] = pa_terms_from_post($this->pdo, $new, [], 'regular', $client);
        self::assertSame('New standard terms', $text);
        $clientSet = pa_terms_save_scoped($this->pdo, 'client', $client, 'Synthetic terms client', "Client terms\r\nline two", 0);
        self::assertSame('New standard terms', pa_terms_global_text($this->pdo, $new, 'regular'));
        self::assertSame([$clientSet, "Client terms\nline two"], pa_terms_from_post($this->pdo, $new, [], 'regular', $client));
        self::assertSame($clientSet, pa_terms_save_scoped($this->pdo, 'client', $client, 'Renamed', 'Client terms v2', 0), 'one set per client');

        // Posted text: an unchanged set keeps its id, edited text is the document's own.
        self::assertSame([$clientSet, 'Client terms v2'], pa_terms_from_post($this->pdo, $new, ['terms_set_id' => $clientSet, 'terms_text' => "Client terms v2\r\n"], 'regular', $client));
        self::assertSame([null, 'Edited'], pa_terms_from_post($this->pdo, $new, ['terms_set_id' => $clientSet, 'terms_text' => 'Edited'], 'regular', $client));

        $draft = $this->quote($client);
        pa_terms_store($this->pdo, 'quote', $draft, [null, 'Edited']);
        $copy = $this->quote($client);
        pa_terms_copy($this->pdo, 'quote', $draft, 'quote', $copy, $new);
        self::assertSame('Edited', pa_terms_document_text($this->pdo, $new, 'quote', $this->row($copy)));
        pa_terms_sync_globals($this->pdo, $new, ['terms' => 'Third']);
        self::assertSame('Edited', pa_terms_document_text($this->pdo, $new, 'quote', $this->row($copy)));
    }

    public function testGlobalSetsCannotBeSavedThroughTheScopedPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        pa_terms_save_scoped($this->pdo, 'global', 1, 'x', 'y', 0);
    }
}
