<?php

declare(strict_types=1);

use Surface\Contracts\Engines\Capability;
use Surface\Contracts\Engines\Mail\CapabilityMissing;
use Surface\Contracts\Graphics\Painter;
use Surface\NutsAndBolts\Stroke;

/** Every CapabilityMissing the engine sends from now on. */
function sent(): ArrayObject
{
    $mail = new ArrayObject();
    app('signals')->listen('engine.capability.missing.blend2d', function (CapabilityMissing $missing) use ($mail): void {
        $mail->append([$missing->engine, $missing->capability]);
    });

    return $mail;
}

it('answers for each capability as Blend2D has it', function (): void {
    expect(array_values(array_filter(Capability::cases(), engine()->supports(...))))->toBe([
        Capability::QUADRATIC_SEGMENTS,
        Capability::GRADIENT_SPREAD,
        Capability::STROKE_MITER_LIMIT,
        Capability::GRADIENT_HARD_STOPS,
        Capability::GRADIENT_UNLIMITED_STOPS,
    ]);
});

it('says nothing when a list uses only what Blend2D has', function (): void {
    $recorder = recorder();
    $mail = sent();
    $root = scene($recorder, fn (Painter $p) => $p->fill(box($p, 0, 0, 10, 10), red()));
    $root->setOpacity(1.0);

    expect(draw(frame(100, 100), $recorder->list($root)))->toBe([])
        ->and($mail->count())->toBe(0);
});

it('leaves out what is drawn under a clip until its restore, and draws the rest', function (): void {
    $recorder = recorder();
    $frame = frame(100, 100);
    $missed = draw($frame, $recorder->list(scene($recorder, fn (Painter $p) => $p
        ->fill(box($p, 0, 0, 10, 10), red())
        ->save()
        ->clip(box($p, 0, 0, 100, 100))
        ->fill(box($p, 20, 0, 30, 10), red())
        ->save()
        ->fill(box($p, 40, 0, 50, 10), red())
        ->restore()
        ->stroke(box($p, 60, 0, 70, 10), red(), new Stroke(4.0))
        ->restore()
        ->fill(box($p, 80, 0, 90, 10), red()))));

    expect($missed)->toBe([Capability::CLIP_TO_PATH])
        ->and(rgba($frame, 5, 5))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 25, 5))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 45, 5))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 60, 5))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 85, 5))->toBe([255, 0, 0, 255]);
});

it('ends a clip made outside any save with its picture', function (): void {
    $recorder = recorder();
    $frame = frame(100, 100);
    draw($frame, $recorder->list(scene(
        $recorder,
        fn (Painter $p) => $p->clip(box($p, 0, 0, 100, 100))->fill(box($p, 0, 0, 10, 10), red()),
        fn (Painter $p) => $p->fill(box($p, 20, 0, 30, 10), red()),
    )));

    expect(rgba($frame, 5, 5))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 25, 5))->toBe([255, 0, 0, 255]);
});

it('leaves out a group it cannot draw, with all that is inside it', function (string $setting, Capability $capability): void {
    $recorder = recorder();
    $square = fn (float $x) => $recorder->record(fn (Painter $p) => $p->fill(box($p, $x, 0, $x + 10, 10), red()));
    $without = $recorder->group()
        ->add($square(20))
        ->add($recorder->group()->add($square(40)));
    $setting === 'clip'
        ? $without->setClip(box($recorder, 0, 0, 100, 100))
        : $without->setOpacity(0.5);
    $root = $recorder->group()->add($square(0))->add($without)->add($square(60));

    $frame = frame(100, 100);

    expect(draw($frame, $recorder->list($root)))->toBe([$capability])
        ->and(rgba($frame, 5, 5))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 25, 5))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 45, 5))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 65, 5))->toBe([255, 0, 0, 255]);
})->with([
    'a clip' => ['clip', Capability::CLIP_TO_PATH],
    'an opacity' => ['opacity', Capability::GROUP_OPACITY],
]);

it('leaves out a dashed stroke and nothing else', function (): void {
    $recorder = recorder();
    $frame = frame(100, 100);
    $missed = draw($frame, $recorder->list(scene($recorder, fn (Painter $p) => $p
        ->stroke($p->path()->moveTo(0, 20)->lineTo(100, 20), red(), new Stroke(10.0, dashes: [40.0, 10.0]))
        ->stroke($p->path()->moveTo(0, 60)->lineTo(100, 60), red(), new Stroke(10.0)))));

    expect($missed)->toBe([Capability::STROKE_DASHES])
        ->and(rgba($frame, 10, 20))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 10, 60))->toBe([255, 0, 0, 255]);
});

it('sends one mail for each capability, the first time it is missed', function (): void {
    $recorder = recorder();
    $mail = sent();
    $list = $recorder->list(scene($recorder, fn (Painter $p) => $p
        ->clip(box($p, 0, 0, 100, 100))));
    $dashed = $recorder->list(scene($recorder, fn (Painter $p) => $p
        ->stroke(box($p, 0, 0, 10, 10), red(), new Stroke(2.0, dashes: [2.0, 2.0]))));

    $first = frame(10, 10);
    $second = frame(10, 10);

    expect(draw($first, $list))->toBe([Capability::CLIP_TO_PATH])
        ->and(draw($first, $list))->toBe([Capability::CLIP_TO_PATH])
        ->and(draw($second, $list))->toBe([Capability::CLIP_TO_PATH])
        ->and(draw($second, $dashed))->toBe([Capability::STROKE_DASHES])
        ->and($mail->getArrayCopy())->toBe([['blend2d', Capability::CLIP_TO_PATH], ['blend2d', Capability::STROKE_DASHES]]);
});
