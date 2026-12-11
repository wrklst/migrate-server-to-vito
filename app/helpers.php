<?php

use Illuminate\Support\Number;

if (! function_exists('bytes')) {
    /**
     * Format a number of bytes for people.
     */
    function bytes(int|float|null $bytes): string
    {
        return $bytes === null ? '–' : Number::fileSize($bytes, precision: 0);
    }
}
