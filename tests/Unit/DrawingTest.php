<?php

declare(strict_types=1);

use Surface\Contracts\Graphics\Painter;
use Surface\Contracts\NutsAndBolts\FillRule;
use Surface\Contracts\NutsAndBolts\StrokeCap;
use Surface\Contracts\NutsAndBolts\StrokeJoin;
use Surface\NutsAndBolts\Affine;
use Surface\NutsAndBolts\Stroke;

it('fills a path with a color', function (): void {
    $recorder = recorder();
    $frame = drawn($recorder, scene($recorder, fn (Painter $p) => $p->fill(box($p, 10, 10, 50, 50), red())));

    expect(rgba($frame, 30, 30))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 70, 70))->toBe([0, 0, 0, 0]);
});

it('fills quadratic and cubic segments', function (): void {
    $recorder = recorder();
    // both curves leave (x, 90) and come back to it; the quadratic peaks at y 50, the cubic at y 30
    $frame = drawn($recorder, scene(
        $recorder,
        fn (Painter $p) => $p->fill($p->path()->moveTo(5, 90)->quadTo(25, 10, 45, 90)->close(), red()),
        fn (Painter $p) => $p->fill($p->path()->moveTo(55, 90)->cubicTo(55, 10, 95, 10, 95, 90)->close(), red()),
    ));

    expect(rgba($frame, 25, 60))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 25, 40))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 75, 40))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 75, 20))->toBe([0, 0, 0, 0]);
});

it('starts a new subpath where close() left off', function (): void {
    $recorder = recorder();
    $frame = drawn($recorder, scene($recorder, fn (Painter $p) => $p->fill(
        box($p, 10, 10, 30, 30)->lineTo(90, 10)->lineTo(90, 40)->close(),
        red(),
    )));

    expect(rgba($frame, 20, 20))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 80, 25))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 50, 60))->toBe([0, 0, 0, 0]);
});

it('follows each fill rule', function (FillRule $rule, array $middle): void {
    $recorder = recorder();
    // two squares wound the same way, one inside the other
    $frame = drawn($recorder, scene($recorder, fn (Painter $p) => $p->fill(
        box($p, 30, 30, 70, 70, box($p, 10, 10, 90, 90)),
        red(),
        $rule,
    )));

    expect(rgba($frame, 20, 50))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 50, 50))->toBe($middle);
})->with([
    'non-zero' => [FillRule::NON_ZERO, [255, 0, 0, 255]],
    'even-odd' => [FillRule::EVEN_ODD, [0, 0, 0, 0]],
]);

it('ends a stroke with each cap', function (StrokeCap $cap, bool $past, bool $corner): void {
    $recorder = recorder();
    $frame = drawn($recorder, scene($recorder, fn (Painter $p) => $p->stroke(
        $p->path()->moveTo(20, 50)->lineTo(60, 50),
        red(),
        new Stroke(20.0, $cap),
    )));
    $ink = [255, 0, 0, 255];
    $none = [0, 0, 0, 0];

    expect(rgba($frame, 40, 55))->toBe($ink)
        ->and(rgba($frame, 40, 65))->toBe($none)
        ->and(rgba($frame, 65, 50))->toBe($past ? $ink : $none)
        ->and(rgba($frame, 68, 58))->toBe($corner ? $ink : $none);
})->with([
    'butt' => [StrokeCap::BUTT, false, false],
    'round' => [StrokeCap::ROUND, true, false],
    'square' => [StrokeCap::SQUARE, true, true],
]);

it('turns a corner with each join, and cuts a miter past its limit', function (StrokeJoin $join, float $limit, bool $near, bool $tip): void {
    $recorder = recorder();
    // a right angle whose outer corner is (80, 80); a right angle's miter is √2 half widths long
    $frame = drawn($recorder, scene($recorder, fn (Painter $p) => $p->stroke(
        $p->path()->moveTo(20, 70)->lineTo(70, 70)->lineTo(70, 20),
        red(),
        new Stroke(20.0, StrokeCap::BUTT, $join, $limit),
    )));
    $ink = [255, 0, 0, 255];
    $none = [0, 0, 0, 0];

    expect(rgba($frame, 40, 70))->toBe($ink)
        ->and(rgba($frame, 76, 76))->toBe($near ? $ink : $none)
        ->and(rgba($frame, 78, 78))->toBe($tip ? $ink : $none);
})->with([
    'miter' => [StrokeJoin::MITER, 4.0, true, true],
    'miter past its limit' => [StrokeJoin::MITER, 1.0, false, false],
    'round' => [StrokeJoin::ROUND, 4.0, true, false],
    'bevel' => [StrokeJoin::BEVEL, 4.0, false, false],
]);

it('saves, transforms and restores as the picture says', function (): void {
    $recorder = recorder();
    $frame = drawn($recorder, scene($recorder, fn (Painter $p) => $p
        ->save()
        ->transform(Affine::translation(40, 0))
        ->transform(Affine::scaling(2, 2))
        ->fill(box($p, 0, 0, 10, 10), red())          // 40..60 by 0..20
        ->restore()
        ->fill(box($p, 0, 40, 10, 50), blue())));

    expect(rgba($frame, 50, 10))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 90, 10))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 5, 45))->toBe([0, 0, 255, 255]);
});

it('ends a picture\'s transform with the picture', function (): void {
    $recorder = recorder();
    $frame = drawn($recorder, scene(
        $recorder,
        fn (Painter $p) => $p->transform(Affine::translation(50, 50))->fill(box($p, 0, 0, 10, 10), red()),
        fn (Painter $p) => $p->fill(box($p, 0, 0, 10, 10), blue()),
    ));

    expect(rgba($frame, 55, 55))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 5, 5))->toBe([0, 0, 255, 255]);
});

it('draws a group through its transform, and groups through each other\'s', function (): void {
    $recorder = recorder();
    $square = fn () => $recorder->record(fn (Painter $p) => $p->fill(box($p, 0, 0, 10, 10), red()));
    $inner = $recorder->group()->setTransform(Affine::translation(10, 0))->add($square());
    $outer = $recorder->group()->setTransform(Affine::scaling(3, 3))->add($inner);          // 30..60 by 0..30
    $root = $recorder->group()->add($outer)->add(
        $recorder->group()->setTransform(Affine::translation(70, 70))->add($square()),     // 70..80 by 70..80
    )->add($square());                                                                    // 0..10 by 0..10
    $frame = drawn($recorder, $root);

    expect(rgba($frame, 45, 15))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 75, 75))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 5, 5))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 20, 15))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 45, 45))->toBe([0, 0, 0, 0]);
});

it('asks an unchanged picture\'s outline nothing on a redraw, and draws it the same', function (): void {
    $recorder = recorder();
    $first = $recorder->record(fn (Painter $p) => $p->fill(box($p, 10, 10, 40, 40), red()));
    $root = $recorder->group()->add($first);
    $list = $recorder->list($root);
    $frame = frame(100, 100);

    draw($frame, $list);
    $compiled = engine()->kept[$first];
    $root->add($recorder->record(fn (Painter $p) => $p->fill(box($p, 60, 60, 90, 90), blue())));
    draw($frame, $list);

    expect(engine()->kept[$first])->toBe($compiled)
        ->and(engine()->kept)->toHaveCount(2)
        ->and(rgba($frame, 25, 25))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 75, 75))->toBe([0, 0, 255, 255]);
});
