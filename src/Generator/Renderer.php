<?php

namespace ElgiborSolution\ModuleKit\Generator;

use RuntimeException;

/**
 * Plain PHP templates (resources/stubs/*.php): the stub is package code, the spec only reaches it as data and
 * leaves it through Php::* literal helpers. No eval, no template language. As in any PHP file, the newline right
 * after `?>` is dropped, so stubs leave an empty line after a line ending in an echo.
 */
final class Renderer
{
    public function __construct(private readonly string $directory) {}

    public static function default(): self
    {
        return new self(dirname(__DIR__, 2).'/resources/stubs');
    }

    /** @param  array<string, mixed>  $vars */
    public function render(string $stub, array $vars): string
    {
        $file = $this->directory.'/'.$stub.'.php';
        if (! is_file($file)) {
            throw new RuntimeException("Stub {$stub} not found");
        }

        $level = ob_get_level();
        ob_start();
        try {
            (static function (string $__file, array $__vars): void {
                extract($__vars, EXTR_SKIP);
                require $__file;
            })($file, $vars);
        } finally {
            $out = '';
            while (ob_get_level() > $level) {
                $out = (string) ob_get_clean().$out;
            }
        }

        // Collapse runs of blank lines left by conditional blocks; one trailing newline.
        return rtrim((string) preg_replace("/\n{3,}/", "\n\n", $out))."\n";
    }
}
