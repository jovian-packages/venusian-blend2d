<?php

namespace Jovian\Rendering\Blend2D\Engine;

use Surface\Contracts\Engines\EngineCapability;

/** A picture made ready for Blend2D: its steps in order, and what it used that Blend2D lacks. */
readonly class Blend2DPicture
{
    /**
     * @param list<array{0: Step}> $steps
     * @param array<string, EngineCapability> $missed by the capability's value
     */
    public function __construct(
        public array $steps,
        public array $missed,
    ) {}
}
