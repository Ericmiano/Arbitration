<?php

namespace App\Contracts;

interface DocumentScanner
{
    /**
     * Scans one file on disk and returns 'clean', 'infected', or 'error'
     * (scanner unreachable, timed out, or any other failure to get a
     * definitive answer - treated the same as infected by callers: fail
     * closed, never silently treated as clean).
     */
    public function scan(string $absolutePath): string;
}
