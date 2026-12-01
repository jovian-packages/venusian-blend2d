---
type: Runbook
title: Testing
description: Pixels read at points well inside and outside each shape, each capability both ways, lists from the recorder the application gives; a workbench with path repositories to topside and the framework; zhp and CI.
resource: tests/
tags: [blend2d, pest]
status: draft
generated: { by: claude-opus/5.5, at: 2026-11-30T20:28:39Z }
sources:
  - id: pest
    resource: tests/Pest.php
    title: tests/Pest.php
  - id: support
    resource: tests/Support/
    title: tests/Support
  - id: ci
    resource: .github/workflows/tests.yml
    title: tests.yml
---

# Steps

* The suite needs ext-blend2d and stops loudly without it. Each test gets a framework core with topside's providers and this package's, and reaches the engine through topside's engine manager.[^pest] Every test reads lists from the recorder the application gives; the driver reads a `DrawList` and knows nothing of who made it.
* A pixel is checked at a point well inside or well outside a shape, where the answer is the paint or the background, read from the address the frame's `PixelMemory` hands over, one pixel a call, by Blend2D's pixel converter (`pixelAt()` in `tests/Support`). Every expected value is written in the test; no engine's output is one.[^support]
* A frame on a surface that lends its memory is checked in memory of another Blend2D image (`memory()` and `lending()` in `tests/Support`).
* Workbench, never the repo root: copy the package without `vendor/`, `.git` and lock files to `<scratch>/jovian/venusian-blend2d` beside links `<scratch>/venusian/topside` and `<scratch>/venusian/framework`; there add each as a path repository (`composer config repositories.topside '{"type": "path", "url": "../../venusian/topside"}'`, and the same for the framework) and run `composer update`.
* Mac: `XDEBUG_MODE=off zhp vendor/bin/pest`.
* After: delete the workbench. The repo keeps no `vendor/` and no lock file.
* CI: `tests.yml` builds ext-blend2d from `php-io-extensions` (branch `0.11.x`), clones `VenusianPHP/topside` beside the checkout as a path repository, and runs the suite on PHP 8.4 and 8.5, Ubuntu 24.04.[^ci]
* A test names the behavior it protects. Break that logic once before trusting the test.

[^pest]: tests/Pest.php
[^support]: tests/Support
[^ci]: tests.yml
