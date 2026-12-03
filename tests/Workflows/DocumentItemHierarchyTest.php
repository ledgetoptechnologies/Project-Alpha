<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/utils/invoice_item_hierarchy.php';

final class DocumentItemHierarchyTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach (['quote_items', 'contract_items'] as $table) {
            $this->pdo->exec("CREATE TABLE {$table} (id INTEGER PRIMARY KEY AUTOINCREMENT, item TEXT, parent_item_id INTEGER NULL)");
        }
    }

    private function insert(string $table, string $item): int
    {
        $this->pdo->prepare("INSERT INTO {$table} (item) VALUES (?)")->execute([$item]);
        return (int)$this->pdo->lastInsertId();
    }

    /** @return array<string,?int> item => parent item name */
    private function tree(string $table): array
    {
        $rows = $this->pdo->query("SELECT c.item, p.item AS parent FROM {$table} c LEFT JOIN {$table} p ON p.id = c.parent_item_id ORDER BY c.id")->fetchAll(PDO::FETCH_KEY_PAIR);
        return $rows;
    }

    public function testFormRowsLinkSubItemsToTheirSavedParentOnly(): void
    {
        $posted = [
            ['item' => '2D Map', 'row_key' => 'docItem_0', 'parent_key' => ''],
            ['item' => 'Additional acres', 'row_key' => 'docItem_2', 'parent_key' => 'docItem_0'],
            ['item' => 'Nested try', 'row_key' => 'docItem_3', 'parent_key' => 'docItem_2'],
            ['item' => 'Orphan', 'row_key' => 'docItem_4', 'parent_key' => 'docItem_9'],
            ['item' => 'Photo package', 'row_key' => '', 'parent_key' => ''],
        ];
        $saved = [];
        foreach ($posted as $row) {
            document_item_track($this->pdo, 'quote_items', $this->insert('quote_items', $row['item']), $row, $saved);
        }

        self::assertSame([
            '2D Map' => null,
            'Additional acres' => '2D Map',
            'Nested try' => null,
            'Orphan' => null,
            'Photo package' => null,
        ], $this->tree('quote_items'));
    }

    public function testCopiesKeepTheHierarchyOnTheNewDocument(): void
    {
        $source = [
            ['id' => 41, 'parent_item_id' => null, 'item' => '2D Map'],
            ['id' => 42, 'parent_item_id' => 41, 'item' => 'Additional acres'],
            ['id' => 43, 'parent_item_id' => null, 'item' => 'Photo package'],
        ];
        $saved = [];
        foreach ($source as $row) {
            document_item_track($this->pdo, 'contract_items', $this->insert('contract_items', $row['item']), document_item_copy_keys($row), $saved);
        }

        self::assertSame(['2D Map' => null, 'Additional acres' => '2D Map', 'Photo package' => null], $this->tree('contract_items'));
    }

    public function testUnknownTablesAreRefused(): void
    {
        $saved = [];
        $this->expectException(InvalidArgumentException::class);
        document_item_track($this->pdo, 'users', 1, ['row_key' => 'x', 'parent_key' => ''], $saved);
    }

    public function testRenderedSubItemsAreIndentedBehindAConnector(): void
    {
        self::assertStringContainsString('border-left:2px solid', document_item_name_style(['parent_item_id' => 5]));
        self::assertSame('', document_item_name_style(['parent_item_id' => null]));
        self::assertStringNotContainsString('border-top', document_item_row_style(['parent_item_id' => 5]));
    }
}
