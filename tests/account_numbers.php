<?php
namespace MCPI;

// Run with php tests/account_numbers.php. No database or OCR engine needed.
require_once __DIR__ . '/../app/code/constants.php';
require_once DIR_CODE . 'core/abstract.php';
require_once DIR_CODE . 'core/model/abstract.php';

class Core_Model_Dbo extends Core_Model_Abstract
{
    public static $rows = [];
    public static $last_sql = '';

    static function get($sql, $data = [], $key_column = 'id')
    {
        self::$last_sql = $sql;
        return self::$rows;
    }
}

require_once DIR_CODE . 'account/model.php';
require_once DIR_CODE . 'ocr/model.php';

// 1. parseAccountNumbers() with single, multiple delimiters, leading zeros, duplicates, blanks
$cases = [
    [null, []],
    ['', []],
    ['   ', []],
    ['1234', ['1234']],
    ['0123', ['0123']],
    ['0123, 4567', ['0123', '4567']],
    ['1234; 5678 | 9012 / 0042  1234', ['1234', '5678', '9012', '0042']],
    ['0123, 123', ['0123', '123']],
];

foreach ($cases as [$input, $expected])
{
    $actual = Account_Model::parseAccountNumbers($input);
    if ($actual !== $expected)
    {
        throw new \RuntimeException('parseAccountNumbers mismatch for ' . var_export($input, true)
            . ': got ' . var_export($actual, true));
    }
}

// 2. getNumberMap() expands multiple numbers per account and keeps leading zeros + first-seen order
Core_Model_Dbo::$rows = [
    10 => ['id' => 10, 'account_number' => '0123, 4567'],
    20 => ['id' => 20, 'account_number' => '4567 / 8901'],
    30 => ['id' => 30, 'account_number' => '   '],
];

$map = Account_Model::getNumberMap();
if (($map['0123']['id'] ?? null) !== 10)
{
    throw new \RuntimeException('Expected leading-zero number 0123 to map to account 10');
}
if (($map['4567']['id'] ?? null) !== 10)
{
    throw new \RuntimeException('Expected first-seen account 10 to win for shared number 4567');
}
if (($map['8901']['id'] ?? null) !== 20)
{
    throw new \RuntimeException('Expected secondary number 8901 to map to account 20');
}
if (count($map) !== 3)
{
    throw new \RuntimeException('Expected 3 mapped numbers, got ' . count($map));
}

// 3. OCR 4-digit card extraction supports start-of-line, leading zeros, and adjacent numbers
$ocr = new class extends OCR_Model
{
    public function setLines($lines)
    {
        $this->text = $lines;
    }
};

$ocr->setLines([
    '0123 4567',
    'Card ending in ****8901',
    'Date 02/2023 Order 12345',
]);
$found = $ocr->getPattern('(?<![/\d])(\d{4})(?!\d)', 1);
if ($found !== ['0123', '4567', '8901'])
{
    throw new \RuntimeException('Unexpected OCR card numbers: ' . var_export($found, true));
}
