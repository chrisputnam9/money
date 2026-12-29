<?php
// Run with php tests/ocr_dollars.php. No image, database or OCR engine needed.
require_once __DIR__ . '/../app/code/constants.php';
require_once DIR_CODE . 'core/abstract.php';
require_once DIR_CODE . 'core/model/abstract.php';
require_once DIR_CODE . 'ocr/model.php';

$ocr = new class extends MCPI\OCR_Model
{
    public function setLines($lines)
    {
        $this->text = $lines;
    }
};

foreach ([
    [['Total $1,234.56'], ['1234.56']],
    [['$12,345,678.90 tax $1,002.00', 'Fee 0.05'], ['12345678.90', '1002.00', '0.05']],
    [['$1000.00 and $1,000.00'], ['1000.00', '1000.00']],
    [['No total', '1,234 items'], false],
] as [$lines, $expected])
{
    $ocr->setLines($lines);
    $actual = $ocr->getDollars();
    if ($actual !== $expected)
    {
        throw new RuntimeException('Unexpected dollar amounts for ' . implode(' ', $lines)
            . ': ' . var_export($actual, true));
    }
}
