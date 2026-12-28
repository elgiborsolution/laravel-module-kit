<?php

namespace ElgiborSolution\ModuleKit\Spec;

use InvalidArgumentException;

/**
 * The report `formula` grammar, parsed when generating and compiled to plain PHP (never eval'd at runtime):
 *
 *   expr := number | column | fn "(" expr ("," expr)* ")"
 *   fn   := ratio(a, b) | percent(a, b) | diff(a, b) | sum(a, ...) | mean_nonzero(a, ...) | min(a, ...) | max(a, ...)
 *
 * Division by 0 or null gives 0. A column is another report column (null counts as 0).
 *
 * @phpstan-type Node array{0: 'num', 1: string}|array{0: 'col', 1: string}|array{0: 'fn', 1: string, 2: list<mixed>}
 */
final class Formula
{
    /** function => [min args, max args] (null = unbounded) */
    public const FUNCTIONS = [
        'ratio' => [2, 2],
        'percent' => [2, 2],
        'diff' => [2, 2],
        'sum' => [1, null],
        'mean_nonzero' => [1, null],
        'min' => [1, null],
        'max' => [1, null],
    ];

    /** @var list<string> */
    private array $tokens = [];

    private int $at = 0;

    /**
     * @return array<mixed> the syntax tree (Node)
     *
     * @throws InvalidArgumentException with a human message
     */
    public static function parse(string $formula): array
    {
        $parser = new self;
        preg_match_all('/\s*([a-z_][a-z0-9_]*|\d+(?:\.\d+)?|[(),]|\S)/', $formula, $m);
        $parser->tokens = $m[1];
        if ($parser->tokens === []) {
            throw new InvalidArgumentException('empty formula');
        }
        $node = $parser->expr(0);
        if ($parser->at < count($parser->tokens)) {
            throw new InvalidArgumentException("unexpected '{$parser->tokens[$parser->at]}'");
        }

        return $node;
    }

    /**
     * Column names the formula reads, in order of appearance.
     *
     * @param  array<mixed>  $node
     * @return list<string>
     */
    public static function refs(array $node): array
    {
        if ($node[0] === 'col') {
            return [(string) $node[1]];
        }
        $refs = [];
        if ($node[0] === 'fn') {
            foreach ((array) $node[2] as $arg) {
                array_push($refs, ...self::refs((array) $arg));
            }
        }

        return array_values(array_unique($refs));
    }

    /**
     * PHP expression over $var (an array of column => int|float|null). Helpers used: self::ratio(), self::meanNonzero(),
     * self::num() (the generated controller defines them).
     *
     * @param  array<mixed>  $node
     */
    public static function php(array $node, string $var = '$row'): string
    {
        if ($node[0] === 'num') {
            return (string) $node[1]; // digits and one dot only (tokenizer)
        }
        if ($node[0] === 'col') {
            return 'self::num('.$var.'['.var_export((string) $node[1], true).'])';
        }
        $args = array_map(fn ($a) => self::php((array) $a, $var), (array) $node[2]);

        return match ($node[1]) {
            'ratio' => "self::ratio({$args[0]}, {$args[1]})",
            'percent' => "self::ratio({$args[0]} * 100, {$args[1]})",
            'diff' => "({$args[0]} - {$args[1]})",
            'sum' => count($args) === 1 ? $args[0] : '('.implode(' + ', $args).')',
            'mean_nonzero' => 'self::meanNonzero(['.implode(', ', $args).'])',
            'min' => count($args) === 1 ? $args[0] : 'min('.implode(', ', $args).')',
            'max' => count($args) === 1 ? $args[0] : 'max('.implode(', ', $args).')',
            default => throw new InvalidArgumentException("unknown function {$node[1]}"),
        };
    }

    /**
     * Functions used by a formula (to emit only the helpers it needs).
     *
     * @param  array<mixed>  $node
     * @return list<string>
     */
    public static function functions(array $node): array
    {
        if ($node[0] !== 'fn') {
            return [];
        }
        $fns = [(string) $node[1]];
        foreach ((array) $node[2] as $arg) {
            array_push($fns, ...self::functions((array) $arg));
        }

        return array_values(array_unique($fns));
    }

    /** @return array<mixed> */
    private function expr(int $depth): array
    {
        if ($depth > 20) {
            throw new InvalidArgumentException('nested too deeply');
        }
        $token = $this->tokens[$this->at] ?? null;
        if ($token === null) {
            throw new InvalidArgumentException('unexpected end');
        }
        $this->at++;
        if (preg_match('/^\d+(\.\d+)?$/', $token) === 1) {
            return ['num', $token];
        }
        if (preg_match('/^[a-z_][a-z0-9_]*$/', $token) !== 1) {
            throw new InvalidArgumentException("unexpected '{$token}'");
        }
        if (($this->tokens[$this->at] ?? null) !== '(') {
            return ['col', $token];
        }
        if (! isset(self::FUNCTIONS[$token])) {
            throw new InvalidArgumentException("unknown function {$token}() (allowed: ".implode(', ', array_keys(self::FUNCTIONS)).')');
        }
        $this->at++;
        $args = [$this->expr($depth + 1)];
        while (($this->tokens[$this->at] ?? null) === ',') {
            $this->at++;
            $args[] = $this->expr($depth + 1);
        }
        if (($this->tokens[$this->at] ?? null) !== ')') {
            throw new InvalidArgumentException("expected ')' after the arguments of {$token}()");
        }
        $this->at++;
        [$min, $max] = self::FUNCTIONS[$token];
        if (count($args) < $min || ($max !== null && count($args) > $max)) {
            throw new InvalidArgumentException("{$token}() takes {$min} argument(s), got ".count($args));
        }

        return ['fn', $token, $args];
    }
}
