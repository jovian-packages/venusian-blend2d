<?php

declare(strict_types=1);

use Jovian\Rendering\Blend2D\Engine\Blend2DEngine;
use Surface\Contracts\Engines\Capability;
use Surface\Contracts\Engines\ImageCapability;
use Surface\Contracts\Engines\ImageEngine;
use Surface\Contracts\Graphics\Painter;
use Surface\Contracts\NutsAndBolts\Image;
use Surface\Contracts\NutsAndBolts\ImageSampling;
use Surface\Engines\FrameRequest;
use Surface\Engines\OffscreenSurface;
use Surface\Engines\PixelMemory;
use Surface\Images\Images;
use Surface\NutsAndBolts\Affine;
use Surface\NutsAndBolts\FormatSpec;
use Surface\Engines\Gfx;
use Surface\Contracts\Engines\FrameOutcome;
use Surface\Contracts\Images\ImageException;
use Symfony\Component\Console\Output\OutputInterface;
use Voyager\Contracts\Debug\ExceptionHandler;

const RED = 0xFFFF0000;
const GREEN = 0xFF00FF00;
const BLUE = 0xFF0000FF;
const WHITE = 0xFFFFFFFF;

/** Premultiplied BGRA memory of a Blend2D image: each cell one pixel, x, y and its color. */
function painted(int $width, int $height, array ...$cells): PixelMemory
{
    $memory = memory($width, $height);
    $context = new BLContextCore();
    bl_context_init_as($context, $memory->owner, null);
    foreach ($cells as [$x, $y, $argb]) {
        bl_context_fill_rect_i_rgba32($context, new BLRectI($x, $y, 1, 1), $argb);
    }
    bl_context_end($context);

    return $memory;
}

/** Red and green over blue and white. */
function quadrants(): PixelMemory
{
    return painted(2, 2, [0, 0, RED], [1, 0, GREEN], [0, 1, BLUE], [1, 1, WHITE]);
}

/** An image that answers $memory whatever it is asked, and counts how often. */
function answering(int $width, int $height, ?PixelMemory $memory): Image
{
    return new class($width, $height, $memory) implements Image
    {
        public int $asked = 0;

        public function __construct(private readonly int $width, private readonly int $height, private readonly ?PixelMemory $memory) {}

        public function size(): array
        {
            return [$this->width, $this->height];
        }

        public function pixels(FormatSpec ...$formats): ?PixelMemory
        {
            $this->asked++;

            return $this->memory;
        }

        public function part(int $x, int $y, int $width, int $height, FormatSpec ...$formats): ?PixelMemory
        {
            throw new LogicException('Blend2D draws a part where it lies.');
        }
    };
}

/** The application's exception handler, which keeps the message of what is reported. */
function handler(): ExceptionHandler
{
    $handler = new class implements ExceptionHandler
    {
        /** @var list<string> */
        public array $reported = [];

        public function report(Throwable $e): void
        {
            $this->reported[] = $e->getMessage();
        }

        public function shouldReport(Throwable $e): bool
        {
            return true;
        }

        public function renderForConsole(OutputInterface $output, Throwable $e): void {}
    };
    app()->registerInstance(ExceptionHandler::class, $handler);

    return $handler;
}

/** An image whose memory cannot be had. */
function refusing(): Image
{
    return new class implements Image
    {
        public function size(): array
        {
            return [10, 10];
        }

        public function pixels(FormatSpec ...$formats): ?PixelMemory
        {
            throw ImageException::noMemory(10, 10);
        }

        public function part(int $x, int $y, int $width, int $height, FormatSpec ...$formats): ?PixelMemory
        {
            throw ImageException::noMemory(10, 10);
        }
    };
}

/** What a 100 x 100 frame missed of $draw, and the frame. */
function pictured(Closure $draw, float $scale = 1.0): array
{
    $frame = frame(100, 100, $scale);

    return [$frame, draw($frame, recorder()->list(scene(recorder(), $draw)))];
}

it('is an ImageEngine that takes any transform and both samplings, and not any size', function (): void {
    expect(engine())->toBeInstanceOf(ImageEngine::class)
        ->and(array_values(array_filter(ImageCapability::cases(), engine()->supportsImages(...))))
        ->toBe([ImageCapability::IMAGES, ImageCapability::TRANSFORMS, ImageCapability::SAMPLING]);
});

it('draws an image as its own pixels, from a whole pixel, moved between pixels or not', function (float $x, float $y, float $scale, ?ImageSampling $sampling): void {
    [$frame, $missed] = pictured(fn (Painter $p) => $p
        ->transform(Affine::translation($x / $scale, $y / $scale)->multiply(Affine::scaling(1 / $scale, 1 / $scale)))
        ->image(Images::of(quadrants()), sampling: $sampling), $scale);

    expect($missed)->toBe([])
        ->and(rgba($frame, 10, 20))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 11, 20))->toBe([0, 255, 0, 255])
        ->and(rgba($frame, 10, 21))->toBe([0, 0, 255, 255])
        ->and(rgba($frame, 11, 21))->toBe([255, 255, 255, 255])
        ->and(rgba($frame, 9, 20))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 12, 21))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 10, 19))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 10, 22))->toBe([0, 0, 0, 0]);
})->with([
    'on a pixel' => [10.0, 20.0, 1.0, null],
    'past a pixel' => [10.4, 20.3, 1.0, null],
    'before a pixel' => [9.6, 19.5, 1.0, null],
    'on a dense frame, scaled back' => [10.4, 19.6, 2.0, null],
    'smooth' => [10.4, 20.3, 1.0, ImageSampling::SMOOTH],
    'nearest' => [10.4, 20.3, 1.0, ImageSampling::NEAREST],
]);

it('covers one drawing unit with one pixel of the image', function (): void {
    [$frame] = pictured(fn (Painter $p) => $p->image(Images::of(memory(10, 10, RED))), 2.0);

    expect(rgba($frame, 15, 15))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 25, 15))->toBe([0, 0, 0, 0]);
});

it('scales, turns, mirrors and shears an image under the transform', function (Affine $transform, array $red, array $green, array $blue, array $clear): void {
    [$frame, $missed] = pictured(fn (Painter $p) => $p->transform($transform)->image(Images::of(quadrants()), sampling: ImageSampling::NEAREST));

    expect($missed)->toBe([])
        ->and(rgba($frame, ...$red))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, ...$green))->toBe([0, 255, 0, 255])
        ->and(rgba($frame, ...$blue))->toBe([0, 0, 255, 255])
        ->and(rgba($frame, ...$clear))->toBe([0, 0, 0, 0]);
})->with([
    'scaled' => [new Affine(20, 0, 0, 20, 50, 50), [60, 60], [80, 60], [60, 80], [40, 60]],
    'turned a quarter' => [new Affine(0, 20, -20, 0, 50, 50), [40, 60], [40, 80], [20, 60], [60, 60]],
    'mirrored' => [new Affine(-20, 0, 0, 20, 50, 50), [40, 60], [20, 60], [40, 80], [60, 60]],
    'sheared' => [new Affine(20, 0, 10, 20, 20, 50), [35, 60], [55, 60], [45, 80], [22, 80]],
]);

it('samples smooth or nearest as asked, and smooth when not', function (?ImageSampling $sampling, bool $mixed): void {
    $image = Images::of(painted(2, 1, [0, 0, RED], [1, 0, BLUE]));
    [$frame, $missed] = pictured(fn (Painter $p) => $p
        ->transform(Affine::scaling(40, 40))
        ->image($image, sampling: $sampling)
        ->transform(Affine::translation(0, 1))
        ->image($image));
    [$r, , $b] = rgba($frame, 36, 20);
    [$next, , $after] = rgba($frame, 36, 60);

    expect($missed)->toBe([])
        ->and($r > 0 && $b > 0)->toBe($mixed)
        ->and($r > $b)->toBeTrue()
        ->and($next > 0 && $after > 0)->toBeTrue();
})->with([
    'smooth' => [ImageSampling::SMOOTH, true],
    'nearest' => [ImageSampling::NEAREST, false],
    'neither' => [null, true],
]);

it('draws an image at its opacity, and what follows at its own', function (): void {
    [$frame] = pictured(fn (Painter $p) => $p
        ->image(Images::of(memory(10, 10, RED)), 0.5)
        ->transform(Affine::translation(20, 0))
        ->image(Images::of(memory(10, 10, RED)))
        ->fill(box($p, 20, 0, 30, 10), blue()));

    expect(rgba($frame, 5, 5)[3])->toBeGreaterThan(125)->toBeLessThan(130)
        ->and(rgba($frame, 25, 5))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 45, 5))->toBe([0, 0, 255, 255]);
});

it('blends an image over what is under it by its pixels\' alpha', function (): void {
    [$frame] = pictured(fn (Painter $p) => $p
        ->fill(box($p, 0, 0, 20, 20), blue())
        ->image(Images::of(painted(2, 1, [0, 0, RED]))));

    expect(rgba($frame, 0, 0))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 1, 0))->toBe([0, 0, 255, 255]);
});

it('draws a part with its first pixel at the origin, and no color of its neighbors', function (?ImageSampling $sampling): void {
    $memory = painted(3, 3, ...array_map(fn (int $i) => [$i % 3, intdiv($i, 3), $i === 4 ? RED : GREEN], range(0, 8)));
    [$frame, $missed] = pictured(fn (Painter $p) => $p->transform(new Affine(20, 0, 0, 20, 10, 10))->image(Images::of($memory), sampling: $sampling, part: [1, 1, 1, 1]));

    expect($missed)->toBe([])
        ->and(rgba($frame, 10, 10))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 29, 29))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 20, 20))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 9, 20))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 30, 20))->toBe([0, 0, 0, 0]);
})->with([[null], [ImageSampling::SMOOTH], [ImageSampling::NEAREST]]);

it('lays a part at its own size from a whole pixel', function (): void {
    [$frame] = pictured(fn (Painter $p) => $p->transform(Affine::translation(10.4, 19.6))->image(Images::of(quadrants()), part: [1, 0, 1, 2]));

    expect(rgba($frame, 10, 20))->toBe([0, 255, 0, 255])
        ->and(rgba($frame, 10, 21))->toBe([255, 255, 255, 255])
        ->and(rgba($frame, 11, 20))->toBe([0, 0, 0, 0]);
});

it('writes nothing into the image', function (): void {
    $memory = quadrants();
    pictured(fn (Painter $p) => $p->transform(Affine::scaling(7, 9))->image(Images::of($memory), 0.5));

    expect(pixelAt($memory, 0, 0))->toBe([255, 0, 0, 255])
        ->and(pixelAt($memory, 1, 0))->toBe([0, 255, 0, 255])
        ->and(pixelAt($memory, 0, 1))->toBe([0, 0, 255, 255])
        ->and(pixelAt($memory, 1, 1))->toBe([255, 255, 255, 255]);
});

it('asks an image for its pixels once, however often its picture is drawn', function (): void {
    $image = answering(10, 10, memory(10, 10, RED));
    $list = recorder()->list(scene(recorder(), fn (Painter $p) => $p->image($image)));
    draw(frame(100, 100), $list);
    $frame = frame(100, 100);
    draw($frame, $list);

    expect($image->asked)->toBe(1)
        ->and(rgba($frame, 5, 5))->toBe([255, 0, 0, 255]);
});

it('lets the pixels go with the picture', function (): void {
    $memory = memory(10, 10, RED);
    $owner = WeakReference::create($memory->owner);
    pictured(fn (Painter $p) => $p->image(Images::of($memory)));
    unset($memory);

    expect($owner->get())->toBeNull();
});

it('draws images on Blend2D\'s own threads', function (): void {
    $engine = new Blend2DEngine(2);
    $frame = $engine->frame(new OffscreenSurface(100, 100));
    $engine->execute(new FrameRequest($frame, [recorder()->list(scene(recorder(), fn (Painter $p) => $p->transform(Affine::scaling(5, 5))->image(Images::of(memory(10, 10, RED)))))]));

    expect(rgba($frame, 25, 25))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 75, 25))->toBe([0, 0, 0, 0]);
});

it('leaves out an image it is given no pixels for, and draws the rest', function (): void {
    [$frame, $missed] = pictured(fn (Painter $p) => $p
        ->image(answering(10, 10, null))
        ->fill(box($p, 20, 0, 30, 10), blue()));

    expect($missed)->toBe([ImageCapability::IMAGES])
        ->and(rgba($frame, 5, 5))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 25, 5))->toBe([0, 0, 255, 255]);
});

it('leaves out an image Blend2D will not wrap, and draws the rest', function (int $width, int $height): void {
    $memory = new PixelMemory(memory(1, 1)->address, $width, $height, $width * 4, FormatSpec::bgra8Premultiplied(), new stdClass());
    [$frame, $missed] = pictured(fn (Painter $p) => $p
        ->image(answering($width, $height, $memory))
        ->fill(box($p, 20, 0, 30, 10), blue()));

    expect($missed)->toBe([ImageCapability::SIZE])
        ->and(rgba($frame, 5, 5))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 25, 5))->toBe([0, 0, 255, 255]);
})->with(['too wide' => [65536, 1], 'too tall' => [1, 65536], 'past 2 GB' => [65535, 8193]]);

it('draws an image as wide as Blend2D wraps', function (): void {
    [$frame, $missed] = pictured(fn (Painter $p) => $p->transform(Affine::translation(-65500, 0))->image(Images::of(memory(65535, 1, RED))));

    expect($missed)->toBe([])
        ->and(rgba($frame, 34, 0))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 35, 0))->toBe([0, 0, 0, 0]);
});

it('leaves out an image under a clip, and asks for none of its pixels', function (): void {
    $image = answering(10, 10, memory(10, 10, RED));
    [$frame, $missed] = pictured(fn (Painter $p) => $p->clip(box($p, 0, 0, 100, 100))->image($image));

    expect($missed)->toBe([Capability::CLIP_TO_PATH])
        ->and($image->asked)->toBe(0)
        ->and(rgba($frame, 5, 5))->toBe([0, 0, 0, 0]);
});

it('leaves out an image whose pixels cannot be had, draws the rest, and reports it once', function (?array $part): void {
    $handler = handler();
    $frame = frame(100, 100);
    $draw = fn (Painter $p) => $p->image(refusing(), part: $part)->image(refusing(), part: $part)->fill(box($p, 20, 0, 30, 10), blue());
    $list = recorder()->list(scene(recorder(), $draw));

    foreach ([1, 2] as $_) {
        $response = Gfx::pipeline('blend2d')->draw(new FrameRequest($frame, [$list], [PixelMemory::class]));

        expect($response->outcome)->toBe(FrameOutcome::DRAWN)
            ->and($response->missed)->toBe([])
            ->and(rgba($frame, 5, 5))->toBe([0, 0, 0, 0])
            ->and(rgba($frame, 25, 5))->toBe([0, 0, 255, 255]);
    }
    expect($handler->reported)->toBe(['The blend2d engine leaves out an image: There is no memory for an image of 10 by 10 pixels.']);
})->with(['whole' => [null], 'a part' => [[1, 1, 5, 5]]]);
