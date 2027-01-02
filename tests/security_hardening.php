<?php
// Regression tests for security hardening in constants, Transaction_Controller, and Login_Helper.
define('SESSION_FILE', sys_get_temp_dir() . '/money_test_sessions_' . getmypid() . '.json');
define('COOKIE_DOMAIN', 'example.test');
define('MCPI_SKIP_AUTOROUTE', true);

require_once __DIR__ . '/../app/code/constants.php';
require_once DIR_CODE . 'core/abstract.php';
require_once DIR_CODE . 'core/controller/abstract.php';
require_once DIR_CODE . 'core/helper/abstract.php';
require_once DIR_CODE . 'transaction/controller.php';
require_once DIR_CODE . 'login/helper.php';

function assert_eq($actual, $expected, string $label)
{
    if ($actual !== $expected)
    {
        throw new RuntimeException("FAIL [$label]: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function assert_true($cond, string $label)
{
    if (!$cond)
    {
        throw new RuntimeException("FAIL [$label]");
    }
}

// 1. DIR_UPLOAD is outside DIR_PUBLIC
assert_true(strpos(DIR_UPLOAD, DIR_PUBLIC) === false, 'DIR_UPLOAD must not be inside DIR_PUBLIC');

// 2. Filename sanitization
assert_eq(MCPI\Transaction_Controller::sanitizeFilename('20270101-120000_receipt.png', ['png', 'jpg']), '20270101-120000_receipt.png', 'valid png filename');
assert_eq(MCPI\Transaction_Controller::sanitizeFilename('20270101-120000_note.txt', ['txt']), '20270101-120000_note.txt', 'valid txt filename');
assert_eq(MCPI\Transaction_Controller::sanitizeFilename('../../config/db.php', ['txt']), false, 'reject traversal php');
assert_eq(MCPI\Transaction_Controller::sanitizeFilename('../secret.txt', ['txt']), false, 'reject traversal txt');
assert_eq(MCPI\Transaction_Controller::sanitizeFilename('sub/file.txt', ['txt']), false, 'reject subdir');
assert_eq(MCPI\Transaction_Controller::sanitizeFilename('.hidden.txt', ['txt']), false, 'reject dotfile');
assert_eq(MCPI\Transaction_Controller::sanitizeFilename("bad\0.txt", ['txt']), false, 'reject null byte');
assert_eq(MCPI\Transaction_Controller::sanitizeFilename('shell.php', ['png', 'txt']), false, 'reject disallowed extension');

// 3. Realpath confinement
$tmp_base = sys_get_temp_dir() . '/money_sec_test_' . getmypid();
$tmp_outside = $tmp_base . '_outside.txt';
mkdir($tmp_base, 0700, true);
file_put_contents($tmp_base . '/ok.txt', 'hello');
file_put_contents($tmp_outside, 'secret');
symlink($tmp_outside, $tmp_base . '/escape.txt');

try
{
    assert_eq(MCPI\Transaction_Controller::resolveSafePath('ok.txt', $tmp_base . '/', ['txt']), realpath($tmp_base . '/ok.txt'), 'resolve valid file');
    assert_eq(MCPI\Transaction_Controller::resolveSafePath('escape.txt', $tmp_base . '/', ['txt']), false, 'block symlink escape outside base dir');
    assert_eq(MCPI\Transaction_Controller::resolveSafePath('../' . basename($tmp_outside), $tmp_base . '/', ['txt']), false, 'block relative escape');
}
finally
{
    @unlink($tmp_base . '/escape.txt');
    @unlink($tmp_base . '/ok.txt');
    @rmdir($tmp_base);
    @unlink($tmp_outside);
}

// 4. Form input allowlisting (prevents repeat/debug injection and traversal)
$filtered_form = MCPI\Transaction_Controller::filterFormInput([
    'amount' => '12.34',
    'file' => '../../config/db.php',
    'image' => '20270101-120000_receipt.png',
    'repeat' => ['is_repeat_child' => 1, 'parent_url' => 'javascript:alert(1)'],
    'debug_body_data' => '1',
    'unknown_key' => 'evil',
]);
assert_eq($filtered_form['amount'], '12.34', 'keep allowed amount');
assert_eq($filtered_form['file'], '', 'strip traversal file');
assert_eq($filtered_form['image'], '20270101-120000_receipt.png', 'keep valid image');
assert_true(!array_key_exists('repeat', $filtered_form), 'strip repeat from GET/POST');
assert_true(!array_key_exists('debug_body_data', $filtered_form), 'strip debug_body_data');
assert_true(!array_key_exists('unknown_key', $filtered_form), 'strip unknown keys');

// 5. Save column allowlisting (prevents mass assignment)
$filtered_save = MCPI\Transaction_Controller::filterSaveData([
    'amount' => '42.00',
    'notes' => 'Coffee',
    'image' => '../../etc/passwd',
    'file' => '20270101-120000_note.txt',
    'csrf_token' => 'abc',
    'extra_column' => 'injected',
]);
assert_eq($filtered_save['amount'], '42.00', 'keep save amount');
assert_eq($filtered_save['image'], '', 'strip traversal image on save');
assert_eq($filtered_save['file'], '20270101-120000_note.txt', 'keep valid file on save');
assert_true(!array_key_exists('csrf_token', $filtered_save), 'strip csrf_token from DB payload');
assert_true(!array_key_exists('extra_column', $filtered_save), 'strip extra column from DB payload');

// 6. Session token hashing, CSRF verification, and cookie flags
$token1 = MCPI\Login_Helper::generateToken();
$token2 = MCPI\Login_Helper::generateToken();
assert_eq(strlen($token1), 64, '256-bit hex token length');
assert_true($token1 !== $token2, 'tokens are unique');

$hashed = MCPI\Login_Helper::hashToken($token1);
assert_true($hashed !== $token1, 'stored token is hashed');
$sessions = [$hashed => time() + 3600];
assert_eq(MCPI\Login_Helper::findSessionKey($sessions, $token1), $hashed, 'findSessionKey matches hashed token');
assert_eq(MCPI\Login_Helper::findSessionKey($sessions, $token2), null, 'findSessionKey rejects wrong token');

$_COOKIE['money_token'] = $token1;
$csrf = MCPI\Login_Helper::getCsrfToken();
assert_true($csrf !== '' && strlen($csrf) === 64, 'CSRF token derived');
assert_true(MCPI\Login_Helper::verifyCsrfToken($csrf), 'verifyCsrfToken accepts matching token');
assert_true(!MCPI\Login_Helper::verifyCsrfToken('wrong'), 'verifyCsrfToken rejects wrong token');
assert_true(!MCPI\Login_Helper::verifyCsrfToken(''), 'verifyCsrfToken rejects empty token');

$cookie_opts = MCPI\Login_Helper::cookieOptions(time() + 3600);
assert_eq($cookie_opts['httponly'], true, 'cookie httponly enabled');
assert_eq($cookie_opts['secure'], true, 'cookie secure enabled');
assert_eq($cookie_opts['samesite'], 'Lax', 'cookie samesite Lax');
