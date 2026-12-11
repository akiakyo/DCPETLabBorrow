<?php
// field-level audit trail: which field changed, from what, to what

// compares two rows and returns [field label => [old, new]] for the fields listed
function diff_fields(array $before, array $after, array $labels): array
{
    $changes = [];
    foreach ($labels as $field => $label) {
        $old = isset($before[$field]) ? trim((string) $before[$field]) : '';
        $new = isset($after[$field]) ? trim((string) $after[$field]) : '';
        if ($old !== $new) {
            $changes[$label] = [$old, $new];
        }
    }
    return $changes;
}

function log_changes(int $activityId, array $changes): void
{
    foreach ($changes as $label => [$old, $new]) {
        db_run(
            'INSERT INTO audit_changes (activity_id, field_name, old_value, new_value) VALUES (?, ?, ?, ?)',
            [$activityId, mb_substr($label, 0, 40), $old === '' ? null : mb_substr($old, 0, 255), $new === '' ? null : mb_substr($new, 0, 255)]
        );
    }
}

// activity entries for one record, newest first, each with its field changes
function record_history(string $entityType, int $entityId): array
{
    $rows = db_all(
        'SELECT a.*, u.full_name, u.role FROM activity_log a LEFT JOIN users u ON u.id = a.user_id
         WHERE a.entity_type = ? AND a.entity_id = ? ORDER BY a.id DESC',
        [$entityType, $entityId]
    );
    return attach_changes($rows);
}

function attach_changes(array $rows): array
{
    if (!$rows) return $rows;
    $ids = array_column($rows, 'id');
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $byActivity = [];
    foreach (db_all("SELECT * FROM audit_changes WHERE activity_id IN ($marks) ORDER BY id", $ids) as $c) {
        $byActivity[$c['activity_id']][] = $c;
    }
    foreach ($rows as &$row) {
        $row['changes'] = $byActivity[$row['id']] ?? [];
    }
    return $rows;
}

// shared markup for the change list under a log entry
function render_changes(array $changes): string
{
    if (!$changes) return '';
    $html = '<dl class="changes">';
    foreach ($changes as $c) {
        $html .= '<div><dt>' . e($c['field_name']) . '</dt><dd><del>' . e($c['old_value'] ?? '(empty)') . '</del>'
            . '<span class="changes-arrow" aria-label="changed to">→</span><ins>' . e($c['new_value'] ?? '(empty)') . '</ins></dd></div>';
    }
    return $html . '</dl>';
}
