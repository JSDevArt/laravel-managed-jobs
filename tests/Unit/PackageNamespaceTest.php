<?php

namespace JSDevArt\LaravelManagedJobs\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class PackageNamespaceTest extends TestCase
{
    private const NAMESPACE = 'JSDevArt\\LaravelManagedJobs\\';

    private const SCANNED = ['src', 'tests', 'config', 'database', '.github', 'composer.json', 'README.md', 'phpunit.xml'];

    public function test_no_package_file_mentions_the_previous_vendor_namespace(): void
    {
        $previousVendor = 'Your' . 'Vendor';

        $offending = array_values(array_filter(
            $this->packageFiles(),
            fn (string $file): bool => str_contains(file_get_contents($file), $previousVendor),
        ));

        $this->assertSame([], $offending);
    }

    public function test_composer_declares_the_autoload_and_provider_under_the_package_namespace(): void
    {
        $composer = json_decode(file_get_contents($this->root() . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['src/'], array_values($composer['autoload']['psr-4']));
        $this->assertSame([self::NAMESPACE], array_keys($composer['autoload']['psr-4']));
        $this->assertSame([self::NAMESPACE . 'Tests\\'], array_keys($composer['autoload-dev']['psr-4']));
        $this->assertSame(
            [self::NAMESPACE . 'ManagedJobsServiceProvider'],
            $composer['extra']['laravel']['providers'],
        );
    }

    private function packageFiles(): array
    {
        $files = [];

        foreach (self::SCANNED as $entry) {
            $path = $this->root() . '/' . $entry;

            if (is_file($path)) {
                $files[] = $path;

                continue;
            }

            if (! is_dir($path)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
