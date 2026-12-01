<?php

declare(strict_types=1);

use Surface\Contracts\Graphics\Painter;
use Surface\Contracts\NutsAndBolts\GradientSpread;
use Surface\NutsAndBolts\Affine;
use Surface\NutsAndBolts\LinearGradient;
use Surface\NutsAndBolts\RadialGradient;
use Surface\NutsAndBolts\Stroke;

/** Which of the two stops a pixel is nearer: the gradients here run from red to blue. */
function nearer(array $pixel): string
{
    [$red, , $blue] = $pixel;

    return $red > 180 && $blue < 75 ? 'red' : ($blue > 180 && $red < 75 ? 'blue' : "red {$red}, blue {$blue}");
}

function redToBlue(): array
{
    return [[0.0, red()], [1.0, blue()]];
}

it('paints a linear gradient with each spread', function (GradientSpread $spread, string $before, string $after): void {
    $recorder = recorder();
    // the gradient runs from x 40 to x 60
    $frame = drawn($recorder, scene($recorder, fn (Painter $p) => $p->fill(box($p, 0, 0, 100, 100), new LinearGradient(40, 0, 60, 0, redToBlue(), $spread))));

    expect(nearer(rgba($frame, 41, 50)))->toBe('red')
        ->and(nearer(rgba($frame, 58, 50)))->toBe('blue')
        ->and(nearer(rgba($frame, 38, 50)))->toBe($before)    // t = -0.075
        ->and(nearer(rgba($frame, 62, 50)))->toBe($after);    // t = 1.125
})->with([
    'pad' => [GradientSpread::PAD, 'red', 'blue'],
    'repeat' => [GradientSpread::REPEAT, 'blue', 'red'],
    'reflect' => [GradientSpread::REFLECT, 'red', 'blue'],
]);

it('paints a radial gradient with each spread', function (GradientSpread $spread, string $past): void {
    $recorder = recorder();
    $frame = drawn($recorder, scene($recorder, fn (Painter $p) => $p->fill(box($p, 0, 0, 100, 100), new RadialGradient(50, 50, 20, redToBlue(), $spread))));

    expect(nearer(rgba($frame, 50, 50)))->toBe('red')
        ->and(nearer(rgba($frame, 68, 50)))->toBe('blue')
        ->and(nearer(rgba($frame, 72, 50)))->toBe($past);     // t = 1.125
})->with([
    'pad' => [GradientSpread::PAD, 'blue'],
    'repeat' => [GradientSpread::REPEAT, 'red'],
    'reflect' => [GradientSpread::REFLECT, 'blue'],
]);

it('moves a gradient with the transform its shape is drawn through', function (): void {
    $recorder = recorder();
    $frame = drawn($recorder, scene($recorder, fn (Painter $p) => $p
        ->transform(Affine::translation(50, 0))
        ->fill(box($p, 0, 0, 50, 100), new LinearGradient(0, 0, 40, 0, redToBlue()))));

    expect(nearer(rgba($frame, 52, 50)))->toBe('red')
        ->and(nearer(rgba($frame, 95, 50)))->toBe('blue');
});

it('strokes with a gradient', function (): void {
    $recorder = recorder();
    $frame = drawn($recorder, scene($recorder, fn (Painter $p) => $p->stroke(
        $p->path()->moveTo(0, 50)->lineTo(100, 50),
        new LinearGradient(20, 0, 80, 0, redToBlue()),
        new Stroke(20.0),
    )));

    expect(nearer(rgba($frame, 10, 50)))->toBe('red')
        ->and(nearer(rgba($frame, 90, 50)))->toBe('blue')
        ->and(rgba($frame, 50, 80))->toBe([0, 0, 0, 0]);
});

it('draws two stops at one offset as a hard edge between their colors', function (): void {
    $recorder = recorder();
    $stops = [[0.0, red()], [0.5, red()], [0.5, blue()], [1.0, blue()]];
    $frame = drawn($recorder, scene($recorder, fn (Painter $p) => $p->fill(box($p, 0, 0, 100, 100), new LinearGradient(0, 0, 100, 0, $stops))));

    expect(rgba($frame, 49, 50))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 50, 50))->toBe([0, 0, 255, 255]);
});

it('holds all 64 stops of a gradient: past its end it shows the 64th, and misses nothing', function (): void {
    $recorder = recorder();
    // 64 stops at even steps across x 0 to 50, the first 63 red and the 64th blue; past x 50 the pad shows the last stop
    $stops = array_map(static fn (int $i): array => [$i / 63, $i < 63 ? red() : blue()], range(0, 63));
    $frame = frame(100, 100);
    $missed = draw($frame, $recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 0, 0, 100, 100), new LinearGradient(0, 0, 50, 0, $stops)))));

    expect($missed)->toBe([])
        ->and(rgba($frame, 10, 50))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 90, 50))->toBe([0, 0, 255, 255]);
});
