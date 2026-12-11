<?php
require __DIR__ . '/includes/auth.php';

$me = require_login();

if (is_post() && input('action') === 'read_all') {
    check_csrf();
    $count = db_run('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0', [$me['id']]);
    flash('success', $count ? 'Marked ' . $count . ' notification' . ($count === 1 ? '' : 's') . ' as read.' : 'Everything was already read.');
    redirect('notifications.php');
}

// opening one marks it read, then goes to its request
if (input('open') !== '') {
    $n = db_one('SELECT * FROM notifications WHERE id = ? AND user_id = ?', [(int) input('open'), $me['id']]);
    if (!$n) {
        flash('error', 'That notification no longer exists.');
        redirect('notifications.php');
    }
    db_run('UPDATE notifications SET is_read = 1 WHERE id = ?', [$n['id']]);
    redirect($n['request_id'] ? 'requests.php?action=view&id=' . (int) $n['request_id'] : 'notifications.php');
}

$show = input('show') === 'unread' ? 'unread' : 'all';
$page = max(1, (int) input('page', 1));
$where = 'WHERE user_id = ?' . ($show === 'unread' ? ' AND is_read = 0' : '');
$total = (int) db_value("SELECT COUNT(*) FROM notifications $where", [$me['id']]);
$pages = max(1, (int) ceil($total / 20));
$page = min($page, $pages);
$rows = db_all("SELECT * FROM notifications $where ORDER BY id DESC LIMIT 20 OFFSET " . (($page - 1) * 20), [$me['id']]);

$page_title = 'Notifications';
$active_nav = 'notifications';
$page_styles = ['notifications'];
require __DIR__ . '/includes/layout/header.php';
$unreadNow = unread_notifications((int) $me['id']);
?>
<div class="page-head">
  <div>
    <h1 class="page-title">Notifications</h1>
    <p class="page-lead"><?= can('requests.process') ? 'New requests from borrowers and updates on your own requests.' : 'Updates on your requests, plus reminders before and after an item is due.' ?></p>
  </div>
  <?php if ($unreadNow): ?>
    <form method="post" class="inline-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="read_all">
      <button type="submit" class="btn"><?= icon('check') ?>Mark All as Read</button>
    </form>
  <?php endif; ?>
</div>

<nav class="tabs" aria-label="Show">
  <a href="notifications.php"<?= $show === 'all' ? ' aria-current="page"' : '' ?>>All</a>
  <a href="notifications.php?show=unread"<?= $show === 'unread' ? ' aria-current="page"' : '' ?>>Unread<?= $unreadNow ? ' (' . $unreadNow . ')' : '' ?></a>
</nav>

<?php if (!$rows): ?>
  <div class="empty">
    <?= icon('bell') ?>
    <p><strong><?= $show === 'unread' ? 'You’re all caught up.' : 'No notifications yet.' ?></strong></p>
    <p class="muted">You’ll see approvals, returns and due-date reminders here.</p>
  </div>
<?php else: ?>
  <ul class="rows notice-list">
    <?php foreach ($rows as $n): ?>
      <li class="<?= $n['is_read'] ? '' : 'is-unread' ?>">
        <a class="row-link" href="notifications.php?open=<?= (int) $n['id'] ?>">
          <span class="notice-dot" aria-hidden="true"></span>
          <span class="row-main">
            <span class="row-title"><?= e(NOTIFICATION_TYPES[$n['type']] ?? 'Update') ?><?= $n['is_read'] ? '' : '<span class="visually-hidden"> (unread)</span>' ?></span>
            <span class="notice-text"><?= e($n['message']) ?></span>
            <span class="sub"><?= fmt_datetime($n['created_at']) ?></span>
          </span>
          <?= icon('next', 'chev') ?>
        </a>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php if ($pages > 1): ?>
    <nav class="pagination" aria-label="Pages">
      <?php if ($page > 1): ?><a class="btn btn-tertiary" href="<?= e(query_with(['page' => $page - 1])) ?>"><?= icon('back') ?>Newer</a><?php endif; ?>
      <span>Page <?= $page ?> of <?= $pages ?></span>
      <?php if ($page < $pages): ?><a class="btn btn-tertiary" href="<?= e(query_with(['page' => $page + 1])) ?>">Older<?= icon('next') ?></a><?php endif; ?>
    </nav>
  <?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout/footer.php'; ?>
