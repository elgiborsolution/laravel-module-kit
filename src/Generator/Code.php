<?php

namespace ElgiborSolution\ModuleKit\Generator;

use ElgiborSolution\ModuleKit\Spec\Field;
use ElgiborSolution\ModuleKit\Spec\ModuleSpec;

/** Per-field code fragments shared by the stubs (column, cast, rules, faker value, docblock type). */
final class Code
{
    /** Values of approval_status: draft until submitted, then what approval-flow's state driver writes. */
    public const APPROVAL_STATES = ['draft', 'pending_approval', 'returned', 'rejected', 'approved', 'cancelled'];

    /** approval_status values that allow edits and a (new) submit. */
    public const APPROVAL_EDITABLE = ['draft', 'returned', 'rejected', 'cancelled'];

    /** E.164-ish after normalisation (see the generated request's normalizePhone()). */
    public const PHONE_REGEX = '/^\+[1-9][0-9]{7,14}$/';

    /** Official dotted region code formats per level (@elgiborsolution/indonesian-regions). */
    public const REGION_REGEX = [
        'province' => '/^\d{2}$/',
        'city' => '/^\d{2}\.\d{2}$/',
        'district' => '/^\d{2}\.\d{2}\.\d{2}$/',
        'subdistrict' => '/^\d{2}\.\d{2}\.\d{2}\.\d{4}$/',
    ];

    public const REGION_SAMPLE = [
        'province' => '31',
        'city' => '31.71',
        'district' => '31.71.01',
        'subdistrict' => '31.71.01.1001',
    ];

    /** Migration column statement (without `$table->` indentation). */
    public static function column(Field $f, Context $c): string
    {
        $n = Php::str($f->name);
        $col = match ($f->type) {
            'string', 'email', 'phone', 'region', 'enum' => "string({$n}, {$f->maxLength()})",
            'text' => "text({$n})",
            'integer' => "integer({$n})",
            'decimal' => "decimal({$n}, {$f->precision}, {$f->scale})",
            'boolean' => "boolean({$n})->default(false)",
            'date' => "date({$n})",
            'datetime' => "dateTime({$n})",
            'lookup' => $c->lookup($f)['int'] ? "unsignedBigInteger({$n})" : "string({$n}, 64)",
            default => throw new \LogicException("Unknown type {$f->type}"),
        };

        return '$table->'.$col.($f->type !== 'boolean' && ! $f->required() ? '->nullable()' : '').';';
    }

    /** Eloquent cast, or null for plain strings. */
    public static function cast(Field $f): ?string
    {
        return match ($f->type) {
            'integer' => 'integer',
            'decimal' => "decimal:{$f->scale}",
            'boolean' => 'boolean',
            'date' => 'date:Y-m-d',
            'datetime' => 'datetime',
            'lookup' => null,
            default => null,
        };
    }

    /** PHPDoc type of the model property. */
    public static function docType(Field $f, Context $c): string
    {
        $type = match ($f->type) {
            'integer' => 'int',
            'boolean' => 'bool',
            'date', 'datetime' => '\Illuminate\Support\Carbon',
            'lookup' => $c->lookup($f)['int'] ? 'int' : 'string',
            default => 'string',
        };

        return $f->type === 'boolean' || $f->required() ? $type : $type.'|null';
    }

    /**
     * Validation rules as PHP expressions (one per element). Uniqueness and lookups are scoped to the tenant.
     *
     * @return list<string>
     */
    public static function rules(Field $f, Context $c): array
    {
        $s = $c->spec;
        $rules = [Php::str($f->type === 'boolean' ? 'required' : ($f->required() ? 'required' : 'nullable'))];
        if ($f->type === 'boolean') {
            $rules = [Php::str('sometimes'), Php::str('boolean')];
        }
        $rules = array_merge($rules, array_map(fn (string $r) => Php::str($r), match ($f->type) {
            'string', 'text', 'region' => ['string', 'max:'.$f->maxLength()],
            'email' => ['string', 'max:255', 'email:rfc'],
            'phone' => ['string', 'regex:'.self::PHONE_REGEX],
            'enum' => ['string'],
            'integer' => ['integer', 'between:-2147483648,2147483647'],
            'decimal' => ['numeric', $f->scale > 0
                ? 'regex:/^-?\d{1,'.($f->precision - $f->scale).'}(\.\d{1,'.$f->scale.'})?$/'
                : 'regex:/^-?\d{1,'.$f->precision.'}$/'],
            'date' => ['date_format:Y-m-d'],
            'datetime' => ['date'],
            'lookup' => $c->lookup($f)['int'] ? ['bail', 'integer'] : ['bail', 'string', 'max:64'],
            default => [],
        }));
        if ($f->type === 'enum') {
            $rules[] = 'Rule::in(array_keys('.$c->model().'::'.self::optionsConst($f).'))';
        }
        if ($f->type === 'region') {
            $rules[] = $c->features['region_rule']
                ? 'new IndonesianRegionCode('.Php::str((string) $f->level).($f->within !== null ? ', parent: '.Php::str($f->within) : '').')'
                : '$this->regionRule('.Php::str((string) $f->level).')';
        }
        foreach ($f->extraRules() as $rule) {
            $rules[] = Php::str($rule);
        }
        if ($f->unique) {
            $u = 'Rule::unique('.$c->model().'::class, '.Php::str($f->name).')';
            if ($s->tenant) {
                $u .= "->where('tenant_id', \$tenant)";
            }
            $rules[] = $u.'->ignore($this->ignoreId())';
        }
        if ($f->type === 'lookup' && $f->lookup !== null) {
            $meta = $c->lookup($f);
            $e = 'Rule::exists('.$f->lookup->shortModel().'::class, '.Php::str($meta['key']).')';
            if ($f->lookup->tenant) {
                $e .= "->where('tenant_id', \$tenant)";
            }
            if ($f->lookup->dependsOn !== null) {
                $e .= '->where('.Php::str((string) $f->lookup->parentColumn).', $this->parentKey('.Php::str($f->lookup->dependsOn).'))';
            }
            $rules[] = $e;
        }

        return $rules;
    }

    public static function optionsConst(Field $f): string
    {
        return strtoupper($f->name).'_OPTIONS';
    }

    /** Factory value expression. $a is the attributes array inside lookup closures. */
    public static function fake(Field $f, Context $c): string
    {
        $digits = self::ruleArg($f, 'digits');
        $unique = $f->unique ? 'fake()->unique()->' : 'fake()->';

        return match ($f->type) {
            'string' => $digits !== null
                ? $unique.'numerify('.Php::str(str_repeat('#', (int) $digits)).')'
                : $unique.'lexify('.Php::str(str_repeat('?', max(1, min(12, $f->maxLength())))).')',
            'text' => 'fake()->sentence()',
            'email' => $unique.'safeEmail()',
            'phone' => $unique.'numerify(\'+628##########\')',
            'integer' => $unique.'numberBetween('.(self::ruleArg($f, 'min') ?? '1').', '.(self::ruleArg($f, 'max') ?? '100000').')',
            'decimal' => 'fake()->numerify(\'###\')'.($f->scale > 0 ? '.'.Php::str('.'.str_repeat('5', $f->scale)) : ''),
            'boolean' => 'fake()->boolean()',
            'date' => $f->unique ? 'fake()->unique()->date()' : 'fake()->date()',
            'datetime' => 'fake()->dateTime()->format(\'Y-m-d H:i:s\')',
            'enum' => 'fake()->randomElement(array_keys('.$c->model().'::'.self::optionsConst($f).'))',
            'region' => Php::str(self::REGION_SAMPLE[(string) $f->level]),
            'lookup' => self::fakeLookup($f, $c),
            default => 'null',
        };
    }

    private static function fakeLookup(Field $f, Context $c): string
    {
        $l = $f->lookup;
        if ($l === null) {
            return 'null';
        }
        $state = [];
        if ($l->tenant) {
            $state[] = "'tenant_id' => \$a['tenant_id']";
        }
        if ($l->dependsOn !== null) {
            $state[] = Php::str((string) $l->parentColumn)." => \$a[".Php::str($l->dependsOn).']';
        }

        return 'fn (array $a) => '.$l->shortModel().'::factory()->create(['.implode(', ', $state).'])->getKey()';
    }

    /** Argument of an extra rule like digits:16 / min:3, or null. */
    public static function ruleArg(Field $f, string $rule): ?string
    {
        foreach ($f->rules as $r) {
            if (str_starts_with($r, $rule.':')) {
                return substr($r, strlen($rule) + 1);
            }
        }

        return null;
    }

    /** Field the generated tests can write ordered values to for the sort test, or null. */
    public static function sortProbe(ModuleSpec $s): ?Field
    {
        foreach ($s->fields as $f) {
            if ($f->sort && in_array($f->type, ['integer', 'date', 'datetime'], true)) {
                return $f;
            }
            if ($f->sort && $f->type === 'string' && $f->extraRules() === [] && ! $f->unique) {
                return $f;
            }
        }

        return null;
    }

    /**
     * Two ordered raw values for sortProbe().
     *
     * @return array{0: string, 1: string}
     */
    public static function sortValues(Field $f): array
    {
        return match ($f->type) {
            'integer' => ['1', '2'],
            'date' => ['2020-01-01', '2021-01-01'],
            'datetime' => ['2020-01-01 00:00:00', '2021-01-01 00:00:00'],
            default => ['aaa', 'bbb'],
        };
    }

    /** Regex matching numbers of a Sequence format, for tests. */
    public static function numberRegex(string $format): string
    {
        $parts = preg_split('/(\{[A-Z]+(?::\d+)?\})/', $format, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $regex = '';
        foreach ($parts as $part) {
            $regex .= match (true) {
                $part === '{YEAR}' => '\d{4}',
                in_array($part, ['{YY}', '{MONTH}', '{DAY}'], true) => '\d{2}',
                $part === '{SEQ}' => '\d{4,}',
                preg_match('/^\{SEQ:(\d+)\}$/', $part, $m) === 1 => '\d{'.$m[1].',}',
                default => preg_quote($part, '#'),
            };
        }

        return '#^'.$regex.'$#';
    }

    /** Fake upload expression for an attachment type in generated tests (real bytes: content is sniffed). */
    public static function fakeUpload(\ElgiborSolution\ModuleKit\Spec\Attachment $a): string
    {
        foreach (['png', 'jpg', 'jpeg', 'webp'] as $ext) {
            if (in_array($ext, $a->mimes, true)) {
                return "UploadedFile::fake()->image('{$a->name}.{$ext}', 8, 8)";
            }
        }

        return "UploadedFile::fake()->createWithContent('{$a->name}.pdf', \"%PDF-1.4\\n1 0 obj<<>>endobj\\ntrailer<<>>\\n%%EOF\\n\")";
    }
}
