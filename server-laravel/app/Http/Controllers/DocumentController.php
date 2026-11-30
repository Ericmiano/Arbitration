<?php

namespace App\Http\Controllers;

use App\Jobs\ScanDocumentJob;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Services\AuditService;
use App\Services\CaseAccessService;
use App\Services\CaseTimelineService;
use App\Services\DocumentAccessService;
use App\Support\Ids;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DocumentController extends Controller
{
    // Only formats AAK actually expects for scanned dispute documents.
    private const ALLOWED_MIME_TYPES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    public function store(Request $request): JsonResponse
    {
        if (! $request->hasFile('file')) {
            return response()->json(['error' => 'A file is required'], 400);
        }
        $file = $request->file('file');
        // Captured now, before move() - afterwards the UploadedFile still
        // points at the original tmp path, which by then no longer exists,
        // and a later getMimeType() call throws instead of returning it.
        $mimeType = $file->getMimeType();
        if (! $file->isValid() || ! in_array($mimeType, self::ALLOWED_MIME_TYPES, true)) {
            return response()->json(['error' => 'Unsupported file type'], 400);
        }
        if ($file->getSize() > $this->maxUploadBytes()) {
            return response()->json(['error' => 'File exceeds the '.config('app.max_upload_mb').'MB upload limit'], 413);
        }

        try {
            $data = $request->validate([
                'caseId' => ['required', 'integer', 'min:1'],
                'documentType' => ['required', 'in:contract_copy,evidence,submission_agreement,correspondence,award,id_kyc,other'],
                'visibility' => ['nullable', 'in:staff_arbitrator,shared_all_parties,uploader_only'],
            ]);
        } catch (ValidationException) {
            return response()->json(['error' => 'caseId and documentType are required'], 400);
        }

        $user = Auth::user();
        if (! CaseAccessService::canAccess($data['caseId'], $user)) {
            return response()->json(['error' => 'Case not found'], 404);
        }

        // Only staff/arbitrator may choose to widen visibility beyond the
        // default - enforced here, not trusted from the client for party uploads.
        $isStaffOrArbitrator = $user->role !== 'party';
        $visibility = $isStaffOrArbitrator ? ($data['visibility'] ?? 'staff_arbitrator') : 'uploader_only';

        // Never trust the original filename for the stored path - avoids
        // path traversal and collisions. The original name is kept
        // separately in the documents.file_name DB column for display only.
        // Extension from the detected content type, not the uploader's
        // filename - a file is never stored as .php/.html just because it was named so.
        $storedName = Str::uuid()->toString().'.'.($file->guessExtension() ?: 'bin');
        $destination = config('app.document_storage_path');
        if (! is_dir($destination)) {
            mkdir($destination, 0755, true);
        }
        $file->move($destination, $storedName);
        $absolutePath = $destination.DIRECTORY_SEPARATOR.$storedName;
        $checksum = hash_file('sha256', $absolutePath);

        $document = Document::create([
            'case_id' => $data['caseId'],
            'uploaded_by' => $user->id,
            'document_type' => $data['documentType'],
            'visibility' => $visibility,
            'file_name' => $file->getClientOriginalName(),
            'storage_path' => $storedName,
            'mime_type' => $mimeType,
            'file_size' => filesize($absolutePath),
            'checksum_sha256' => $checksum,
            'scan_status' => 'pending',
        ]);
        // public_id is a DB-generated default (uuid()) - the in-memory model
        // doesn't know it until we re-read the row, and without this the API
        // response below would hand back publicId: null for a document that
        // very much has one, making it unreachable by the caller right after upload.
        $document->refresh();

        AuditService::log($user->id, 'document_uploaded', 'document', $document->id, ['caseId' => $data['caseId'], 'documentType' => $data['documentType']], $request->ip());
        CaseTimelineService::log(
            (int) $data['caseId'], 'document_uploaded', $user->id,
            "Document uploaded: {$document->file_name}",
            referenceType: 'document', referenceId: (int) $document->id,
        );

        // Nothing downloads, previews or AI-classifies this file until the
        // scan comes back clean - see ScanDocumentJob.
        ScanDocumentJob::dispatch($document->id);

        return response()->json([
            'publicId' => $document->public_id,
            'fileName' => $document->file_name,
            'documentType' => $document->document_type,
            'visibility' => $document->visibility,
            'createdAt' => $document->created_at,
        ], 201);
    }

    /**
     * Uploads a new version of an existing document. The live `documents`
     * row stays the current pointer (same public_id, so existing
     * links/shares never break) - its current file info is archived into
     * document_versions first, then overwritten in place with the new file.
     */
    public function storeVersion(Request $request, string $publicId): JsonResponse
    {
        $document = Document::where('public_id', $publicId)->first();
        if (! $document) {
            return response()->json(['error' => 'Document not found'], 404);
        }

        $user = Auth::user();
        // Being able to view a document isn't the same as being authorized
        // to replace it (AAK Arbitration System Audit, A-03).
        if (! DocumentAccessService::canUploadNewVersion($document, $user)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        if (! $request->hasFile('file')) {
            return response()->json(['error' => 'A file is required'], 400);
        }
        $file = $request->file('file');
        $mimeType = $file->getMimeType();
        if (! $file->isValid() || ! in_array($mimeType, self::ALLOWED_MIME_TYPES, true)) {
            return response()->json(['error' => 'Unsupported file type'], 400);
        }
        if ($file->getSize() > $this->maxUploadBytes()) {
            return response()->json(['error' => 'File exceeds the '.config('app.max_upload_mb').'MB upload limit'], 413);
        }

        try {
            $data = $request->validate(['changeReason' => ['nullable', 'string', 'max:500']]);
        } catch (ValidationException) {
            $data = ['changeReason' => null];
        }

        // A fresh, independently-addressable storage key for every version -
        // never reused, never overwritten. The superseded file stays on
        // disk forever at its own existing storage_path (no unlink here
        // anymore): this is the only thing that makes document_versions'
        // stored checksum/path actually mean something later (AAK
        // Arbitration System Audit, A-03).
        $storedName = Str::uuid()->toString().'.'.($file->guessExtension() ?: 'bin');
        $destination = config('app.document_storage_path');
        $file->move($destination, $storedName);
        $absolutePath = $destination.DIRECTORY_SEPARATOR.$storedName;
        $checksum = hash_file('sha256', $absolutePath);
        $newFileSize = filesize($absolutePath);

        DB::transaction(function () use ($document, $data, $storedName, $mimeType, $checksum, $newFileSize) {
            DocumentVersion::create([
                'document_id' => $document->id,
                'version_number' => $document->version,
                'storage_path' => $document->storage_path,
                'checksum_sha256' => $document->checksum_sha256,
                'file_size' => $document->file_size,
                'scan_status' => $document->scan_status,
                'uploaded_by' => $document->uploaded_by,
                'uploaded_at' => $document->created_at,
                'change_reason' => $data['changeReason'] ?? null,
            ]);

            $document->update([
                'storage_path' => $storedName,
                'mime_type' => $mimeType,
                'file_size' => $newFileSize,
                'checksum_sha256' => $checksum,
                'version' => $document->version + 1,
                'scan_status' => 'pending',
            ]);
        });

        AuditService::log($user->id, 'document_version_uploaded', 'document', $document->id, ['version' => $document->version], $request->ip());
        CaseTimelineService::log(
            (int) $document->case_id, 'document_version_uploaded', $user->id,
            "New version (v{$document->version}) uploaded: {$document->file_name}",
            $data['changeReason'] ?? null, referenceType: 'document', referenceId: (int) $document->id,
        );

        ScanDocumentJob::dispatch($document->id);

        return response()->json([
            'publicId' => $document->public_id,
            'fileName' => $document->file_name,
            'version' => $document->version,
        ]);
    }

    /** The full version history for a document - same visibility rule as the document itself (AAK Arbitration System Audit, A-03). */
    public function listVersions(string $publicId): JsonResponse
    {
        $document = Document::where('public_id', $publicId)->first();
        if (! $document) {
            return response()->json(['error' => 'Document not found'], 404);
        }
        if (! DocumentAccessService::canView($document, Auth::user())) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $versions = DocumentVersion::where('document_id', $document->id)
            ->orderByDesc('version_number')
            ->get()
            ->map(fn (DocumentVersion $v) => [
                'version' => $v->version_number,
                'fileSize' => $v->file_size,
                'checksumSha256' => $v->checksum_sha256,
                'scanStatus' => $v->scan_status,
                'uploadedBy' => $v->uploaded_by,
                'uploadedAt' => $v->uploaded_at,
                'changeReason' => $v->change_reason,
                'current' => false,
            ]);

        return response()->json($versions->prepend([
            'version' => $document->version,
            'fileSize' => $document->file_size,
            'checksumSha256' => $document->checksum_sha256,
            'scanStatus' => $document->scan_status,
            'uploadedBy' => $document->uploaded_by,
            'uploadedAt' => $document->created_at,
            'changeReason' => null,
            'current' => true,
        ]));
    }

    /** Downloads one specific archived version's original bytes - not the live document, which show() already serves. */
    public function downloadVersion(Request $request, string $publicId, string $versionNumber)
    {
        $document = Document::where('public_id', $publicId)->first();
        if (! $document) {
            return response()->json(['error' => 'Document not found'], 404);
        }
        $user = Auth::user();
        if (! DocumentAccessService::canView($document, $user)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $version = DocumentVersion::where('document_id', $document->id)->where('version_number', (int) $versionNumber)->first();
        if (! $version) {
            return response()->json(['error' => 'Version not found'], 404);
        }
        if ($version->scan_status !== 'clean') {
            return response()->json(['error' => $this->scanStatusMessage($version->scan_status)], 423);
        }

        $absolutePath = config('app.document_storage_path').DIRECTORY_SEPARATOR.$version->storage_path;
        if (! is_file($absolutePath)) {
            return response()->json(['error' => 'File is no longer available'], 410);
        }

        AuditService::log($user->id, 'document_version_downloaded', 'document', $document->id, ['version' => $version->version_number], $request->ip());

        return response()->download($absolutePath, "v{$version->version_number}-{$document->file_name}");
    }

    /**
     * Staff widening (or narrowing) a document's blanket visibility - the
     * main use case is a party's evidence upload, which always lands as
     * uploader_only (see store()), reaching the tribunal and the other side
     * only once staff makes that call here.
     */
    public function updateVisibility(Request $request, string $publicId): JsonResponse
    {
        $document = Document::where('public_id', $publicId)->first();
        if (! $document) {
            return response()->json(['error' => 'Document not found'], 404);
        }

        try {
            $data = $request->validate([
                'visibility' => ['required', 'in:staff_arbitrator,shared_all_parties,uploader_only'],
            ]);
        } catch (ValidationException) {
            return response()->json(['error' => 'A valid visibility value is required'], 400);
        }

        $previous = $document->visibility;
        if ($data['visibility'] === $previous) {
            return response()->json([
                'publicId' => $document->public_id,
                'visibility' => $document->visibility,
            ]);
        }

        $document->update(['visibility' => $data['visibility']]);

        $user = Auth::user();
        AuditService::log($user->id, 'document_visibility_changed', 'document', $document->id, [
            'from' => $previous,
            'to' => $data['visibility'],
        ], $request->ip());
        CaseTimelineService::log(
            (int) $document->case_id, 'document_visibility_changed', $user->id,
            "Document visibility changed to \"{$this->visibilityLabel($data['visibility'])}\": {$document->file_name}",
            referenceType: 'document', referenceId: (int) $document->id,
        );

        return response()->json([
            'publicId' => $document->public_id,
            'visibility' => $document->visibility,
        ]);
    }

    private function visibilityLabel(string $visibility): string
    {
        return match ($visibility) {
            'shared_all_parties' => 'Shared with all parties',
            'staff_arbitrator' => 'Staff & arbitrator only',
            default => 'Uploader only',
        };
    }

    private function canView(Document $document, $user): bool
    {
        return DocumentAccessService::canView($document, $user);
    }

    /**
     * Documents for one case (?caseId=), or - with no caseId - the full
     * register across every case the current user can access, for the
     * Document register screen. Visibility is enforced in SQL
     * (DocumentAccessService::scopeVisible(), the same rules as canView())
     * rather than by loading a batch and discarding rows in PHP - the
     * previous limit(500)->get()->filter(canView) could let hidden
     * documents consume the whole page before any authorized one was
     * returned, and cost one extra query per row for non-staff callers
     * (AAK Arbitration System Audit, A-17). ?q= matches file name
     * (FULLTEXT, natural language).
     */
    public function index(Request $request): JsonResponse
    {
        $caseIdParam = $request->query('caseId');
        $user = Auth::user();

        $query = Document::query()->with('case:id,case_number');
        DocumentAccessService::scopeVisible($query, $user);

        if ($caseIdParam !== null) {
            $caseId = Ids::parse($caseIdParam);
            if ($caseId === null) {
                return response()->json(['error' => 'Invalid caseId'], 400);
            }
            if (! CaseAccessService::canAccess($caseId, $user)) {
                return response()->json(['error' => 'Case not found'], 404);
            }
            $query->where('case_id', $caseId);
        } else {
            $query->whereIn('case_id', CaseAccessService::accessibleCaseIds($user));
        }

        if ($q = $request->query('q')) {
            $query->whereFullText('file_name', $q);
        }

        $documents = $query->orderByDesc('created_at')
            ->limit(1000)
            ->get();

        return response()->json($documents->map(fn (Document $d) => [
            'publicId' => $d->public_id,
            'fileName' => $d->file_name,
            'documentType' => $d->document_type,
            'visibility' => $d->visibility,
            'uploadedBy' => $d->uploaded_by,
            'scanStatus' => $d->scan_status,
            'version' => $d->version,
            'createdAt' => $d->created_at,
            'caseId' => $d->case->id,
            'caseNumber' => $d->case->case_number,
        ])->values());
    }

    public function show(Request $request, string $publicId)
    {
        $document = Document::where('public_id', $publicId)->first();
        if (! $document) {
            return response()->json(['error' => 'Document not found'], 404);
        }

        $user = Auth::user();
        if (! $this->canView($document, $user)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        // Never served until the scanner clears it - pending, infected and
        // error are all withheld the same way (see ScanDocumentJob / AAK
        // Arbitration System Audit, A-04).
        if ($document->scan_status !== 'clean') {
            return response()->json(['error' => $this->scanStatusMessage($document->scan_status)], 423);
        }

        $absolutePath = config('app.document_storage_path').DIRECTORY_SEPARATOR.$document->storage_path;
        if (! is_file($absolutePath)) {
            return response()->json(['error' => 'File is no longer available'], 410);
        }

        AuditService::log($user->id, 'document_downloaded', 'document', $document->id, null, $request->ip());

        return response()->download($absolutePath, $document->file_name);
    }

    private function scanStatusMessage(string $scanStatus): string
    {
        return match ($scanStatus) {
            'infected' => 'This file failed a security scan and cannot be downloaded.',
            'error' => 'This file could not be scanned and is being held back as a precaution. Contact AAK if this persists.',
            default => 'This file is still being scanned and will be available shortly.',
        };
    }

    /**
     * MAX_UPLOAD_MB was documented (.env.example) but never actually
     * enforced server-side - PHP's own upload_max_filesize/post_max_size
     * happen to reject an oversized request first today, but that's an
     * accident of current php.ini values, not a guarantee (AAK Arbitration
     * System Audit, A-13).
     */
    private function maxUploadBytes(): int
    {
        return (int) config('app.max_upload_mb') * 1024 * 1024;
    }
}
