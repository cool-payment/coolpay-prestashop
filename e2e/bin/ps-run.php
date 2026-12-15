<?php

/**
 * Test helper: boots the PrestaShop shop given as the first argument and runs the PHP code read from stdin
 * (the code echoes JSON). Used by the e2e suite to read order state; never shipped in the module zip.
 */

declare(strict_types=1);

$shop = $argv[1] ?? '';
if ($shop === '' || !is_file($shop . '/config/config.inc.php')) {
    fwrite(STDERR, "usage: ps-run.php <shop dir> < code.php\n");
    exit(2);
}
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost:8082';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REQUEST_METHOD'] = 'GET';
chdir($shop);
require $shop . '/config/config.inc.php';
$code = stream_get_contents(STDIN);
eval($code);
