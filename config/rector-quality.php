<?php

use Rector\Config\RectorConfig;
use Rector\Php80\Rector\Identical\StrStartsWithRector;

return RectorConfig::configure()
    ->withPaths([__DIR__ . '/../wordpress/mu-plugins'])
    // CI keeps this folder between runs. A file with a proposal is never cached.
    ->withCache(__DIR__ . '/../.artifacts/rector')
    ->withRules([StrStartsWithRector::class]);
