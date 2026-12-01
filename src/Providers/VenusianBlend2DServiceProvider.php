<?php

namespace Jovian\Rendering\Blend2D\Providers;

use Jovian\Rendering\Blend2D\Engine\Blend2DEngine;
use Surface\Engines\EngineManager;
use Voyager\Contracts\Core\FrameworkCore;
use Voyager\NutsAndBolts\ServiceProvider;

class VenusianBlend2DServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->callAfterResolving('engines', function (EngineManager $engines): void {
            $engines->extend('blend2d', fn (FrameworkCore $app) => new Blend2DEngine(
                (int) $app->make('config')->get('blend2d.thread_count', 0),
                (bool) $app->make('config')->get('blend2d.jit', true),
            ));
        });
    }

    public function boot(): void
    {
        $source = realpath($raw = __DIR__.'/../../config/blend2d.php') ?: $raw;
        $this->publishes([$source => $this->app->configPath('blend2d.php')], 'blend2d-config');
        $this->mergeConfigFrom($source, 'blend2d');
    }
}
