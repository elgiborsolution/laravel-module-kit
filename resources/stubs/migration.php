<?php
use ElgiborSolution\ModuleKit\Generator\Code;
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
/** @var list<array{0: string, 1: list<string>, 2: string}> $indexes */
/** @var list<array{0: string, 1: string, 2: string, 3: string}> $foreign */
$t = Php::str($s->table);
?>
<?= "<?php\n" ?>

// <?= $c->header() ?>


use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable(<?= $t ?>)) {
            throw new \RuntimeException(<?= Php::str("Table {$s->table} already exists (created outside this migration); choose another module table or drop it first.") ?>);
        }

        Schema::create(<?= $t ?>, function (Blueprint $table) {
            $table->id();
<?php if ($s->tenant): ?>
            $table->string('tenant_id', 64)->default('');
<?php endif; ?>
<?php if ($s->number !== null): ?>
            $table->string(<?= Php::str($s->number['field']) ?>, 64)->nullable();
<?php endif; ?>
<?php foreach ($s->fields as $f): ?>
            <?= Code::column($f, $c) ?>

<?php endforeach; ?>
<?php if ($s->workflow !== null): ?>
            $table->string('approval_status', 32)->default('draft');
            $table->timestamp('approved_at')->nullable(); // set once by the approval listener (redelivery guard)
<?php endif; ?>
<?php if ($s->lifecycle !== null): ?>
            $table->string(<?= Php::str($s->lifecycle['field']) ?>, 32)->nullable();
<?php endif; ?>
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

<?php foreach ($indexes as [$kind, $columns, $name]): ?>
            $table-><?= $kind ?>(<?= Php::arr($columns) ?>, <?= Php::str($name) ?>);
<?php endforeach; ?>
<?php foreach ($foreign as [$column, $references, $on, $name]): ?>
            $table->foreign(<?= Php::str($column) ?>, <?= Php::str($name) ?>)->references(<?= Php::str($references) ?>)->on(<?= Php::str($on) ?>)->restrictOnDelete();
<?php endforeach; ?>
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(<?= $t ?>);
    }
};
