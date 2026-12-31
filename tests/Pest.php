<?php

use wedevstudios\quickshop\tests\Support\IntegrationTestCase;

$shop = getenv('QSHOP_TESTS');
foreach (['processes', 'products', 'orders', 'store', 'users', 'volumes'] as $file) {
    require_once "$shop/Support/$file.php";
}
require_once __DIR__ . '/Support/stripe.php';

uses(IntegrationTestCase::class)->in('Integration');
