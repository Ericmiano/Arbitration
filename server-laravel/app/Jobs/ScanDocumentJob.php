<?php

namespace App\Jobs;

use App\Contracts\DocumentScanner;
use App\Models\Document;
use App\Services\AuditService;
use App\Services\DocumentAiService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Runs after every document upload and version upload (scan_status starts
 * 'pending' either way) - see AAK Arbitration System Audit, A-04. Nothing
 * downloads a document, attaches it to a filing, or sends it to AI
 * classification while scan_status isn't 'clean'; this job is the only
 * thing that ever moves it out of 'pending', and the only place that
 * triggers DocumentAiService - it used to run inline in the upload request
 * (A-12's "synchronous external call on the upload path"), before any scan
 * had even started.
 */
class ScanDocumentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const AI_ELIGIBLE_TYPES = ['submission_agreement', 'contract_copy', 'evidence'];

    private const AI_ELIGIBLE_CASE_STATUSES = ['intake', 'pending_agreement', 'pending_assignment'];

    public int $tries = 3;

    public array $backoff = [10, 30, 60];

    public function __construct(private readonly int $documentId) {}

    public function handle(DocumentScanner $scanner): void
    {
        $document = Document::find($this->documentId);
        if (! $document || $document->scan_status !== 'pending') {
            return;
        }

        $absolutePath = config('app.document_storage_path').DIRECTORY_SEPARATOR.$document->storage_path;
        $result = $scanner->scan($absolutePath);

        $document->update(['scan_status' => $result]);

        if ($result === 'infected') {
            AuditService::log(null, 'document_infected', 'document', $document->id, [
                'caseId' => $document->case_id,
                'fileName' => $document->file_name,
            ], null);

            return;
        }

        if ($result === 'clean') {
            $this->maybeClassify($document);
        }
    }

    private function maybeClassify(Document $document): void
    {
        if (! in_array($document->document_type, self::AI_ELIGIBLE_TYPES, true) || ! DocumentAiService::isConfigured()) {
            return;
        }

        $case = $document->case;
        if ($case && in_array($case->status, self::AI_ELIGIBLE_CASE_STATUSES, true)) {
            DocumentAiService::scanAndSuggest($document, $case);
        }
    }

    /** Only reached once every retry is exhausted - leaves the document quarantined rather than stuck at 'pending' forever. */
    public function failed(): void
    {
        $document = Document::find($this->documentId);
        if ($document && $document->scan_status === 'pending') {
            $document->update(['scan_status' => 'error']);
        }
    }
}
