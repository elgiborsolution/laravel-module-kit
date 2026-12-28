<?php

namespace ElgiborSolution\ModuleKit;

use ElgiborSolution\ModuleKit\Console\MakeModuleCommand;
use Illuminate\Support\ServiceProvider;

class ModuleKitServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/module-kit.php', 'module-kit');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([MakeModuleCommand::class]);
            $this->publishes([__DIR__.'/../config/module-kit.php' => config_path('module-kit.php')], 'module-kit-config');
        }
    }
}
