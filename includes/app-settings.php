<?php
// lab rules stored in the settings table, defaults used if a row is missing
const SETTING_RULES = [
    'max_loan_days' => [
        'label' => 'Longest loan',
        'unit' => 'days',
        'hint' => 'A borrow request can run at most this many days, counting the borrow date.',
        'min' => 1, 'max' => 60, 'default' => 14,
    ],
    'due_soon_days' => [
        'label' => 'Due-soon reminder',
        'unit' => 'days before',
        'hint' => 'Borrowers get a reminder this many days before an item is due. 0 turns reminders off.',
        'min' => 0, 'max' => 7, 'default' => 2,
    ],
    'max_units_per_request' => [
        'label' => 'Most units per request',
        'unit' => 'units',
        'hint' => 'The largest quantity one request can ask for, even when more units are free.',
        'min' => 1, 'max' => 50, 'default' => 10,
    ],
];

function setting(string $key): int
{
    static $values = null;
    if ($values === null) {
        $values = [];
        foreach (db_all('SELECT setting_key, setting_value FROM settings') as $row) {
            $values[$row['setting_key']] = $row['setting_value'];
        }
    }
    $rule = SETTING_RULES[$key];
    $value = isset($values[$key]) && ctype_digit($values[$key]) ? (int) $values[$key] : $rule['default'];
    return max($rule['min'], min($rule['max'], $value));
}
