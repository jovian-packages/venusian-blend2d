---
type: Module
title: Decoder
description: The blend2d image decoder - how it reads a file, what it answers and what it refuses.
resource: src/Decoder/
tags: [blend2d, images]
status: draft
generated: { by: claude-opus/5.5, at: 2026-12-08T04:57:29Z }
sources:
  - id: decoder
    resource: src/Decoder/Blend2DImageDecoder.php
    title: Blend2DImageDecoder.php
---

# Overview

`Blend2DImageDecoder` is topside's `ImageDecoder`, registered as `blend2d` on topside's `ImageDecoderManager`. An application that names `blend2d` in `images.decoder` opens files with it: `Images::open($path)`.[^decoder]

It reads a file with Blend2D's own codecs, with `bl_image_read_from_file()`; `bl_image_convert()` makes it `BL_FORMAT_PRGB32`, since a file with no alpha is decoded into a format with none. The `BLImageCore` owns the pixels. A refusal gives Blend2D's result. It answers `PixelMemory` in `FormatSpec::bgra8Premultiplied()`, the format the engine asks an image for, so the engine draws it where it lies. No pixel is a PHP value.

# Refusals

A file Blend2D reads no image from is an `ImageException` that names the file and the decoder. What Blend2D refuses is its own.

[^decoder]: Blend2DImageDecoder.php
