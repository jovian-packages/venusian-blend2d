<?php

namespace Jovian\Rendering\Blend2D\Decoder;

use BLImageCore;
use Surface\Contracts\Images\ImageDecoder;
use Surface\Contracts\Images\ImageException;
use Surface\Engines\PixelMemory;
use Surface\NutsAndBolts\FormatSpec;

/** Decoding by Blend2D's own codecs, into an image of Blend2D's that owns the pixels: premultiplied BGRA. */
class Blend2DImageDecoder implements ImageDecoder
{
    public function decode(string $path): PixelMemory
    {
        $image = new BLImageCore();
        $this->check(bl_image_init($image), $path);
        $this->check(bl_image_read_from_file($image, $path, null), $path);
        // A file with no alpha is decoded into a format with none.
        $this->check(bl_image_convert($image, BL_FORMAT_PRGB32), $path);
        $data = null;
        $this->check(bl_image_get_data($image, $data), $path);

        return new PixelMemory($data->pixel_data, $data->size->w, $data->size->h, $data->stride, FormatSpec::bgra8Premultiplied(), $image);
    }

    /** @throws ImageException When Blend2D did not do what it was asked. */
    private function check(int $result, string $path): void
    {
        if ($result !== BL_SUCCESS) {
            throw ImageException::notDecoded('blend2d', $path, "Blend2D's result is {$result}");
        }
    }
}
