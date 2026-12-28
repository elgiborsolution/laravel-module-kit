<?php
use ElgiborSolution\ModuleKit\Generator\Php;

/** @var ElgiborSolution\ModuleKit\Spec\ModuleSpec $s */
/** @var ElgiborSolution\ModuleKit\Generator\Context $c */
$menu = [];
if ($s->menu !== null) {
    $item = ['key' => $s->menu['key'], 'label' => $s->menu['label']];
    if ($s->menu['icon'] !== null) {
        $item['icon'] = $s->menu['icon'];
    }
    if ($s->menu['parent'] !== null) {
        $item['parent'] = $s->menu['parent'];
    }
    if ($s->menu['order'] !== null) {
        $item['order'] = $s->menu['order'];
    }
    $item['route'] = $s->key().'.index';
    $item['permission'] = $s->permission('View');
    $item['context'] = $s->tenant ? 'tenant' : 'all';
    $menu[] = $item;
}
?>
<?= "<?php\n" ?>

// <?= $c->header() ?>


return [
    // PackageRoutes::api('<?= $s->key() ?>'): keep `prefix` when overriding.
    'routes' => [
        'enabled' => true,
        'prefix' => <?= Php::str('api/'.$s->slug()) ?>,
        'middleware' => ['api', 'auth:api'],
    ],

    // Collected by `php artisan authentication:sync-permissions`.
    'permissions' => <?= Php::block($s->permissions(), 4) ?>,

    // Collected by `php artisan authentication:sync-menu`; GET api/me/menu filters by permission.
    'menu' => <?= Php::block($menu, 4) ?>,
];
