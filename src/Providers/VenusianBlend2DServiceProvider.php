<?php

namespace Jovian\Rendering\Blend2D\Providers;

use Jovian\Rendering\Blend2D\Decoder\Blend2DImageDecoder;
use Jovian\Rendering\Blend2D\Engine\Blend2DEngine;
use Surface\Engines\EngineManager;
use Surface\Images\Decoders\ImageDecoderManager;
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

        $this->callAfterResolving('images.decoders', function (ImageDecoderManager $decoders): void {
            $decoders->extend('blend2d', fn () => new Blend2DImageDecoder());
        });
    }

    public function boot(): void
    {
        $source = realpath($raw = __DIR__.'/../../config/blend2d.php') ?: $raw;
        $this->publishes([$source => $this->app->configPath('blend2d.php')], 'blend2d-config');
        $this->mergeConfigFrom($source, 'blend2d');
    }
}
