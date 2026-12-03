<?php
// Terms card for the document editors. Set before including:
// $termsFamily (quote|contract|invoice), $termsKind (regular|long_term|on_demand),
// $termsClientId (0 when none yet), $termsDoc (the saved document row, or null when new).
require_once __DIR__ . '/../../utils/document_terms.php';
require_once __DIR__ . '/../../utils/csrf.php';

$termsDoc = $termsDoc ?? null;
$termsKind = pa_terms_kind($termsKind ?? null);
$termsClientId = (int)($termsClientId ?? 0);
if ($termsDoc) {
    pa_terms_seed_globals($pdo, $appConfig);
    $termsText = pa_terms_document_text($pdo, $appConfig, $termsFamily, $termsDoc);
    $termsSetId = (int)($termsDoc['terms_set_id'] ?? 0);
} else {
    [$termsSetId, $termsText] = pa_terms_default($pdo, $appConfig, $termsKind, $termsClientId, '', (int)($termsProjectId ?? 0));
}
$termsOptions = pa_terms_options($pdo, $termsClientId);
$termsById = array_column($termsOptions, null, 'id');
if (!isset($termsById[$termsSetId]) || pa_terms_clean((string)$termsById[$termsSetId]['body']) !== $termsText) {
    $termsSetId = 0;
}
$termsGlobal = pa_terms_global_text($pdo, $appConfig, $termsKind);
$termsScopeLabel = ['client' => 'Client', 'organization' => 'Organization', 'global' => 'Default'];
$termsEsc = static fn ($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<section class="card terms-picker" data-terms-picker <?php echo $termsDoc ? '' : 'data-new '; ?>data-kind="<?php echo $termsEsc($termsKind); ?>" data-client-id="<?php echo $termsClientId ?: ''; ?>" data-csrf="<?php echo $termsEsc(csrf_token()); ?>" aria-labelledby="termsPickerHeading">
  <div class="terms-picker__head">
    <h3 class="card-title" id="termsPickerHeading">Terms</h3>
    <span class="badge badge-warning" data-terms-custom <?php echo $termsText === $termsGlobal ? 'hidden' : ''; ?>>Differs from default</span>
  </div>
  <label class="field"><span class="label">Terms set</span>
    <select class="input" name="terms_set_id" data-terms-select>
      <option value="">Custom for this document</option>
      <?php foreach ($termsOptions as $set): ?>
        <option value="<?php echo (int)$set['id']; ?>" <?php echo (int)$set['id'] === $termsSetId ? 'selected' : ''; ?>><?php echo $termsEsc($termsScopeLabel[$set['scope']] . ': ' . $set['name']); ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label class="field"><span class="label">Terms text</span>
    <textarea class="input" name="terms_text" rows="8" maxlength="<?php echo PA_TERMS_MAX; ?>" data-terms-text><?php echo $termsEsc($termsText); ?></textarea>
  </label>
  <div class="terms-picker__save">
    <span class="label">Save as default for</span>
    <button type="button" class="btn btn-sm" data-terms-save="client">This client</button>
    <button type="button" class="btn btn-sm" data-terms-save="organization" hidden>This organization</button>
    <span role="status" data-terms-status></span>
  </div>
  <script type="application/json" data-terms-data><?php echo json_encode(['options' => array_map(static fn (array $s): array => ['id' => (int)$s['id'], 'body' => $s['body']], $termsOptions), 'global' => $termsGlobal, 'organization_id' => pa_terms_client_org_id($pdo, $termsClientId) ?: null], JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
</section>
