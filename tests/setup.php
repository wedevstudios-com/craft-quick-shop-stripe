<?php

// Quick Shop's tests include this before each test and with each request to their web server.

use wedevstudios\quickshopstripe\tests\Support\FakeStripe;

require_once __DIR__ . '/Support/FakeStripe.php';
FakeStripe::use();
