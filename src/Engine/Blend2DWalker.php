<?php

namespace Jovian\Rendering\Blend2D\Engine;

use BLContextCore;
use BLContextCookie;
use BLPoint;
use Surface\Contracts\Engines\Capability;
use Surface\Contracts\Graphics\Group;
use Surface\Contracts\Graphics\Picture;
use Surface\Contracts\Graphics\SceneReader;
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
    /** @var array<string, Capability> */
    private array $missed = [];

    /** How many groups deep the walk is inside a group that is left out; 0 while drawing. */
    private int $leftOut = 0;

    /** @var list<BLContextCookie> the cookie of each save waiting for its restore */
    private array $cookies = [];

    private readonly BLPoint $origin;

    /** @param WeakMap<Picture, Blend2DPicture> $kept the pictures compiled by earlier walks */
    public function __construct(
        private readonly BLContextCore $context,
        private readonly WeakMap $kept,
    ) {
        $this->origin = new BLPoint(0.0, 0.0);
    }

    /** @return list<Capability> */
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
            }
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
