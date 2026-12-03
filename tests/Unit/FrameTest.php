<?php

declare(strict_types=1);

use Surface\Engines\Gfx;
use Surface\NutsAndBolts\Color;
use Surface\Engines\PixelMemory;
use Surface\NutsAndBolts\Affine;
use Surface\Engines\FrameRequest;
use Surface\NutsAndBolts\FormatSpec;
use Surface\Contracts\Engines\Frame;
use Surface\Engines\OffscreenSurface;
use Surface\Contracts\Graphics\Painter;
use Surface\Contracts\Engines\FrameHolds;
use Surface\Contracts\Engines\FrameOutcome;
use Surface\Contracts\Engines\EngineException;
use Jovian\Rendering\Blend2D\Engine\Blend2DEngine;

it('is the blend2d engine of the engine manager', function (): void {
    expect(engine())->toBeInstanceOf(Blend2DEngine::class)->and(engine())->toBe(engine());
});

it('gives its memory as premultiplied B, G, R, A rows, at one address for the life of the frame', function (): void {
    $frame = frame(40, 30);
    $memory = $frame->give(PixelMemory::class);

    expect($frame->size())->toBe([40, 30])
        ->and($frame->gives())->toBe([PixelMemory::class])
        ->and([$memory->width, $memory->height])->toBe([40, 30])
        ->and($memory->format->equals(FormatSpec::bgra8Premultiplied()))->toBeTrue()
        ->and($memory->stride)->toBeGreaterThanOrEqual(160)
        ->and($memory->address)->not->toBe(0);

    $recorder = recorder();
    draw($frame, $recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 0, 0, 40, 30), red()))));

    expect($frame->give(PixelMemory::class)->address)->toBe($memory->address);
});

it('is transparent before its first draw, and each draw starts from transparent', function (): void {
    $recorder = recorder();
    $frame = frame(100, 100);
    expect(rgba($frame, 50, 50))->toBe([0, 0, 0, 0]);

    $root = scene($recorder, fn (Painter $p) => $p->fill(box($p, 10, 10, 90, 90), red()));
    $list = $recorder->list($root);
    draw($frame, $list);
    expect(rgba($frame, 50, 50))->toBe([255, 0, 0, 255]);

    $root->remove($root->children()[0]);
    draw($frame, $list);
    expect(rgba($frame, 50, 50))->toBe([0, 0, 0, 0]);
});

it('keeps a see-through color premultiplied', function (): void {
    $recorder = recorder();
    $frame = drawn($recorder, scene($recorder, fn (Painter $p) => $p->fill(box($p, 10, 10, 90, 90), new Color(1.0, 0.0, 0.0, 128 / 255))));

    expect(rgba($frame, 50, 50))->toBe([128, 0, 0, 128]);
});

it('refuses a form it does not give', function (): void {
    expect(fn () => frame(10, 10)->give(stdClass::class))->toThrow(EngineException::class, 'stdClass');
});

it('refuses a frame with no pixels', function (): void {
    expect(fn () => frame(0, 10))->toThrow(EngineException::class, '0x10');
});

it('refuses to be used once released', function (): void {
    $recorder = recorder();
    $frame = frame(10, 10);
    $frame->release();
    $frame->release();

    expect(fn () => $frame->give(PixelMemory::class))->toThrow(EngineException::class, 'released')
        ->and(fn () => draw($frame, $recorder->list($recorder->group())))->toThrow(EngineException::class, 'released');
});

it('is gone once nothing holds it, released or not', function (): void {
    $frame = frame(10, 10);
    $reference = WeakReference::create($frame);

    unset($frame);

    expect($reference->get())->toBeNull();
});

it('has its size in pixels and draws each drawing unit as scale pixels', function (): void {
    $recorder = recorder();
    $frame = frame(100, 100, 2.0);
    // 5..20 drawing units is 10..40 pixels, and the picture's own transform is under the scale too
    draw($frame, $recorder->list(scene(
        $recorder,
        fn (Painter $p) => $p->fill(box($p, 5, 5, 20, 20), red()),
        fn (Painter $p) => $p->transform(Affine::translation(30, 30))->fill(box($p, 0, 0, 10, 10), red()),
    )));

    expect($frame->size())->toBe([100, 100])
        ->and($frame->scale())->toBe(2.0)
        ->and(rgba($frame, 35, 35))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 7, 7))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 45, 25))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 70, 70))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 40, 70))->toBe([0, 0, 0, 0]);
});

it('is named blend2d, and gives and takes pixel memory', function (): void {
    expect(engine()->name())->toBe('blend2d')
        ->and(engine()->gives())->toBe([PixelMemory::class])
        ->and(engine()->takes())->toBe([PixelMemory::class]);
});

it('answers with the frame drawn and the whole of it changed', function (): void {
    $recorder = recorder();
    $frame = frame(40, 30);

    $response = engine()->execute(new FrameRequest($frame, [$recorder->list($recorder->group())]));

    expect($response->frame)->toBe($frame)
        ->and($response->outcome)->toBe(FrameOutcome::DRAWN)
        ->and($response->changed)->toBe([[0, 0, 40, 30]])
        ->and($response->missed)->toBe([]);
});

it('draws the lists in order, the first under the rest', function (): void {
    $recorder = recorder();
    $frame = frame(100, 100);
    $under = $recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 10, 10, 60, 60), red())));
    $over = $recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 40, 40, 90, 90), blue())));

    engine()->execute(new FrameRequest($frame, [$under, $over]));

    expect(rgba($frame, 20, 20))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 50, 50))->toBe([0, 0, 255, 255])
        ->and(rgba($frame, 80, 80))->toBe([0, 0, 255, 255]);
});

it('clears the frame when the request says it holds nothing', function (): void {
    $recorder = recorder();
    $frame = frame(100, 100);
    draw($frame, $recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 10, 10, 40, 40), red()))));

    engine()->execute(new FrameRequest($frame, [$recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 60, 60, 90, 90), blue())))], holds: FrameHolds::NOTHING));

    expect(rgba($frame, 25, 25))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 75, 75))->toBe([0, 0, 255, 255]);
});

it('draws over what the frame holds when the request says it holds a backdrop', function (): void {
    $recorder = recorder();
    $frame = frame(100, 100);
    draw($frame, $recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 10, 10, 40, 40), red()))));

    engine()->execute((new FrameRequest($frame, [$recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 60, 60, 90, 90), blue())))]))->withBackdrop());

    expect(rgba($frame, 25, 25))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 75, 75))->toBe([0, 0, 255, 255]);
});

it('draws a frame said to hold its last draw as one that holds nothing, and answers the whole frame changed', function (): void {
    $recorder = recorder();
    $frame = frame(100, 100);
    draw($frame, $recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 10, 10, 40, 40), red()))));

    $response = engine()->execute(new FrameRequest($frame, [$recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 60, 60, 90, 90), blue())))], holds: FrameHolds::LAST_DRAW));

    expect(rgba($frame, 25, 25))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 75, 75))->toBe([0, 0, 255, 255])
        ->and($response->changed)->toBe([[0, 0, 100, 100]]);
});

it('draws straight into the memory a surface lends, and gives that memory', function (): void {
    $recorder = recorder();
    $memory = memory(100, 100, 0xFF0000FF);
    $frame = engine()->frame(lending(100, 100, [PixelMemory::class => $memory], 2.0));

    expect(pixelAt($memory, 50, 50))->toBe([0, 0, 255, 255]);

    engine()->execute((new FrameRequest($frame, [$recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 5, 5, 20, 20), red())))]))->withBackdrop());

    expect($frame->size())->toBe([100, 100])
        ->and($frame->scale())->toBe(2.0)
        ->and($frame->give(PixelMemory::class))->toBe($memory)
        ->and(pixelAt($memory, 30, 30))->toBe([255, 0, 0, 255])
        ->and(pixelAt($memory, 70, 70))->toBe([0, 0, 255, 255]);
});

it('clears lent memory when the request says it holds nothing', function (): void {
    $recorder = recorder();
    $memory = memory(100, 100, 0xFF0000FF);
    $frame = engine()->frame(lending(100, 100, [PixelMemory::class => $memory]));

    draw($frame, $recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 10, 10, 40, 40), red()))));

    expect(pixelAt($memory, 25, 25))->toBe([255, 0, 0, 255])
        ->and(pixelAt($memory, 75, 75))->toBe([0, 0, 0, 0]);
});

it('refuses lent memory of another size than the surface, naming both', function (): void {
    expect(fn () => engine()->frame(lending(100, 100, [PixelMemory::class => memory(100, 80)])))
        ->toThrow(EngineException::class, 'The surface is 100x100 and the memory it lends is 100x80.');
});

it('refuses lent memory with a stride below a row, naming it and the least it can be', function (): void {
    expect(fn () => engine()->frame(lending(100, 100, [PixelMemory::class => memory(100, 100, stride: 200)])))
        ->toThrow(EngineException::class, 'The memory lent has a stride of 200 bytes; a row of 100 pixels needs at least 400.');
});

it('refuses lent memory with a negative stride, naming it', function (): void {
    expect(fn () => engine()->frame(lending(100, 100, [PixelMemory::class => memory(100, 100, stride: -400)])))
        ->toThrow(EngineException::class, 'The memory lent has a stride of -400 bytes; a row of 100 pixels needs at least 400.');
});

it('draws into lent memory whose stride is not a multiple of four', function (): void {
    $recorder = recorder();
    $memory = memory(100, 100, stride: 402);
    $frame = engine()->frame(lending(100, 100, [PixelMemory::class => $memory]));

    draw($frame, $recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 10, 10, 60, 60), red()))));

    expect($memory->stride)->toBe(402)
        ->and(pixelAt($memory, 30, 50))->toBe([255, 0, 0, 255])
        ->and(pixelAt($memory, 80, 90))->toBe([0, 0, 0, 0]);
});

it('draws through the kernel a request that accepts pixel memory', function (): void {
    $recorder = recorder();
    $frame = frame(100, 100);
    $list = $recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 10, 10, 60, 60), red())));

    $response = Gfx::pipeline('blend2d')->draw(new FrameRequest($frame, [$list], [PixelMemory::class]));

    expect($response->outcome)->toBe(FrameOutcome::DRAWN)
        ->and($response->frame)->toBe($frame)
        ->and(rgba($frame, 30, 30))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 80, 80))->toBe([0, 0, 0, 0]);
});

it('refuses lent memory in another format, naming both formats', function (string $name, string $words): void {
    expect(fn () => engine()->frame(lending(10, 10, [PixelMemory::class => memory(10, 10, format: FormatSpec::named($name))])))
        ->toThrow(EngineException::class, "The surface lends memory in {$words}; the blend2d engine draws into 32-bit rows, BGRA, premultiplied alpha.");
})->with([
    'rgba-premultiplied' => ['rgba-premultiplied', '32-bit rows, RGBA, premultiplied alpha'],
    'bgra-straight' => ['bgra-straight', '32-bit rows, BGRA, straight alpha'],
    'rgba-straight' => ['rgba-straight', '32-bit rows, RGBA, straight alpha'],
]);

it('makes its own frames in the format makes() names', function (): void {
    $memory = frame(40, 30)->give(PixelMemory::class);

    expect(engine()->makes())->toEqual([FormatSpec::bgra8Premultiplied(), FormatSpec::rgba8Straight()])
        ->and($memory->format->equals(engine()->makes()[0]))->toBeTrue();
});

it('draws into lent memory in each format draws() names, at the lent address', function (): void {
    expect(engine()->draws())->toEqual([FormatSpec::bgra8Premultiplied()]);

    foreach (engine()->draws() as $format) {
        $recorder = recorder();
        $memory = memory(100, 100, format: $format);
        $frame = engine()->frame(lending(100, 100, [PixelMemory::class => $memory]));
        engine()->execute(new FrameRequest($frame, [$recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 10, 10, 30, 30), red())))]));

        expect($frame->give(PixelMemory::class)->address)->toBe($memory->address)
            ->and(pixelAt($memory, 20, 20))->toBe([255, 0, 0, 255])
            ->and(pixelAt($memory, 60, 60))->toBe([0, 0, 0, 0]);
    }
});

it('makes a frame of its own in the first format wanted on a surface that lends only a form it does not take', function (): void {
    $surface = lending(10, 12, [stdClass::class => new stdClass()], formats: [FormatSpec::rgba8Straight(), FormatSpec::bgra8Premultiplied()]);
    $frame = engine()->frame($surface);
    $memory = $frame->give(PixelMemory::class);

    expect($frame->size())->toBe([10, 12])
        ->and($memory->format)->toEqual(FormatSpec::rgba8Straight())
        ->and($memory->stride)->toBe(40);
});

it('refuses a frame it did not make, naming its class and the engine', function (): void {
    $foreign = new class implements Frame
    {
        public function size(): array
        {
            return [1, 1];
        }

        public function scale(): float
        {
            return 1.0;
        }

        public function gives(): array
        {
            return [];
        }

        public function give(string $form): object
        {
            throw EngineException::formNotGiven($form, []);
        }

        public function release(): void
        {
            throw new LogicException('A frame no engine made holds nothing to release.');
        }
    };

    expect(fn () => engine()->execute(new FrameRequest($foreign, [])))
        ->toThrow(EngineException::class, 'The blend2d engine draws only into its own frames, not a '.$foreign::class.'.');
});

it('draws into a blend2d frame another blend2d engine made', function (): void {
    $recorder = recorder();
    $frame = (new Blend2DEngine())->frame(new OffscreenSurface(100, 100));

    draw($frame, $recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 10, 10, 90, 90), red()))));

    expect(rgba($frame, 50, 50))->toBe([255, 0, 0, 255]);
});

it('makes a frame of its own in the format the surface asks for, when it makes that format', function (): void {
    $frame = engine()->frame(new OffscreenSurface(10, 10, 1.0, [FormatSpec::bgra8Premultiplied()]));

    expect($frame->give(PixelMemory::class)->format->equals(FormatSpec::bgra8Premultiplied()))->toBeTrue();
});

it('makes a frame of its own in the first format it makes when the surface asks only for one it does not make', function (): void {
    $frame = engine()->frame(new OffscreenSurface(10, 10, 1.0, [FormatSpec::rgba8Premultiplied()]));

    expect($frame->give(PixelMemory::class)->format->equals(engine()->makes()[0]))->toBeTrue();
});

it('makes a frame of its own in the first format it makes when the surface asks for none', function (): void {
    $frame = engine()->frame(new OffscreenSurface(10, 10, 1.0, []));

    expect($frame->give(PixelMemory::class)->format->equals(engine()->makes()[0]))->toBeTrue();
});

/** A frame of the engine's own on a surface that asks for straight RGBA. */
function straight(int $width, int $height): Frame
{
    return engine()->frame(new OffscreenSurface($width, $height, 1.0, [FormatSpec::rgba8Straight()]));
}

it('gives a frame made for a surface asking for straight RGBA as that format, rows of exactly width * 4 bytes', function (): void {
    $frame = straight(40, 30);
    $memory = $frame->give(PixelMemory::class);
    $recorder = recorder();
    draw($frame, $recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 5, 5, 20, 20), red()))));

    expect($memory->format->equals(FormatSpec::rgba8Straight()))->toBeTrue()
        ->and($memory->stride)->toBe(160)
        ->and([$memory->width, $memory->height])->toBe([40, 30])
        ->and($frame->give(PixelMemory::class)->address)->toBe($memory->address);
});

it('gives straight RGBA pixels: opaque, see-through unpremultiplied, and transparent', function (): void {
    $recorder = recorder();
    $frame = straight(100, 100);
    draw($frame, $recorder->list(scene(
        $recorder,
        fn (Painter $p) => $p->fill(box($p, 10, 10, 40, 40), red()),
        fn (Painter $p) => $p->fill(box($p, 60, 60, 90, 90), new Color(1.0, 0.0, 0.0, 128 / 255)),
    )));
    $memory = $frame->give(PixelMemory::class);

    expect(pixelAt($memory, 25, 25))->toBe([255, 0, 0, 255])
        ->and(pixelAt($memory, 75, 75))->toBe([255, 0, 0, 128])
        ->and(pixelAt($memory, 50, 50))->toBe([0, 0, 0, 0]);
});

it('follows a draw said to hold its last draw in the straight RGBA copy, drawn whole', function (): void {
    $recorder = recorder();
    $frame = straight(100, 100);
    draw($frame, $recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 10, 10, 40, 40), red()))));

    engine()->execute(new FrameRequest($frame, [$recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 60, 60, 90, 90), blue())))], holds: FrameHolds::LAST_DRAW));
    $memory = $frame->give(PixelMemory::class);

    expect(pixelAt($memory, 25, 25))->toBe([0, 0, 0, 0])
        ->and(pixelAt($memory, 75, 75))->toBe([0, 0, 255, 255]);
});

it('draws a backdrop on the premultiplied image, and the straight RGBA copy follows', function (): void {
    $recorder = recorder();
    $frame = straight(100, 100);
    draw($frame, $recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 10, 10, 40, 40), new Color(1.0, 0.0, 0.0, 128 / 255)))));

    engine()->execute((new FrameRequest($frame, [$recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 60, 60, 90, 90), blue())))]))->withBackdrop());
    $memory = $frame->give(PixelMemory::class);

    expect(pixelAt($memory, 25, 25))->toBe([255, 0, 0, 128])
        ->and(pixelAt($memory, 75, 75))->toBe([0, 0, 255, 255]);
});

it('keeps the straight RGBA copy past release() while its memory is held, and lets it go with the memory', function (): void {
    $recorder = recorder();
    $frame = straight(100, 100);
    draw($frame, $recorder->list(scene($recorder, fn (Painter $p) => $p->fill(box($p, 10, 10, 40, 40), red()))));
    $memory = $frame->give(PixelMemory::class);
    $owner = WeakReference::create($memory->owner);

    $frame->release();

    expect(pixelAt($memory, 25, 25))->toBe([255, 0, 0, 255]);

    unset($memory);

    expect($owner->get())->toBeNull();
});
