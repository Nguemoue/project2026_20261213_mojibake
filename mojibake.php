#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "mojibake is a CLI tool\n");
    exit(2);
}

require_once __DIR__ . '/src/mojibake.php';

exit(mojibake_main($argv));
