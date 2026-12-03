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

    private function client(?int $organizationId = null): int
    {
        $this->pdo->prepare("INSERT INTO clients (name,email,organization_id) VALUES ('Synthetic terms client','never-send@example.invalid',?)")->execute([$organizationId]);
        return (int)$this->pdo->lastInsertId();
    }

    private function doc(string $family, int $clientId, string $type, ?string $terms, string $projectCode = ''): int
    {
        [$table, $typeColumn] = PA_TERMS_TABLES[$family];
        $this->pdo->prepare("INSERT INTO {$table} (client_id, status, {$typeColumn}, terms, project_code) VALUES (?, 'draft', ?, ?, ?)")->execute([$clientId, $type, $terms, $projectCode ?: null]);
        return (int)$this->pdo->lastInsertId();
    }

    private function printed(string $family, int $id, array $config): string
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ' . PA_TERMS_TABLES[$family][0] . ' WHERE id=?');
        $stmt->execute([$id]);
        return pa_terms_document_text($this->pdo, $config, $family, $stmt->fetch(PDO::FETCH_ASSOC));
    }

    public function testFreezeKeepsExactlyWhatEachKindOfDocumentPrintedBefore(): void
    {
        $client = $this->client();
        $old = ['terms' => 'Standard', 'long_term_terms' => 'Recurring (never printed)', 'on_demand_terms' => 'As-needed'];
        $this->pdo->prepare('INSERT INTO project_meta (project_code, client_id, terms) VALUES (?,?,?)')->execute(['SYN-TERMS-1', $client, 'Project terms']);
        $docs = [
            'recurring quote ignores its own terms' => ['quote', 'long_term', 'Own', '', 'Standard'],
            'as-needed quote' => ['quote', 'on_demand', null, '', 'As-needed'],
            'standard quote with its own terms' => ['quote', 'regular', 'Own', '', 'Own'],
            'project terms come first' => ['quote', 'regular', 'Own', 'SYN-TERMS-1', 'Project terms'],
            'signed recurring contract' => ['contract', 'long_term', 'Signed text', '', 'Signed text'],
            'recurring contract without terms' => ['contract', 'long_term', null, '', 'Standard'],
            'as-needed contract' => ['contract', 'on_demand', null, '', 'Standard'],
            'as-needed invoice' => ['invoice', 'on_demand', null, '', 'As-needed'],
            'recurring invoice' => ['invoice', 'long_term', null, '', 'Standard'],
        ];
        $ids = [];
        foreach ($docs as $label => [$family, $type, $terms, $code, $expected]) {
            $ids[$label] = $this->doc($family, $client, $type, $terms, $code);
            self::assertSame($expected, $this->printed($family, $ids[$label], $old), $label . ' before');
        }
        $new = ['terms' => 'New standard', 'long_term_terms' => 'New recurring', 'on_demand_terms' => 'New as-needed'];
        pa_terms_sync_globals($this->pdo, $old, $new);
        $this->pdo->prepare('UPDATE project_meta SET terms=? WHERE project_code=?')->execute(['Changed project terms', 'SYN-TERMS-1']);
        foreach ($docs as $label => [$family, , , , $expected]) {
            self::assertSame($expected, $this->printed($family, $ids[$label], $new), $label . ' after');
        }

        // A document saved by a path that never snapshotted is still frozen by the next settings change.
        $missed = $this->doc('quote', $client, 'regular', null);
        self::assertSame('New standard', $this->printed('quote', $missed, $new));
        pa_terms_sync_globals($this->pdo, $new, ['terms' => 'Third']);
        self::assertSame('New standard', $this->printed('quote', $missed, ['terms' => 'Third']));
    }

    public function testNewDocumentsTakeClientThenOrganizationThenProjectThenDefault(): void
    {
        $this->pdo->exec("INSERT INTO organizations (name) VALUES ('Synthetic terms org')");
        $org = (int)$this->pdo->lastInsertId();
        $client = $this->client($org);
        $config = ['terms' => 'Standard', 'long_term_terms' => 'Recurring'];
        $this->pdo->prepare('INSERT INTO project_meta (project_code, client_id, terms) VALUES (?,?,?)')->execute(['SYN-TERMS-2', $client, 'Project terms']);

        self::assertSame('Standard', pa_terms_default($this->pdo, $config, 'regular', $client)[1]);
        self::assertSame('Recurring', pa_terms_default($this->pdo, $config, 'long_term', $client)[1]);
        self::assertSame([null, 'Project terms'], pa_terms_default($this->pdo, $config, 'regular', $client, 'SYN-TERMS-2'));
        $orgSet = pa_terms_save_scoped($this->pdo, 'organization', $org, 'Org', 'Org terms', 0);
        self::assertSame([$orgSet, 'Org terms'], pa_terms_default($this->pdo, $config, 'regular', $client, 'SYN-TERMS-2'));
        $clientSet = pa_terms_save_scoped($this->pdo, 'client', $client, 'Client', 'Client terms', 0);
        self::assertSame([$clientSet, 'Client terms'], pa_terms_default($this->pdo, $config, 'long_term', $client, 'SYN-TERMS-2'));
        self::assertSame(['Client terms', 'Org terms', 'Recurring', 'Standard'], array_column(pa_terms_options($this->pdo, $client), 'body'));
        self::assertSame('Standard', pa_terms_global_text($this->pdo, $config, 'regular'), 'saving client and organization terms leaves the default alone');

        // With no settings and no library there is nothing to snapshot.
        $this->pdo->exec('DELETE FROM terms_sets');
        self::assertNull(pa_terms_default($this->pdo, [], 'regular', $this->client()));
    }

    public function testAProjectPickedOnTheNewPageBringsItsOldJobTerms(): void
    {
        $client = $this->client();
        $config = ['terms' => 'Standard'];
        $this->pdo->prepare("INSERT INTO projects (client_id, name, status) VALUES (?, 'Synthetic terms project', 'active')")->execute([$client]);
        $project = (int)$this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO quotes (client_id, status, quote_type, project_id, project_code) VALUES (?, "draft", "regular", ?, ?)')->execute([$client, $project, 'SYN-TERMS-3']);
        $this->pdo->prepare('INSERT INTO project_meta (project_code, client_id, terms) VALUES (?,?,?)')->execute(['SYN-TERMS-3', $client, 'Old job terms']);

        self::assertSame('Standard', pa_terms_default($this->pdo, $config, 'regular', $client)[1]);
        self::assertSame([null, 'Old job terms'], pa_terms_default($this->pdo, $config, 'regular', $client, '', $project));
        $clientSet = pa_terms_save_scoped($this->pdo, 'client', $client, 'Client', 'Client terms', 0);
        self::assertSame([$clientSet, 'Client terms'], pa_terms_default($this->pdo, $config, 'regular', $client, '', $project), 'client terms still come first');
    }

    public function testGlobalSetsCannotBeSavedThroughTheScopedPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        pa_terms_save_scoped($this->pdo, 'global', 1, 'x', 'y', 0);
    }
}
