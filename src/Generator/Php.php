<?php

namespace ElgiborSolution\ModuleKit\Generator;

/**
 * PHP literal writer for stubs. Every spec value reaches generated code only through these methods, which
 * produce escaped literals (var_export), so a spec cannot inject code.
 */
final class Php
{
    public static function str(string $value): string
    {
        return var_export($value, true);
    }

    /** Spec text placed in a PHP comment: cannot close the comment or leave PHP mode, one line. */
    public static function comment(string $text): string
    {
        return str_replace(['*/', '?>', "\r", "\n"], ['* /', '? >', ' ', ' '], $text);
    }

    /** Inline literal: scalars, null, lists and maps (short array syntax, keys in given order). */
    public static function val(mixed $value): string
    {
        return match (true) {
            is_array($value) => self::arr($value),
            is_string($value) => self::str($value),
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => (string) $value,
            $value === null => 'null',
            default => throw new \InvalidArgumentException('Unsupported literal type '.get_debug_type($value)),
        };
    }

    /** @param  array<mixed>  $value */
    public static function arr(array $value): string
    {
        if ($value === []) {
            return '[]';
        }
        $items = [];
        foreach ($value as $k => $v) {
            $items[] = array_is_list($value) ? self::val($v) : self::val($k).' => '.self::val($v);
        }

        return '['.implode(', ', $items).']';
    }

    /**
     * Multi-line literal for config files; nested arrays indented by 4 spaces.
     *
     * @param  array<mixed>  $value
     */
    public static function block(array $value, int $indent = 0): string
    {
        if ($value === []) {
            return '[]';
        }
        $pad = str_repeat(' ', $indent + 4);
        $lines = [];
        $list = array_is_list($value);
        foreach ($value as $k => $v) {
            $literal = is_array($v) && self::needsBlock($v) ? self::block($v, $indent + 4) : self::val($v);
            $lines[] = $pad.($list ? '' : self::val($k).' => ').$literal.',';
        }

        return "[\n".implode("\n", $lines)."\n".str_repeat(' ', $indent).']';
    }

    /** @param  array<mixed>  $value */
    private static function needsBlock(array $value): bool
    {
        if (strlen(self::arr($value)) > 80) {
            return true;
        }
        foreach ($value as $v) {
            if (is_array($v) && $v !== []) {
                return ! array_is_list($value);
            }
        }

        return false;
    }

    /**
     * Index/constraint name within MySQL's 64-char limit, deterministic.
     *
     * @param  list<string>  $columns
     */
    public static function indexName(string $table, array $columns, string $type): string
    {
        $name = strtolower($table.'_'.implode('_', $columns).'_'.$type);

        return strlen($name) <= 60 ? $name : substr($table, 0, 40).'_'.substr(sha1($name), 0, 10).'_'.$type;
    }
}
