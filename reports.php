<?php
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/inventory.php';
require __DIR__ . '/includes/csv.php';

$me = require_permission('reports.view');

/* the selection: borrow date range, status and category */
$from = input('from', date('Y-01-01'));
$to = input('to', today());
$status = input('status', 'ALL');
$category = input('category', 'ALL');
$errors = [];
if (!is_valid_date($from)) $errors['from'] = 'Pick a start date.';
if (!is_valid_date($to)) $errors['to'] = 'Pick an end date.';
if (!$errors && $from > $to) $errors['to'] = 'The end date must be on or after the start date.';
if ($status !== 'ALL' && !isset(STATUS_LABELS[$status])) $status = 'ALL';

$rows = [];
if (!$errors) {
    $where = ['r.borrow_date BETWEEN ? AND ?'];
    $args = [$from, $to];
    if ($status === 'OVERDUE') {
        $where[] = "r.status = 'BORROWED' AND r.due_date < CURDATE()";
    } elseif ($status === 'BORROWED') {
        $where[] = "r.status = 'BORROWED' AND r.due_date >= CURDATE()";
    } elseif ($status !== 'ALL') {
        $where[] = 'r.status = ?';
        $args[] = $status;
    }
    if ($category !== 'ALL') {
        $where[] = 'e.category = ?';
        $args[] = $category;
    }
    $rows = db_all(REQUEST_SELECT . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY r.borrow_date, r.id', $args);
}

/* totals, computed from the same rows that are shown */
$totals = ['requests' => count($rows), 'units' => 0, 'late' => 0, 'by_status' => array_fill_keys(array_keys(STATUS_LABELS), 0)];
$byItem = [];
foreach ($rows as $r) {
    $totals['units'] += (int) $r['quantity'];
    $totals['by_status'][$r['display_status']]++;
    if ($r['returned_date'] && $r['returned_date'] > $r['due_date']) $totals['late']++;
    $byItem[$r['equipment_name']] = ($byItem[$r['equipment_name']] ?? 0) + (int) $r['quantity'];
}
arsort($byItem);

$selection = fmt_date($from) . ' – ' . fmt_date($to)
    . ($status !== 'ALL' ? ' · ' . STATUS_LABELS[$status] : ' · All statuses')
    . ($category !== 'ALL' ? ' · ' . $category : ' · All categories');

/* csv of exactly the rows on screen */
if (input('format') === 'csv' && !$errors) {
    log_activity('export', 'report', null, 'Exported borrowing report to CSV (' . count($rows) . ' rows, ' . $selection . ')');
    send_csv('labborrow-report-' . $from . '-to-' . $to . '.csv',
        ['Request ID', 'Borrower', 'ID number', 'Borrower type', 'Item code', 'Item', 'Category', 'Quantity', 'Purpose', 'Borrow date', 'Due date', 'Returned date', 'Status'],
        array_map(fn($r) => [$r['code'], $r['borrower_name'], $r['borrower_school_id'], $r['borrower_type'], $r['equipment_code'], $r['equipment_name'], $r['category'],
            $r['quantity'], $r['purpose'], $r['borrow_date'], $r['due_date'], $r['returned_date'] ?? '', STATUS_LABELS[$r['display_status']]], $rows));
}

$queryNow = http_build_query(['from' => $from, 'to' => $to, 'status' => $status, 'category' => $category]);

/* print view: plain page the browser can print or save as pdf */
if (input('format') === 'print' && !$errors) {
    log_activity('export', 'report', null, 'Opened print / PDF view of borrowing report (' . count($rows) . ' rows, ' . $selection . ')');
    require __DIR__ . '/includes/reports/print-view.php';
    exit;
}

$categories = distinct_values('category');
$page_title = 'Reports';
$active_nav = 'reports';
$page_styles = ['reports'];
require __DIR__ . '/includes/layout/header.php';
$err = fn($k) => '<p class="error" id="' . $k . '-error">' . e($errors[$k] ?? '') . '</p>';
$inv = fn($k) => isset($errors[$k]) ? ' aria-invalid="true" aria-describedby="' . $k . '-error"' : '';
?>
<div class="page-head">
  <div>
    <h1 class="page-title">Borrowing report</h1>
    <p class="page-lead">Requests whose borrow date falls in the range. Totals are counted from the rows below.</p>
  </div>
</div>

<form class="search report-filters" method="get" aria-label="Report selection" novalidate>
  <div class="filters">
    <div class="field">
      <label for="from">From</label>
      <input id="from" name="from" type="date" value="<?= e($from) ?>"<?= $inv('from') ?>>
      <?= $err('from') ?>
    </div>
    <div class="field">
      <label for="to">To</label>
      <input id="to" name="to" type="date" value="<?= e($to) ?>"<?= $inv('to') ?>>
      <?= $err('to') ?>
    </div>
    <div class="field">
      <label for="status">Status</label>
      <select id="status" name="status">
        <option value="ALL">All statuses</option>
        <?php foreach (STATUS_LABELS as $k => $label): ?><option value="<?= $k ?>"<?= selected($status, $k) ?>><?= $label ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label for="category">Category</label>
      <select id="category" name="category">
        <option value="ALL">All categories</option>
        <?php foreach ($categories as $c): ?><option<?= selected($category, $c['v']) ?>><?= e($c['v']) ?></option><?php endforeach; ?>
      </select>
    </div>
  </div>
  <div class="report-actions">
    <button type="submit" class="btn btn-primary"><?= icon('report') ?>Generate Report</button>
  </div>
</form>

<?php if (!$errors): ?>
  <section class="section report-summary" aria-labelledby="summary-title">
    <h2 id="summary-title" class="section-title">Summary <span class="muted report-selection"><?= e($selection) ?></span></h2>
    <div class="stats">
      <div class="stat"><p class="stat-label"><?= icon('requests') ?>Requests</p><p class="stat-value"><?= $totals['requests'] ?></p></div>
      <div class="stat"><p class="stat-label"><?= icon('equipment') ?>Units requested</p><p class="stat-value"><?= $totals['units'] ?></p></div>
      <div class="stat"><p class="stat-label"><?= icon('return') ?>Returned</p><p class="stat-value"><?= $totals['by_status']['RETURNED'] ?></p><p class="stat-note"><?= $totals['late'] ?> returned late</p></div>
      <div class="stat"<?= $totals['by_status']['OVERDUE'] ? ' data-tone="danger"' : '' ?>><p class="stat-label"><?= icon('danger') ?>Overdue now</p><p class="stat-value"><?= $totals['by_status']['OVERDUE'] ?></p></div>
      <div class="stat"><p class="stat-label"><?= icon('close') ?>Rejected</p><p class="stat-value"><?= $totals['by_status']['REJECTED'] ?></p></div>
    </div>
    <p class="report-status-line">
      <?php foreach ($totals['by_status'] as $s => $n): ?><span><?= badge($s) ?> <?= $n ?></span><?php endforeach; ?>
    </p>
  </section>

  <div class="report-actions report-exports">
    <a class="btn" href="reports.php?<?= e($queryNow) ?>&amp;format=print" target="_blank" rel="noopener"><?= icon('printer') ?>Print or Save as PDF</a>
    <a class="btn" href="reports.php?<?= e($queryNow) ?>&amp;format=csv"><?= icon('download') ?>Export CSV</a>
  </div>

  <?php if (!$rows): ?>
    <div class="empty">
      <?= icon('report') ?>
      <p><strong>No requests in this range.</strong></p>
      <p class="muted">Try a wider date range or All statuses.</p>
    </div>
  <?php else: ?>
    <table class="table">
      <caption class="visually-hidden">Requests in the report</caption>
      <thead>
        <tr>
          <th scope="col">Request</th>
          <th scope="col">Borrower</th>
          <th scope="col">Item</th>
          <th scope="col">Qty</th>
          <th scope="col">Dates</th>
          <th scope="col">Status</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td data-label="Request" class="mono"><a href="requests.php?action=view&amp;id=<?= (int) $r['id'] ?>"><?= e($r['code']) ?></a></td>
            <td data-label="Borrower"><?= e($r['borrower_name']) ?><span class="sub"><?= e($r['borrower_school_id'] . ' · ' . $r['borrower_type']) ?></span></td>
            <td data-label="Item"><?= e($r['equipment_name']) ?><span class="sub"><?= e($r['category']) ?></span></td>
            <td data-label="Qty"><?= (int) $r['quantity'] ?></td>
            <td data-label="Dates"><?= fmt_date($r['borrow_date']) ?><span class="sub">due <?= fmt_date($r['due_date']) ?><?= $r['returned_date'] ? ' · back ' . fmt_date($r['returned_date']) : '' ?></span></td>
            <td data-label="Status"><?= badge($r['display_status']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr>
          <th scope="row" colspan="3">Total</th>
          <td data-label="Units"><strong><?= $totals['units'] ?></strong></td>
          <td colspan="2"><?= $totals['requests'] ?> request<?= $totals['requests'] === 1 ? '' : 's' ?></td>
        </tr>
      </tfoot>
    </table>
  <?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout/footer.php'; ?>
