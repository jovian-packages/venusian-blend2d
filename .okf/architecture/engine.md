---
type: Module
title: Engine
description: The blend2d engine - what it makes of a request, what it keeps, the frames it makes on a surface, what Blend2D lacks with the evidence, and what drawing measured.
resource: src/Engine/
tags: [blend2d, engines]
status: draft
generated: { by: claude-opus/5.5, at: 2026-12-08T04:27:26Z }
sources:
  - id: engine
    resource: src/Engine/
    title: Blend2DEngine, Blend2DFrame, Blend2DConverted, Blend2DWalker, Blend2DCompiler, Blend2DPicture, Step
  - id: roadmap
    resource: https://blend2d.com/roadmap.html
    title: Blend2D roadmap
  - id: context
    resource: https://blend2d.com/doc/classBLContext.html
    title: BLContext
  - id: bundled
    resource: ../../../php-io-extensions/blend2d/lib/blend2d/blend2d/
    title: The Blend2D 0.21.3 that ext-blend2d builds
---

# Pieces

| Class | What it is |
|---|---|
| `Blend2DEngine` | extends topside's `RenderingEngineAdapter` and implements `GlyphEngine` and `ImageEngine`; registered as `blend2d` on topside's `EngineManager`, and `name()` answers that; gives and takes `PixelMemory`; makes frames on a surface and keeps none of them, executes requests, keeps each compiled picture; a missed capability goes to the adapter's `missed()`, which sends `CapabilityMissing` once for each[^engine] |
| `Blend2DFrame` | one `BL_FORMAT_PRGB32` image, of Blend2D's own memory or of lent memory; gives `PixelMemory` in `FormatSpec::bgra8Premultiplied()` at one address for its life, or the straight RGBA copy it keeps beside its own image |
| `Blend2DConverted` | a frame's straight RGBA copy: a byte array Blend2D allocates and the pixel converter that fills it from the image; the owner of the `PixelMemory` the frame gives for it |
| `Blend2DWalker` | topside's `SceneReader`: groups, and the steps of each picture, including glyph masks and images, held alive until the context ends |
| `Blend2DCompiler` | topside's `PictureReader`, `GlyphReader` and `ImageReader`: one picture into `Blend2DPicture` |
| `Blend2DPicture`, `Step` | a picture's steps, the capabilities it missed, and the Blend2D mask images kept by step and frame scale |

# A frame

`frame(DrawingSurface)` takes the surface's size and scale. A surface that lends no `PixelMemory`, whether it lends nothing or only other forms, gets an image Blend2D allocates (`bl_image_init_as`), cleared to transparent black. A frame of its own is in the first of the surface's `formats()` that `makes()` names, else in the first of `makes()`, so no surface is refused for a format; on lent memory `formats()` is not read. A surface that lends `PixelMemory` in `FormatSpec::bgra8Premultiplied()`, compared with `equals()`, gets an image over that memory at its stride (`bl_image_init_as_from_data`, read and write); the memory is not cleared then, and the frame gives that same `PixelMemory`. Memory in another format (the refusal names the lent format and premultiplied BGRA with `describe()`), of another size than the surface (both sizes are named), a stride less than a row of the width (a negative one included: topside's memory runs up from its address), or a stride Blend2D refuses, is refused in `frame()`. A stride that is not a multiple of four is taken; Blend2D asks only that a row fits. Measured on 2026-11-30 with Blend2D 0.21.3 as bundled in ext-blend2d, on 64-bit ARM, JIT on, at 0, 1 and 4 threads: lent memory at strides of width × 4 plus 0, 1, 2 and 3 bytes, 1,680 frames for each offset at each thread count (21 widths, 16 of them not a multiple of four, heights 1 to 40, cleared and over a backdrop, random ellipse and rectangle fills, strokes and linear gradients crossing every edge), changed no byte outside a row: none in the guards, the 16 bytes before the first row, any row's padding or the bytes after the last row. The same comparison with each row's last pixel counted as outside found 118,097 to 120,816 changed bytes for each offset. Blend2D's own check has no multiple-of-four rule for any format (`core/image.cpp` lines 73 to 89). `draws()` answers `FormatSpec::bgra8Premultiplied()`; `makes()` answers it and then `FormatSpec::rgba8Straight()`. A frame of its own in `FormatSpec::rgba8Straight()` keeps its premultiplied image as it is and a copy beside it, rows of exactly width × 4 bytes of R, G, B, A, straight alpha, in a byte array Blend2D allocates (`bl_array_resize`, its address from `bl_array_make_mutable`), filled whole by Blend2D's pixel converter (`bl_pixel_converter_convert`) at the end of each draw: its `PixelMemory` is the copy, unwritten until the next draw, and its owner, `Blend2DConverted`, holds the array and the converter, so the copy outlives `release()` while that `PixelMemory` is held.

A frame's width and height are pixels, and its scale is how many pixels one drawing unit covers. `execute(FrameRequest)` first refuses a frame that is not a `Blend2DFrame`, naming its class; a frame of another blend2d engine is drawn. It starts one rendering context on the image, clears it to transparent black unless the request's `holds` is `BACKDROP` (`LAST_DRAW` is drawn as `NOTHING`, the whole frame), puts the scale under the whole request (`BL_TRANSFORM_OP_SCALE`), walks the lists in order and ends the context, so the memory is complete when `execute()` returns, with any thread count. The response is the frame, `DRAWN`, the whole frame as changed, and what was missed. A released frame refuses. `release()` drops the image; a `PixelMemory` already given, or the lender, still holds the memory.

# What is kept

A picture never changes once recorded. The first walk that meets one reads it into steps: a `BLPath` for each outline, a color as `0xAARRGGBB` or a `BLGradient`, a stroke's settings and a `BLMatrix2D`. Later walks run the steps and do not call `replay()`. The engine holds them in a `WeakMap`, so they go with the picture. A group's transform is read on every walk.

A group saves the context around what is under it. A picture saves it only when it transforms outside any `save()`.

# Calls

| In a list | Blend2D |
|---|---|
| segments | `blphp_path_append_segments`, ext-blend2d's own helper, one call a path, from `Outline::memory()` |
| fill rules | `BL_FILL_RULE_NON_ZERO`, `BL_FILL_RULE_EVEN_ODD` |
| solid and gradient paint | `bl_context_fill_path_d_rgba32` and `_ext`, `bl_context_stroke_path_d_rgba32` and `_ext` |
| gradients | `BLGradient`, linear, and radial with both circles at the center and a focal radius of 0; `BL_EXTEND_MODE_PAD`, `_REPEAT`, `_REFLECT`; stops are interpolated by Blend2D |
| caps | `BL_STROKE_CAP_BUTT`, `_ROUND`, `_SQUARE` |
| joins | `BL_STROKE_JOIN_MITER_BEVEL` (a miter cut to a bevel past the limit), `_ROUND`, `_BEVEL`; `bl_context_set_stroke_miter_limit` |
| save, restore, transforms | the context's own; `BL_TRANSFORM_OP_TRANSFORM` |
| glyph runs | outlines compiled once to `BLPath` via `blphp_path_append_segments` (not `bl_context_fill_glyph_run_d`, whose bundled `otglyf.cpp:536` leaves point-matched composite glyphs unimplemented and re-extracts outlines every draw); runs without outlines draw through coverage masks kept on `Blend2DPicture` by step and frame scale (`BL_FORMAT_A8` with `bl_context_fill_mask_d_*` when upright at a 4-byte-aligned stride, else `MaskDepth::FOUR_BYTES` baked once with `BL_COMP_OP_DST_IN` into a kept `BL_FORMAT_PRGB32` image, snapped to whole device pixels when upright; mask and painted image owners held until after `bl_context_end`) |
| images | `bl_image_init_as_from_data` over the image's pixels where they lie, when the picture is compiled; `bl_context_blit_scaled_image_d` under the context's transform, with its image area for a part; see [Images](#images) |

An outline's segments are in memory (`Surface\NutsAndBolts\PathMemory`: a kind byte each, then their doubles). Blend2D stores a path another way, one command and one vertex a point with its own command codes, and a close with a vertex, and its C API (`core/path.h`) has no call that takes segments of several kinds at once: `bl_path_poly_to` takes line points only, `bl_path_add_geometry` whole shapes and polylines, and `bl_path_modify_op` hands out the path's memory to be written in C.[^bundled] ext-blend2d's helper writes it there. No segment is a PHP value.

# Images

The compiler asks an image for `FormatSpec::bgra8Premultiplied()` once, when its picture is first met, and wraps that memory read-only in a `BL_FORMAT_PRGB32` image; the step holds both, and nothing is copied. An image's first pixel is at the origin and one pixel of it is one drawing unit. Where the transform makes one pixel of the image one pixel of the frame, it is laid from a whole pixel, the offset rounded. The opacity is `bl_context_set_global_alpha` and the sampling `BL_CONTEXT_HINT_PATTERN_QUALITY`, left as the context has it (bilinear) when none is asked; the context's restore puts both back. A part is the blit's image area: its fetcher is given the area's first pixel and size and no other (`raster/renderfetchdata_p.h` lines 147 to 158), and past an edge it reflects (`raster/rastercontext_p.h` line 51), so no pixel outside the part is read.[^bundled]

| `ImageCapability` | Case | Evidence |
|---|---|---|
| `IMAGES` | has the call | an image whose pixels come back null is left out and named by this one; one whose pixels are refused with an `ImageException` is left out and reported through the adapter's `report()`, once when its picture is compiled, and nothing is missed |
| `TRANSFORMS` | has the call | `bl_context_blit_scaled_image_d` under any transform |
| `SAMPLING` | has the call | `BL_PATTERN_QUALITY_NEAREST`, `BL_PATTERN_QUALITY_BILINEAR` |
| `SIZE` | lacks it | Blend2D wraps no image past 65,535 pixels a side, or whose rows pass 2 GB (`core/image.cpp` lines 73 to 90); such an image is left out, its parts with it |

# Capabilities

| Capability | Case | Evidence |
|---|---|---|
| `QUADRATIC_SEGMENTS` | has the call | `bl_path_quad_to` |
| `GRADIENT_SPREAD` | has the call | the extend modes |
| `STROKE_MITER_LIMIT` | has the call | `bl_context_set_stroke_miter_limit` |
| `GRADIENT_HARD_STOPS` | has the call | two stops added at one offset with `bl_gradient_add_stop_rgba32` are kept as a sharp transition: `core/gradient.h` lines 669 to 673 ("two stops can occupy the same offset to create sharp transitions"; never 3), `core/gradient.cpp` lines 153 and 154 (of 3 or more at one offset, the first and last are kept), and the ramp is written with the later color at that offset, `pixelops/interpolation.cpp` lines 51 and 52 (a segment of no width sets the color to its end). Drawn: red to red at 0.5, blue from 0.5, across 100 pixels, is red at x 49 and blue at x 50, the pixels each side of the edge[^bundled] |
| `GRADIENT_UNLIMITED_STOPS` | has the call | `bl_gradient_add_stop_rgba64` grows the stop array by the count it is given, with no maximum (`core/gradient.cpp` 780-784), and the color table is built from every stop (`ensure_lut32`, `core/gradient.cpp` 301; `interpolate_prgb32` walks them all, `pixelops/interpolation.cpp` 143). The table holds 256 to 1024 colors: a table of colors, not a limit on stops. |
| `CLIP_TO_PATH` | lacks it | the context has `clip_to_rect_i`, `clip_to_rect_d` and `restore_clipping` only; `BL_CLIP_MODE_MASK` is an enum value no call sets; the roadmap has "Clip to path: Pending"; the documentation gives no other way[^roadmap][^context] |
| `GROUP_OPACITY` | lacks it | no layer call; global alpha is state applied to each draw; the documentation gives no way to draw a group as a whole[^context] |
| `STROKE_DASHES` | lacks it | `bl_context_set_stroke_dash_array` and `_offset` store the values, and nothing reads them to stroke: in 0.21.3 they appear only where state is set, read, compared and saved (`core/context.cpp`, `core/path.cpp`, `raster/rastercontext.cpp`), never in `core/pathstroke.cpp`; the roadmap has "New stroking engine ... includes improved stroking algorithms and dashing: In Progress"[^roadmap][^bundled] |

Left out for each: a group with a clip or an opacity below 1, with all that is inside it; what a picture draws under `clip()` until its restore, or the picture's end; a dashed stroke. What is inside a part left out is not read, so the response does not name capabilities only that part used.

# Measured

PHP 8.4.27 ZTS with `pcov.enabled=0`, macOS arm64, lists from the recorder the application gives, a 1024 × 768 frame of the engine's own, one 8 × 6 fill of five segments in each picture, best of seven, each one `execute()` of one list. A redraw has one picture of the list changed.

| Fills | First draw | Redraw |
|---|---|---|
| 500 | 1.06 ms | 0.26 ms |
| 10,000 | 26.60 ms | 6.80 ms |

A path of cubic segments handed to Blend2D the first time, from `ops()` with one `bl_path_*` call a segment, and from `memory()` with the helper, best of seven:

| Segments | Calls | Helper |
|---|---|---|
| 4 | 0.9 µs | 0.5 µs |
| 200 | 29.3 µs | 1.7 µs |
| 5,000 | 747.3 µs | 30.0 µs |

[^engine]: src/Engine
[^roadmap]: Blend2D roadmap
[^context]: BLContext
[^bundled]: The bundled Blend2D
