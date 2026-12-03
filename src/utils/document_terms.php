<?php
declare(strict_types=1);

// Document terms: a library of terms sets (global, per organization, per client) and a
// snapshot on every document. A document with terms_snapshot=1 always prints its own
// `terms`; older documents keep the previous live lookup until they are frozen.

const PA_TERMS_TABLES = ['quote' => ['quotes', 'quote_type'], 'contract' => ['contracts', 'contract_type'], 'invoice' => ['invoices', 'invoice_type']];
const PA_TERMS_KINDS = ['regular' => 'Standard', 'long_term' => 'Recurring', 'on_demand' => 'As-needed'];
const PA_TERMS_MAX = 20000;

function pa_terms_kind(?string $subtype): string
{
    return isset(PA_TERMS_KINDS[(string)$subtype]) ? (string)$subtype : 'regular';
}

function pa_terms_clean(?string $text): string
{
    return mb_substr(trim(str_replace("\r\n", "\n", (string)$text)), 0, PA_TERMS_MAX);
}

/** The settings-file text for a kind; the old fallback before the library existed. */
function pa_terms_setting_text(array $appConfig, string $kind): string
{
    $key = ['regular' => 'terms', 'long_term' => 'long_term_terms', 'on_demand' => 'on_demand_terms'][$kind];
    $text = pa_terms_clean($appConfig[$key] ?? '');
    return $text !== '' ? $text : pa_terms_clean($appConfig['terms'] ?? '');
}

/** @return array<string,array<string,mixed>> global default sets keyed by kind */
function pa_terms_global_defaults(PDO $pdo): array
{
    $rows = $pdo->query('SELECT * FROM terms_sets WHERE scope="global" AND default_for IS NOT NULL AND archived_at IS NULL')->fetchAll(PDO::FETCH_ASSOC);
    return array_column($rows, null, 'default_for');
}

/** Global default text for a kind: the library's default, else the Standard default, else settings. */
function pa_terms_global_text(PDO $pdo, array $appConfig, string $kind): string
{
    $defaults = pa_terms_global_defaults($pdo);
    $set = $defaults[$kind] ?? $defaults['regular'] ?? null;
    return $set ? (string)$set['body'] : pa_terms_setting_text($appConfig, $kind);
}

/** What a not-yet-frozen document shows: project terms, its own terms, then the kind's global terms. */
function pa_terms_legacy_text(PDO $pdo, array $appConfig, array $doc, string $kind): string
{
    $projectCode = (string)($doc['project_code'] ?? '');
    if ($projectCode !== '') {
        $stmt = $pdo->prepare('SELECT terms FROM project_meta WHERE project_code=?');
        $stmt->execute([$projectCode]);
        $projectTerms = pa_terms_clean((string)$stmt->fetchColumn());
        if ($projectTerms !== '') {
            return $projectTerms;
        }
    }
    $own = pa_terms_clean($doc['terms'] ?? '');
    return $own !== '' ? $own : pa_terms_global_text($pdo, $appConfig, $kind);
}

/** The terms a document prints. $family is quote, contract or invoice. */
function pa_terms_document_text(PDO $pdo, array $appConfig, string $family, array $doc): string
{
    $kind = pa_terms_kind($doc[PA_TERMS_TABLES[$family][1]] ?? null);
    if (!empty($doc['terms_snapshot'])) {
        return pa_terms_clean($doc['terms'] ?? '');
    }
    return pa_terms_legacy_text($pdo, $appConfig, $doc, $kind);
}

/** True when a document's terms are not its kind's global default. */
function pa_terms_is_custom(PDO $pdo, array $appConfig, string $family, array $doc, string $text): bool
{
    $kind = pa_terms_kind($doc[PA_TERMS_TABLES[$family][1]] ?? null);
    return $text !== pa_terms_global_text($pdo, $appConfig, $kind);
}

/**
 * Create the global sets from the settings file the first time, then freeze every
 * existing document to the terms it shows today. Safe to call repeatedly.
 */
function pa_terms_library_ensure(PDO $pdo, array $appConfig): void
{
    if ((int)$pdo->query('SELECT COUNT(*) FROM terms_sets WHERE scope="global"')->fetchColumn() > 0) {
        return;
    }
    $locked = (int)$pdo->query('SELECT GET_LOCK("pa_terms_library", 10)')->fetchColumn() === 1;
    try {
        if ((int)$pdo->query('SELECT COUNT(*) FROM terms_sets WHERE scope="global"')->fetchColumn() > 0) {
            return;
        }
        pa_terms_freeze_documents($pdo, $appConfig);
        $insert = $pdo->prepare('INSERT INTO terms_sets (name, body, scope, default_for) VALUES (?,?,"global",?)');
        $standard = pa_terms_clean($appConfig['terms'] ?? '');
        foreach (PA_TERMS_KINDS as $kind => $name) {
            $body = $kind === 'regular' ? $standard : pa_terms_clean($appConfig[$kind . '_terms'] ?? '');
            if ($kind === 'regular' || ($body !== '' && $body !== $standard)) {
                $insert->execute([$name, $body, $kind]);
            }
        }
    } finally {
        if ($locked) {
            $pdo->query('SELECT RELEASE_LOCK("pa_terms_library")');
        }
    }
}

/** Write each unfrozen document's current terms into the document itself. */
function pa_terms_freeze_documents(PDO $pdo, array $appConfig): void
{
    foreach (PA_TERMS_TABLES as $family => [$table, $typeColumn]) {
        $rows = $pdo->query("SELECT id, project_code, terms, {$typeColumn} FROM {$table} WHERE terms_snapshot = 0")->fetchAll(PDO::FETCH_ASSOC);
        $update = $pdo->prepare("UPDATE {$table} SET terms = ?, terms_snapshot = 1 WHERE id = ? AND terms_snapshot = 0");
        foreach ($rows as $row) {
            $update->execute([pa_terms_legacy_text($pdo, $appConfig, $row, pa_terms_kind($row[$typeColumn] ?? null)), (int)$row['id']]);
        }
    }
}

function pa_terms_client_org_id(PDO $pdo, int $clientId): int
{
    if ($clientId <= 0) {
        return 0;
    }
    $stmt = $pdo->prepare('SELECT COALESCE(organization_id, 0) FROM clients WHERE id=?');
    $stmt->execute([$clientId]);
    return (int)$stmt->fetchColumn();
}

/** @return list<array<string,mixed>> sets offered on a document for this client: client's, organization's, then global. */
function pa_terms_options(PDO $pdo, int $clientId, int $organizationId = 0): array
{
    $organizationId = $organizationId > 0 ? $organizationId : pa_terms_client_org_id($pdo, $clientId);
    $stmt = $pdo->prepare('
        SELECT id, name, body, scope, default_for FROM terms_sets
        WHERE archived_at IS NULL AND (scope = "global" OR (scope = "client" AND client_id = ?) OR (scope = "organization" AND organization_id = ?))
        ORDER BY FIELD(scope, "client", "organization", "global"), default_for IS NULL, name
    ');
    $stmt->execute([$clientId, $organizationId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Default set for a new document: client, then organization, then the kind's global default. */
function pa_terms_default_set(array $options, string $kind): ?array
{
    foreach (['client', 'organization'] as $scope) {
        foreach ($options as $set) {
            if ($set['scope'] === $scope) {
                return $set;
            }
        }
    }
    $fallback = null;
    foreach ($options as $set) {
        if (($set['default_for'] ?? null) === $kind) {
            return $set;
        }
        if (($set['default_for'] ?? null) === 'regular') {
            $fallback = $set;
        }
    }
    return $fallback;
}

/**
 * Terms for a document being saved: the posted set and text when the editor sent them,
 * otherwise the default for this client. Editing the text makes it the document's own
 * (no set). Project terms still win as the default when the project has them.
 * @return array{0:?int,1:string} [terms_set_id, terms]
 */
function pa_terms_from_post(PDO $pdo, array $appConfig, array $post, string $kind, int $clientId, int $organizationId = 0, string $projectCode = ''): array
{
    pa_terms_library_ensure($pdo, $appConfig);
    $options = array_column(pa_terms_options($pdo, $clientId, $organizationId), null, 'id');
    if (array_key_exists('terms_text', $post)) {
        $text = pa_terms_clean((string)$post['terms_text']);
        $setId = (int)($post['terms_set_id'] ?? 0);
        $set = $options[$setId] ?? null;
        return [$set && pa_terms_clean((string)$set['body']) === $text ? $setId : null, $text];
    }
    if ($projectCode !== '') {
        $stmt = $pdo->prepare('SELECT terms FROM project_meta WHERE project_code=?');
        $stmt->execute([$projectCode]);
        $projectTerms = pa_terms_clean((string)$stmt->fetchColumn());
        if ($projectTerms !== '') {
            return [null, $projectTerms];
        }
    }
    $set = pa_terms_default_set(array_values($options), $kind);
    return $set ? [(int)$set['id'], pa_terms_clean((string)$set['body'])] : [null, pa_terms_setting_text($appConfig, $kind)];
}

/** Save the text as a client's or organization's own set (one each); never touches global sets. */
function pa_terms_save_scoped(PDO $pdo, string $scope, int $ownerId, string $name, string $body, int $userId): int
{
    if (!in_array($scope, ['client', 'organization'], true) || $ownerId <= 0) {
        throw new InvalidArgumentException('Choose a client or organization.');
    }
    $column = $scope === 'client' ? 'client_id' : 'organization_id';
    $pdo->prepare("
        INSERT INTO terms_sets (name, body, scope, {$column}, created_by) VALUES (?,?,?,?,?)
        ON DUPLICATE KEY UPDATE name = VALUES(name), body = VALUES(body), archived_at = NULL, id = LAST_INSERT_ID(id)
    ")->execute([mb_substr(trim($name), 0, 120), pa_terms_clean($body), $scope, $ownerId, $userId ?: null]);
    return (int)$pdo->lastInsertId();
}

/** Copy one document's terms onto a document made from it (quote → contract → invoice). */
function pa_terms_copy(PDO $pdo, string $fromFamily, int $fromId, string $toFamily, int $toId, array $appConfig): void
{
    [$fromTable] = PA_TERMS_TABLES[$fromFamily];
    [$toTable] = PA_TERMS_TABLES[$toFamily];
    $stmt = $pdo->prepare("SELECT * FROM {$fromTable} WHERE id=?");
    $stmt->execute([$fromId]);
    $source = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$source) {
        return;
    }
    $pdo->prepare("UPDATE {$toTable} SET terms = ?, terms_set_id = ?, terms_snapshot = 1 WHERE id = ?")
        ->execute([pa_terms_document_text($pdo, $appConfig, $fromFamily, $source), $source['terms_set_id'] ?? null, $toId]);
}

/** Store terms on a just-saved document. */
function pa_terms_store(PDO $pdo, string $family, int $id, array $terms): void
{
    [$table] = PA_TERMS_TABLES[$family];
    $pdo->prepare("UPDATE {$table} SET terms_set_id = ?, terms = ?, terms_snapshot = 1 WHERE id = ?")->execute([$terms[0], $terms[1], $id]);
}

/**
 * Settings saved new global terms: freeze documents to what they show now (with the old
 * settings), then make the library's global sets match the new text.
 */
function pa_terms_sync_globals(PDO $pdo, array $oldConfig, array $newConfig): void
{
    pa_terms_library_ensure($pdo, $oldConfig);
    $standard = pa_terms_clean($newConfig['terms'] ?? '');
    $upsert = $pdo->prepare('INSERT INTO terms_sets (name, body, scope, default_for) VALUES (?,?,"global",?) ON DUPLICATE KEY UPDATE body = VALUES(body), archived_at = NULL');
    $drop = $pdo->prepare('DELETE FROM terms_sets WHERE scope = "global" AND default_for = ?');
    foreach (PA_TERMS_KINDS as $kind => $name) {
        $body = $kind === 'regular' ? $standard : pa_terms_clean($newConfig[$kind . '_terms'] ?? '');
        if ($kind === 'regular' || $body !== '') {
            $upsert->execute([$name, $body, $kind]);
        } else {
            $drop->execute([$kind]);
        }
    }
}
