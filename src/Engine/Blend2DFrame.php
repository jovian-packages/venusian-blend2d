<?php

namespace Jovian\Rendering\Blend2D\Engine;

use BLImageCore;
use BLContextCore;
use BLContextCreateInfo;
use Surface\Engines\PixelMemory;
use Surface\NutsAndBolts\FormatSpec;
use Surface\Contracts\Engines\Frame;
use Surface\Contracts\Engines\EngineException;

/**
 * One BL_FORMAT_PRGB32 image: rows of premultiplied B, G, R, A bytes, in memory Blend2D allocates or in memory a
 * surface lent. Each frame the engine draws is one rendering context on it, ended before the drawing returns, so the
 * memory is complete whenever it is read. The image and its address stay the same for the frame's life.
 *
 * A frame made in a format Blend2D does not draw into keeps that image as it is and a converted copy beside it,
 * filled whole at the end of each draw: the PixelMemory it gives is the copy, unwritten until the next draw.
 *
 * The width and height are pixels, and the scale is how many pixels one drawing unit covers: it is the context's
 * transform under the whole list.
 */
class Blend2DFrame implements Frame
{
    private ?BLImageCore $image;

    private ?PixelMemory $memory;

    private ?Blend2DConverted $converted = null;

    public function __construct(
        private readonly BLContextCreateInfo $createInfo,
        private readonly int $width,
        private readonly int $height,
        private readonly float $scale,
        FormatSpec|PixelMemory $into,
    ) {
        $image = new BLImageCore();
        if ($into instanceof FormatSpec) {
            if ($width < 1 || $height < 1 || bl_image_init_as($image, $width, $height, self::blFormat($into)) !== BL_SUCCESS) {
                throw new EngineException("Blend2D cannot make a {$width}x{$height} frame: each side is 1 to ".BL_RUNTIME_MAX_IMAGE_SIZE.', in memory there is room for.');
            }
            $this->image = $image;
            if (! $into->equals(FormatSpec::bgra8Premultiplied())) {
                $this->converted = new Blend2DConverted($width, $height, $into);
            }
            // a new image holds whatever its memory last held
            $this->end($this->begin(true));

            if (is_null($this->converted)) {
                $data = null;
                bl_image_get_data($image, $data);
                $this->memory = new PixelMemory($data->pixel_data, $width, $height, $data->stride, $into, $image);
            } else {
                $this->memory = new PixelMemory($this->converted->address, $width, $height, $width * 4, $into, $this->converted);
            }

            return;
        }

        $address = $into->address;
        if (bl_image_init_as_from_data($image, $width, $height, BL_FORMAT_PRGB32, $address, $into->stride, BL_DATA_ACCESS_RW) !== BL_SUCCESS) {
            throw new EngineException("Blend2D cannot draw into {$width}x{$height} memory with a stride of {$into->stride} bytes.");
        }
        $this->image = $image;
        $this->memory = $into;
    }

    /**
     * Blend2D's image format for $format: the format it draws in, which a converted copy is filled from.
     *
     * @throws EngineException When Blend2D makes no frame in $format.
     */
    private static function blFormat(FormatSpec $format): int
    {
        if ($format->equals(FormatSpec::bgra8Premultiplied()) || $format->equals(FormatSpec::rgba8Straight())) {
            return BL_FORMAT_PRGB32;
        }

        throw new EngineException("Blend2D makes no frame in {$format->describe()}.");
    }

    public function size(): array
    {
        return [$this->width, $this->height];
    }

    public function scale(): float
    {
        return $this->scale;
    }

    public function gives(): array
    {
        return [PixelMemory::class];
    }

    public function give(string $form): PixelMemory
    {
        $this->kept();
        $form === PixelMemory::class || throw EngineException::formNotGiven($form, $this->gives());

        return $this->memory;
    }

    /** Lets the image and any copy go. Each lives on only while a PixelMemory that was given holds it, or its lender does. */
    public function release(): void
    {
        if (! is_null($this->image)) {
            $this->image = null;
            $this->memory = null;
            $this->converted = null;
        }
    }

    private function kept(): BLImageCore
    {
        return $this->image ?? throw new EngineException('This frame was released.');
    }

    /**
     * A rendering context on the image; with $clear, the image cleared to transparent black.
     *
     * @throws EngineException When the frame was released.
     */
    public function begin(bool $clear): BLContextCore
    {
        $context = new BLContextCore();
        bl_context_init_as($context, $this->kept(), $this->createInfo) === BL_SUCCESS
            || throw new EngineException('Blend2D cannot start a rendering context on the frame.');
        if ($clear) {
            bl_context_clear_all($context);
        }

        return $context;
    }

    /** Ends what begin() started, so the memory is complete, and fills the converted copy when the frame has one. */
    public function end(BLContextCore $context): void
    {
        $result = bl_context_end($context);
        bl_context_destroy($context);
        $result === BL_SUCCESS || throw new EngineException("Blend2D could not finish the frame: result {$result}.");

        if (! is_null($this->converted)) {
            $data = null;
            bl_image_get_data($this->kept(), $data);
            $this->converted->fill($data->pixel_data, $data->stride);
        }
    }
}
