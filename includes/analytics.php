<?php
// dashboard numbers, scope is '1=1' for staff or 'r.user_id = ?' for a borrower

// requests per borrow month for the last $months months, empty months included
function requests_per_month(string $scope, array $args, int $months = 6): array
{
    $start = date('Y-m-01', strtotime('-' . ($months - 1) . ' months', strtotime(date('Y-m-01'))));
    $found = [];
    foreach (db_all("SELECT DATE_FORMAT(r.borrow_date, '%Y-%m') AS ym, COUNT(*) AS n, SUM(r.quantity) AS units
                     FROM borrow_requests r WHERE $scope AND r.borrow_date >= ? GROUP BY ym", array_merge($args, [$start])) as $row) {
        $found[$row['ym']] = $row;
    }
    $series = [];
    for ($i = 0; $i < $months; $i++) {
        $ym = date('Y-m', strtotime("+$i months", strtotime($start)));
        $series[] = [
            'ym' => $ym,
            'label' => date('M', strtotime($ym . '-01')),
            'year' => date('Y', strtotime($ym . '-01')),
            'requests' => (int) ($found[$ym]['n'] ?? 0),
            'units' => (int) ($found[$ym]['units'] ?? 0),
        ];
    }
    return $series;
}

// items with the most units borrowed (approved, borrowed or returned)
function top_items(string $scope, array $args, int $limit = 5): array
{
    return db_all("SELECT e.name, e.code, SUM(r.quantity) AS units, COUNT(*) AS requests
                   FROM borrow_requests r JOIN equipment e ON e.id = r.equipment_id
                   WHERE $scope AND r.status IN ('APPROVED','BORROWED','RETURNED')
                   GROUP BY e.id ORDER BY units DESC, e.name LIMIT " . (int) $limit, $args);
}

// share of units out right now, per category, for staff
function units_in_use_by_category(): array
{
    return db_all("SELECT e.category, SUM(e.total_units) AS total,
                          COALESCE(SUM(c.out_units), 0) AS in_use
                   FROM equipment e
                   LEFT JOIN (SELECT equipment_id, SUM(quantity) AS out_units FROM borrow_requests WHERE status IN ('APPROVED','BORROWED') GROUP BY equipment_id) c
                          ON c.equipment_id = e.id
                   WHERE e.archived_at IS NULL AND e.item_condition <> 'Retired'
                   GROUP BY e.category ORDER BY COALESCE(SUM(c.out_units), 0) / SUM(e.total_units) DESC, e.category");
}
