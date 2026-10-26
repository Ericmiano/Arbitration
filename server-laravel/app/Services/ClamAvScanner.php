<?php

namespace App\Services;

use App\Contracts\DocumentScanner;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Shells out to clamscan (or clamdscan, if CLAMAV_BINARY is pointed at it -
 * either way the exit-code contract is the same: 0 clean, 1 infected,
 * anything else an error). Deliberately NOT best-effort like
 * DocumentAiService - an unconfigured or unreachable scanner fails closed
 * ('error'), it never falls back to treating a file as clean just because
 * nothing was there to check it (see AAK Arbitration System Audit, A-04).
 */
class ClamAvScanner implements DocumentScanner
{
    public function scan(string $absolutePath): string
    {
        $binary = config('services.clamav.binary');
        if (! $binary) {
            Log::warning('ClamAvScanner: no scanner binary configured - failing closed', ['path' => $absolutePath]);

            return 'error';
        }

        if (! is_file($absolutePath)) {
            return 'error';
        }

        try {
            $result = Process::timeout((int) config('services.clamav.timeout', 60))
                ->run([$binary, '--no-summary', $absolutePath]);
        } catch (Throwable $e) {
            Log::warning('ClamAvScanner: scan failed', ['path' => $absolutePath, 'error' => $e->getMessage()]);

            return 'error';
        }

        return match ($result->exitCode()) {
            0 => 'clean',
            1 => 'infected',
            default => tap('error', fn () => Log::warning('ClamAvScanner: non-standard exit code', [
                'path' => $absolutePath,
                'exitCode' => $result->exitCode(),
                'output' => $result->errorOutput() ?: $result->output(),
            ])),
        };
    }
}
