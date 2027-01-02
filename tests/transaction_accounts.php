<?php
namespace MCPI;

// Run with php tests/transaction_accounts.php. No database or OCR service needed.
$test_tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'money_txn_acct_test_' . getmypid();
mkdir($test_tmp . DIRECTORY_SEPARATOR . 'file', 0700, true);
file_put_contents($test_tmp . DIRECTORY_SEPARATOR . 'file' . DIRECTORY_SEPARATOR . 'receipt.txt', "Zebra\n");
register_shutdown_function(function () use ($test_tmp) {
    @unlink($test_tmp . DIRECTORY_SEPARATOR . 'file' . DIRECTORY_SEPARATOR . 'receipt.txt');
    @rmdir($test_tmp . DIRECTORY_SEPARATOR . 'file');
    @rmdir($test_tmp);
});
define('MCPI\DIR_UPLOAD', $test_tmp . DIRECTORY_SEPARATOR);
define('MCPI\DIR_TMP', $test_tmp . DIRECTORY_SEPARATOR);
const DS = DIRECTORY_SEPARATOR;
const EOL = PHP_EOL;

class Core_Abstract
{
    static $response;

    static function getRequest() { return new FormRequest(); }
    static function getResponse() { return self::$response = new FormResponse(); }
    static function getBudgetMenu() {}
    static function getDateFilter() {}
}

class FormRequest
{
    function index($i, $match=null)
    {
        $part = ['transaction', 'form'][$i];
        return $match === null ? $part : $part === $match;
    }

    function get($key=null) { return $key === null ? $_GET : ($_GET[$key] ?? null); }
    function post() { return false; }
}

class FormResponse
{
    public $body_data, $body_template, $main_data;
    function finalize() {}
}

class OCR_Model
{
    function getText() { return ['Zebra']; }
}

require_once __DIR__ . '/../app/code/core/controller/abstract.php';
require_once __DIR__ . '/../app/code/core/model/abstract.php';

class Core_Model_Dbo extends Core_Model_Abstract
{
    static $queries = 0;
    static $accounts = [];

    static function getAll($table, $order=null) { return []; }
    static function get($sql)
    {
        self::$queries++;
        return self::$accounts;
    }
}

require_once __DIR__ . '/../app/code/account/model.php';
require_once __DIR__ . '/../app/code/transaction/model.php';

foreach (['Bank', 'Card', 'Other', 'Other'] as $i => $classification)
{
    $id = $i + 1;
    $title = ['Checking', 'Credit', 'Apple', 'Zebra'][$i];
    Core_Model_Dbo::$accounts[$id] = compact('id', 'title', 'classification') + ['popular_account_from' => null];
}

$_GET = ['file' => 'receipt.txt', 'amount' => 10, 'account_from' => 1,
         'date_occurred' => '2021-02-26', 'ignore_duplicates' => 1];
require_once __DIR__ . '/../app/code/transaction/controller.php';
$form = Core_Abstract::$response->body_data;
if (Core_Model_Dbo::$queries !== 1)
{
    throw new \RuntimeException('Expected one grouped account query, got ' . Core_Model_Dbo::$queries);
}
if ($form['account_to_options'][0]['options'][0]['id'] !== 4 ||
    !$form['account_to_options'][0]['options'][0]['selected'] ||
    $form['account_from_options'][2]['options'][0]['id'] !== 3)
{
    throw new \RuntimeException('Only the destination list should put the matched merchant first');
}

Core_Model_Dbo::$accounts = [];
$_GET = [];
Transaction_Controller::route();
if (Core_Model_Dbo::$queries !== 2 || Core_Abstract::$response->body_data['account_from_options'] !== [])
{
    throw new \RuntimeException('A new form should load its own accounts');
}
