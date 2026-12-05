<?php

namespace Jovian\Rendering\Blend2D\Engine;

use BLContextCore;
use BLContextCookie;
use BLGradientCore;
use BLImageCore;
use BLMatrix2D;
use BLPatternCore;
use BLPoint;
use BLPointI;
use BLRect;
use BLRectI;
use Surface\Contracts\Engines\Capability;
use Surface\Contracts\Engines\EngineCapability;
use Surface\Contracts\Engines\EngineException;
use Surface\Contracts\Graphics\Group;
use Surface\Contracts\Graphics\Picture;
use Surface\Contracts\Graphics\SceneReader;
use Surface\Contracts\NutsAndBolts\GlyphRun;
use Surface\Contracts\Typography\MaskDepth;
use WeakMap;

/**
 * One walk of a draw list into a rendering context. A picture never changes once recorded, so it is compiled the first
 * time it is met and its steps are run from then on, without replaying it: transforms, save() and restore() are the
 * context's own, and each fill and stroke is Blend2D's call on the objects the compiler made.
 *
 * A group Blend2D cannot draw, one with a clip or an opacity below 1, is left out with all that is inside it.
 */
class Blend2DWalker implements SceneReader
{
    /** @var array<string, EngineCapability> */
    private array $missed = [];

    /** How many groups deep the walk is inside a group that is left out; 0 while drawing. */
    private int $leftOut = 0;

    /** @var list<BLContextCookie> the cookie of each save waiting for its restore */
    private array $cookies = [];

    /** @var list<object> glyph masks, wrapped images and scratch images kept alive until bl_context_end() returns */
    private array $held = [];

    private readonly BLPoint $origin;

    /** @param WeakMap<Picture, Blend2DPicture> $kept the pictures compiled by earlier walks */
    public function __construct(
        private readonly BLContextCore $context,
        private readonly WeakMap $kept,
        private readonly float $scale = 1.0,
    ) {
        $this->origin = new BLPoint(0.0, 0.0);
    }

    /** @return list<EngineCapability> */
    public function missed(): array
    {
        return array_values($this->missed);
    }

    public function enter(Group $group): void
    {
        if ($this->leftOut > 0) {
            $this->leftOut++;

            return;
        }
        if ($group->clip() !== null) {
            $this->missed[Capability::CLIP_TO_PATH->value] = Capability::CLIP_TO_PATH;
            $this->leftOut = 1;
        }
        if ($group->opacity() < 1.0) {
            $this->missed[Capability::GROUP_OPACITY->value] = Capability::GROUP_OPACITY;
            $this->leftOut = 1;
        }
        if ($this->leftOut > 0) {
            return;
        }
        $this->save();
        $matrix = $group->transform();
        if ($matrix !== null) {
            $this->transform(Blend2DCompiler::matrix($matrix));
        }
    }

    public function leave(Group $group): void
    {
        if ($this->leftOut > 0) {
            $this->leftOut--;

            return;
        }
        $this->restore();
    }

    public function picture(Picture $picture): void
    {
        if ($this->leftOut > 0) {
            return;
        }
        $compiled = $this->kept[$picture] ??= Blend2DCompiler::compile($picture);
        if ($compiled->missed !== []) {
            $this->missed += $compiled->missed;
        }
        $context = $this->context;
        foreach ($compiled->steps as $step) {
            switch ($step[0]) {
                case Step::FILL_COLOR:
                    bl_context_set_fill_rule($context, $step[1]);
                    bl_context_fill_path_d_rgba32($context, $this->origin, $step[2], $step[3]);
                    break;
                case Step::FILL_GRADIENT:
                    bl_context_set_fill_rule($context, $step[1]);
                    bl_context_fill_path_d_ext($context, $this->origin, $step[2], $step[3]);
                    break;
                case Step::STROKE_COLOR:
                    $this->pen($step);
                    bl_context_stroke_path_d_rgba32($context, $this->origin, $step[1], $step[2]);
                    break;
                case Step::STROKE_GRADIENT:
                    $this->pen($step);
                    bl_context_stroke_path_d_ext($context, $this->origin, $step[1], $step[2]);
                    break;
                case Step::SAVE:
                    $this->save();
                    break;
                case Step::RESTORE:
                    $this->restore();
                    break;
                case Step::TRANSFORM:
                    $this->transform($step[1]);
                    break;
                case Step::GLYPH_MASK_COLOR:
                case Step::GLYPH_MASK_GRADIENT:
                    $this->glyphMask($step[1], $step[2]);
                    break;
            }
        }
    }

    /**
     * Paints a glyph run from its coverage mask at the frame's scale. Under a pure translation at the frame's scale,
     * the mask is placed at whole device pixels: directly with bl_context_fill_mask_d() in BL_FORMAT_A8 when the row
     * stride is a multiple of four (which ext-blend2d requires for A8), and through a scratch PRGB32 image under
     * BL_COMP_OP_DST_IN otherwise. Under any other transform, the scratch image is blitted under the context's own
     * transform.
     */
    private function glyphMask(GlyphRun $run, int|BLGradientCore $style): void
    {
        $matrix = null;
        bl_context_get_final_transform($this->context, $matrix);
        $upright = abs($matrix->m00 - $this->scale) < 1e-9
            && abs($matrix->m11 - $this->scale) < 1e-9
            && abs($matrix->m01) < 1e-9
            && abs($matrix->m10) < 1e-9;

        if ($upright) {
            $mask = $run->mask($this->scale, MaskDepth::ONE_BYTE);
            if (is_null($mask) || $mask->width === 0 || $mask->height === 0) {
                return;
            }
            if ($mask->stride % 4 === 0) {
                $image = new BLImageCore();
                $address = $mask->address;
                bl_image_init_as_from_data($image, $mask->width, $mask->height, BL_FORMAT_A8, $address, $mask->stride, BL_DATA_ACCESS_READ) === BL_SUCCESS
                    || throw new EngineException("Blend2D could not wrap a {$mask->width}x{$mask->height} glyph mask.");
                $this->held[] = $mask;
                $this->held[] = $image;
                $tx = floor($matrix->m20 + 0.5);
                $ty = floor($matrix->m21 + 0.5);
                $origin = new BLPoint($tx + $mask->left, $ty + $mask->top);
                $this->save();
                bl_context_apply_transform_op($this->context, BL_TRANSFORM_OP_RESET, null);
                if (is_int($style)) {
                    bl_context_fill_mask_d_rgba32($this->context, $origin, $image, null, $style);
                } else {
                    $gradient = new BLGradientCore();
                    bl_gradient_init_weak($gradient, $style);
                    bl_gradient_apply_transform_op($gradient, BL_TRANSFORM_OP_ASSIGN, new BLMatrix2D($this->scale, 0.0, 0.0, $this->scale, $tx, $ty));
                    $this->held[] = $gradient;
                    bl_context_fill_mask_d_ext($this->context, $origin, $image, null, $gradient);
                }
                $this->restore();

                return;
            }
        }

        $mask = $run->mask($this->scale, MaskDepth::FOUR_BYTES);
        if (is_null($mask) || $mask->width === 0 || $mask->height === 0) {
            return;
        }
        $maskImage = new BLImageCore();
        $address = $mask->address;
        bl_image_init_as_from_data($maskImage, $mask->width, $mask->height, BL_FORMAT_PRGB32, $address, $mask->stride, BL_DATA_ACCESS_READ) === BL_SUCCESS
            || throw new EngineException("Blend2D could not wrap a {$mask->width}x{$mask->height} glyph mask.");
        $scratch = new BLImageCore();
        bl_image_init_as($scratch, $mask->width, $mask->height, BL_FORMAT_PRGB32) === BL_SUCCESS
            || throw new EngineException("Blend2D could not allocate a {$mask->width}x{$mask->height} scratch image for a glyph mask.");
        $sc = new BLContextCore();
        bl_context_init_as($sc, $scratch, null) === BL_SUCCESS
            || throw new EngineException('Blend2D could not start a scratch context for a glyph mask.');
        try {
            bl_context_clear_all($sc);
            if (is_int($style)) {
                bl_context_fill_rect_i_rgba32($sc, new BLRectI(0, 0, $mask->width, $mask->height), $style);
            } else {
                bl_context_apply_transform_op($sc, BL_TRANSFORM_OP_TRANSLATE, [(float) -$mask->left, (float) -$mask->top]);
                bl_context_apply_transform_op($sc, BL_TRANSFORM_OP_SCALE, [$this->scale, $this->scale]);
                bl_context_fill_rect_d_ext(
                    $sc,
                    new BLRect($mask->left / $this->scale, $mask->top / $this->scale, $mask->width / $this->scale, $mask->height / $this->scale),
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
        $this->held[] = $scratch;

        if ($upright) {
            $ox = (int) floor($matrix->m20 + 0.5) + $mask->left;
            $oy = (int) floor($matrix->m21 + 0.5) + $mask->top;
            $this->save();
            bl_context_apply_transform_op($this->context, BL_TRANSFORM_OP_RESET, null);
            bl_context_blit_image_i($this->context, new BLPointI($ox, $oy), $scratch, null);
            $this->restore();
        } else {
            bl_context_blit_scaled_image_d(
                $this->context,
                new BLRect($mask->left / $this->scale, $mask->top / $this->scale, $mask->width / $this->scale, $mask->height / $this->scale),
                $scratch,
                null,
            );
        }
    }

    /** The stroke settings a stroke step carries after its path and paint. */
    private function pen(array $step): void
    {
        bl_context_set_stroke_width($this->context, $step[3]);
        bl_context_set_stroke_caps($this->context, $step[4]);
        bl_context_set_stroke_join($this->context, $step[5]);
        bl_context_set_stroke_miter_limit($this->context, $step[6]);
    }

    private function save(): void
    {
        bl_context_save($this->context, $cookie);
        $this->cookies[] = $cookie;
    }

    private function restore(): void
    {
        bl_context_restore($this->context, array_pop($this->cookies));
    }

    /** BL_TRANSFORM_OP_TRANSFORM puts the matrix before the transform already there: it applies to what is drawn first. */
    private function transform(object $matrix): void
    {
        bl_context_apply_transform_op($this->context, BL_TRANSFORM_OP_TRANSFORM, $matrix);
    }
}
