<?php
// src/views/pages/settings/terms.php
?>
<fieldset style="border:1px solid #eee;border-radius:8px;padding:12px;margin-top:16px">
  <legend style="padding:0 6px;color:var(--muted)">Document Validity</legend>
  <label style="margin-bottom:8px;display:block">
    <div style="margin-bottom:6px">Documents Valid for (days)</div>
    <input type="number" min="0" name="documents_valid_days" value="<?php echo htmlspecialchars((string)($appConfig['documents_valid_days'] ?? 14)); ?>" style="width:120px;padding:10px;border-radius:8px;border:1px solid #ddd">
    <div style="margin-top:6px;color:var(--muted);font-size:13px">Number of days public document links remain valid.</div>
  </label>
</fieldset>

<?php
require_once __DIR__ . '/../../../utils/document_terms.php';
$termsScoped = [];
try {
    $termsScoped = $pdo->query('SELECT t.scope, t.name, t.updated_at FROM terms_sets t WHERE t.scope <> "global" AND t.archived_at IS NULL ORDER BY t.scope, t.name')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { /* terms_sets not migrated yet */ }
?>
<fieldset style="border:1px solid #eee;border-radius:8px;padding:12px;margin-top:16px">
  <legend style="padding:0 6px;color:var(--muted)">Default terms</legend>
  <label class="field" style="display:block;margin-bottom:12px"><span class="label">Standard</span>
    <textarea name="terms" rows="10" class="input"><?php echo htmlspecialchars($appConfig['terms'] ?? ''); ?></textarea>
  </label>
  <label class="field" style="display:block;margin-bottom:12px"><span class="label">Recurring <small>(blank uses Standard)</small></span>
    <textarea name="long_term_terms" rows="8" class="input"><?php echo htmlspecialchars($appConfig['long_term_terms'] ?? ''); ?></textarea>
  </label>
  <label class="field" style="display:block"><span class="label">As-needed <small>(blank uses Standard)</small></span>
    <textarea name="on_demand_terms" rows="6" class="input"><?php echo htmlspecialchars($appConfig['on_demand_terms'] ?? ''); ?></textarea>
  </label>
</fieldset>

<fieldset style="border:1px solid #eee;border-radius:8px;padding:12px;margin-top:16px">
  <legend style="padding:0 6px;color:var(--muted)">Client and organization terms</legend>
  <?php if (!$termsScoped): ?>
    <p style="margin:0;color:var(--muted);font-size:13px">None yet. Save them from the Terms card on any document.</p>
  <?php else: ?>
    <table class="table" style="width:100%">
      <thead><tr><th>For</th><th>Name</th><th>Updated</th></tr></thead>
      <tbody>
      <?php foreach ($termsScoped as $set): ?>
        <tr><td><?php echo $set['scope'] === 'client' ? 'Client' : 'Organization'; ?></td><td><?php echo htmlspecialchars((string)$set['name']); ?></td><td><?php echo htmlspecialchars((string)$set['updated_at']); ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</fieldset>
