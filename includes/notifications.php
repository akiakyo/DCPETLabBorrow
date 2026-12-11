<?php
require_once __DIR__ . '/app-settings.php';

const NOTIFICATION_TYPES = [
    'new_request' => 'New request',
    'approved' => 'Approved',
    'rejected' => 'Rejected',
    'released' => 'Released',
    'returned' => 'Returned',
    'due_soon' => 'Due soon',
    'overdue' => 'Overdue',
];

// insert ignore: a reminder with the same dedupe key is only sent once
function notify(int $userId, ?int $requestId, string $type, string $message, ?string $dedupeKey = null): void
{
    db_run(
        'INSERT IGNORE INTO notifications (user_id, request_id, type, message, dedupe_key) VALUES (?, ?, ?, ?, ?)',
        [$userId, $requestId, $type, mb_substr($message, 0, 255), $dedupeKey]
    );
}

// every active lab staff account except the one who did the action
function notify_staff(int $requestId, string $message, int $exceptUserId): void
{
    $staff = db_all("SELECT id FROM users WHERE role IN ('admin','super_admin') AND is_active = 1 AND archived_at IS NULL AND id <> ?", [$exceptUserId]);
    foreach ($staff as $s) {
        notify((int) $s['id'], $requestId, 'new_request', $message);
    }
}

// due-soon and overdue reminders are made when the borrower opens any page
function sync_reminders(int $userId): void
{
    $soon = setting('due_soon_days');
    $rows = db_all(
        "SELECT r.id, r.code, r.due_date, e.name FROM borrow_requests r JOIN equipment e ON e.id = r.equipment_id
         WHERE r.user_id = ? AND r.status = 'BORROWED' AND r.due_date <= CURDATE() + INTERVAL ? DAY",
        [$userId, $soon]
    );
    foreach ($rows as $r) {
        if ($r['due_date'] < today()) {
            notify($userId, (int) $r['id'], 'overdue',
                $r['code'] . ': ' . $r['name'] . ' was due on ' . fmt_date($r['due_date']) . '. Please return it to the lab.',
                'overdue:' . $r['id'] . ':' . $r['due_date']);
        } elseif ($soon > 0) {
            $days = days_between(today(), $r['due_date']);
            notify($userId, (int) $r['id'], 'due_soon',
                $r['code'] . ': ' . $r['name'] . ' is due ' . ($days === 0 ? 'today' : ($days === 1 ? 'tomorrow' : 'in ' . $days . ' days')) . ' (' . fmt_date($r['due_date']) . ').',
                'due:' . $r['id'] . ':' . $r['due_date']);
        }
    }
}

function unread_notifications(int $userId): int
{
    return (int) db_value('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$userId]);
}
