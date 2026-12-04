<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Tests\Conformance;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Locates the pinned contracts checkout: $SILOKIT_CONTRACTS_DIR, else ./.contracts.
 * Fails (does not skip) when it is missing or not the version and commit in contracts.lock.json.
 */
abstract class ContractsTestCase extends TestCase
{
    private static ?string $dir = null;

    protected static function dir(): string
    {
        if (self::$dir !== null) {
            return self::$dir;
        }
        $root = \dirname(__DIR__, 2);
        $lock = json_decode((string) file_get_contents($root . '/contracts.lock.json'), true, flags: JSON_THROW_ON_ERROR);
        $dir = getenv('SILOKIT_CONTRACTS_DIR') ?: $root . '/.contracts';
        if (!is_file($dir . '/compatibility/manifest.yaml')) {
            self::fail("Contracts not found at {$dir}. Set SILOKIT_CONTRACTS_DIR or check out {$lock['repository']} at {$lock['commit']} into .contracts.");
        }
        $manifest = Yaml::parseFile($dir . '/compatibility/manifest.yaml');
        self::assertSame($lock['version'], $manifest['contracts_version'], 'Contracts version differs from contracts.lock.json.');
        if (is_dir($dir . '/.git')) {
            $head = trim((string) shell_exec('git -C ' . escapeshellarg($dir) . ' rev-parse HEAD 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null')));
            self::assertSame($lock['commit'], $head, 'Contracts checkout is not the pinned commit.');
        }

        return self::$dir = $dir;
    }

    protected static function json(string $path, bool $assoc = true): mixed
    {
        return json_decode((string) file_get_contents(self::dir() . '/' . $path), $assoc, flags: JSON_THROW_ON_ERROR);
    }

    protected static function yaml(string $path): mixed
    {
        return Yaml::parseFile(self::dir() . '/' . $path);
    }
}
