<?php

namespace ElgiborSolution\ModuleKit\Tests\Unit;

use ElgiborSolution\ModuleKit\Generator\Context;
use ElgiborSolution\ModuleKit\Generator\ModuleGenerator;
use ElgiborSolution\ModuleKit\Generator\Renderer;
use ElgiborSolution\ModuleKit\Spec\SpecLoader;
use ElgiborSolution\ModuleKit\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Backward compatibility: the 1.0 fixture specs generate byte-identical files to what kit 1.0.0 generated
 * (tests/Fixtures/golden/<spec>/, captured from the 1.0.0 tag). Never regenerate these to make a change pass:
 * a diff here is a breaking change for every 1.x app.
 */
class GoldenOutputTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function specs(): iterable
    {
        yield 'product' => ['product'];
        yield 'salesman-basic' => ['salesman-basic'];
        yield 'salesman' => ['salesman'];
    }

    #[DataProvider('specs')]
    public function test_1_0_specs_generate_byte_identical_output(string $name): void
    {
        $golden = dirname(__DIR__).'/Fixtures/golden/'.$name;
        $files = self::generate($name);
        if (getenv('MODULE_KIT_WRITE_GOLDEN') === '1') {
            foreach ($files as $path => $contents) {
                @mkdir(dirname("{$golden}/{$path}"), 0755, true);
                file_put_contents("{$golden}/{$path}", $contents);
            }
        }

        $expected = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($golden, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            $expected[substr($file->getPathname(), strlen($golden) + 1)] = (string) file_get_contents($file->getPathname());
        }
        ksort($expected);
        ksort($files);

        $this->assertSame(array_keys($expected), array_keys($files));
        foreach ($expected as $path => $contents) {
            $this->assertSame($contents, $files[$path], "{$name}: {$path} differs from 1.0.0");
        }
    }

    /** @return array<string, string> */
    private static function generate(string $name): array
    {
        $spec = (new SpecLoader(checkClasses: false))->load(self::spec($name.'.yaml'));
        $lookups = [];
        foreach ($spec->lookups() as $field) {
            $lookups[$field->name] = ['table' => $field->name === 'company_id' ? 'companies' : 'branches', 'key' => 'id', 'int' => true];
        }
        $context = new Context($spec, $name.'.yaml', 'App', 'App\\Models\\User', 'Tests\\TestCase', $lookups,
            ['region_rule' => true, 'lifecycle' => true, 'approval' => true, 'provisioning' => true]);
        $paths = ['app' => 'app', 'database' => 'database', 'routes' => 'routes', 'config' => 'config', 'tests' => 'tests/Feature/Modules', 'docs' => 'docs/openapi'];
        $files = [];
        foreach ((new ModuleGenerator(Renderer::default(), $paths))->generate($context, '2026_01_01_000000', []) as $file) {
            $files[$file->path] = $file->contents;
        }

        return $files;
    }
}
