# Security Policy

## Supported versions

Venusian is pre-1.0. No 0.x release receives security fixes or advisories; fixes land in the
next release line. Security support starts with 1.0.

| Version | Security fixes |
|---------|----------------|
| < 1.0   | No             |

## Reporting a vulnerability

Please don't open a public issue for a security problem.

Report it privately through GitHub: the **Report a vulnerability** button on this repository's
**Security** tab. If that isn't available, email **info@projectsaturnstudios.com**.

Include what you found, the affected version, and steps to reproduce. Reports are read and
weighed for the release line in development; before 1.0 there is no response-time commitment.

## Security model

- Draw lists are drawn by Blend2D, in C, through ext-blend2d. This package parses no file. An image file that `Images::open()` is given is opened and decoded by Blend2D's own codecs, in C; a file from someone else is as safe as they are.
- A frame on a surface that lends nothing keeps its pixels in memory Blend2D allocates. `PixelMemory` gives that memory's address with its size and stride; its `owner` keeps the memory alive, and a caller holding the address can write anywhere in the frame.
- A frame on a surface that lends `PixelMemory` has Blend2D read and write memory at the address the lender gives, for the width, height and stride the lender states. The driver trusts those: it cannot see whether the memory is there. Before it does, `frame()` refuses memory whose format does not equal `FormatSpec::bgra8Premultiplied()`, memory of another size than the surface, and a stride less than a row of the width (a negative stride included, since the memory runs up from its address), and Blend2D refuses what it cannot take. The memory's `owner` is kept for the frame's life.
- A path goes to Blend2D by the addresses its outline gives (`PathMemory`); ext-blend2d's helper trusts them and checks the kinds and the count of numbers. An engine reads only outlines a draw list hands it, whose recorder owns that memory.
- A glyph run's outline goes to Blend2D as a path does, by the addresses its `PathMemory` gives. A run's mask is read at the address its `GlyphMask` gives, for the width, height and stride it states; the engine trusts them, as the typesetter that placed the run made that memory. A `BL_FORMAT_A8` image over a mask reads it where it lies, and the `GlyphMask`, with its owner, is kept with the compiled picture for as long as the image is. An image painted through a mask is Blend2D's own memory. The engine opens no font file and reads no glyph from a font.
- An image's pixels are read at the address its `PixelMemory` gives, for the width, height and stride it states, and are never written. The engine trusts those, and keeps the `PixelMemory`, with its owner, for as long as the compiled picture. The engine opens no image file.
- A frame of a size Blend2D cannot make is refused before it is used.
