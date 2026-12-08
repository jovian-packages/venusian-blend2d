<?php

namespace Jovian\Rendering\Blend2D\Engine;

use WeakMap;
use BLContextCreateInfo;
use Surface\Engines\PixelMemory;
use Surface\Engines\FrameRequest;
use Surface\Engines\FrameResponse;
use Surface\NutsAndBolts\FormatSpec;
use Surface\Contracts\Graphics\Picture;
use Surface\Contracts\Engines\Capability;
use Surface\Contracts\Engines\FrameHolds;
use Surface\Contracts\Engines\GlyphEngine;
use Surface\Contracts\Engines\ImageEngine;
use Surface\Contracts\Engines\FrameOutcome;
use Surface\Engines\RenderingEngineAdapter;
use Surface\Contracts\Engines\DrawingSurface;
use Surface\Contracts\Engines\EngineException;
use Surface\Contracts\Images\ImageException;
use Surface\Contracts\Engines\GlyphCapability;
use Surface\Contracts\Engines\ImageCapability;

/**
 * Blend2D as an engine: it draws on the CPU, each instruction as it reads it, into an image of its own or into
 * premultiplied B, G, R, A memory a surface lends. A frame asks the engine for nothing but the settings of its
 * rendering contexts.
 */
class Blend2DEngine extends RenderingEngineAdapter implements GlyphEngine, ImageEngine
{
    private readonly BLContextCreateInfo $createInfo;

    /** @var WeakMap<Picture, Blend2DPicture> each picture compiled, for as long as the picture lives */
    public readonly WeakMap $kept;

    /**
     * @param int $threads Blend2D's rendering threads; 0 draws on the calling thread.
     * @param bool $jit False turns off Blend2D's generated pipelines.
     */
    public function __construct(
        int $threads = 0,
        bool $jit = true
    ) {
        $this->validateInstallation();
        $threads >= 0 || throw new EngineException("Blend2D's thread count is 0 or more, got {$threads}.");
        $this->kept = new WeakMap();
        $this->createInfo = new BLContextCreateInfo($jit ? 0 : BL_CONTEXT_CREATE_FLAG_DISABLE_JIT, $threads);
    }

    /**
     * Blend2D clips to rectangles only (its roadmap has "Clip to path" as pending), has no layer to draw a group into,
     * and keeps a stroke's dashes without its stroker reading them. (its roadmap has dashing in a stroking engine not
     * yet merged) Its documentation gives no other way to any of the three.
     *
     * @see https://blend2d.com/roadmap.html
     * @see https://blend2d.com/doc/classBLContext.html
     */
    public function supports(Capability $capability): bool
    {
        return match ($capability) {
            Capability::QUADRATIC_SEGMENTS, Capability::GRADIENT_SPREAD, Capability::STROKE_MITER_LIMIT, Capability::GRADIENT_HARD_STOPS,
            Capability::GRADIENT_UNLIMITED_STOPS => true,
            Capability::CLIP_TO_PATH, Capability::GROUP_OPACITY, Capability::STROKE_DASHES => false,
        };
    }

    public function supportsGlyphs(GlyphCapability $capability): bool
    {
        return match ($capability) {
            GlyphCapability::RUNS, GlyphCapability::MASKS => true,
        };
    }

    /** Blend2D wraps no image past 65,535 pixels a side, or past 2 GB of rows. */
    public function supportsImages(ImageCapability $capability): bool
    {
        return match ($capability) {
            ImageCapability::IMAGES, ImageCapability::TRANSFORMS, ImageCapability::SAMPLING => true,
            ImageCapability::SIZE => false,
        };
    }

    public function name(): string
    {
        return 'blend2d';
    }

    public function gives(): array
    {
        return [PixelMemory::class];
    }

    public function takes(): array
    {
        return [PixelMemory::class];
    }

    public function draws(): array
    {
        return [FormatSpec::bgra8Premultiplied()];
    }

    public function makes(): array
    {
        return [FormatSpec::bgra8Premultiplied(), FormatSpec::rgba8Straight()];
    }

    /**
     * On a surface that lends PixelMemory, Blend2D draws into that memory: premultiplied BGRA at the surface's size,
     * rows of the memory's stride. On any other, one that lends nothing or only forms the engine does not take, an
     * image of Blend2D's own at the surface's size, with a converted copy beside it when the format made is straight
     * RGBA.
     *
     * @throws EngineException When the memory lent is in another format, of another size, or has a stride Blend2D
     *     cannot use.
     */
    public function frame(DrawingSurface $surface): Blend2DFrame
    {
        [$width, $height] = $surface->size();

        if (in_array(PixelMemory::class, $surface->lends(), true)) {
            $frame = new Blend2DFrame($this->createInfo, $width, $height, $surface->scale(), $this->lent($surface));
        } else {
            $frame = new Blend2DFrame($this->createInfo, $width, $height, $surface->scale(), $this->made($surface));
        }

        return $frame;
    }

    /**
     * Draws the lists into the frame, in order, in one rendering context: over what it holds when the request says it
     * holds a backdrop, else on a cleared frame. A frame said to hold its last draw is drawn whole, as one that holds
     * nothing, so the whole frame is answered changed.
     *
     * @throws EngineException When the frame is not a blend2d frame, or was released.
     */
    public function execute(FrameRequest $request): FrameResponse
    {
        $frame = $request->frame;
        if (! $frame instanceof Blend2DFrame) {
            throw new EngineException("The {$this->name()} engine draws only into its own frames, not a ".$frame::class.'.');
        }

        $context = $frame->begin($request->holds !== FrameHolds::BACKDROP);
        $walker = new Blend2DWalker($context, $this->kept, $frame->scale());
        try {
            bl_context_apply_transform_op($context, BL_TRANSFORM_OP_SCALE, [$frame->scale(), $frame->scale()]);
            foreach ($request->lists as $list) {
                $list->read($walker);
            }
        } finally {
            $frame->end($context);
        }

        $this->reportRefused($walker->refused());
        $missed = $walker->missed();
        foreach ($missed as $capability) {
            $this->missed($capability);
        }
        [$width, $height] = $frame->size();

        return new FrameResponse($frame, FrameOutcome::DRAWN, [[0, 0, $width, $height]], $missed);
    }

    /**
     * Reports each image left out because its pixels could not be had.
     *
     * @param list<ImageException> $refused
     */
    public function reportRefused(array $refused): void
    {
        foreach ($refused as $failure) {
            $this->report("The blend2d engine leaves out an image: {$failure->getMessage()}", $failure);
        }
    }

    /**
     * The memory $surface lends, when Blend2D can draw into it as it is.
     *
     * @throws EngineException When its format is not premultiplied BGRA, the one Blend2D draws into, its size is not the surface's, or its
     *     stride is less than a row: topside's memory runs up from its address, so a negative stride is memory that was
     *     not lent.
     */
    private function lent(DrawingSurface $surface): PixelMemory
    {
        /** @var PixelMemory $memory */
        $memory = $surface->lend(PixelMemory::class);
        if (! $memory->format->equals(FormatSpec::bgra8Premultiplied())) {
            throw new EngineException("The surface lends memory in {$memory->format->describe()}; the blend2d engine draws into ".FormatSpec::bgra8Premultiplied()->describe().'.');
        }

        [$width, $height] = $surface->size();
        if ($memory->width !== $width || $memory->height !== $height) {
            throw new EngineException("The surface is {$width}x{$height} and the memory it lends is {$memory->width}x{$memory->height}.");
        }

        if ($memory->stride < $width * 4) {
            throw new EngineException("The memory lent has a stride of {$memory->stride} bytes; a row of {$width} pixels needs at least ".($width * 4).'.');
        }

        return $memory;
    }

    protected function validateInstallation(): void
    {
        if(! function_exists('blphp_path_append_segments'))
        {
            throw new EngineException("Missing ext-blend2d with blphp_path_append_segments(): install it using 'pie install php-io-extensions/blend2d'");
        }
    }

    /** The format of a frame of its own on $surface: the first of the surface's formats() it makes, else the first it makes. */
    private function made(DrawingSurface $surface): FormatSpec
    {
        $makes = $this->makes();
        foreach ($surface->formats() as $wanted) {
            foreach ($makes as $format) {
                if ($format->equals($wanted)) {
                    return $format;
                }
            }
        }

        return $makes[0];
    }
}
