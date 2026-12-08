<?php

declare(strict_types=1);

use Jovian\Rendering\Blend2D\Decoder\Blend2DImageDecoder;
use Surface\Contracts\Graphics\Painter;
use Surface\Contracts\Images\ImageDecoder;
use Surface\Contracts\Images\ImageException;
use Surface\Images\Images;
use Surface\NutsAndBolts\Affine;
use Surface\NutsAndBolts\FormatSpec;

/*
| Opening files with the blend2d decoder. Pixels are read as red, green, blue and alpha, premultiplied.
*/

beforeEach(function (): void {
    $this->files = sys_get_temp_dir().'/blend2d-images-'.bin2hex(random_bytes(6));
    mkdir($this->files);
});

afterEach(function (): void {
    array_map(unlink(...), glob("{$this->files}/*"));
    rmdir($this->files);
});

function decoder(): ImageDecoder
{
    return app('images.decoders')->driver('blend2d');
}

/** A PNG of four pixels that Blend2D writes. A pixel is 0xAARRGGBB, straight. */
function writePng(): string
{
    $image = new BLImageCore();
    bl_image_init_as($image, 2, 2, BL_FORMAT_PRGB32);
    $context = new BLContextCore();
    bl_context_init_as($context, $image, null);
    bl_context_set_comp_op($context, BL_COMP_OP_SRC_COPY);
    bl_context_fill_all_rgba32($context, 0);
    foreach ([[0, 0, 0xFFC86432], [1, 0, 0x80FFFFFF], [1, 1, 0xFF0000FF]] as [$x, $y, $argb]) {
        bl_context_fill_rect_i_rgba32($context, new BLRectI($x, $y, 1, 1), $argb);
    }
    bl_context_end($context);
    bl_image_write_to_file($image, $path = test()->files.'/image.png', null) === BL_SUCCESS || throw new RuntimeException('Blend2D cannot write the PNG.');

    return $path;
}

/** A JPEG of 8 by 8 pixels, all of red 200, green 100 and blue 50: Blend2D reads a JPEG and writes none. */
function writeJpeg(): string
{
    file_put_contents($path = test()->files.'/image.jpg', base64_decode('/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2ODApLCBxdWFsaXR5ID0gOTAK/9sAQwADAgIDAgIDAwMDBAMDBAUIBQUEBAUKBwcGCAwKDAwLCgsLDQ4SEA0OEQ4LCxAWEBETFBUVFQwPFxgWFBgSFBUU/9sAQwEDBAQFBAUJBQUJFA0LDRQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQUFBQU/8AAEQgACAAIAwERAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8AqV+Hn9IH/9k='));

    return $path;
}

it('is registered on topside\'s manager, beside topside\'s own', function (): void {
    expect(decoder())->toBeInstanceOf(Blend2DImageDecoder::class)
        ->and(app('images.decoders')->registered())->toContain('blend2d', 'gd');
});

it('reads a png with its alpha, rows from the top', function (): void {
    $memory = decoder()->decode(writePng());

    // Red 200, green 100, blue 50, opaque, beside half of white; a clear pixel under the first.
    expect([$memory->width, $memory->height])->toBe([2, 2])
        ->and($memory->stride)->toBeGreaterThanOrEqual(8)
        ->and($memory->format->equals(FormatSpec::bgra8Premultiplied()))->toBeTrue()
        ->and(pixelAt($memory, 0, 0))->toBe([200, 100, 50, 255])
        ->and(pixelAt($memory, 1, 0))->toBe([128, 128, 128, 128])
        ->and(pixelAt($memory, 0, 1))->toBe([0, 0, 0, 0])
        ->and(pixelAt($memory, 1, 1))->toBe([0, 0, 255, 255]);
});

it('reads a jpeg, opaque', function (): void {
    $memory = decoder()->decode(writeJpeg());
    [$red, $green, $blue, $alpha] = pixelAt($memory, 4, 4);
    $data = null;
    bl_image_get_data($memory->owner, $data);

    expect([$memory->width, $memory->height, $alpha])->toBe([8, 8, 255])
        ->and(abs($red - 200))->toBeLessThanOrEqual(6)
        ->and(abs($green - 100))->toBeLessThanOrEqual(6)
        ->and(abs($blue - 50))->toBeLessThanOrEqual(6)
        // Blend2D decodes a JPEG into a format with no alpha.
        ->and($data->format)->toBe(BL_FORMAT_PRGB32)
        ->and($memory->format->equals(FormatSpec::bgra8Premultiplied()))->toBeTrue();
});

it('refuses a file it reads no image from, and names the file and the decoder', function (string $bytes): void {
    file_put_contents($path = "{$this->files}/not.png", $bytes);

    expect(fn () => decoder()->decode($path))->toThrow(ImageException::class, "The blend2d image decoder reads no image from '{$path}'");
})->with(['empty' => [''], 'text' => ['This is no image.'], 'a png signature alone' => ["\x89PNG\r\n\x1a\n"]]);

it('refuses a png cut short, and a path where nothing is', function (): void {
    $png = file_get_contents(writePng());
    file_put_contents($path = "{$this->files}/cut.png", substr($png, 0, intdiv(strlen($png), 2)));

    expect(fn () => decoder()->decode($path))->toThrow(ImageException::class, 'reads no image from')
        ->and(fn () => decoder()->decode("{$this->files}/none.png"))->toThrow(ImageException::class, 'reads no image from');
});

it('lets its memory go with the object answered', function (): void {
    $memory = decoder()->decode(writePng());
    $owner = WeakReference::create($memory->owner);

    expect($owner->get())->not->toBeNull();
    unset($memory);
    expect($owner->get())->toBeNull();
});

it('opens a file an engine draws where it lies', function (): void {
    app('config')->set('images.decoder', 'blend2d');
    $image = Images::open(writePng());
    $memory = $image->pixels(FormatSpec::bgra8Premultiplied());
    $frame = drawn(recorder(), scene(recorder(), function (Painter $painter) use ($image): void {
        $painter->transform(Affine::translation(10, 20));
        $painter->image($image);
    }));

    expect($image->size())->toBe([2, 2])
        ->and($image->pixels(FormatSpec::bgra8Premultiplied()))->toBe($memory)
        ->and(rgba($frame, 10, 20))->toBe([200, 100, 50, 255])
        ->and(rgba($frame, 11, 20))->toBe([128, 128, 128, 128])
        ->and(rgba($frame, 10, 21))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 11, 21))->toBe([0, 0, 255, 255]);
});
