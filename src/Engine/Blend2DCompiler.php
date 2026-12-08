<?php

namespace Jovian\Rendering\Blend2D\Engine;

use BLGradientCore;
use BLImageCore;
use BLLinearGradientValues;
use BLMatrix2D;
use BLPathCore;
use BLRadialGradientValues;
use BLRect;
use BLRectI;
use Surface\Contracts\Engines\Capability;
use Surface\Contracts\Engines\EngineCapability;
use Surface\Contracts\Images\ImageException;
use Surface\Contracts\Engines\EngineException;
use Surface\Contracts\Engines\ImageCapability;
use Surface\Contracts\Graphics\GlyphReader;
use Surface\Contracts\Graphics\ImageReader;
use Surface\Contracts\Graphics\Picture;
use Surface\Contracts\Graphics\PictureReader;
use Surface\Contracts\NutsAndBolts\FillRule;
use Surface\Contracts\NutsAndBolts\GlyphRun;
use Surface\Contracts\NutsAndBolts\GradientPaint;
use Surface\Contracts\NutsAndBolts\GradientSpread;
use Surface\Contracts\NutsAndBolts\Image;
use Surface\Contracts\NutsAndBolts\ImageSampling;
use Surface\Contracts\NutsAndBolts\Matrix;
use Surface\Contracts\NutsAndBolts\Outline;
use Surface\Contracts\NutsAndBolts\Paint;
use Surface\Contracts\NutsAndBolts\SolidPaint;
use Surface\Contracts\NutsAndBolts\StrokeCap;
use Surface\Contracts\NutsAndBolts\StrokeJoin;
use Surface\Contracts\NutsAndBolts\StrokeStyle;
use Surface\NutsAndBolts\FormatSpec;
use Surface\NutsAndBolts\PathMemory;

/**
 * Reads one picture into what Blend2D is handed to draw it: an outline is a BLPath filled from the outline's memory
 * in one call, a glyph run with outlines becomes one BLPath per fill rule, a glyph run without outlines stays as a
 * mask step painted at the frame's scale, an image is a BLImage over its pixels where they lie, a color is 0xAARRGGBB
 * not multiplied by its alpha, a gradient is a BLGradient in the shape's own units, and a matrix is a BLMatrix2D.
 *
 * What Blend2D lacks is left out: what is drawn under a clip until that clip's restore, or the picture's end, a dashed
 * stroke, and an image too large for a BLImage.
 */
class Blend2DCompiler implements PictureReader, GlyphReader, ImageReader
{
    /** @var list<array{0: Step}> */
    private array $steps = [];

    /** @var array<string, EngineCapability> */
    private array $missed = [];

    /** @var array<string, ImageException> why each image left out had no pixels, by its message */
    private array $refused = [];

    /** The saves open. */
    private int $depth = 0;

    /** The save depth the first clip was made at, while what follows it is left out. */
    private ?int $clipped = null;

    /** Whether a transform was made outside any save(), which must not outlive the picture. */
    private bool $leaks = false;

    public static function compile(Picture $picture): Blend2DPicture
    {
        $compiler = new self();
        $picture->replay($compiler);
        $steps = $compiler->leaks ? [[Step::SAVE], ...$compiler->steps, [Step::RESTORE]] : $compiler->steps;

        return new Blend2DPicture($steps, $compiler->missed, $compiler->refused);
    }

    public function fill(Outline $outline, Paint $paint, FillRule $rule): void
    {
        if ($this->clipped !== null) {
            return;
        }
        $style = self::style($paint);
        $this->steps[] = [
            is_int($style) ? Step::FILL_COLOR : Step::FILL_GRADIENT,
            $rule === FillRule::EVEN_ODD ? BL_FILL_RULE_EVEN_ODD : BL_FILL_RULE_NON_ZERO,
            self::path($outline),
            $style,
        ];
    }

    public function stroke(Outline $outline, Paint $paint, StrokeStyle $stroke): void
    {
        if ($this->clipped !== null) {
            return;
        }
        if ($stroke->dashes() !== []) {
            $this->miss(Capability::STROKE_DASHES);

            return;
        }
        $style = self::style($paint);
        $this->steps[] = [
            is_int($style) ? Step::STROKE_COLOR : Step::STROKE_GRADIENT,
            self::path($outline),
            $style,
            $stroke->width(),
            match ($stroke->cap()) {
                StrokeCap::BUTT => BL_STROKE_CAP_BUTT,
                StrokeCap::ROUND => BL_STROKE_CAP_ROUND,
                StrokeCap::SQUARE => BL_STROKE_CAP_SQUARE,
            },
            // MITER_BEVEL is the miter that is cut to a bevel past the limit, which is topside's MITER
            match ($stroke->join()) {
                StrokeJoin::MITER => BL_STROKE_JOIN_MITER_BEVEL,
                StrokeJoin::ROUND => BL_STROKE_JOIN_ROUND,
                StrokeJoin::BEVEL => BL_STROKE_JOIN_BEVEL,
            },
            $stroke->miterLimit(),
        ];
    }

    public function save(): void
    {
        $this->depth++;
        if ($this->clipped === null) {
            $this->steps[] = [Step::SAVE];
        }
    }

    public function restore(): void
    {
        $this->depth--;
        if ($this->clipped === null) {
            $this->steps[] = [Step::RESTORE];
        } elseif ($this->depth < $this->clipped) {
            // this restore ends the clip: it closes the save made before the clip
            $this->clipped = null;
            $this->steps[] = [Step::RESTORE];
        }
    }

    public function transform(Matrix $matrix): void
    {
        if ($this->clipped !== null) {
            return;
        }
        $this->leaks = $this->leaks || $this->depth === 0;
        $this->steps[] = [Step::TRANSFORM, self::matrix($matrix)];
    }

    public function clip(Outline $outline): void
    {
        if (is_null($this->clipped)) {
            $this->miss(Capability::CLIP_TO_PATH);
            $this->clipped = $this->depth;
        }
    }

    public function glyphs(GlyphRun $run, Paint $paint): void
    {
        if (! is_null($this->clipped) || is_null($run->box())) {
            return;
        }
        $nonZero = $run->outline(FillRule::NON_ZERO);
        $evenOdd = $run->outline(FillRule::EVEN_ODD);
        $style = self::style($paint);
        if (! is_null($nonZero) || ! is_null($evenOdd)) {
            $step = is_int($style) ? Step::FILL_COLOR : Step::FILL_GRADIENT;
            if (! is_null($nonZero)) {
                $this->steps[] = [$step, BL_FILL_RULE_NON_ZERO, self::pathMemory($nonZero), $style];
            }
            if (! is_null($evenOdd)) {
                $this->steps[] = [$step, BL_FILL_RULE_EVEN_ODD, self::pathMemory($evenOdd), $style];
            }

            return;
        }
        $this->steps[] = [
            is_int($style) ? Step::GLYPH_MASK_COLOR : Step::GLYPH_MASK_GRADIENT,
            $run,
            $style,
        ];
    }

    public function image(Image $image, float $opacity, ?ImageSampling $sampling, ?array $part): void
    {
        if (! is_null($this->clipped)) {
            return;
        }
        try {
            $pixels = $image->pixels(FormatSpec::bgra8Premultiplied());
        } catch (ImageException $refused) {
            $this->refused[$refused->getMessage()] = $refused;

            return;
        }
        if (is_null($pixels)) {
            $this->miss(ImageCapability::IMAGES);

            return;
        }
        $wrapped = new BLImageCore();
        $address = $pixels->address;
        $result = bl_image_init_as_from_data($wrapped, $pixels->width, $pixels->height, BL_FORMAT_PRGB32, $address, $pixels->stride, BL_DATA_ACCESS_READ);
        if ($result !== BL_SUCCESS) {
            $this->miss(ImageCapability::SIZE);

            return;
        }
        [, , $width, $height] = $part ?? [0, 0, $pixels->width, $pixels->height];
        $this->steps[] = [
            Step::IMAGE,
            $wrapped,
            $pixels,
            new BLRect(0.0, 0.0, $width, $height),
            is_null($part) ? null : new BLRectI(...$part),
            $opacity,
            match ($sampling) {
                ImageSampling::SMOOTH => BL_PATTERN_QUALITY_BILINEAR,
                ImageSampling::NEAREST => BL_PATTERN_QUALITY_NEAREST,
                null => null,
            },
        ];
    }

    public static function matrix(Matrix $matrix): BLMatrix2D
    {
        return new BLMatrix2D(...$matrix->toArray());
    }

    private function miss(EngineCapability $capability): void
    {
        $this->missed[$capability->value] = $capability;
    }

    /**
     * The outline as a BLPath, in one call: ext-blend2d's helper reads the segments where the outline keeps them. The
     * PathMemory is held until the call returns, and its owner keeps the memory.
     */
    private static function path(Outline $outline): BLPathCore
    {
        return self::pathMemory($outline->memory());
    }

    private static function pathMemory(PathMemory $memory): BLPathCore
    {
        $path = new BLPathCore();
        bl_path_init($path);
        $result = blphp_path_append_segments($path, $memory->kinds, $memory->segments, $memory->numbers, $memory->count);
        $result === BL_SUCCESS
            || throw new EngineException("Blend2D could not take a path of {$memory->segments} segments: result {$result}.");

        return $path;
    }

    private static function style(Paint $paint): int|BLGradientCore
    {
        return $paint instanceof SolidPaint ? self::argb(...$paint->components()) : self::gradient($paint);
    }

    /**
     * A BLGradient of the paint's geometry, stops and spread. A radial gradient's two circles share the center: the
     * outer one has the paint's radius, the focal one none.
     */
    private static function gradient(GradientPaint $paint): BLGradientCore
    {
        $g = $paint->geometry();
        [$type, $values] = match ($paint->kind()) {
            'linear' => [BL_GRADIENT_TYPE_LINEAR, new BLLinearGradientValues($g[0], $g[1], $g[2], $g[3])],
            'radial' => [BL_GRADIENT_TYPE_RADIAL, new BLRadialGradientValues($g[0], $g[1], $g[0], $g[1], $g[2], 0.0)],
        };
        $extend = match ($paint->spread()) {
            GradientSpread::PAD => BL_EXTEND_MODE_PAD,
            GradientSpread::REPEAT => BL_EXTEND_MODE_REPEAT,
            GradientSpread::REFLECT => BL_EXTEND_MODE_REFLECT,
        };
        $gradient = new BLGradientCore();
        bl_gradient_init_as($gradient, $type, $values, $extend, [], 0, null);
        foreach ($paint->stops() as [$offset, $red, $green, $blue, $alpha]) {
            bl_gradient_add_stop_rgba32($gradient, $offset, self::argb($red, $green, $blue, $alpha));
        }

        return $gradient;
    }

    /** 0xAARRGGBB, not multiplied by its alpha, as Blend2D's rgba32 calls take a color. */
    private static function argb(float $red, float $green, float $blue, float $alpha): int
    {
        return ((int) round($alpha * 255) << 24) | ((int) round($red * 255) << 16)
            | ((int) round($green * 255) << 8) | (int) round($blue * 255);
    }
}
