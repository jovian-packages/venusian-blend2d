<?php

namespace Jovian\Rendering\Blend2D\Engine;

/** One thing a prepared picture asks of the rendering context; what each carries follows it in the step's array. */
enum Step
{
    /** fill rule, BLPath, color as 0xAARRGGBB */
    case FILL_COLOR;

    /** fill rule, BLPath, BLGradient */
    case FILL_GRADIENT;

    /** BLPath, color, width, cap, join, miter limit */
    case STROKE_COLOR;

    /** BLPath, BLGradient, width, cap, join, miter limit */
    case STROKE_GRADIENT;

    /** nothing */
    case SAVE;

    /** nothing */
    case RESTORE;

    /** BLMatrix2D */
    case TRANSFORM;

    /** GlyphRun, color as 0xAARRGGBB */
    case GLYPH_MASK_COLOR;

    /** GlyphRun, BLGradient */
    case GLYPH_MASK_GRADIENT;

    /** BLImage, its PixelMemory, BLRect at the origin, BLRectI of the part or null, opacity, pattern quality or null */
    case IMAGE;
}
