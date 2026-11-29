<?php
declare(strict_types = 1);

use Slothsoft\Core\ServerEnvironment;
use Slothsoft\Farah\Module\Module;

require dirname(__DIR__) . '/vendor/autoload.php';

$directory = getenv('CRON_RUN_HTTP_FIXTURE');
if ($directory === false) {
    throw new RuntimeException('Missing HTTP fixture directory.');
}

ServerEnvironment::setCacheDirectory($directory);
ServerEnvironment::setLogDirectory($directory);
ServerEnvironment::setDataDirectory($directory);
Module::registerWithXmlManifestAndDefaultAssets('slothsoft@cron-test', $directory);

require __DIR__ . '/index.php';
