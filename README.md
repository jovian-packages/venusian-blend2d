# jovian/venusian-blend2d

[Blend2D](https://blend2d.com) for Venusian Topside, through [ext-blend2d](https://github.com/php-io-extensions/blend2d): the `blend2d` drawing engine and the `blend2d` image decoder. The engine reads a draw list and draws it on the CPU, with Blend2D's own calls, into memory Blend2D allocates.

## Requirements

- Linux or macOS, PHP 8.4+.
- [ext-blend2d](https://github.com/php-io-extensions/blend2d) 0.11, which builds the Blend2D it ships with, with its `blphp_path_append_segments()`.
- venusian/topside 0.11.

## Install

```bash
composer require jovian/venusian-blend2d
```

The provider registers `blend2d` on topside's engine manager. Name it in config to make it the default:

```php
// config/engines.php
return ['default' => 'blend2d'];
```

It registers `blend2d` on topside's image decoder manager as well. Name it in config to open image files with it:

```php
// config/images.php
return ['decoder' => 'blend2d'];
```

Its own settings are Blend2D's rendering threads and its JIT, in `config/blend2d.php`:

```bash
php computer vendor:publish --tag=blend2d-config
```

## Usage

```php
use Surface\Contracts\Graphics\Painter;
use Surface\Engines\FrameRequest;
use Surface\Engines\OffscreenSurface;
use Surface\Engines\PixelMemory;
use Surface\NutsAndBolts\Color;

$recorder = app('graphics.recorders')->driver();
$root = $recorder->group()->add($recorder->record(
    fn (Painter $painter) => $painter->fill(
        $painter->path()->moveTo(10, 10)->lineTo(90, 10)->lineTo(50, 90)->close(),
        new Color(1.0, 0.0, 0.0),
    ),
));

$engine = app('engines')->driver('blend2d');
$frame = $engine->frame(new OffscreenSurface(100, 100));
$response = $engine->execute(new FrameRequest($frame, [$recorder->list($root)]));
$response->missed;                               // [] when all of it was drawn
$memory = $frame->give(PixelMemory::class);      // address, width, height, stride, FormatSpec::bgra8Premultiplied()
```

## Behavior

- **Frames.** One `BL_FORMAT_PRGB32` image a frame: rows of premultiplied B, G, R, A bytes at one address for the frame's life. On a surface that lends `PixelMemory` in `FormatSpec::bgra8Premultiplied()`, at the surface's size, Blend2D draws into that memory at its stride; on any other, one that lends nothing or only forms the engine does not take, Blend2D allocates the memory at the surface's size. A frame of its own is in the first of the surface's `formats()` that `makes()` names, else in the first of `makes()`, so no surface is refused for a format; on lent memory `formats()` is not read. Lent memory in another format (both are named with `describe()`), of another size, or with a stride less than a row (a negative one included) is refused; a stride that is not a multiple of four is taken. A frame's width and height are pixels; the surface's scale is how many pixels one drawing unit covers and applies to the whole request. `draws()` answers `FormatSpec::bgra8Premultiplied()`; `makes()` answers it and then `FormatSpec::rgba8Straight()`. A frame of its own in `FormatSpec::rgba8Straight()` keeps its premultiplied image as it is and a copy beside it, rows of exactly width × 4 bytes of R, G, B, A, straight alpha, in a byte array Blend2D allocates (`bl_array_resize`, its address from `bl_array_make_mutable`), filled whole by Blend2D's pixel converter (`bl_pixel_converter_convert`) at the end of each draw: its `PixelMemory` is the copy, unwritten until the next draw, and its owner, `Blend2DConverted`, holds the array and the converter, so the copy outlives `release()` while that `PixelMemory` is held. A frame gives `PixelMemory`; no pixel is ever a PHP value.
- **Requests.** `execute()` draws a request's lists in order in one rendering context, over what the frame holds when the request says it holds a backdrop and on a cleared frame otherwise (a frame said to hold its last draw is drawn whole), and answers with the frame, the whole of it changed, and what was missed. It draws only into a blend2d frame.
- **Drawing.** Paths, fill rules, solid colors, linear and radial gradients with every spread, caps, joins, miter limits, save, restore and transforms are Blend2D's own. Gradient stops are interpolated by Blend2D, a gradient holds any number of them, and two stops at one offset are a hard edge between their colors.
- **Redraws.** A picture never changes, so the engine reads it once and keeps the `BLPath`s, colors, gradients and matrices it made, for as long as the picture lives. A new picture's paths go from their own memory into `BLPath`s in one call each, whatever their length.
- **Glyph runs.** The engine is a `GlyphEngine`, and answers yes to `GlyphCapability::RUNS` and `GlyphCapability::MASKS`; its compiler is a `GlyphReader`. A run whose face has outlines is filled from `GlyphRun::outline()`, once for each fill rule it answers, into a `BLPath` in one call, as every path is. It is never drawn by glyph number: Blend2D 0.21.3's `bl_context_fill_glyph_run_d()` takes the two point numbers of a TrueType component placed by matched points as its offset (`opentype/otglyf.cpp` lines 531 to 542), and the suite draws such a glyph and finds its outline in the right place. A run whose face has no outlines is drawn from `GlyphRun::mask()` at the frame's scale. When the transform is a translation at that scale, the mask is placed on a whole device pixel, and filled with `bl_context_fill_mask_d()` from a `BL_FORMAT_A8` image over the mask's memory if its rows are a multiple of four bytes, which ext-blend2d asks of an A8 image because Blend2D writes past its last row otherwise. In every other case the paint is filled into a premultiplied image of the engine's own and the mask's coverage is put through it under `BL_COMP_OP_DST_IN`; that image is drawn on a whole device pixel under such a translation, and under the transform otherwise. What the engine makes of a mask is kept with the compiled picture, one for each frame scale, so a redraw asks the run for nothing. A run under a clip is left out with the rest of what the clip covers.
- **Images.** The engine is an `ImageEngine`, and answers yes to `ImageCapability::IMAGES`, `TRANSFORMS` and `SAMPLING`; its compiler is an `ImageReader`. An image is asked for premultiplied BGRA once, when its picture is first drawn, and Blend2D reads it where it lies. It is drawn with `bl_context_blit_scaled_image_d()` under the transform, with its opacity, its part and the sampling asked, bilinear when none is; at its own size it is laid from a whole device pixel. No pixel outside a part is read. An image past 65,535 pixels a side or 2 GB is left out and named as `SIZE`, and one that does not give its pixels in that format as `IMAGES`. An image under a clip is left out with the rest of what the clip covers.
- **Image files.** With `blend2d` named in `images.decoder`, `Images::open()` decodes a file with Blend2D, into memory of Blend2D's, premultiplied BGRA, which the engine draws where it lies. A file Blend2D reads no image from is refused with an `ImageException`.
- **What Blend2D lacks** is left out with all that is inside it, and the rest is drawn:

| Capability | Left out |
|---|---|
| `CLIP_TO_PATH` | what a picture draws under `clip()` until its restore; a group with a clip |
| `GROUP_OPACITY` | a group with an opacity below 1 |
| `STROKE_DASHES` | a dashed stroke |

The response's `missed` names the capabilities it missed, `supports()` answers beforehand, and one `CapabilityMissing` mail (`engine.capability.missing.blend2d`) goes out the first time each is missed, through topside's `RenderingEngineAdapter`.

## Testing

See [.okf/runbooks/testing.md](.okf/runbooks/testing.md). The tests need ext-blend2d.

## License

MIT. See [LICENSE](LICENSE).
