<?php
namespace MCPI;

/**
 * Account Model
 */
class Account_Model extends Core_Model_Dbo
{
    const BANK_ACCOUNT = 1;
    const CREDIT_CARD = 2;
    const OTHER = 3;

    // Half-life (in days) for frecency-weighted auto-selection of category and account_from.
    const FRECENCY_HALF_LIFE_DAYS = 90;

    protected static $table = 'account';

    /**
     * Build a SQL ORDER BY expression that scores rows by exponential time-decay frecency.
     * Each transaction contributes 2^(-age_days / half_life_days), with future dates clamped to 0.
     */
    static function frecencyOrderSql($date_column, $half_life_days = self::FRECENCY_HALF_LIFE_DAYS)
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*(\.[a-zA-Z_][a-zA-Z0-9_]*)?$/', $date_column))
        {
            throw new \InvalidArgumentException('Invalid date column: ' . $date_column);
        }
        $half_life = max(1, (int) $half_life_days);

        return "SUM(EXP(-LN(2) * GREATEST(DATEDIFF(NOW(), {$date_column}), 0) / {$half_life}))";
    }

    /**
     * Compute the frecency score for a list of date strings (mirrors frecencyOrderSql).
     */
    static function frecencyScore(array $dates, $now = null, $half_life_days = self::FRECENCY_HALF_LIFE_DAYS)
    {
        $now_ts = is_int($now) ? $now : ($now === null ? time() : strtotime($now));
        $half_life = max(1, (int) $half_life_days);
        $score = 0.0;

        foreach ($dates as $date)
        {
            $ts = is_int($date) ? $date : strtotime((string) $date);
            if ($ts === false)
            {
                continue;
            }
            $age_days = max(0, (int) floor(($now_ts - $ts) / 86400));
            $score += exp(-log(2) * $age_days / $half_life);
        }

        return $score;
    }

    /**
     * Pick the highest-frecency value from transaction rows (mirrors the SQL subqueries).
     */
    static function pickFrecencyWinner(array $rows, $value_key, $date_key = 'date_occurred', $now = null, $half_life_days = self::FRECENCY_HALF_LIFE_DAYS)
    {
        $grouped = [];
        foreach ($rows as $row)
        {
            if (!isset($row[$value_key]) || $row[$value_key] === '' || $row[$value_key] === null)
            {
                continue;
            }
            $val = $row[$value_key];
            if (!isset($grouped[$val]))
            {
                $grouped[$val] = [];
            }
            $grouped[$val][] = $row[$date_key] ?? null;
        }

        $best_value = null;
        $best_score = -1.0;
        foreach ($grouped as $val => $dates)
        {
            $score = self::frecencyScore($dates, $now, $half_life_days);
            if ($score > $best_score)
            {
                $best_score = $score;
                $best_value = $val;
            }
        }

        return $best_value;
    }

    /**
     * Parse one or more account/card numbers from an account_number field.
     * Supports comma, semicolon, pipe, slash, or whitespace delimiters and preserves leading zeros.
     */
    static function parseAccountNumbers($raw)
    {
        if ($raw === null)
        {
            return [];
        }

        $parts = preg_split('/[\s,;|\/]+/', trim((string) $raw));
        if ($parts === false)
        {
            return [];
        }

        $numbers = [];
        foreach ($parts as $part)
        {
            if ($part === '')
            {
                continue;
            }
            if (!in_array($part, $numbers, true))
            {
                $numbers[] = $part;
            }
        }

        return $numbers;
    }

    // Get grouped array of accounts
    static function getGroupedAccounts()
    {
        $grouped_accounts = [];

        $category_frecency = self::frecencyOrderSql('t.date_occurred');
        $account_from_frecency = self::frecencyOrderSql('t2.date_occurred');

        $sql = "SELECT a.*, c.title as classification,"
             . " ("
             . "    SELECT t.category"
             . "    FROM transaction t"
             . "    WHERE t.account_to = a.id"
             . "    GROUP BY t.category"
             . "    ORDER BY {$category_frecency} DESC"
             . "    LIMIT 1"
             . " ) AS popular_category,"
             . " ("
             . "    SELECT t2.account_from"
             . "    FROM transaction t2"
             . "    WHERE t2.account_to = a.id"
             . "    GROUP BY t2.account_from"
             . "    ORDER BY {$account_from_frecency} DESC"
             . "    LIMIT 1"
             . " ) AS popular_account_from"
             . " FROM account a"
             . " LEFT JOIN account_classification c ON (a.classification = c.id)"
             . " GROUP BY a.id"
             . " ORDER BY a.title"
        ;

        $accounts = self::get($sql);

        foreach ($accounts as $id => $account)
        {
            // Card Replacement - PNC Old => New
            if ($account['popular_account_from'] == 4)
            {
                $account['popular_account_from'] = 213;
            }
            
            $group = $account['classification'];
            if (!isset($grouped_accounts[$group]))
            {
                $grouped_accounts[$group] = [
                    'group' => $group,
                    'options' => [],
                ];
            }
            $grouped_accounts[$group]['options'][$id]= $account;
        }

        ksort($grouped_accounts);
        return array_values($grouped_accounts);
    }

    // Get map of account numbers to account rows (supports multiple numbers per account)
    static function getNumberMap()
    {
        $sql = "SELECT a.id,a.account_number FROM account a WHERE a.account_number <> '' ORDER BY a.id ASC";
        $rows = self::get($sql);
        $map = [];

        foreach ($rows as $row)
        {
            foreach (self::parseAccountNumbers($row['account_number'] ?? '') as $number)
            {
                if (!isset($map[$number]))
                {
                    $map[$number] = $row;
                }
            }
        }

        return $map;
    }

}
