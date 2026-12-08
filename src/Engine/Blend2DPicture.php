<?php

namespace Jovian\Rendering\Blend2D\Engine;

use BLContextCore;
use BLGradientCore;
use BLImageCore;
use BLPatternCore;
use BLRect;
use BLRectI;
use Surface\Contracts\Engines\EngineCapability;
use Surface\Contracts\Images\ImageException;
use Surface\Contracts\Engines\EngineException;
use Surface\Contracts\NutsAndBolts\GlyphRun;
use Surface\Contracts\Typography\MaskDepth;
use Surface\NutsAndBolts\GlyphMask;

/**
 * A picture made ready for Blend2D: its steps in order, what it used that Blend2D lacks, and any Blend2D images built
 * from glyph masks, kept by step and frame scale for as long as the picture lives.
 */
class Blend2DPicture
{
    /** @var array<string, array{0: 'a8', 1: GlyphMask, 2: BLImageCore}|array{0: 'prgb', 1: int, 2: int, 3: int, 4: int, 5: BLImageCore}|null> */
    private array $masks = [];

    /**
     * @param list<array{0: Step}> $steps
     * @param array<string, EngineCapability> $missed by the capability's value
     * @param array<string, ImageException> $refused why each image left out had no pixels, by its message
     */
    public function __construct(
        public readonly array $steps,
        public readonly array $missed,
        private array $refused,
    ) {}

    /**
     * Why each image left out had no pixels, answered once.
     *
     * @return list<ImageException>
     */
    public function takeRefused(): array
    {
        $refused = array_values($this->refused);
        $this->refused = [];

        return $refused;
    }

    /**
     * The kept Blend2D image for glyph-mask step $step at $scale: an A8 BLImageCore wrapping the one-byte mask when
     * upright and its stride is a multiple of four (ext-blend2d's A8 requirement), or a baked premultiplied PRGB32
     * BLImageCore carrying the paint masked by the four-byte coverage otherwise. Null when the mask covers nothing.
     *
     * @return array{0: 'a8', 1: GlyphMask, 2: BLImageCore}|array{0: 'prgb', 1: int, 2: int, 3: int, 4: int, 5: BLImageCore}|null
     */
    public function mask(int $step, GlyphRun $run, int|BLGradientCore $style, float $scale, bool $upright): ?array
    {
        $scaleKey = sprintf('%.17g', $scale);
        $key = $upright ? "{$step}:{$scaleKey}:upright" : "{$step}:{$scaleKey}:prgb";
        if (array_key_exists($key, $this->masks)) {
            return $this->masks[$key];
        }

        if ($upright) {
            $mask = $run->mask($scale, MaskDepth::ONE_BYTE);
            if (is_null($mask) || $mask->width === 0 || $mask->height === 0) {
                return $this->masks[$key] = null;
            }
            if ($mask->stride % 4 === 0) {
                $image = new BLImageCore();
                $address = $mask->address;
                bl_image_init_as_from_data($image, $mask->width, $mask->height, BL_FORMAT_A8, $address, $mask->stride, BL_DATA_ACCESS_READ) === BL_SUCCESS
                    || throw new EngineException("Blend2D could not wrap a {$mask->width}x{$mask->height} glyph mask.");

                return $this->masks[$key] = ['a8', $mask, $image];
            }
        }

        $prgbKey = "{$step}:{$scaleKey}:prgb";
        if (array_key_exists($prgbKey, $this->masks)) {
            return $this->masks[$key] = $this->masks[$prgbKey];
        }

        $mask = $run->mask($scale, MaskDepth::FOUR_BYTES);
        if (is_null($mask) || $mask->width === 0 || $mask->height === 0) {
            $this->masks[$prgbKey] = null;

            return $this->masks[$key] = null;
        }

        $maskImage = new BLImageCore();
        $address = $mask->address;
        bl_image_init_as_from_data($maskImage, $mask->width, $mask->height, BL_FORMAT_PRGB32, $address, $mask->stride, BL_DATA_ACCESS_READ) === BL_SUCCESS
            || throw new EngineException("Blend2D could not wrap a {$mask->width}x{$mask->height} glyph mask.");
        $painted = new BLImageCore();
        bl_image_init_as($painted, $mask->width, $mask->height, BL_FORMAT_PRGB32) === BL_SUCCESS
            || throw new EngineException("Blend2D could not allocate a {$mask->width}x{$mask->height} scratch image for a glyph mask.");
        $sc = new BLContextCore();
        bl_context_init_as($sc, $painted, null) === BL_SUCCESS
            || throw new EngineException('Blend2D could not start a scratch context for a glyph mask.');
        try {
            bl_context_clear_all($sc);
            if (is_int($style)) {
                bl_context_fill_rect_i_rgba32($sc, new BLRectI(0, 0, $mask->width, $mask->height), $style);
            } else {
                bl_context_apply_transform_op($sc, BL_TRANSFORM_OP_TRANSLATE, [(float) -$mask->left, (float) -$mask->top]);
                bl_context_apply_transform_op($sc, BL_TRANSFORM_OP_SCALE, [$scale, $scale]);
                bl_context_fill_rect_d_ext(
                    $sc,
                    new BLRect($mask->left / $scale, $mask->top / $scale, $mask->width / $scale, $mask->height / $scale),
                    $style,
                );
                bl_context_apply_transform_op($sc, BL_TRANSFORM_OP_RESET, null);
            }
            bl_context_set_comp_op($sc, BL_COMP_OP_DST_IN);
            $pattern = new BLPatternCore();
            bl_pattern_init_as($pattern, $maskImage, null, BL_EXTEND_MODE_PAD, null) === BL_SUCCESS
                || throw new EngineException('Blend2D could not make a pattern for a glyph mask.');
            bl_context_fill_rect_i_ext($sc, new BLRectI(0, 0, $mask->width, $mask->height), $pattern);
        } finally {
            bl_context_end($sc);
            bl_context_destroy($sc);
        }

        $entry = ['prgb', $mask->left, $mask->top, $mask->width, $mask->height, $painted];
        $this->masks[$prgbKey] = $entry;

        return $this->masks[$key] = $entry;
    }
}
