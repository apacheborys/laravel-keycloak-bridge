<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

// The bridge requires the illuminate/* split packages. The dev install has laravel/framework (through
// orchestra/testbench), which replaces them, so every Illuminate class is found in laravel/framework: the analyser
// then sees laravel/framework as a shadow dependency and the splits as unused. The consumer install
// (.github/consumer, no dev packages) resolves the splits alone.
$illuminate = [
    'illuminate/auth',
    'illuminate/console',
    'illuminate/container',
    'illuminate/contracts',
    'illuminate/database',
    'illuminate/http',
    'illuminate/routing',
    'illuminate/support',
];

return new Configuration()
    ->ignoreErrorsOnPackages($illuminate, [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnPackage('laravel/framework', [ErrorType::SHADOW_DEPENDENCY]);
