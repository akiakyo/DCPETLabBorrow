<?php
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/accounts.php';

$me = require_login();
$errors = [];
$photoError = null;
$form = $me;

/* post: new profile photo */
if (is_post() && input('action') === 'photo') {
    check_csrf();
    [$path, $photoError] = save_avatar($_FILES['photo'] ?? [], (int) $me['id']);
    if ($path) {
        db_run('UPDATE users SET photo_path = ? WHERE id = ?', [$path, $me['id']]);
        delete_avatar($me['photo_path']);
        $logId = log_activity('update', 'user', (int) $me['id'], $me['full_name'] . ' changed their profile photo');
        log_changes($logId, ['Profile photo' => [$me['photo_path'] ? basename($me['photo_path']) : '', basename($path)]]);
        flash('success', 'Your new photo was saved.');
        redirect('account.php');
    }
}

/* post: remove photo, back to initials */
if (is_post() && input('action') === 'remove_photo') {
    check_csrf();
    if ($me['photo_path']) {
        db_run('UPDATE users SET photo_path = NULL WHERE id = ?', [$me['id']]);
        delete_avatar($me['photo_path']);
        $logId = log_activity('update', 'user', (int) $me['id'], $me['full_name'] . ' removed their profile photo');
        log_changes($logId, ['Profile photo' => [basename($me['photo_path']), '']]);
        flash('success', 'Your photo was removed.');
    }
    redirect('account.php');
}

/* post: details and password */
if (is_post() && input('action') === 'details') {
    check_csrf();
    $d = read_user_form();
    // id, role, type and status stay as they are; only staff change those
    $d['school_id'] = $me['school_id'];
    $d['role'] = $me['role'];
    $d['borrower_type'] = $me['borrower_type'];
    $errors = validate_user_form($d, (int) $me['id'], false);
    if ($d['password'] !== '' && !password_verify((string) ($_POST['current_password'] ?? ''), $me['password_hash'])) {
        $errors['current_password'] = 'Your current password is not correct.';
    }
    if ($errors) {
        $form = array_merge($me, $d);
    } else {
        $changes = diff_fields($me, $d, ['full_name' => 'Full name', 'email' => 'Email']);
        if ($d['password'] !== '') $changes['Password'] = ['(hidden)', 'Changed by owner'];
        $pdo = db();
        $pdo->beginTransaction();
        db_run('UPDATE users SET full_name = ?, email = ? WHERE id = ?', [$d['full_name'], $d['email'], $me['id']]);
        if ($d['password'] !== '') {
            db_run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($d['password'], PASSWORD_DEFAULT), $me['id']]);
        }
        $logId = log_activity('update', 'user', (int) $me['id'], $d['full_name'] . ' updated their own account' . ($changes ? ' (' . implode(', ', array_keys($changes)) . ')' : ' (no changes)'));
        log_changes($logId, $changes);
        $pdo->commit();
        flash('success', $changes ? 'Your account was saved.' : 'Nothing changed.');
        redirect('account.php');
    }
}

$page_title = 'My Account';
$active_nav = 'account';
$page_styles = ['account'];
require __DIR__ . '/includes/layout/header.php';
?>
<div class="page-head">
  <div>
    <h1 class="page-title">My account</h1>
    <p class="page-lead">Your ID number and role are set by the lab office.</p>
  </div>
</div>

<section class="photo-section" aria-labelledby="photo-title">
  <h2 id="photo-title" class="visually-hidden">Profile photo</h2>
  <?= avatar_html($me, 'avatar-xl') ?>
  <div class="photo-actions">
    <form method="post" enctype="multipart/form-data" class="photo-form" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="photo">
      <label for="photo" class="field-label">Profile photo</label>
      <input id="photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp"<?= $photoError ? ' aria-invalid="true" aria-describedby="photo-error"' : '' ?>>
      <p class="hint">JPG, PNG or WebP, up to 2 MB. It shows next to your name.</p>
      <p class="error" id="photo-error"><?= e($photoError ?? '') ?></p>
      <div class="button-row">
        <button type="submit" class="btn btn-primary"><?= icon('camera') ?>Upload Photo</button>
      </div>
    </form>
    <?php if ($me['photo_path']): ?>
      <form method="post" class="inline-form" data-confirm="Your initials will show instead of your photo." data-confirm-title="Remove your photo?" data-confirm-label="Remove">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="remove_photo">
        <button type="submit" class="btn btn-tertiary">Remove Photo</button>
      </form>
    <?php endif; ?>
  </div>
</section>

<form method="post" class="form" novalidate>
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="details">
  <fieldset class="form-section">
    <legend>Profile</legend>
    <div class="form-fields">
    <div class="field">
      <span class="field-label">ID number</span>
      <p class="static-value mono"><?= e($me['school_id']) ?></p>
    </div>
    <div class="field">
      <span class="field-label">Role</span>
      <p class="static-value"><?= e(ROLE_LABELS[$me['role']]) ?> · <?= e($me['borrower_type']) ?></p>
    </div>
    <div class="field">
      <label for="full_name">Full name</label>
      <input id="full_name" name="full_name" value="<?= e($form['full_name']) ?>"<?= invalid_attr($errors, 'full_name') ?>>
      <?= field_error($errors, 'full_name') ?>
    </div>
    <div class="field">
      <label for="email">Email</label>
      <input id="email" name="email" type="email" value="<?= e($form['email']) ?>"<?= invalid_attr($errors, 'email') ?>>
      <?= field_error($errors, 'email') ?>
    </div>
  </div>
  </fieldset>
  <fieldset class="form-section">
    <legend>Change password <span class="optional">(optional)</span></legend>
    <div class="form-fields">
    <div class="field">
      <label for="current_password">Current password</label>
      <input id="current_password" name="current_password" type="password" autocomplete="current-password"<?= invalid_attr($errors, 'current_password') ?>>
      <?= field_error($errors, 'current_password') ?>
    </div>
    <div class="field">
      <label for="password">New password</label>
      <input id="password" name="password" type="password" autocomplete="new-password"<?= invalid_attr($errors, 'password') ?>>
      <?= field_error($errors, 'password') ?>
    </div>
    <div class="field">
      <label for="password_confirm">Confirm new password</label>
      <input id="password_confirm" name="password_confirm" type="password" autocomplete="new-password"<?= invalid_attr($errors, 'password_confirm') ?>>
      <?= field_error($errors, 'password_confirm') ?>
    </div>
  </div>
  </fieldset>
  <div class="form-actions">
    <button type="submit" class="btn btn-primary"><?= icon('check') ?>Save Changes</button>
  </div>
</form>
<?php require __DIR__ . '/includes/layout/footer.php'; ?>
