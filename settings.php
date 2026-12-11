<?php
require __DIR__ . '/includes/auth.php';

$me = require_permission('settings.manage');
$errors = [];
$form = [];
foreach (SETTING_RULES as $key => $rule) {
    $form[$key] = setting($key);
}

if (is_post()) {
    check_csrf();
    $before = $form;
    foreach (SETTING_RULES as $key => $rule) {
        $value = input($key);
        $form[$key] = $value;
        if (!ctype_digit((string) $value) || (int) $value < $rule['min'] || (int) $value > $rule['max']) {
            $errors[$key] = 'Enter a whole number from ' . $rule['min'] . ' to ' . $rule['max'] . '.';
        }
    }
    if (!$errors) {
        $labels = array_map(fn($r) => $r['label'], SETTING_RULES);
        $changes = diff_fields($before, array_map('intval', $form), $labels);
        if ($changes) {
            $pdo = db();
            $pdo->beginTransaction();
            foreach (SETTING_RULES as $key => $rule) {
                db_run('INSERT INTO settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)
                        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)',
                    [$key, (string) (int) $form[$key], $me['id']]);
            }
            $logId = log_activity('update', 'settings', null, 'Changed lab settings (' . implode(', ', array_keys($changes)) . ')');
            log_changes($logId, $changes);
            $pdo->commit();
            flash('success', 'Settings saved. They apply to new requests right away.');
        } else {
            flash('info', 'Nothing changed.');
        }
        redirect('settings.php');
    }
}

$updated = db_one('SELECT s.updated_at, u.full_name FROM settings s LEFT JOIN users u ON u.id = s.updated_by WHERE s.updated_by IS NOT NULL ORDER BY s.updated_at DESC LIMIT 1');
$history = attach_changes(db_all(
    "SELECT a.*, u.full_name, u.role FROM activity_log a LEFT JOIN users u ON u.id = a.user_id WHERE a.entity_type = 'settings' ORDER BY a.id DESC LIMIT 10"
));

$page_title = 'Settings';
$active_nav = 'settings';
require __DIR__ . '/includes/layout/header.php';
$err = fn($k) => '<p class="error" id="' . $k . '-error">' . e($errors[$k] ?? '') . '</p>';
$inv = fn($k) => isset($errors[$k]) ? ' aria-invalid="true" aria-describedby="' . $k . '-error"' : '';
?>
<div class="page-head">
  <div>
    <h1 class="page-title">Settings</h1>
    <p class="page-lead">Lab rules for borrowing. Changes apply to new and edited requests; requests already filed keep their dates.
      <?php if ($updated): ?><span class="sub">Last changed by <?= e($updated['full_name']) ?> on <?= fmt_datetime($updated['updated_at']) ?>.</span><?php endif; ?></p>
  </div>
</div>

<?php if ($errors): ?>
  <div class="flash flash-error" role="alert"><?= icon('danger') ?><p>Please fix the highlighted setting<?= count($errors) > 1 ? 's' : '' ?> below.</p></div>
<?php endif; ?>

<form method="post" class="form" novalidate>
  <?= csrf_field() ?>
  <fieldset class="form-section">
    <legend>Borrowing rules</legend>
    <div class="form-fields">
      <?php foreach (SETTING_RULES as $key => $rule): ?>
        <div class="field">
          <label for="<?= $key ?>"><?= e($rule['label']) ?> <span class="optional">(<?= e($rule['unit']) ?>)</span></label>
          <input id="<?= $key ?>" name="<?= $key ?>" type="number" inputmode="numeric" min="<?= $rule['min'] ?>" max="<?= $rule['max'] ?>" value="<?= e($form[$key]) ?>"<?= $inv($key) ?>>
          <p class="hint"><?= e($rule['hint']) ?> Default <?= $rule['default'] ?>, allowed <?= $rule['min'] ?>–<?= $rule['max'] ?>.</p>
          <?= $err($key) ?>
        </div>
      <?php endforeach; ?>
    </div>
  </fieldset>
  <div class="form-actions">
    <button type="submit" class="btn btn-primary"><?= icon('check') ?>Save Settings</button>
  </div>
</form>

<section class="section" aria-labelledby="history-title">
  <h2 id="history-title" class="section-title"><?= icon('history') ?>Recent changes</h2>
  <?php if (!$history): ?>
    <p class="muted">The settings still have their default values.</p>
  <?php else: ?>
    <ol class="timeline">
      <?php foreach ($history as $h): ?>
        <li>
          <time datetime="<?= e($h['created_at']) ?>"><?= fmt_datetime($h['created_at']) ?></time>
          <span><?= e($h['summary']) ?>
            <span class="sub"><?= e($h['full_name'] ?? 'Guest') ?></span>
            <?= render_changes($h['changes']) ?></span>
        </li>
      <?php endforeach; ?>
    </ol>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/includes/layout/footer.php'; ?>
