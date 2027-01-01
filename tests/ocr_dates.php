<?php
// Run with php tests/ocr_dates.php. No image, database or OCR engine needed.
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
    [['Order placed February 13, 2023'], ['February 13, 2023']],
    [['Date: Feb. 13, 2023'], ['Feb. 13, 2023']],
    [['Shipped February 13th, 2023'], ['February 13th, 2023']],
    [['Invoice 2023-02-13'], ['2023-02-13']],
    [['Receipt 02/13/2023 and 2-13-23'], ['2-13-23', '02/13/2023']],
    [['No dates on this line'], false],
] as [$lines, $expected])
{
    $ocr->setLines($lines);
    $actual = $ocr->getDates();
    if ($actual !== $expected)
    {
        throw new RuntimeException('Unexpected dates for ' . implode(' ', $lines)
            . ': ' . var_export($actual, true));
    }
}
