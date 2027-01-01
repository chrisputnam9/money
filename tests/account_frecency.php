<?php
namespace MCPI;

// Run with php tests/account_frecency.php. No database needed.
require_once __DIR__ . '/../app/code/constants.php';
require_once DIR_CODE . 'core/abstract.php';
require_once DIR_CODE . 'core/model/abstract.php';

class Core_Model_Dbo extends Core_Model_Abstract
{
    public static $last_sql = '';
    public static $accounts = [];

    static function get($sql)
    {
        self::$last_sql = $sql;
        return self::$accounts;
    }
}

require_once DIR_CODE . 'account/model.php';

// 1. SQL builder produces exponential time-decay frecency expression and rejects unsafe columns
$sql_expr = Account_Model::frecencyOrderSql('t.date_occurred');
if (strpos($sql_expr, 'SUM(EXP(-LN(2) * GREATEST(DATEDIFF(NOW(), t.date_occurred), 0) / 90))') === false)
{
    throw new \RuntimeException('Unexpected frecency SQL expression: ' . $sql_expr);
}

$rejected = false;
try
{
    Account_Model::frecencyOrderSql('t.date_occurred; DROP TABLE transaction');
}
catch (\InvalidArgumentException $e)
{
    $rejected = true;
}
if (!$rejected)
{
    throw new \RuntimeException('Expected invalid SQL column to throw InvalidArgumentException');
}

// 2. getGroupedAccounts() uses frecency ordering for both popular_category and popular_account_from
Core_Model_Dbo::$accounts = [
    1 => ['id' => 1, 'title' => 'Weis', 'classification' => 'Other', 'popular_category' => 5, 'popular_account_from' => 9],
];
$grouped = Account_Model::getGroupedAccounts();
if (strpos(Core_Model_Dbo::$last_sql, 'DATEDIFF(NOW(), t.date_occurred)') === false
    || strpos(Core_Model_Dbo::$last_sql, 'DATEDIFF(NOW(), t2.date_occurred)') === false)
{
    throw new \RuntimeException('getGroupedAccounts SQL did not use frecency ordering: ' . Core_Model_Dbo::$last_sql);
}
if (count($grouped) !== 1 || $grouped[0]['options'][1]['popular_account_from'] !== 9)
{
    throw new \RuntimeException('Unexpected grouped accounts result: ' . var_export($grouped, true));
}

// 3. Pure PHP frecency score + winner selection matches expected half-life decay behavior
$now = strtotime('2026-06-01 12:00:00');

// Half-life check: 90 days ago = 0.5, today = 1.0, future date clamped to 1.0
$score_today = Account_Model::frecencyScore(['2026-06-01 00:00:00'], $now, 90);
$score_half = Account_Model::frecencyScore(['2026-03-03 12:00:00'], $now, 90);
$score_future = Account_Model::frecencyScore(['2026-06-15 12:00:00'], $now, 90);
if (abs($score_today - 1.0) > 0.001 || abs($score_half - 0.5) > 0.001 || abs($score_future - 1.0) > 0.001)
{
    throw new \RuntimeException("Unexpected half-life scores: today=$score_today, half=$score_half, future=$score_future");
}

// A newly adopted card (1 recent charge) beats an old card used 25 times 2 years ago
$rows = [];
for ($i = 0; $i < 25; $i++)
{
    $rows[] = ['account_from' => 'old_card', 'date_occurred' => '2024-05-01'];
}
$rows[] = ['account_from' => 'new_card', 'date_occurred' => '2026-05-29'];

$winner = Account_Model::pickFrecencyWinner($rows, 'account_from', 'date_occurred', $now, 90);
if ($winner !== 'new_card')
{
    throw new \RuntimeException('Expected new_card to beat stale old_card, got ' . var_export($winner, true));
}

// Regular recent usage (4 charges in last month) beats a single one-off charge today
$rows2 = [
    ['account_from' => 'regular_card', 'date_occurred' => '2026-05-05'],
    ['account_from' => 'regular_card', 'date_occurred' => '2026-05-12'],
    ['account_from' => 'regular_card', 'date_occurred' => '2026-05-19'],
    ['account_from' => 'regular_card', 'date_occurred' => '2026-05-26'],
    ['account_from' => 'one_off_card', 'date_occurred' => '2026-06-01'],
];
$winner2 = Account_Model::pickFrecencyWinner($rows2, 'account_from', 'date_occurred', $now, 90);
if ($winner2 !== 'regular_card')
{
    throw new \RuntimeException('Expected regular_card to beat single one-off, got ' . var_export($winner2, true));
}

// Empty input returns null
if (Account_Model::pickFrecencyWinner([], 'account_from', 'date_occurred', $now) !== null)
{
    throw new \RuntimeException('Expected null for empty rows');
}
