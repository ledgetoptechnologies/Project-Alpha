<?php
declare(strict_types=1);

// Document terms: a library of terms sets (one global default per kind, one per organization,
// one per client) and a snapshot on every document. A document with terms_snapshot=1 always
// prints its own `terms`. Older documents keep the exact lookup their page used before, until
// the first change to the global terms freezes them to what they show.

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

/** Settings text for a kind (blank Recurring/As-needed fall back to Standard). */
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

/** Create the global sets from settings when missing. Idempotent and race-safe (unique default_for). */
function pa_terms_seed_globals(PDO $pdo, array $appConfig): void
{
    $insert = $pdo->prepare('INSERT IGNORE INTO terms_sets (name, body, scope, default_for) VALUES (?,?,"global",?)');
    $standard = pa_terms_clean($appConfig['terms'] ?? '');
    foreach (PA_TERMS_KINDS as $kind => $name) {
        $body = $kind === 'regular' ? $standard : pa_terms_clean($appConfig[$kind . '_terms'] ?? '');
        if ($kind === 'regular' || ($body !== '' && $body !== $standard)) {
            $insert->execute([$name, $body, $kind]);
        }
    }
}

function pa_terms_project_text(PDO $pdo, string $projectCode): string
{
    if ($projectCode === '') {
        return '';
    }
    $stmt = $pdo->prepare('SELECT terms FROM project_meta WHERE project_code=?');
    $stmt->execute([$projectCode]);
    return trim((string)$stmt->fetchColumn());
}

/** A project's old Job Terms: the newest non-empty ones on the project or on any of its quotes or contracts. */
function pa_terms_project_text_for_project(PDO $pdo, int $projectId): string
{
    if ($projectId <= 0) {
        return '';
    }
    $stmt = $pdo->prepare('
        SELECT terms FROM project_meta
        WHERE TRIM(COALESCE(terms, "")) <> "" AND (project_id = ? OR project_code IN (
            SELECT project_code FROM quotes WHERE project_id = ? UNION SELECT project_code FROM contracts WHERE project_id = ?))
        ORDER BY updated_at DESC, id DESC LIMIT 1
    ');
    $stmt->execute([$projectId, $projectId, $projectId]);
    return trim((string)$stmt->fetchColumn());
}

/**
 * What a not-yet-frozen document printed before the library, per page:
 * project terms, then its own terms (recurring quotes never read theirs), then
 * on_demand_terms for as-needed quotes and invoices, then the Standard setting.
 * long_term_terms was never read.
 */
function pa_terms_legacy_text(PDO $pdo, array $appConfig, string $family, array $doc): string
{
    $type = (string)($doc[PA_TERMS_TABLES[$family][1]] ?? '');
    $text = pa_terms_project_text($pdo, (string)($doc['project_code'] ?? ''));
    if ($text === '' && !($family === 'quote' && $type === 'long_term')) {
        $text = trim((string)($doc['terms'] ?? ''));
    }
    if ($text === '' && $type === 'on_demand' && $family !== 'contract') {
        $text = trim((string)($appConfig['on_demand_terms'] ?? ''));
    }
    return $text !== '' ? $text : trim((string)($appConfig['terms'] ?? ''));
}

/** The terms a document prints. $family is quote, contract or invoice. */
function pa_terms_document_text(PDO $pdo, array $appConfig, string $family, array $doc): string
{
    if (!empty($doc['terms_snapshot'])) {
        return pa_terms_clean($doc['terms'] ?? '');
    }
    return pa_terms_legacy_text($pdo, $appConfig, $family, $doc);
}

/** True when a document's terms are not its kind's global default. */
function pa_terms_is_custom(PDO $pdo, array $appConfig, string $family, array $doc, string $text): bool
{
    $kind = pa_terms_kind($doc[PA_TERMS_TABLES[$family][1]] ?? null);
    return pa_terms_clean($text) !== pa_terms_global_text($pdo, $appConfig, $kind);
}

/**
 * Write each unfrozen document's current terms into the document itself. Run with the
 * settings as they are before any change to global terms; safe to repeat.
 */
function pa_terms_freeze_documents(PDO $pdo, array $appConfig): void
{
    foreach (PA_TERMS_TABLES as $family => [$table, $typeColumn]) {
        $rows = $pdo->query("SELECT id, project_code, terms, {$typeColumn} FROM {$table} WHERE terms_snapshot = 0")->fetchAll(PDO::FETCH_ASSOC);
        $update = $pdo->prepare("UPDATE {$table} SET terms = ?, terms_snapshot = 1 WHERE id = ? AND terms_snapshot = 0");
        foreach ($rows as $row) {
            $update->execute([pa_terms_legacy_text($pdo, $appConfig, $family, $row), (int)$row['id']]);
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

/**
 * @return list<array<string,mixed>> sets a document for this client may use: the client's,
 * its organization's (always the client's own organization), then global.
 */
function pa_terms_options(PDO $pdo, int $clientId): array
{
    $stmt = $pdo->prepare('
        SELECT id, name, body, scope, default_for FROM terms_sets
        WHERE archived_at IS NULL AND (scope = "global" OR (scope = "client" AND client_id = ?) OR (scope = "organization" AND organization_id = ?))
        ORDER BY CASE scope WHEN "client" THEN 0 WHEN "organization" THEN 1 ELSE 2 END, default_for IS NULL, name
    ');
    $stmt->execute([$clientId, pa_terms_client_org_id($pdo, $clientId)]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Starting terms for a new document: client set, organization set, project terms, then the
 * kind's global default. Null when there is nothing to go on (no settings and no library).
 * @return array{0:?int,1:string}|null [terms_set_id, terms]
 */
function pa_terms_default(PDO $pdo, array $appConfig, string $kind, int $clientId, string $projectCode = '', int $projectId = 0): ?array
{
    if ($appConfig) {
        pa_terms_seed_globals($pdo, $appConfig);
    }
    $options = pa_terms_options($pdo, $clientId);
    foreach (['client', 'organization'] as $scope) {
        foreach ($options as $set) {
            if ($set['scope'] === $scope) {
                return [(int)$set['id'], pa_terms_clean((string)$set['body'])];
            }
        }
    }
    $project = $projectCode !== '' ? pa_terms_project_text($pdo, $projectCode) : pa_terms_project_text_for_project($pdo, $projectId);
    if ($project !== '') {
        return [null, pa_terms_clean($project)];
    }
    $byKind = array_column(array_filter($options, static fn (array $s): bool => $s['scope'] === 'global'), null, 'default_for');
    $set = $byKind[$kind] ?? $byKind['regular'] ?? null;
    if ($set) {
        return [(int)$set['id'], pa_terms_clean((string)$set['body'])];
    }
    return $appConfig ? [null, pa_terms_setting_text($appConfig, $kind)] : null;
}

/**
 * Terms for a document being saved: the posted set and text when the editor sent them
 * (edited text is the document's own, with no set), otherwise the default.
 * @return array{0:?int,1:string}|null
 */
function pa_terms_from_post(PDO $pdo, array $appConfig, array $post, string $kind, int $clientId, string $projectCode = ''): ?array
{
    if (!array_key_exists('terms_text', $post)) {
        return pa_terms_default($pdo, $appConfig, $kind, $clientId, $projectCode);
    }
    $text = pa_terms_clean((string)$post['terms_text']);
    $setId = (int)($post['terms_set_id'] ?? 0);
    $set = array_column(pa_terms_options($pdo, $clientId), null, 'id')[$setId] ?? null;
    return [$set && pa_terms_clean((string)$set['body']) === $text ? $setId : null, $text];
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

/** Store terms on a just-saved document; null (nothing to go on) leaves it unfrozen. */
function pa_terms_store(PDO $pdo, string $family, int $id, ?array $terms): void
{
    if ($terms === null) {
        return;
    }
    [$table] = PA_TERMS_TABLES[$family];
    $pdo->prepare("UPDATE {$table} SET terms_set_id = ?, terms = ?, terms_snapshot = 1 WHERE id = ?")->execute([$terms[0], $terms[1], $id]);
}

/**
 * Settings saved new global terms: freeze documents to what they show now (with the old
 * settings), then make the library's global sets match the new text.
 */
function pa_terms_sync_globals(PDO $pdo, array $oldConfig, array $newConfig): void
{
    pa_terms_freeze_documents($pdo, $oldConfig);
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
