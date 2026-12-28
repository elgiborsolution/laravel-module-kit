<?php
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$ctl = $c->controller();
$a = fn (string $ability) => Php::str($s->key().'.'.$ability);
$r = $s->report;
$hasLookups = $r !== null && $r->columnsWhere(fn ($col) => $col['type'] === 'lookup') !== [];
?>
<?= "<?php\n" ?>

// <?= $c->header() ?>


use <?= $c->namespace ?>\Http\Controllers\<?= $ctl ?>;
use ElgiborSolution\Support\Http\PackageRoutes;
use Illuminate\Support\Facades\Route;

// Prefix + middleware from config('<?= $s->key() ?>.routes'). Read-only report: every route has a Gate ability on top
// of auth (<?= $c->policy() ?>). Unknown lookup fields are a 404 from the controller.
PackageRoutes::api(<?= Php::str($s->key()) ?>, function () {
    Route::name(<?= Php::str($s->key().'.') ?>)->controller(<?= $ctl ?>::class)->group(function () {
        Route::get('/', 'index')->name('index')->can(<?= $a('viewAny') ?>);
<?php if ($s->exportCsv): ?>
        Route::get('export', 'export')->name('export')->can(<?= $a('export') ?>);
<?php endif; ?>
<?php if ($hasLookups): ?>
        Route::get('lookups/{field}', 'lookup')->name('lookup')->where('field', '[a-z0-9_]+')->can(<?= $a('viewAny') ?>);
<?php endif; ?>
<?php if ($r?->detail !== null): ?>
        Route::get('{id}/detail', 'detail')->name('detail')->where('id', '[A-Za-z0-9-]+')->can(<?= $a('viewAny') ?>);
<?php endif; ?>
    });
});
