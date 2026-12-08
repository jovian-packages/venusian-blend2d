<?php

declare(strict_types=1);

use Jovian\Rendering\Blend2D\Engine\Blend2DCompiler;
use Jovian\Rendering\Blend2D\Engine\Blend2DEngine;
use Surface\Contracts\Engines\Capability;
use Surface\Contracts\Engines\GlyphCapability;
use Surface\Contracts\Engines\GlyphEngine;
use Surface\Contracts\Graphics\GlyphReader;
use Surface\Contracts\Graphics\Painter;
use Surface\Contracts\Graphics\PictureReader;
use Surface\Contracts\NutsAndBolts\FillRule;
use Surface\Contracts\Typography\MaskDepth;
use Surface\Engines\FrameRequest;
use Surface\Engines\OffscreenSurface;
use Surface\NutsAndBolts\Affine;
use Surface\NutsAndBolts\Color;
use Surface\NutsAndBolts\LinearGradient;

it('implements GlyphEngine, uses a GlyphReader compiler, and supports runs and masks', function (): void {
    $engine = engine();

    expect($engine)->toBeInstanceOf(GlyphEngine::class)
        ->and($engine->supportsGlyphs(GlyphCapability::RUNS))->toBeTrue()
        ->and($engine->supportsGlyphs(GlyphCapability::MASKS))->toBeTrue()
        ->and(is_subclass_of(Blend2DCompiler::class, GlyphReader::class))->toBeTrue()
        ->and(is_subclass_of(Blend2DCompiler::class, PictureReader::class))->toBeTrue();
});

it('draws TrueType box and quadratic-arch runs through Typography::set(), with solid and gradient paints', function (): void {
    $path = writeTempFont(testTrueTypeFont('BlendTTF'), 'ttf');
    try {
        configurePhpTypography([$path]);
        // At size 100 (upem 1000, ascent 800): baseline is y=80.
        // 'A' is x: 0..40, y: 20..80. 'O' is an arch starting at x=50, width 60 (50..110), peak at y=40.
        $runA = typesetRun('A', 'BlendTTF', 100.0);
        $runO = typesetRun('O', 'BlendTTF', 100.0);
        $gradient = new LinearGradient(0.0, 0.0, 40.0, 0.0, [[0.0, red()], [0.5, red()], [0.5, blue()], [1.0, blue()]]);

        $recorder = recorder();
        $frame = frame(140, 100);
        $missed = draw($frame, $recorder->list(scene(
            $recorder,
            fn (Painter $p) => $p->glyphs($runA, $gradient),
            fn (Painter $p) => $p->transform(Affine::translation(50.0, 0.0))->glyphs($runO, red()),
        )));

        expect($missed)->toBe([])
            ->and(rgba($frame, 10, 50))->toBe([255, 0, 0, 255])
            ->and(rgba($frame, 30, 50))->toBe([0, 0, 255, 255])
            ->and(rgba($frame, 45, 50))->toBe([0, 0, 0, 0])
            ->and(rgba($frame, 80, 60))->toBe([255, 0, 0, 255])
            ->and(rgba($frame, 80, 10))->toBe([0, 0, 0, 0]);
    } finally {
        @unlink($path);
    }
});

it('draws a CFF cubic outline run cleanly', function (): void {
    $path = writeTempFont(testCffFont('BlendCFF'), 'otf');
    try {
        configurePhpTypography([$path]);
        // At size 100 (upem 1000, ascent 800): baseline is y=80; cubic arch spans x: 0..60, y: 20..80.
        $run = typesetRun('B', 'BlendCFF', 100.0);
        $recorder = recorder();
        $frame = frame(100, 100);

        expect(draw($frame, $recorder->list(scene($recorder, fn (Painter $p) => $p->glyphs($run, blue())))))->toBe([])
            ->and(rgba($frame, 30, 55))->toBe([0, 0, 255, 255])
            ->and(rgba($frame, 30, 5))->toBe([0, 0, 0, 0]);
    } finally {
        @unlink($path);
    }
});

it('honors both non-zero and even-odd outline fill rules on glyph runs', function (): void {
    $nz = nestedSquaresRun(FillRule::NON_ZERO, 100.0);
    $eo = nestedSquaresRun(FillRule::EVEN_ODD, 100.0);
    $recorder = recorder();
    $frame = frame(100, 100);
    $missed = draw($frame, $recorder->list(scene(
        $recorder,
        fn (Painter $p) => $p->glyphs($nz, red()),
        fn (Painter $p) => $p->transform(Affine::translation(50.0, 0.0))->glyphs($eo, blue()),
    )));

    // Each glyph is outer (0..40, 10..50), inner (10..30, 20..40). Center is (20, 30) and (70, 30).
    expect($missed)->toBe([])
        ->and(rgba($frame, 5, 30))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 20, 30))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 55, 30))->toBe([0, 0, 255, 255])
        ->and(rgba($frame, 70, 30))->toBe([0, 0, 0, 0]);
});

it('places a point-attached glyf composite accurately where Blend2D\'s own fill_glyph_run_d misplaces it', function (): void {
    // Proposal 25: Blend2D 0.21.3's otglyf.cpp ignores !ARGS_ARE_XY_VALUES point matching and uses the point numbers
    // as an XY offset. Draw the same point-attached composite 'C' via raw bl_context_fill_glyph_run_d (proving the
    // upstream bug), via the engine (outline form), and verify the mask form agrees with the outline form.
    $path = writeTempFont(testTrueTypeFont('CompositeTTF'), 'ttf');
    try {
        configurePhpTypography([$path]);
        // At size 100 (upem 1000, ascent 800, baseline y=80):
        // Component 1 occupies x: 0..20, y: 60..80.
        // Component 2 (point-matched to (200, 200)) MUST occupy x: 20..40, y: 40..60.
        $run = typesetRun('C', 'CompositeTTF', 100.0);

        // 1. Direct Blend2D run form (bl_context_fill_glyph_run_d): component 2 is misplaced near (0, 60..80), missing (30, 50).
        $fontData = new BLFontDataCore();
        bl_font_data_init($fontData);
        expect(bl_font_data_create_from_file($fontData, $path, 0))->toBe(BL_SUCCESS);
        $fontFace = new BLFontFaceCore();
        bl_font_face_init($fontFace);
        expect(bl_font_face_create_from_data($fontFace, $fontData, 0))->toBe(BL_SUCCESS);
        $blFont = new BLFontCore();
        bl_font_init($blFont);
        expect(bl_font_create_from_face($blFont, $fontFace, 100.0))->toBe(BL_SUCCESS);

        $rawImage = new BLImageCore();
        bl_image_init_as($rawImage, 100, 100, BL_FORMAT_PRGB32);
        $rawCtx = new BLContextCore();
        bl_context_init_as($rawCtx, $rawImage, null);
        bl_context_clear_all($rawCtx);
        $mem = $run->memory();
        $blRun = new BLGlyphRun(
            glyph_data: $mem->glyphs,
            placement_data: $mem->positions,
            size: $mem->count,
            placement_type: BL_GLYPH_PLACEMENT_TYPE_USER_UNITS,
            glyph_advance: 4,
            placement_advance: 16,
        );
        expect(bl_context_fill_glyph_run_d_rgba32($rawCtx, new BLPoint(0.0, 0.0), $blFont, $blRun, 0xFFFF0000))->toBe(BL_SUCCESS);
        bl_context_end($rawCtx);
        $rawData = null;
        bl_image_get_data($rawImage, $rawData);
        $rawPixelMemory = new Surface\Engines\PixelMemory(
            $rawData->pixel_data,
            100,
            100,
            $rawData->stride,
            Surface\NutsAndBolts\FormatSpec::bgra8Premultiplied(),
            $rawImage,
        );

        // Blend2D's run form hits component 1 at (10, 70) but misses component 2 at (30, 50).
        expect(pixelAt($rawPixelMemory, 10, 70))->toBe([255, 0, 0, 255])
            ->and(pixelAt($rawPixelMemory, 30, 50))->toBe([0, 0, 0, 0]);

        // 2. Engine (outline form): hits BOTH component 1 at (10, 70) AND component 2 at (30, 50).
        $recorder = recorder();
        $frame = frame(100, 100);
        expect(draw($frame, $recorder->list(scene($recorder, fn (Painter $p) => $p->glyphs($run, red())))))->toBe([])
            ->and(rgba($frame, 10, 70))->toBe([255, 0, 0, 255])
            ->and(rgba($frame, 30, 50))->toBe([255, 0, 0, 255])
            ->and(rgba($frame, 30, 70))->toBe([0, 0, 0, 0]);

        // 3. Mask form from the same run agrees: covers both (10, 70) and (30, 50).
        $mask = $run->mask(1.0, MaskDepth::ONE_BYTE);
        expect($mask)->not->toBeNull()
            ->and($mask->left)->toBe(0)
            ->and($mask->top)->toBe(40)
            ->and($mask->width)->toBe(40)
            ->and($mask->height)->toBe(40);
    } finally {
        @unlink($path);
    }
});

it('draws bitmap-face runs from masks for both 4-byte-aligned and unaligned widths, with solid and gradient paints', function (): void {
    // 8x8 exercises direct BL_FORMAT_A8 fill_mask_d; 5x5 exercises the PRGB32 scratch DST_IN fallback (stride % 4 !== 0).
    $aligned = bitmapRun(8, 8, left: 0, top: 0);
    $unaligned = bitmapRun(5, 5, left: 0, top: 0);
    $grad8 = new LinearGradient(0.0, 0.0, 8.0, 0.0, [[0.0, red()], [0.5, red()], [0.5, blue()], [1.0, blue()]]);
    $grad5 = new LinearGradient(0.0, 0.0, 5.0, 0.0, [[0.0, red()], [0.4, red()], [0.4, blue()], [1.0, blue()]]);

    $recorder = recorder();
    $frame = frame(100, 100);
    $missed = draw($frame, $recorder->list(scene(
        $recorder,
        fn (Painter $p) => $p->transform(Affine::translation(10.0, 10.0))->glyphs($aligned, red()),
        fn (Painter $p) => $p->transform(Affine::translation(30.0, 10.0))->glyphs($aligned, $grad8),
        fn (Painter $p) => $p->transform(Affine::translation(10.0, 30.0))->glyphs($unaligned, blue()),
        fn (Painter $p) => $p->transform(Affine::translation(30.0, 30.0))->glyphs($unaligned, $grad5),
    )));

    expect($missed)->toBe([])
        // 8x8 solid at (10, 10)
        ->and(rgba($frame, 10, 10))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 17, 17))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 18, 10))->toBe([0, 0, 0, 0])
        // 8x8 gradient at (30, 10): left half red, right half blue
        ->and(rgba($frame, 31, 14))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 36, 14))->toBe([0, 0, 255, 255])
        // 5x5 solid at (10, 30)
        ->and(rgba($frame, 10, 30))->toBe([0, 0, 255, 255])
        ->and(rgba($frame, 14, 34))->toBe([0, 0, 255, 255])
        ->and(rgba($frame, 15, 30))->toBe([0, 0, 0, 0])
        // 5x5 gradient at (30, 30): left red, right blue
        ->and(rgba($frame, 30, 32))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 34, 32))->toBe([0, 0, 255, 255]);
});

it('snaps upright bitmap masks to whole device pixels under fractional translation and respects frame scale', function (): void {
    $run = bitmapRun(4, 4, left: 0, top: 0);
    $recorder = recorder();
    $picture = $recorder->record(fn (Painter $p) => $p->transform(Affine::translation(10.3, 20.7))->glyphs($run, red()));
    $list = $recorder->list($recorder->group()->add($picture));

    // At scale 1.0: floor(10.3 + 0.5) = 10, floor(20.7 + 0.5) = 21 -> crisp 4x4 at (10..13, 21..24).
    $f1 = frame(60, 60, 1.0);
    expect(draw($f1, $list))->toBe([])
        ->and(rgba($f1, 10, 21))->toBe([255, 0, 0, 255])
        ->and(rgba($f1, 13, 24))->toBe([255, 0, 0, 255])
        ->and(rgba($f1, 9, 21))->toBe([0, 0, 0, 0])
        ->and(rgba($f1, 14, 21))->toBe([0, 0, 0, 0]);

    // Same picture at scale 2.0: floor(20.6 + 0.5) = 21, floor(41.4 + 0.5) = 41 -> crisp 8x8 at (21..28, 41..48).
    $f2 = frame(100, 100, 2.0);
    expect(draw($f2, $list))->toBe([])
        ->and(rgba($f2, 21, 41))->toBe([255, 0, 0, 255])
        ->and(rgba($f2, 28, 48))->toBe([255, 0, 0, 255])
        ->and(rgba($f2, 20, 41))->toBe([0, 0, 0, 0])
        ->and(rgba($f2, 29, 41))->toBe([0, 0, 0, 0]);
});

it('transforms bitmap masks under rotation and extra scaling via scratch image', function (): void {
    $run = bitmapRun(8, 4, left: 0, top: 0);
    $partial = bitmapRun(8, 8, left: 0, top: 0, coverage: 128);
    $grad = new LinearGradient(0.0, 0.0, 8.0, 0.0, [[0.0, red()], [0.5, red()], [0.5, blue()], [1.0, blue()]]);
    $recorder = recorder();
    $frame = frame(100, 100);
    // Rotate 90 degrees clockwise around origin, then translate to (50, 20):
    // local (0..8, 0..4) -> rotated (-4..0, 0..8) -> translated (46..50, 20..28).
    $rotated = Affine::translation(50.0, 20.0)->multiply(Affine::rotation(M_PI / 2.0));
    $missed = draw($frame, $recorder->list(scene(
        $recorder,
        fn (Painter $p) => $p->transform($rotated)->glyphs($run, $grad),
        fn (Painter $p) => $p->transform(Affine::translation(10.0, 60.0))->glyphs($partial, red()),
    )));

    // After 90 deg CW rotation: local x=0..4 (red) maps to y=20..24; local x=4..8 (blue) maps to y=24..28.
    expect($missed)->toBe([])
        ->and(rgba($frame, 48, 22))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 48, 26))->toBe([0, 0, 255, 255])
        ->and(rgba($frame, 55, 22))->toBe([0, 0, 0, 0])
        // Partial coverage 128/255 of opaque red -> premultiplied [128, 0, 0, 128].
        ->and(rgba($frame, 14, 64))->toBe([128, 0, 0, 128]);
});

it('keeps glyph masks and scratch images alive across multithreaded execution', function (): void {
    $threaded = new Blend2DEngine(threads: 4);
    $frame = $threaded->frame(new OffscreenSurface(100, 100));
    $aligned = bitmapRun(8, 8);
    $unaligned = bitmapRun(5, 5);
    $recorder = recorder();
    $list = $recorder->list(scene(
        $recorder,
        fn (Painter $p) => $p->transform(Affine::translation(10.0, 10.0))->glyphs($aligned, red()),
        fn (Painter $p) => $p->transform(Affine::translation(30.0, 10.0))->glyphs($unaligned, blue()),
        fn (Painter $p) => $p->transform(Affine::translation(60.0, 10.0)->multiply(Affine::scaling(2.0, 2.0)))->glyphs($unaligned, red()),
    ));

    expect($threaded->execute(new FrameRequest($frame, [$list]))->missed)->toBe([])
        ->and(rgba($frame, 14, 14))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 32, 12))->toBe([0, 0, 255, 255])
        ->and(rgba($frame, 65, 15))->toBe([255, 0, 0, 255]);
});

it('draws nothing and misses nothing for an empty glyph run, and leaves out a clipped glyph run', function (): void {
    $path = writeTempFont(testTrueTypeFont('SpaceTTF'), 'ttf');
    try {
        configurePhpTypography([$path]);
        $space = typesetRun(' ', 'SpaceTTF', 100.0);
        $letter = typesetRun('A', 'SpaceTTF', 100.0);
        $recorder = recorder();

        $emptyFrame = frame(100, 100);
        expect(draw($emptyFrame, $recorder->list(scene($recorder, fn (Painter $p) => $p->glyphs($space, red())))))->toBe([])
            ->and(rgba($emptyFrame, 10, 50))->toBe([0, 0, 0, 0]);

        $clippedFrame = frame(100, 100);
        $missed = draw($clippedFrame, $recorder->list(scene($recorder, fn (Painter $p) => $p
            ->save()
            ->clip(box($p, 0, 0, 100, 100))
            ->glyphs($letter, red())
            ->restore()
            ->transform(Affine::translation(50.0, 0.0))
            ->glyphs($letter, blue()))));

        expect($missed)->toBe([Capability::CLIP_TO_PATH])
            ->and(rgba($clippedFrame, 20, 50))->toBe([0, 0, 0, 0])
            ->and(rgba($clippedFrame, 70, 50))->toBe([0, 0, 255, 255]);
    } finally {
        @unlink($path);
    }
});

it('keeps Blend2D mask images on the compiled picture across frames and snaps group translations', function (): void {
    $aligned = countingRun(bitmapRun(4, 4, left: 0, top: 0));
    $unaligned = countingRun(bitmapRun(5, 5, left: 0, top: 0));
    $rotated = countingRun(bitmapRun(8, 4, left: 0, top: 0));

    $recorder = recorder();
    $pAligned = $recorder->record(fn (Painter $p) => $p->glyphs($aligned, red()));
    $pUnaligned = $recorder->record(fn (Painter $p) => $p->glyphs($unaligned, blue()));
    $pRotated = $recorder->record(fn (Painter $p) => $p->transform(Affine::translation(50.0, 20.0)->multiply(Affine::rotation(M_PI / 2.0)))->glyphs($rotated, red()));

    $gAligned = $recorder->group()->setTransform(Affine::translation(15.7, 25.3))->add($pAligned);
    $gUnaligned = $recorder->group()->setTransform(Affine::translation(10.2, 50.8))->add($pUnaligned);
    $root = $recorder->group()->add($gAligned)->add($gUnaligned)->add($pRotated);

    $frame = frame(100, 100, 1.0);
    expect(draw($frame, $recorder->list($root)))->toBe([])
        ->and($aligned->maskCalls)->toBe(1)
        ->and($rotated->maskCalls)->toBe(1)
        ->and(rgba($frame, 16, 25))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 19, 28))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 15, 25))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 20, 25))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 10, 51))->toBe([0, 0, 255, 255])
        ->and(rgba($frame, 14, 55))->toBe([0, 0, 255, 255])
        ->and(rgba($frame, 48, 22))->toBe([255, 0, 0, 255]);

    $unalignedAfterFirst = $unaligned->maskCalls;

    // Move both groups to new fractional offsets and draw again: none of the three runs is asked for its mask again.
    $gAligned->setTransform(Affine::translation(30.4, 12.6));
    $gUnaligned->setTransform(Affine::translation(20.7, 60.2));
    expect(draw($frame, $recorder->list($root)))->toBe([])
        ->and($aligned->maskCalls)->toBe(1)
        ->and($unaligned->maskCalls)->toBe($unalignedAfterFirst)
        ->and($rotated->maskCalls)->toBe(1)
        ->and(rgba($frame, 30, 13))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 33, 16))->toBe([255, 0, 0, 255])
        ->and(rgba($frame, 29, 13))->toBe([0, 0, 0, 0])
        ->and(rgba($frame, 21, 60))->toBe([0, 0, 255, 255])
        ->and(rgba($frame, 25, 64))->toBe([0, 0, 255, 255]);
});
