<?php
declare(strict_types = 1);

$directory = getenv('CRON_RUN_HTTP_FIXTURE');
if ($directory !== false) {
    touch($directory . '/started');
    $deadline = hrtime(true) + 15_000_000_000;
    while (! is_file($directory . '/continue')) {
        if (hrtime(true) >= $deadline) {
            exit(1);
        }
        usleep(10_000);
        clearstatcache();
    }
}

echo 'Cron fixture output';
