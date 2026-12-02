<?php

namespace Jovian\Rendering\Blend2D\Engine;

use BLArrayCore;
use BLFormatInfo;
use BLPixelConverterCore;
use Surface\NutsAndBolts\FormatSpec;
use Surface\Contracts\Engines\EngineException;

/**
 * A copy of a frame's image in a format Blend2D does not draw into, in a byte array Blend2D allocates, with the
 * converter that fills it. Rows are exactly width * 4 bytes. It is the owner of the PixelMemory a frame gives for that
 * format, so the bytes live while the frame or a PixelMemory holds it, and go with the last of them.
 */
class Blend2DConverted
{
    private readonly BLArrayCore $bytes;

    private readonly BLPixelConverterCore $converter;

    /** The address of the first byte; it stays the same for the life of the copy. */
    public readonly int $address;

    /**
     * @throws EngineException When Blend2D has no converter to $format, or no room for the bytes.
     */
    public function __construct(
        public readonly int $width,
        public readonly int $height,
        public readonly FormatSpec $format,
    ) {
        $source = null;
        bl_format_info_query($source, BL_FORMAT_PRGB32) === BL_SUCCESS
            || throw new EngineException('Blend2D cannot describe its own premultiplied format.');
        $this->converter = new BLPixelConverterCore();
        bl_pixel_converter_init($this->converter);
        bl_pixel_converter_create($this->converter, self::formatInfo($format), $source, 0) === BL_SUCCESS
            || throw new EngineException("Blend2D has no converter to {$format->describe()}.");

        $this->bytes = new BLArrayCore();
        bl_array_init($this->bytes, BL_OBJECT_TYPE_ARRAY_UINT8);
        $address = 0;
        if (bl_array_resize($this->bytes, $width * 4 * $height, null) !== BL_SUCCESS
            || bl_array_make_mutable($this->bytes, $address) !== BL_SUCCESS) {
            throw new EngineException("Blend2D has no room for a {$width}x{$height} copy in {$format->describe()}.");
        }
        $this->address = $address;
    }

    /**
     * Blend2D's description of $format.
     *
     * @throws EngineException When Blend2D converts to no such format.
     */
    private static function formatInfo(FormatSpec $format): BLFormatInfo
    {
        if ($format->equals(FormatSpec::rgba8Straight())) {
            return new BLFormatInfo(32, BL_FORMAT_FLAG_RGBA | BL_FORMAT_FLAG_BYTE_ALIGNED | BL_FORMAT_FLAG_LE, 8, 8, 8, 8, 0, 8, 16, 24);
        }

        throw new EngineException("Blend2D converts to no frame in {$format->describe()}.");
    }

    /**
     * Converts the whole image at $source, rows of $stride bytes, into the copy.
     *
     * @throws EngineException When Blend2D does not finish the conversion.
     */
    public function fill(int $source, int $stride): void
    {
        $into = $this->address;
        $result = bl_pixel_converter_convert($this->converter, $into, $this->width * 4, $source, $stride, $this->width, $this->height, null);
        $result === BL_SUCCESS || throw new EngineException("Blend2D could not convert the frame to {$this->format->describe()}: result {$result}.");
    }
}
