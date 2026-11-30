<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

// Syntax-lint EVERY PHP file in the plugin (including payments/paymos.php,
// cron/refunds.php, schemas/permissions/*.php, controllers, and tests).
$_srcRoot = PAYMOS_CSCART_PLUGIN_DIR;
$_iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
    $_srcRoot,
    FilesystemIterator::SKIP_DOTS
));
$_allPhpFiles = array();
$_compileFiles = array();
foreach ($_iter as $_f) {
    if (!$_f->isFile() || $_f->getExtension() !== 'php') {
        continue;
    }
    $_rel = str_replace(DIRECTORY_SEPARATOR, '/', substr($_f->getPathname(), strlen($_srcRoot)));
    if (preg_match('!(^|/)(vendor|node_modules|\.github)(/|$)!', $_rel)) {
        continue;
    }
    $_allPhpFiles[] = $_f->getPathname();
    if (preg_match('!(^|/)tests?(/|$)!', $_rel)
        || $_rel === 'app/addons/paymos/payments/paymos.php'
        || strpos($_rel, '/cron/') !== false
        || strpos($_rel, '/schemas/') !== false) {
        continue;
    }
    $_compileFiles[] = $_f->getPathname();
}
sort($_allPhpFiles);
sort($_compileFiles);

foreach ($_allPhpFiles as $_lintFile) {
    $_lintOut = array();
    $_lintExit = 0;
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($_lintFile) . ' 2>&1', $_lintOut, $_lintExit);
    if ($_lintExit !== 0) {
        fwrite(STDERR, "LINT FAIL {$_lintFile}:\n" . implode("\n", $_lintOut) . "\n");
        exit(1);
    }
}

// Compile every loadable plugin source file, not just the ones tests touch: the
// platform loads all of them, so a defect in an untested file must fail HERE.
// Constants the harness itself pre-defined may be re-defined by the plugin's
// entry file (the platform loads that file FIRST in production). Tolerate
// exactly those collisions; anything else — including a real duplicate between
// two plugin files — still fails the run.
$_predefined = get_defined_constants(true);
$_predefined = isset($_predefined['user']) ? $_predefined['user'] : array();
foreach ($_compileFiles as $_file) {
    set_error_handler(static function ($severity, $message, $file, $line) use ($_predefined) {
        if (preg_match('/Constant (\\w+) already defined/', $message, $_m)
            && array_key_exists($_m[1], $_predefined)) {
            return true;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    });
    try {
        require_once $_file;
    } finally {
        restore_error_handler();
    }
}
unset($_srcRoot, $_iter, $_allPhpFiles, $_compileFiles, $_lintFile, $_lintOut, $_lintExit, $_file, $_rel, $_f, $_predefined);

$testFiles = array(
    __DIR__ . '/ConfigTest.php',
    __DIR__ . '/CheckoutProcessorTest.php',
    __DIR__ . '/CheckoutNoticeTest.php',
    __DIR__ . '/WebhookProcessorTest.php',
    __DIR__ . '/PaidLateCallbackTest.php',
    __DIR__ . '/CrashRecoveryTest.php',
    __DIR__ . '/EventStoreTest.php',
    __DIR__ . '/RefundAdapterTest.php',
    __DIR__ . '/refund-native.php',
    __DIR__ . '/NativeRefundGuardTest.php',
    __DIR__ . '/AuditRegressionsTest.php',
);

foreach ($testFiles as $file) {
    require $file;
}

$tests = array_filter(get_defined_functions()['user'], static function ($name) {
    return strpos($name, 'test_cscart_') === 0;
});
sort($tests);

$count = 0;
$skipped = 0;
foreach ($tests as $test) {
    paymos_cscart_reset_test_state();
    try {
        $test();
    } catch (CsCartNativeSkipped $reason) {
        $skipped++;
        echo "SKIP {$test}: {$reason->getMessage()}\n";
        continue;
    }
    $count++;
    echo "PASS {$test}\n";
}

paymos_cscart_reset_test_state();
echo "OK {$count} tests; {$skipped} skipped\n";

// The Connect controller exits; its fixture runs each case in its own process.
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/ConnectCredentialsTest.php'), $connectStatus);
if ($connectStatus !== 0) {
    exit($connectStatus);
}
