<?php

declare(strict_types=1);

use Surface\Graphics\DrawList;
use Surface\NutsAndBolts\Color;
use Surface\Engines\PixelMemory;
use Surface\Engines\FrameRequest;
use Surface\NutsAndBolts\FormatSpec;
use Surface\Contracts\Engines\Frame;
use Surface\Contracts\Engines\Engine;
use Surface\Contracts\Graphics\Group;
use Surface\Engines\OffscreenSurface;
use Surface\Contracts\Graphics\Painter;
use Surface\Contracts\Graphics\Recorder;
use Surface\Contracts\Engines\Capability;
use Surface\Contracts\Engines\DrawingSurface;
use Surface\Contracts\Engines\EngineException;
use Surface\Contracts\NutsAndBolts\PathBuilder;

/*
| What the tests share: the engine as an application reaches it, the recorder the application gives, and small scenes on a 100 x 100
| frame. Pixels are checked at points well inside and well outside a shape.
*/

function engine(): Engine
{
    return app('engines')->driver('blend2d');
}

/** The recorder the application gives. */
function recorder(): Recorder
{
    return app('graphics.recorders')->driver();
}

/** A frame of the engine's own, of $width by $height pixels. */
function frame(int $width, int $height, float $scale = 1.0): Frame
{
    return engine()->frame(new OffscreenSurface($width, $height, $scale));
}

/**
 * Draws $list into $frame on a cleared frame, through the engine.
 *
 * @return list<Capability> what was missed
 */
function draw(Frame $frame, DrawList $list): array
{
    return engine()->execute(new FrameRequest($frame, [$list]))->missed;
}

/** A group holding one picture for each closure, in order. */
function scene(Recorder $recorder, Closure ...$pictures): Group
{
    $root = $recorder->group();
    foreach ($pictures as $draw) {
        $root->add($recorder->record($draw));
    }

    return $root;
}

/**
 * Memory of a Blend2D image of $width by $height, filled with $argb: premultiplied B, G, R, A rows, held by the
 * image. $stride and $format change what the memory says of itself; $format is premultiplied BGRA when none is
 * given. A stride wider than a row gets an image wide enough that every row of that stride lies inside it.
 */
function memory(int $width, int $height, int $argb = 0, ?int $stride = null, ?FormatSpec $format = null): PixelMemory
{
    $format ??= FormatSpec::bgra8Premultiplied();
    $image = new BLImageCore();
    $wide = max($width, intdiv(($stride ?? 0) + 3, 4));
    bl_image_init_as($image, $wide, $height, BL_FORMAT_PRGB32) === BL_SUCCESS
        || throw new RuntimeException("Blend2D cannot make a {$wide}x{$height} image.");
    $context = new BLContextCore();
    bl_context_init_as($context, $image, null);
    bl_context_set_comp_op($context, BL_COMP_OP_SRC_COPY);
    bl_context_fill_all_rgba32($context, $argb);
    bl_context_end($context);

    $data = null;
    bl_image_get_data($image, $data);

    return new PixelMemory($data->pixel_data, $width, $height, $stride ?? $data->stride, $format, $image);
}

/**
 * A surface of $width by $height that lends $lends: each a form and what it lends in that form.
 *
 * @param array<class-string, object> $lends
 */
function lending(int $width, int $height, array $lends, float $scale = 1.0, array $formats = []): DrawingSurface
{
    return new class($width, $height, $lends, $scale, $formats) implements DrawingSurface
    {
        /** @param array<class-string, object> $lent */
        public function __construct(
            private readonly int $width,
            private readonly int $height,
            private readonly array $lent,
            private readonly float $scale,
            private readonly array $wanted,
        ) {}

        public function size(): array
        {
            return [$this->width, $this->height];
        }

        public function scale(): float
        {
            return $this->scale;
        }

        public function lends(): array
        {
            return array_keys($this->lent);
        }

        /** A surface that lends memory is not asked which formats a frame of the engine's own is wanted in. */
        public function formats(): array
        {
            if (isset($this->lent[PixelMemory::class])) {
                throw new LogicException('formats() is not read on a surface that lends memory.');
            }

            return $this->wanted;
        }

        public function lend(string $form): object
        {
            return $this->lent[$form] ?? throw new EngineException("Not lent as {$form}.");
        }
    };
}

/** A new 100 x 100 frame with $root drawn into it. */
function drawn(Recorder $recorder, Group $root): Frame
{
    $frame = frame(100, 100);
    draw($frame, $recorder->list($root));

    return $frame;
}

/** The closed rectangle from ($x0, $y0) to ($x1, $y1). */
function box(Painter|Recorder $from, float $x0, float $y0, float $x1, float $y1, ?PathBuilder $into = null): PathBuilder
{
    return ($into ?? $from->path())->moveTo($x0, $y0)->lineTo($x1, $y0)->lineTo($x1, $y1)->lineTo($x0, $y1)->close();
}

/** @return array{int, int, int, int} the pixel at ($x, $y) as red, green, blue, alpha */
function rgba(Frame $frame, int $x, int $y): array
{
    return pixelAt($frame->give(PixelMemory::class), $x, $y);
}

/**
 * One pixel of the memory a frame hands over, read at its address by Blend2D's pixel converter in the memory's own
 * format, to the same format: premultiplied BGRA memory lies as B, G, R, A, straight RGBA memory as R, G, B, A.
 *
 * @return array{int, int, int, int} red, green, blue, alpha, in the memory's own alpha
 */
function pixelAt(PixelMemory $memory, int $x, int $y): array
{
    if ($x < 0 || $y < 0 || $x >= $memory->width || $y >= $memory->height) {
        throw new OutOfRangeException("The point {$x}, {$y} is outside a frame of {$memory->width} by {$memory->height}.");
    }
    if ($memory->format->equals(FormatSpec::bgra8Premultiplied())) {
        $format = new BLFormatInfo();
        bl_format_info_query($format, BL_FORMAT_PRGB32);
    } elseif ($memory->format->equals(FormatSpec::rgba8Straight())) {
        $format = new BLFormatInfo(32, BL_FORMAT_FLAG_RGBA | BL_FORMAT_FLAG_BYTE_ALIGNED | BL_FORMAT_FLAG_LE, 8, 8, 8, 8, 0, 8, 16, 24);
    } else {
        throw new RuntimeException("The suite reads no memory in {$memory->format->describe()}.");
    }
    $converter = new BLPixelConverterCore();
    bl_pixel_converter_init($converter);
    bl_pixel_converter_create($converter, $format, $format, 0) === BL_SUCCESS
        || throw new RuntimeException('Blend2D cannot make the pixel converter.');
    $bytes = str_repeat("\0", 4);
    $result = bl_pixel_converter_convert($converter, $bytes, 4, $memory->address + $y * $memory->stride + $x * 4, $memory->stride, 1, 1, null);
    $result === BL_SUCCESS || throw new RuntimeException("Blend2D cannot read the pixel: result {$result}.");

    return $memory->format->equals(FormatSpec::rgba8Straight())
        ? [ord($bytes[0]), ord($bytes[1]), ord($bytes[2]), ord($bytes[3])]
        : [ord($bytes[2]), ord($bytes[1]), ord($bytes[0]), ord($bytes[3])];
}

function red(): Color
{
    return new Color(1.0, 0.0, 0.0);
}

function blue(): Color
{
    return new Color(0.0, 0.0, 1.0);
}
