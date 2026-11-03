<?php

namespace App\Http\Controllers;

use App\Models\ArbitrationCase;
use App\Models\CaseParty;
use App\Models\Document;
use App\Models\Filing;
use App\Services\AuditService;
use App\Services\CaseAccessService;
use App\Services\CaseTimelineService;
use App\Services\DocumentAccessService;
use App\Services\ExhibitNumberingService;
use App\Support\Ids;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A formal procedural submission (e.g. "Respondent's Statement of
 * Defence"), grouping a main document with its exhibits - distinct from
 * plain /documents uploads, which keep working unchanged for anything
 * that isn't a formal filing (ID/KYC, correspondence). Every document
 * referenced here must already exist via a normal document upload; this
 * is a grouping/labelling layer on top, not a separate upload path.
 */
class FilingController extends Controller
{
    public function index(string $caseId): JsonResponse
    {
        $id = Ids::parse($caseId);
        if ($id === null) {
            return response()->json(['error' => 'Invalid case id'], 400);
        }
        if (! CaseAccessService::canAccess($id, Auth::user())) {
            return response()->json(['error' => 'Case not found'], 404);
        }

        $user = Auth::user();
        $filings = Filing::where('case_id', $id)
            ->with(['party:id,full_name', 'documents:id,public_id,file_name,document_type,case_id,uploaded_by,visibility'])
            ->orderByDesc('submitted_at')
            ->get();

        // A filing's exhibit list is not a second path around document
        // visibility - a document attached to a filing (possibly before
        // this check existed) stays hidden from a viewer who couldn't see
        // it directly (AAK Arbitration System Audit, A-08).
        $filings->each(function (Filing $filing) use ($user) {
            $visible = $filing->documents
                ->filter(fn (Document $d) => DocumentAccessService::canView($d, $user))
                ->values();
            $visible->makeHidden(['case_id', 'uploaded_by', 'visibility']);
            $filing->setRelation('documents', $visible);
        });

        return response()->json($filings);
    }

    public function store(Request $request, string $caseId): JsonResponse
    {
        $id = Ids::parse($caseId);
        if ($id === null) {
            return response()->json(['error' => 'Invalid case id'], 400);
        }

        $case = ArbitrationCase::find($id);
        $user = Auth::user();
        if (! $case || ! CaseAccessService::canAccess($id, $user)) {
            return response()->json(['error' => 'Case not found'], 404);
        }

        // Only a party or staff files - an arbitrator submitting "a filing"
        // doesn't correspond to any real procedural role here.
        if (! $user->isStaff() && $user->role !== 'party') {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        try {
            $data = $request->validate([
                'partyId' => ['nullable', 'integer', 'min:1'],
                'filingType' => ['required', 'string', 'max:100'],
                'title' => ['required', 'string', 'max:255'],
                'description' => ['nullable', 'string'],
                'documentPublicIds' => ['nullable', 'array'],
                'documentPublicIds.*' => ['uuid'],
            ]);
        } catch (ValidationException $e) {
            return response()->json(['error' => $e->errors()], 400);
        }

        // Party identity is resolved from the session, never trusted from
        // the request - otherwise Party A could submit a filing that
        // displays as having come from Party B (AAK Arbitration System
        // Audit, A-08). Staff may file on behalf of any party actually on
        // this case; submitted_by_user_id (always Auth::id(), below) keeps
        // the real acting user distinct from who the filing is attributed to.
        if ($user->role === 'party') {
            $party = $user->party;
            if (! $party) {
                return response()->json(['error' => 'Forbidden'], 403);
            }
            $partyId = $party->id;
        } else {
            $partyId = $data['partyId'] ?? null;
            if ($partyId !== null && ! CaseParty::where('case_id', $id)->where('party_id', $partyId)->exists()) {
                return response()->json(['error' => 'partyId is not a party on this case'], 400);
            }
        }

        $documents = Document::whereIn('public_id', $data['documentPublicIds'] ?? [])->where('case_id', $id)->get();
        if (count($data['documentPublicIds'] ?? []) !== $documents->count()) {
            return response()->json(['error' => 'One or more documentPublicIds do not belong to this case'], 400);
        }
        if ($documents->contains(fn (Document $d) => ! DocumentAccessService::canView($d, $user))) {
            return response()->json(['error' => 'One or more documents are not visible to you'], 403);
        }

        $partyRole = $partyId !== null
            ? CaseParty::where('case_id', $id)->where('party_id', $partyId)->value('role')
            : null;

        $filing = DB::transaction(function () use ($data, $id, $partyId, $documents, $partyRole) {
            $filing = Filing::create([
                'case_id' => $id,
                'party_id' => $partyId,
                'submitted_by_user_id' => Auth::id(),
                'filing_type' => $data['filingType'],
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
            ]);

            // The first document is the filing's own submission (e.g. the
            // Statement of Defence itself); everything after it is an
            // exhibit and gets the next number on this side of the case.
            foreach ($documents->values() as $i => $document) {
                $role = $i === 0 ? 'main' : 'exhibit';
                $filing->documents()->attach($document->id, [
                    'sort_order' => $i,
                    'document_role' => $role,
                    'exhibit_number' => ExhibitNumberingService::assign($id, $partyRole, $role),
                ]);
            }

            return $filing;
        });

        AuditService::log(Auth::id(), 'filing_submitted', 'filing', $filing->id, ['caseId' => $id, 'filingType' => $data['filingType']], $request->ip());
        CaseTimelineService::log($id, 'filing_submitted', Auth::id(), "Filing submitted: {$data['title']}", referenceType: 'filing', referenceId: (int) $filing->id);

        return response()->json($filing->load('documents:id,public_id,file_name,document_type'), 201);
    }

    /** Attaches an already-uploaded document (e.g. a late exhibit) to an existing filing. */
    public function attachDocument(Request $request, string $filingId): JsonResponse
    {
        $id = Ids::parse($filingId);
        if ($id === null) {
            return response()->json(['error' => 'Invalid filing id'], 400);
        }

        $filing = Filing::find($id);
        $user = Auth::user();
        if (! $filing || ! CaseAccessService::canAccess((int) $filing->case_id, $user)) {
            return response()->json(['error' => 'Filing not found'], 404);
        }

        try {
            $data = $request->validate([
                'documentPublicId' => ['required', 'uuid'],
                'documentRole' => ['nullable', 'string', 'max:50'],
            ]);
        } catch (ValidationException) {
            return response()->json(['error' => 'documentPublicId is required'], 400);
        }

        $document = Document::where('public_id', $data['documentPublicId'])->where('case_id', $filing->case_id)->first();
        if (! $document) {
            return response()->json(['error' => 'Document not found for this case'], 404);
        }
        // Same reasoning as store() - a document you can't otherwise view
        // can't be smuggled into visibility via a filing's exhibit list
        // (AAK Arbitration System Audit, A-08).
        if (! DocumentAccessService::canView($document, $user)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $nextOrder = $filing->documents()->count();
        $role = $data['documentRole'] ?? null;
        $partyRole = $filing->party_id !== null
            ? CaseParty::where('case_id', $filing->case_id)->where('party_id', $filing->party_id)->value('role')
            : null;

        $filing->documents()->syncWithoutDetaching([
            $document->id => [
                'document_role' => $role,
                'sort_order' => $nextOrder,
                'exhibit_number' => ExhibitNumberingService::assign((int) $filing->case_id, $partyRole, $role ?? ''),
            ],
        ]);

        AuditService::log(Auth::id(), 'filing_document_attached', 'filing', $filing->id, ['documentPublicId' => $data['documentPublicId']], $request->ip());

        return response()->json($filing->load('documents:id,public_id,file_name,document_type'));
    }

    public function decide(Request $request, string $filingId): JsonResponse
    {
        $id = Ids::parse($filingId);
        try {
            $data = $request->validate([
                'status' => ['required', 'in:accepted,rejected'],
                'rejectionReason' => ['required_if:status,rejected', 'nullable', 'string', 'max:500'],
            ]);
        } catch (ValidationException) {
            $data = null;
        }
        if ($id === null || $data === null) {
            return response()->json(['error' => 'A valid status is required'], 400);
        }

        $filing = Filing::find($id);
        if (! $filing || $filing->status !== 'submitted') {
            return response()->json(['error' => 'No pending filing found'], 404);
        }

        $now = now();
        $filing->update($data['status'] === 'accepted'
            ? ['status' => 'accepted', 'accepted_at' => $now, 'accepted_by' => Auth::id()]
            : ['status' => 'rejected', 'rejected_at' => $now, 'rejection_reason' => $data['rejectionReason']]);

        AuditService::log(Auth::id(), 'filing_'.$data['status'], 'filing', $id, null, $request->ip());
        CaseTimelineService::log((int) $filing->case_id, 'filing_'.$data['status'], Auth::id(), "Filing {$data['status']}: {$filing->title}", referenceType: 'filing', referenceId: $id);

        return response()->json($filing);
    }
}
