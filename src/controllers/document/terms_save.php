<?php
// Save a document's terms as its client's or organization's own set. Global sets change only in Settings.
require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../utils/acl.php';
require_once __DIR__ . '/../../utils/csrf.php';
require_once __DIR__ . '/../../utils/audit.php';
require_once __DIR__ . '/../../utils/document_terms.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
$fail = static function (int $code, string $message): void {
    http_response_code($code);
    echo json_encode(['error' => $message]);
    exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !csrf_validate()) {
    $fail(400, 'Invalid request.');
}
$userId = (int)($_SESSION['user']['id'] ?? 0);
$isAdmin = ($_SESSION['user']['role'] ?? '') === 'admin';
$scope = (string)($_POST['scope'] ?? '');
$clientId = (int)($_POST['client_id'] ?? 0);
if ($clientId <= 0 || !can_access_record($pdo, 'clients', $clientId, $userId)) {
    $fail(403, 'Choose a client first.');
}
$body = pa_terms_clean((string)($_POST['body'] ?? ''));
if ($body === '') {
    $fail(422, 'Terms are empty.');
}
$stmt = $pdo->prepare('SELECT c.name, c.organization_id, o.name AS organization_name FROM clients c LEFT JOIN organizations o ON o.id = c.organization_id WHERE c.id = ?');
$stmt->execute([$clientId]);
$client = $stmt->fetch(PDO::FETCH_ASSOC);
if ($scope === 'client') {
    if (!$isAdmin && !user_can($pdo, $userId, 'clients.edit', 0)) {
        $fail(403, 'You cannot edit this client.');
    }
    $ownerId = $clientId;
    $name = (string)$client['name'];
} elseif ($scope === 'organization' && !empty($client['organization_id'])) {
    if (!$isAdmin && !user_can($pdo, $userId, 'organizations.manage', 0)) {
        $fail(403, 'You cannot edit this organization.');
    }
    $ownerId = (int)$client['organization_id'];
    $name = (string)$client['organization_name'];
} else {
    $fail(422, 'This client has no organization.');
}
pa_terms_library_ensure($pdo, $appConfig);
$id = pa_terms_save_scoped($pdo, $scope, $ownerId, $name, $body, $userId);
audit_log($pdo, 'terms.saved', 'terms_set', $id, ['scope' => $scope, 'owner_id' => $ownerId]);
echo json_encode(['id' => $id]);
