<?php

namespace Tests\Support;

use App\Contracts\DocumentScanner;

/**
 * Bound over the real ClamAvScanner in tests via app()->instance() - no real
 * antivirus binary needed to verify the gating logic. Configure $result
 * before the request that triggers the scan; the queue runs synchronously
 * in tests (QUEUE_CONNECTION=sync, see phpunit.xml), so the job has already
 * run by the time the HTTP response comes back.
 */
class FakeDocumentScanner implements DocumentScanner
{
    public string $result = 'clean';

    /** @var string[] */
    public array $scannedPaths = [];

    public function scan(string $absolutePath): string
    {
        $this->scannedPaths[] = $absolutePath;

        return $this->result;
    }
}
