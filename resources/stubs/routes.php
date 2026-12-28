<?php
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$m = $s->model;
$p = $s->variable();
$ctl = $c->controller();
?>
<?= "<?php\n" ?>

// <?= $c->header() ?>


use <?= $c->namespace ?>\Http\Controllers\<?= $ctl ?>;
use <?= $c->modelFqcn() ?>;
use ElgiborSolution\Support\Http\PackageRoutes;
use Illuminate\Support\Facades\Route;

// Prefix + middleware from config('<?= $s->key() ?>.routes'). Marked API routes: envelope error rendering and the
// X-Tenant header (allowed users only) apply. Every route has an ability (policy) on top of auth. Unknown lookup
// fields / attachment names are a 404 from the controller (a route constraint would hand them to other catch-alls).
PackageRoutes::api(<?= Php::str($s->key()) ?>, function () {
    Route::name(<?= Php::str($s->key().'.') ?>)->controller(<?= $ctl ?>::class)->group(function () {
        Route::get('/', 'index')->name('index')->can('viewAny', <?= $m ?>::class);
<?php if ($s->exportCsv): ?>
        Route::get('export', 'export')->name('export')->can('export', <?= $m ?>::class);
<?php endif; ?>
<?php if ($s->lookups() !== []): ?>
        Route::get('lookups/{field}', 'lookup')->name('lookup')->where('field', '[a-z0-9_]+')->can('lookup', <?= $m ?>::class);
<?php endif; ?>
        Route::post('/', 'store')->name('store')->can('create', <?= $m ?>::class);
        Route::get(<?= Php::str('{'.$p.'}') ?>, 'show')->name('show')->whereNumber(<?= Php::str($p) ?>)->can('view', <?= Php::str($p) ?>);
        Route::put(<?= Php::str('{'.$p.'}') ?>, 'update')->name('update')->whereNumber(<?= Php::str($p) ?>)->can('update', <?= Php::str($p) ?>);
        Route::delete(<?= Php::str('{'.$p.'}') ?>, 'destroy')->name('destroy')->whereNumber(<?= Php::str($p) ?>)->can('delete', <?= Php::str($p) ?>);
<?php if ($s->workflow !== null): ?>
        // Approve/reject/return/resubmit and the timeline are approval-flow's routes (api/approval/...).
        Route::post(<?= Php::str('{'.$p.'}/submit') ?>, 'submit')->name('submit')->whereNumber(<?= Php::str($p) ?>)->can('update', <?= Php::str($p) ?>);
<?php endif; ?>
<?php if ($s->lifecycle !== null): ?>
        // The action's own permission is checked by the lifecycle; the route checks the record (tenant + view).
        Route::post(<?= Php::str('{'.$p.'}/transitions') ?>, 'transition')->name('transition')->whereNumber(<?= Php::str($p) ?>)->can('view', <?= Php::str($p) ?>);
        Route::get(<?= Php::str('{'.$p.'}/transitions') ?>, 'history')->name('history')->whereNumber(<?= Php::str($p) ?>)->can('view', <?= Php::str($p) ?>);
<?php endif; ?>
<?php if ($s->attachments !== []): ?>
        Route::get(<?= Php::str('{'.$p.'}/attachments/{name}') ?>, 'attachment')->name('attachment')->whereNumber(<?= Php::str($p) ?>)
            ->where('name', '[a-z0-9_]+')->can('view', <?= Php::str($p) ?>);
<?php endif; ?>
    });
});
