<?php
declare(strict_types=1);

/** Keep each child beside its invoice's top-level item, without changing amounts. */
function invoice_items_in_display_order(array $items): array
{
    $roots = [];
    foreach ($items as $item) {
        if (empty($item['parent_item_id'])) {
            $roots[(int)$item['id']] = true;
        }
    }

    $topLevel = [];
    $children = [];
    foreach ($items as $item) {
        $parentId = (int)($item['parent_item_id'] ?? 0);
        if (isset($roots[$parentId])) {
            $children[$parentId][] = $item;
        } else {
            $item['parent_item_id'] = null;
            $topLevel[] = $item;
        }
    }

    $ordered = [];
    foreach ($topLevel as $item) {
        $ordered[] = $item;
        foreach ($children[(int)$item['id']] ?? [] as $child) {
            $ordered[] = $child;
        }
    }
    return $ordered;
}

/** The editor's row key and parent key for posted row $i (empty strings when absent). */
function document_item_keys(int $i): array
{
    $key = static fn (string $name): string => substr(preg_replace('/[^A-Za-z0-9_:-]/', '', (string)($_POST[$name][$i] ?? '')), 0, 64);
    return ['row_key' => $key('item_key'), 'parent_key' => $key('item_parent_key')];
}

/**
 * Call after inserting an item row: remembers top-level rows by key and links a
 * sub-item to its saved parent. One level only; a sub-item whose parent was not
 * saved stays top-level. $keys holds row_key/parent_key (form rows) or
 * document_item_copy_keys() of the source row (copies).
 */
function document_item_track(PDO $pdo, string $table, int $newId, array $keys, array &$saved): void
{
    $rowKey = (string)($keys['row_key'] ?? '');
    $parentKey = (string)($keys['parent_key'] ?? '');
    if (!in_array($table, ['quote_items', 'contract_items', 'invoice_items'], true)) {
        throw new InvalidArgumentException('Unknown item table');
    }
    if ($parentKey !== '' && isset($saved[$parentKey])) {
        $pdo->prepare("UPDATE {$table} SET parent_item_id = ? WHERE id = ?")->execute([$saved[$parentKey], $newId]);
    } elseif ($rowKey !== '') {
        $saved[$rowKey] = $newId;
    }
}

/** Copy keys for a source item row read with its id and parent_item_id. */
function document_item_copy_keys(array $source): array
{
    return [
        'row_key' => isset($source['id']) ? 'id:' . (int)$source['id'] : '',
        'parent_key' => !empty($source['parent_item_id']) ? 'id:' . (int)$source['parent_item_id'] : '',
    ];
}

/** Row style for a rendered item: a sub-item drops the divider and gets a light band, so it reads as part of the item above. */
function document_item_row_style(array $item): string
{
    return !empty($item['parent_item_id']) ? 'background:#f8fafc' : 'border-top:1px solid #f3f4f6';
}

/** Name style for a rendered item: a sub-item is indented behind a connector rule (inline so dompdf keeps it). */
function document_item_name_style(array $item): string
{
    return !empty($item['parent_item_id']) ? 'margin-left:14px;padding-left:10px;border-left:2px solid #94a3b8;font-weight:500;color:#374151' : '';
}
