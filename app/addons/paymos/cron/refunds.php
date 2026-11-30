<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

// Run only from the installed CS-Cart package, using its native bootstrap and DB.
if (!defined('BOOTSTRAP')) {
    if (!defined('AREA')) {
        define('AREA', 'A');
    }
    if (!defined('ACCOUNT_TYPE')) {
        define('ACCOUNT_TYPE', 'admin');
    }
    require dirname(__DIR__, 4) . '/init.php';
}
require_once dirname(__DIR__) . '/src/Autoloader.php';
\PaymosCsCart\Autoloader::register();
\PaymosCsCart\RefundSchema::ensure();

$cursor = isset($argv[1]) && is_string($argv[1]) && $argv[1] !== '' ? $argv[1] : null;
$adapter = new \PaymosCsCart\RefundAdapter(new \PaymosCsCart\RefundIntentStore());
$now = new \DateTimeImmutable('now');
$result = $cursor !== null
    ? $adapter->reconcileDue($now, $cursor)
    : $adapter->reconcileDueAll($now, 100);

echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
