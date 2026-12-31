<?php

// Craft is started by the tests of Quick Shop, which are found in the folder next to this one. tests/run has loaded the
// packages of a test site before.
ini_set('memory_limit', '512M');

spl_autoload_register(static function(string $class): void {
    foreach (['wedevstudios\\quickshopstripe\\tests\\' => __DIR__, 'wedevstudios\\quickshop\\tests\\' => getenv('QSHOP_TESTS')] as $prefix => $folder) {
        if (str_starts_with($class, $prefix)) {
            $file = $folder . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }
});
