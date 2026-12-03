<?php
// Terms sets a document for this client may use, and which one a new document starts with.
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../utils/acl.php';
require_once __DIR__ . '/../../utils/document_terms.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
$clientId = (int)($_GET['client_id'] ?? 0);
if ($clientId > 0 && !can_access_record($pdo, 'clients', $clientId, (int)($_SESSION['user']['id'] ?? 0))) {
    $clientId = 0;
}
$kind = pa_terms_kind($_GET['kind'] ?? null);
// Only a project this client may use (the same rule as the project picker).
require_once __DIR__ . '/../../utils/project_selection.php';
$projectId = (int)($_GET['project_id'] ?? 0);
if ($projectId > 0 && ($clientId <= 0 || !pa_project_is_active_for_client($pdo, $projectId, $clientId, (int)($_SESSION['user']['id'] ?? 0)))) {
    $projectId = 0;
}
$default = pa_terms_default($pdo, $appConfig, $kind, $clientId, '', $projectId);
$options = pa_terms_options($pdo, $clientId);
echo json_encode([
    'options' => array_map(static fn (array $set): array => ['id' => (int)$set['id'], 'name' => $set['name'], 'scope' => $set['scope'], 'body' => $set['body']], $options),
    'default_id' => $default[0] ?? null,
    'default_text' => $default[1] ?? '',
    'global' => pa_terms_global_text($pdo, $appConfig, $kind),
    'organization_id' => pa_terms_client_org_id($pdo, $clientId) ?: null,
]);
