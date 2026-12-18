<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Composer\Autoload\ClassLoader;

// Unit tests run without a kernel or database, so this only registers the plugin's own namespaces.
$pluginRoot = \dirname(__DIR__, 2);

/** @var ClassLoader $classLoader */
$classLoader = require ($_SERVER['PROJECT_ROOT'] ?? \dirname($pluginRoot, 3)) . '/vendor/autoload.php';

/** @var array{autoload: array{psr-4: array<string, string>}, autoload-dev: array{psr-4: array<string, string|list<string>>}} $composer */
$composer = \json_decode((string) \file_get_contents($pluginRoot . '/composer.json'), true, flags: \JSON_THROW_ON_ERROR);

foreach ([...$composer['autoload']['psr-4'], ...$composer['autoload-dev']['psr-4']] as $namespace => $paths) {
    $classLoader->addPsr4($namespace, \array_map(static fn (string $path) => $pluginRoot . '/' . $path, (array) $paths), true);
}
