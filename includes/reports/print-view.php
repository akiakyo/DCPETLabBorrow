<?php
// standalone print layout, uses $rows, $totals, $byItem, $selection, $queryNow from reports.php
?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Borrowing Report <?= e($from . ' to ' . $to) ?> · <?= e(APP_NAME) ?></title>
  <link rel="icon" href="img/logo.svg" type="image/svg+xml">
  <link rel="stylesheet" href="css/app/report-print.css">
</head>
<body>
  <div class="print-toolbar">
    <a href="reports.php?<?= e($queryNow) ?>">Back to Report</a>
    <button type="button" id="print-now">Print or Save as PDF</button>
  </div>

  <header class="doc-head">
    <div>
      <p class="doc-org">DCPET Laboratories · <?= e(APP_NAME) ?></p>
      <h1>Borrowing Report</h1>
      <p class="doc-meta"><?= e($selection) ?></p>
    </div>
    <p class="doc-meta doc-right">Generated <?= e(date('M j, Y g:i A')) ?><br>by <?= e(current_user()['full_name']) ?></p>
  </header>

  <section class="doc-summary" aria-label="Summary">
    <div><span>Requests</span><strong><?= $totals['requests'] ?></strong></div>
    <div><span>Units requested</span><strong><?= $totals['units'] ?></strong></div>
    <?php foreach ($totals['by_status'] as $s => $n): ?>
      <div><span><?= e(STATUS_LABELS[$s]) ?></span><strong><?= $n ?></strong></div>
    <?php endforeach; ?>
    <div><span>Returned late</span><strong><?= $totals['late'] ?></strong></div>
  </section>

  <?php if (!$rows): ?>
    <p class="doc-empty">No requests match this selection.</p>
  <?php else: ?>
    <table>
      <thead>
        <tr><th>#</th><th>Request</th><th>Borrower</th><th>Item</th><th class="num">Qty</th><th>Borrowed</th><th>Due</th><th>Returned</th><th>Status</th></tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $i => $r): ?>
          <tr>
            <td class="num"><?= $i + 1 ?></td>
            <td class="mono"><?= e($r['code']) ?></td>
            <td><?= e($r['borrower_name']) ?><br><small><?= e($r['borrower_school_id']) ?></small></td>
            <td><?= e($r['equipment_name']) ?><br><small><?= e($r['equipment_code'] . ' · ' . $r['category']) ?></small></td>
            <td class="num"><?= (int) $r['quantity'] ?></td>
            <td><?= e(fmt_date($r['borrow_date'])) ?></td>
            <td><?= e(fmt_date($r['due_date'])) ?></td>
            <td><?= e(fmt_date($r['returned_date'])) ?></td>
            <td><?= e(STATUS_LABELS[$r['display_status']]) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
      <tfoot>
        <tr><th colspan="4">Total · <?= $totals['requests'] ?> request<?= $totals['requests'] === 1 ? '' : 's' ?></th><th class="num"><?= $totals['units'] ?></th><th colspan="4"></th></tr>
      </tfoot>
    </table>

    <?php if ($byItem): ?>
      <h2>Units by item</h2>
      <table class="doc-small">
        <thead><tr><th>Item</th><th class="num">Units</th></tr></thead>
        <tbody>
          <?php foreach ($byItem as $name => $units): ?><tr><td><?= e($name) ?></td><td class="num"><?= $units ?></td></tr><?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  <?php endif; ?>

  <footer class="doc-foot">Overdue is counted on <?= e(fmt_date(today())) ?>: borrowed and past the due date. Source: borrow_requests, users and equipment tables.</footer>

  <script>
    document.getElementById("print-now").addEventListener("click", () => window.print());
  </script>
</body>
</html>
