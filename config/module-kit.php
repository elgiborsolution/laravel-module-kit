<?php

// esol:make-module settings. Publish with `php artisan vendor:publish --tag=module-kit-config` only to change them.
return [
    // Root namespace of generated classes (App\Models, App\Http\Controllers, ...).
    'namespace' => 'App',

    // Output directories, relative to the app base path.
    'paths' => [
        'app' => 'app',
        'database' => 'database',
        'routes' => 'routes',
        'config' => 'config',
        'tests' => 'tests/Feature/Modules',
        'docs' => 'docs/openapi',
    ],

    // Auth model the policies type-hint (null = config('auth.providers.users.model')).
    'user_model' => null,

    // Base class of generated tests: needs userWith(array $permissions, array $attrs) and bearer($user), as in
    // laravel-starter's tests/TestCase.php.
    'test_case' => 'Tests\\TestCase',
];
