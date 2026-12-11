<?php
require __DIR__ . '/includes/auth.php';
require __DIR__ . '/includes/inventory.php';
require __DIR__ . '/includes/csv.php';

$me = require_permission('equipment.view');
$action = input('action', 'list');

const IMPORT_COLUMNS = ['name', 'category', 'laboratory', 'total_units', 'item_condition', 'description'];
const EQUIPMENT_FIELDS = ['name' => 'Name', 'category' => 'Category', 'laboratory' => 'Laboratory', 'total_units' => 'Total units', 'item_condition' => 'Condition', 'description' => 'Description'];

function read_equipment_form(): array
{
    return [
        'name' => input('name'),
        'category' => input('category'),
        'laboratory' => input('laboratory'),
        'total_units' => input('total_units'),
        'item_condition' => input('item_condition', 'Good'),
        'description' => input('description'),
    ];
}

function validate_equipment(array $d, int $id): array
{
    $errors = [];
    if (mb_strlen($d['name']) < 2 || mb_strlen($d['name']) > 120) $errors['name'] = 'Enter a name (2–120 characters).';
    if (mb_strlen($d['category']) < 2 || mb_strlen($d['category']) > 60) $errors['category'] = 'Enter a category.';
    if (mb_strlen($d['laboratory']) < 2 || mb_strlen($d['laboratory']) > 80) $errors['laboratory'] = 'Enter the laboratory.';
    if (!in_array($d['item_condition'], CONDITIONS, true)) $errors['item_condition'] = 'Choose a condition: ' . implode(', ', CONDITIONS) . '.';
    if (!ctype_digit((string) $d['total_units']) || (int) $d['total_units'] < 1 || (int) $d['total_units'] > 999) {
        $errors['total_units'] = 'Enter a whole number from 1 to 999.';
    } elseif ($id) {
        // can't shrink below what is already out or approved
        $committed = (int) db_value('SELECT COALESCE(SUM(quantity),0) FROM borrow_requests WHERE equipment_id = ? AND ' . COMMITTED_SQL, [$id]);
        if ((int) $d['total_units'] < $committed) {
            $errors['total_units'] = $committed . ' units are approved or borrowed, so the total can’t go below that.';
        }
    }
    if (mb_strlen($d['description']) > 1000) $errors['description'] = 'Keep the description under 1000 characters.';
    if (!isset($errors['name']) && !isset($errors['laboratory'])) {
        // same item name in the same lab counts as a duplicate
        $dupe = db_value('SELECT code FROM equipment WHERE LOWER(name) = LOWER(?) AND LOWER(laboratory) = LOWER(?) AND id <> ?', [$d['name'], $d['laboratory'], $id]);
        if ($dupe) $errors['name'] = 'This lab already has an item with this name (' . $dupe . '). Edit that one instead.';
    }
    return $errors;
}

// adds one item and gives it the next eq code, caller owns the transaction
function insert_equipment(array $d): array
{
    db_run('INSERT INTO equipment (code, name, category, laboratory, total_units, item_condition, description) VALUES (LEFT(REPLACE(UUID(), \'-\', \'\'), 20), ?, ?, ?, ?, ?, ?)',
        [$d['name'], $d['category'], $d['laboratory'], (int) $d['total_units'], $d['item_condition'], $d['description'] ?: null]);
    $id = (int) db()->lastInsertId();
    $code = sprintf('EQ-%03d', $id);
    db_run('UPDATE equipment SET code = ? WHERE id = ?', [$code, $id]);
    return [$id, $code];
}

function load_item_or_back(): array
{
    $item = find_equipment((int) input('id', 0));
    if (!$item) {
        flash('error', 'That item no longer exists.');
        redirect('equipment.php');
    }
    return $item;
}

/* list query, shared by the page and the csv export */
$q = input('q');
$category = input('category', 'ALL');
$stock = input('stock', 'ALL');
$view = input('view') === 'archived' && can('equipment.archive') ? 'archived' : 'active';

function list_equipment(string $q, string $category, string $stock, string $view): array
{
    $where = [$view === 'archived' ? 'e.archived_at IS NOT NULL' : 'e.archived_at IS NULL'];
    $args = [];
    if ($q !== '') {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $where[] = '(e.code LIKE ? OR e.name LIKE ? OR e.category LIKE ? OR e.laboratory LIKE ? OR e.description LIKE ?)';
        array_push($args, $like, $like, $like, $like, $like);
    }
    if ($category !== 'ALL') {
        $where[] = 'e.category = ?';
        $args[] = $category;
    }
    $having = [
        'available' => 'HAVING available > 0',
        'low' => 'HAVING available > 0 AND available <= e.total_units * 0.25',
        'out' => 'HAVING available <= 0',
    ][$stock] ?? '';
    return db_all(EQUIPMENT_SELECT . ' WHERE ' . implode(' AND ', $where) . " GROUP BY e.id $having ORDER BY e.code", $args);
}

/* csv export of the current list */
if ($action === 'export') {
    $items = list_equipment($q, $category, $stock, $view);
    log_activity('export', 'equipment', null, 'Exported ' . count($items) . ' equipment rows to CSV');
    send_csv('labborrow-equipment-' . date('Y-m-d') . '.csv',
        ['Code', 'Name', 'Category', 'Laboratory', 'Total units', 'Approved or borrowed', 'Free units', 'Condition', 'Description'],
        array_map(fn($it) => [$it['code'], $it['name'], $it['category'], $it['laboratory'], $it['total_units'], $it['committed'], max(0, (int) $it['available']), $it['item_condition'], $it['description']], $items));
}

/* blank import file with the right headers */
if ($action === 'import_template') {
    require_permission('equipment.create');
    send_csv('labborrow-equipment-import-template.csv', IMPORT_COLUMNS, [
        ['Breadboard (830 points)', 'Electronics', 'Electronics Lab (EN-201)', '20', 'Good', 'Solderless, with jumper wires'],
    ]);
}

/* post: create or update */
if (is_post() && $action === 'save') {
    check_csrf();
    $id = (int) input('id', 0);
    require_permission($id ? 'equipment.update' : 'equipment.create');
    $existing = $id ? find_equipment($id) : null;
    if ($id && !$existing) {
        flash('error', 'That item no longer exists.');
        redirect('equipment.php');
    }
    $d = read_equipment_form();
    $errors = validate_equipment($d, $id);
    if ($errors) {
        $form = $d + ['id' => $id, 'code' => $existing['code'] ?? ''];
        $action = $id ? 'edit' : 'new';
    } else {
        $pdo = db();
        $pdo->beginTransaction();
        if ($existing) {
            $changes = diff_fields($existing, $d, EQUIPMENT_FIELDS);
            db_run('UPDATE equipment SET name = ?, category = ?, laboratory = ?, total_units = ?, item_condition = ?, description = ? WHERE id = ?',
                [$d['name'], $d['category'], $d['laboratory'], (int) $d['total_units'], $d['item_condition'], $d['description'] ?: null, $id]);
            $logId = log_activity('update', 'equipment', $id, 'Edited ' . $existing['code'] . ' ' . $d['name'] . ($changes ? ' (' . implode(', ', array_keys($changes)) . ')' : ' (no changes)'));
            log_changes($logId, $changes);
            flash('success', $d['name'] . ' was saved.');
        } else {
            [$id, $code] = insert_equipment($d);
            log_activity('create', 'equipment', $id, 'Added ' . $code . ' ' . $d['name'] . ' (' . (int) $d['total_units'] . ' units)');
            flash('success', $d['name'] . ' was added as ' . $code . '.');
        }
        $pdo->commit();
        redirect('equipment.php');
    }
}

/* post: csv import, valid rows are saved together, bad rows are listed */
if (is_post() && $action === 'import') {
    check_csrf();
    require_permission('equipment.create');
    $file = $_FILES['file'] ?? null;
    $importError = null;
    $results = [];
    if (!$file || $file['error'] === UPLOAD_ERR_NO_FILE) {
        $importError = 'Choose a CSV file to import.';
    } elseif ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > 1024 * 1024) {
        $importError = 'The file must be a CSV under 1 MB.';
    } elseif (strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'csv') {
        $importError = 'Save the sheet as CSV (Comma delimited) first, then upload the .csv file.';
    } else {
        $rows = read_csv_upload($file['tmp_name'], IMPORT_COLUMNS, $importError);
    }
    if (!$importError) {
        $seen = [];
        $pdo = db();
        $pdo->beginTransaction();
        try {
            foreach ($rows as $line => $row) {
                if ($row['item_condition'] === '') $row['item_condition'] = 'Good';
                $errors = validate_equipment($row, 0);
                $key = mb_strtolower($row['name'] . '|' . $row['laboratory']);
                if (!$errors && isset($seen[$key])) {
                    $errors['name'] = 'Same name and lab as line ' . $seen[$key] . ' of this file.';
                }
                if ($errors) {
                    $results[] = ['line' => $line, 'name' => $row['name'], 'ok' => false, 'note' => implode(' ', $errors)];
                    continue;
                }
                $seen[$key] = $line;
                [$newId, $code] = insert_equipment($row);
                $results[] = ['line' => $line, 'name' => $row['name'], 'ok' => true, 'note' => 'Added as ' . $code];
            }
            $added = count(array_filter($results, fn($r) => $r['ok']));
            $rejected = count($results) - $added;
            log_activity('import', 'equipment', null, 'Imported ' . $file['name'] . ': ' . $added . ' added, ' . $rejected . ' rejected');
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }
    }
    $action = 'import';
}

/* post: archive or restore, super admin only */
if (is_post() && ($action === 'archive' || $action === 'restore')) {
    check_csrf();
    require_permission('equipment.archive');
    $item = load_item_or_back();
    if ($action === 'archive') {
        $open = (int) db_value("SELECT COUNT(*) FROM borrow_requests WHERE equipment_id = ? AND status IN ('PENDING','APPROVED','BORROWED')", [$item['id']]);
        if ($open > 0) {
            flash('error', $item['name'] . ' has ' . $open . ' open request' . ($open > 1 ? 's' : '') . '. Finish or reject ' . ($open > 1 ? 'them' : 'it') . ' before archiving.');
            redirect('equipment.php');
        }
        db_run('UPDATE equipment SET archived_at = NOW() WHERE id = ?', [$item['id']]);
        $logId = log_activity('archive', 'equipment', (int) $item['id'], 'Archived ' . $item['code'] . ' ' . $item['name']);
        log_changes($logId, ['Record status' => ['Active', 'Archived']]);
        flash('success', $item['name'] . ' was archived. Find it under Archived to restore it.');
        redirect('equipment.php');
    }
    db_run('UPDATE equipment SET archived_at = NULL WHERE id = ?', [$item['id']]);
    $logId = log_activity('restore', 'equipment', (int) $item['id'], 'Restored ' . $item['code'] . ' ' . $item['name']);
    log_changes($logId, ['Record status' => ['Archived', 'Active']]);
    flash('success', $item['name'] . ' was restored to the active list.');
    redirect('equipment.php?view=archived');
}

/* post: delete */
if (is_post() && $action === 'delete') {
    check_csrf();
    require_permission('equipment.delete');
    $item = load_item_or_back();
    $history = (int) db_value('SELECT COUNT(*) FROM borrow_requests WHERE equipment_id = ?', [$item['id']]);
    if ($history > 0) {
        // fk keeps request history intact
        flash('error', $item['name'] . ' has ' . $history . ' borrow request' . ($history > 1 ? 's' : '') . ' on record, so it can’t be deleted. Archive it instead.');
        redirect('equipment.php');
    }
    db_run('DELETE FROM equipment WHERE id = ?', [$item['id']]);
    log_activity('delete', 'equipment', (int) $item['id'], 'Deleted ' . $item['code'] . ' ' . $item['name']);
    flash('success', $item['name'] . ' was deleted.');
    redirect('equipment.php');
}

$active_nav = 'equipment';

/* import page */
if ($action === 'import') {
    require_permission('equipment.create');
    $page_title = 'Import Equipment';
    $page_styles = ['reports'];
    require __DIR__ . '/includes/layout/header.php';
    ?>
    <a class="back-link" href="equipment.php"><?= icon('back') ?>Equipment</a>
    <div class="page-head">
      <div>
        <h1 class="page-title">Import equipment</h1>
        <p class="page-lead">Add many items at once from a CSV file. Rows with a problem are skipped and listed below; the rest are saved.</p>
      </div>
    </div>

    <?php if (!empty($importError)): ?>
      <div class="flash flash-error" role="alert"><?= icon('danger') ?><p><?= e($importError) ?></p></div>
    <?php endif; ?>

    <?php if (!empty($results)):
        $added = count(array_filter($results, fn($r) => $r['ok'])); ?>
      <div class="flash flash-<?= $added === count($results) ? 'success' : 'warning' ?>" role="status"><?= icon($added === count($results) ? 'check' : 'danger') ?>
        <p><?= $added ?> of <?= count($results) ?> row<?= count($results) === 1 ? '' : 's' ?> added<?= $added < count($results) ? ', ' . (count($results) - $added) . ' rejected. Fix them in the file and import just those rows again.' : '.' ?></p></div>
      <table class="table">
        <caption class="visually-hidden">Import results</caption>
        <thead><tr><th scope="col">Line</th><th scope="col">Item</th><th scope="col">Result</th></tr></thead>
        <tbody>
          <?php foreach ($results as $r): ?>
            <tr>
              <td data-label="Line" class="mono"><?= (int) $r['line'] ?></td>
              <td data-label="Item"><?= e($r['name'] ?: '(no name)') ?></td>
              <td data-label="Result"><span class="badge badge-<?= $r['ok'] ? 'RETURNED' : 'OVERDUE' ?>"><?= $r['ok'] ? 'Added' : 'Rejected' ?></span><span class="sub"><?= e($r['note']) ?></span></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <p class="report-actions"><a class="btn" href="equipment.php"><?= icon('equipment') ?>Go to Equipment</a></p>
    <?php endif; ?>

    <form method="post" action="equipment.php" enctype="multipart/form-data" class="form" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="import">
      <fieldset class="form-section">
        <legend>CSV file</legend>
        <div class="form-fields">
          <div class="field field-wide">
            <label for="file">File</label>
            <input id="file" name="file" type="file" accept=".csv,text/csv">
            <p class="hint">The first row names the columns: <code><?= e(implode(', ', IMPORT_COLUMNS)) ?></code>. Condition can be left blank for Good. Up to 500 rows, 1 MB.</p>
            <p class="hint"><a href="equipment.php?action=import_template"><?= icon('download') ?> Download a sample file</a></p>
          </div>
        </div>
      </fieldset>
      <div class="form-actions">
        <a class="btn btn-tertiary" href="equipment.php">Cancel</a>
        <button type="submit" class="btn btn-primary"><?= icon('upload') ?>Import Items</button>
      </div>
    </form>
    <?php
    require __DIR__ . '/includes/layout/footer.php';
    exit;
}

/* form page */
if ($action === 'new' || $action === 'edit') {
    if (!isset($form)) {
        if ($action === 'edit') {
            require_permission('equipment.update');
            $form = load_item_or_back();
        } else {
            require_permission('equipment.create');
            $form = ['id' => 0, 'name' => '', 'category' => '', 'laboratory' => '', 'total_units' => 1, 'item_condition' => 'Good', 'description' => ''];
        }
    }
    $errors = $errors ?? [];
    $isEdit = (int) $form['id'] > 0;
    $categories = distinct_values('category');
    $labs = distinct_values('laboratory');
    $page_title = $isEdit ? 'Edit Equipment' : 'Add Equipment';
    require __DIR__ . '/includes/layout/header.php';
    $err = fn($k) => '<p class="error" id="' . $k . '-error">' . e($errors[$k] ?? '') . '</p>';
    $inv = fn($k) => isset($errors[$k]) ? ' aria-invalid="true" aria-describedby="' . $k . '-error"' : '';
    ?>
    <a class="back-link" href="equipment.php"><?= icon('back') ?>Equipment</a>
    <div class="page-head">
      <div>
        <h1 class="page-title"><?= $isEdit ? 'Edit ' . e($form['name']) : 'Add equipment' ?></h1>
        <p class="page-lead"><?= $isEdit ? e($form['code']) . ' · changes apply to every request right away.' : 'The item code is given automatically.' ?></p>
      </div>
    </div>

    <form method="post" action="equipment.php" class="form" novalidate>
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" value="<?= (int) $form['id'] ?>">
      <fieldset class="form-section">
        <legend>Item</legend>
        <div class="form-fields">
        <div class="field field-wide">
          <label for="name">Name</label>
          <input id="name" name="name" maxlength="120" value="<?= e($form['name']) ?>"<?= $inv('name') ?>>
          <?= $err('name') ?>
        </div>
        <div class="field">
          <label for="category">Category</label>
          <input id="category" name="category" list="category-list" maxlength="60" value="<?= e($form['category']) ?>"<?= $inv('category') ?>>
          <datalist id="category-list"><?php foreach ($categories as $c): ?><option value="<?= e($c['v']) ?>"><?php endforeach; ?></datalist>
          <?= $err('category') ?>
        </div>
        <div class="field">
          <label for="laboratory">Laboratory</label>
          <input id="laboratory" name="laboratory" list="lab-list" maxlength="80" value="<?= e($form['laboratory']) ?>"<?= $inv('laboratory') ?>>
          <datalist id="lab-list"><?php foreach ($labs as $l): ?><option value="<?= e($l['v']) ?>"><?php endforeach; ?></datalist>
          <?= $err('laboratory') ?>
        </div>
      </div>
      </fieldset>
      <fieldset class="form-section">
        <legend>Stock</legend>
        <div class="form-fields">
        <div class="field">
          <label for="total_units">Total units</label>
          <input id="total_units" name="total_units" type="number" min="1" max="999" inputmode="numeric" value="<?= e($form['total_units']) ?>"<?= $inv('total_units') ?>>
          <?= $err('total_units') ?>
        </div>
        <div class="field">
          <label for="item_condition">Condition</label>
          <select id="item_condition" name="item_condition"<?= $inv('item_condition') ?>>
            <?php foreach (CONDITIONS as $c): ?><option<?= selected($form['item_condition'], $c) ?>><?= e($c) ?></option><?php endforeach; ?>
          </select>
          <p class="hint">Retired items stay on record but can’t be borrowed.</p>
          <?= $err('item_condition') ?>
        </div>
        <div class="field field-wide">
          <label for="description">Description <span class="optional">(optional)</span></label>
          <textarea id="description" name="description" rows="3" maxlength="1000"<?= $inv('description') ?>><?= e($form['description']) ?></textarea>
          <?= $err('description') ?>
        </div>
      </div>
      </fieldset>
      <div class="form-actions">
        <a class="btn btn-tertiary" href="equipment.php">Cancel</a>
        <button type="submit" class="btn btn-primary"><?= icon('check') ?><?= $isEdit ? 'Save Changes' : 'Add Equipment' ?></button>
      </div>
    </form>

    <?php if ($isEdit): $history = record_history('equipment', (int) $form['id']); ?>
      <section class="section" aria-labelledby="history-title">
        <h2 id="history-title" class="section-title"><?= icon('history') ?>History</h2>
        <?php if (!$history): ?>
          <p class="muted">No changes recorded yet.</p>
        <?php else: ?>
          <ol class="timeline">
            <?php foreach ($history as $h): ?>
              <li>
                <time datetime="<?= e($h['created_at']) ?>"><?= fmt_datetime($h['created_at']) ?></time>
                <span><?= e($h['summary']) ?>
                  <span class="sub"><?= e($h['full_name'] ?? 'Guest') ?><?= $h['role'] ? ' · ' . e(ROLE_LABELS[$h['role']]) : '' ?></span>
                  <?= render_changes($h['changes']) ?></span>
              </li>
            <?php endforeach; ?>
          </ol>
        <?php endif; ?>
      </section>
    <?php endif; ?>
    <?php
    require __DIR__ . '/includes/layout/footer.php';
    exit;
}

/* list with search */
$items = list_equipment($q, $category, $stock, $view);
$categories = distinct_values('category');
$filtered = $q !== '' || $category !== 'ALL' || $stock !== 'ALL';
$archivedCount = can('equipment.archive') ? (int) db_value('SELECT COUNT(*) FROM equipment WHERE archived_at IS NOT NULL') : 0;

$page_title = 'Equipment';
require __DIR__ . '/includes/layout/header.php';
?>
<div class="page-head">
  <div>
    <h1 class="page-title">Equipment</h1>
    <p class="page-lead"><?= $view === 'archived' ? 'Archived items are hidden from borrowers. Restore one to make it available again.' : 'Free units = total units − units that are approved or borrowed.' ?></p>
  </div>
  <div class="button-row">
    <a class="btn" href="equipment.php<?= e(query_with(['action' => 'export'])) ?>"><?= icon('download') ?>Export CSV</a>
    <?php if (can('equipment.create')): ?>
      <a class="btn" href="equipment.php?action=import"><?= icon('upload') ?>Import CSV</a>
      <a class="btn btn-primary" href="equipment.php?action=new"><?= icon('new') ?>Add Equipment</a>
    <?php endif; ?>
  </div>
</div>

<?php if (can('equipment.archive')): ?>
  <nav class="tabs" aria-label="Records">
    <a href="equipment.php"<?= $view === 'active' ? ' aria-current="page"' : '' ?>>Active</a>
    <a href="equipment.php?view=archived"<?= $view === 'archived' ? ' aria-current="page"' : '' ?>>Archived<?= $archivedCount ? ' (' . $archivedCount . ')' : '' ?></a>
  </nav>
<?php endif; ?>

<form class="search" method="get" role="search" aria-label="Search equipment">
  <?php if ($view === 'archived'): ?><input type="hidden" name="view" value="archived"><?php endif; ?>
  <div class="search-row">
    <div class="search-input">
      <?= icon('search') ?>
      <label for="q" class="visually-hidden">Search</label>
      <input id="q" name="q" type="search" value="<?= e($q) ?>" placeholder="Search code, name, category, lab…">
    </div>
    <button type="submit" class="btn btn-primary">Search</button>
  </div>
  <div class="filters">
    <div class="field">
      <label for="category">Category</label>
      <select id="category" name="category" data-autosubmit>
        <option value="ALL">All categories</option>
        <?php foreach ($categories as $c): ?><option<?= selected($category, $c['v']) ?>><?= e($c['v']) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label for="stock">Availability</label>
      <select id="stock" name="stock" data-autosubmit>
        <option value="ALL">Any</option>
        <option value="available"<?= selected($stock, 'available') ?>>Has free units</option>
        <option value="low"<?= selected($stock, 'low') ?>>Running low</option>
        <option value="out"<?= selected($stock, 'out') ?>>None free</option>
      </select>
    </div>
  </div>
</form>

<p class="result-count" role="status"><?= count($items) ?> item<?= count($items) === 1 ? '' : 's' ?><?= $q !== '' ? ' for “' . e($q) . '”' : '' ?><?php if ($filtered): ?> · <a href="equipment.php<?= $view === 'archived' ? '?view=archived' : '' ?>">Clear filters</a><?php endif; ?></p>

<?php if (!$items): ?>
  <div class="empty">
    <?= icon($view === 'archived' && !$filtered ? 'archive' : 'search') ?>
    <p><strong><?= $view === 'archived' && !$filtered ? 'No archived items.' : 'No equipment matches your search.' ?></strong></p>
    <?php if ($filtered): ?><a class="btn" href="equipment.php<?= $view === 'archived' ? '?view=archived' : '' ?>">Clear Filters</a><?php endif; ?>
  </div>
<?php else: ?>
  <table class="table">
    <caption class="visually-hidden">Equipment inventory</caption>
    <thead>
      <tr>
        <th scope="col">Code</th>
        <th scope="col">Item</th>
        <th scope="col" class="col-optional">Laboratory</th>
        <th scope="col"><?= $view === 'archived' ? 'Archived' : 'Free units' ?></th>
        <th scope="col" class="col-optional">Condition</th>
        <th scope="col"><span class="visually-hidden">Actions</span></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($items as $it):
          $available = max(0, (int) $it['available']);
          $level = stock_level($available, (int) $it['total_units']);
          $retired = $it['item_condition'] === 'Retired'; ?>
        <tr>
          <td data-label="Code" class="mono"><?= e($it['code']) ?></td>
          <td data-label="Item"><?= e($it['name']) ?><span class="sub"><?= e($it['category']) ?></span></td>
          <td data-label="Laboratory" class="col-optional"><?= e($it['laboratory']) ?></td>
          <?php if ($view === 'archived'): ?>
            <td data-label="Archived"><?= fmt_date($it['archived_at']) ?><span class="sub"><?= (int) $it['total_units'] ?> units</span></td>
          <?php else: ?>
            <td data-label="Free units"><div>
              <strong><?= $available ?></strong> <span class="muted">of <?= (int) $it['total_units'] ?></span>
              <div class="meter" data-level="<?= $level ?>" aria-hidden="true"><span style="width: <?= round($available / max(1, $it['total_units']) * 100) ?>%"></span></div>
              <span class="badge badge-<?= $level ?>"><?= ['OK' => 'In stock', 'LOW' => 'Low', 'OUT' => 'None free'][$level] ?></span>
            </div></td>
          <?php endif; ?>
          <td data-label="Condition" class="col-optional"><?= e($it['item_condition']) ?></td>
          <td class="cell-actions">
            <?php if ($view === 'archived'): ?>
              <form method="post" action="equipment.php" class="inline-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="restore">
                <input type="hidden" name="id" value="<?= (int) $it['id'] ?>">
                <button type="submit" class="btn btn-sm"><?= icon('restore') ?>Restore</button>
              </form>
            <?php else: ?>
              <?php if (!$retired && $available > 0): ?>
                <a class="btn btn-sm" href="requests.php?action=new&amp;equipment_id=<?= (int) $it['id'] ?>"><?= icon('borrow') ?>Borrow</a>
              <?php endif; ?>
              <?php if (can('equipment.update')): ?>
                <a class="btn btn-sm btn-tertiary" href="equipment.php?action=edit&amp;id=<?= (int) $it['id'] ?>"><?= icon('edit') ?>Edit</a>
              <?php endif; ?>
              <?php if (can('equipment.archive')): ?>
                <form method="post" action="equipment.php" class="inline-form" data-confirm="<?= e($it['name']) ?> (<?= e($it['code']) ?>) will be hidden from borrowers. Its request history stays, and you can restore it anytime." data-confirm-title="Archive this item?" data-confirm-label="Archive" data-confirm-tone="neutral">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="archive">
                  <input type="hidden" name="id" value="<?= (int) $it['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-tertiary" aria-label="Archive <?= e($it['name']) ?>"><?= icon('archive') ?>Archive</button>
                </form>
              <?php endif; ?>
              <?php if (can('equipment.delete')): ?>
                <form method="post" action="equipment.php" class="inline-form" data-confirm="<?= e($it['name']) ?> (<?= e($it['code']) ?>) will be removed from the database. This can’t be undone." data-confirm-title="Delete this item?" data-confirm-label="Delete">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?= (int) $it['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-danger" aria-label="Delete <?= e($it['name']) ?>"><?= icon('delete') ?>Delete</button>
                </form>
              <?php endif; ?>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout/footer.php'; ?>
