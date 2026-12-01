<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Thread Count
    |--------------------------------------------------------------------------
    |
    | Blend2D's rendering threads. 0 draws on the calling thread; more draws
    | asynchronously on Blend2D's thread pool. A frame is complete when draw()
    | returns either way.
    |
    */

    'thread_count' => 0,

    /*
    |--------------------------------------------------------------------------
    | JIT
    |--------------------------------------------------------------------------
    |
    | False turns off Blend2D's generated pipelines
    | (BL_CONTEXT_CREATE_FLAG_DISABLE_JIT).
    |
    */

    'jit' => true,

];
