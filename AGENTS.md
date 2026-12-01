# Agent guidance — jovian/venusian-blend2d

1. **Read [`.okf/index.md`](.okf/index.md) first.** Open only the concepts the change touches.
2. **The contracts are Topside's** (`Surface\Contracts\Engines`, the readers in `Surface\Contracts\Graphics`, `Surface\Engines\PixelMemory`, `FrameRequest`, `FrameResponse`, `RenderingEngineAdapter`). Ask before assuming a change to one.
3. **Blend2D's answer, not another library's.** Every pixel is what Blend2D makes of the call. What Blend2D lacks and its documentation gives no way to is a capability the engine answers no to; nothing in PHP stands in for it. No test compares against another engine.
4. **Dependencies:** venusian/topside and ext-blend2d. venusian/framework is a development dependency, for the tests' application. Pixels live in Blend2D's memory and are handed over by address, never as PHP values. No FFI.
5. **Tests** read pixels at points chosen well inside and well outside each shape, with every expected value written in the test. A test names the behavior it protects and fails when that logic is broken. Run them as [`.okf/runbooks/testing.md`](.okf/runbooks/testing.md) says: in a workbench, never the repo root.
6. **Leave nothing behind.** No `vendor/`, lock file, `composer.dev.json` or scratch file stays in the repo after a run; `.gitignore` hiding it does not make it gone.
7. **House files travel with the code.** A change that alters behavior updates `README.md`, the `.okf` concept it touches (bump `generated.at`), `.okf/log.md`, and `SECURITY.md` when what the package reads or writes changes. `.github/workflows/tests.yml` runs the suite on GitHub.
8. **Version** 0.11.0, the framework's line.
