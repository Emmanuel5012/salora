<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Models\ClinicalAmendment;
use App\Modules\Clinical\Models\ClinicalNote;
use App\Modules\Clinical\Models\ClinicalNoteSignature;
use App\Modules\Clinical\Models\ClinicalNoteVersion;
use App\Modules\Clinical\Services\ClinicalAccess;
use App\Modules\Clinical\Services\ClinicalNoteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ClinicalNoteController extends Controller
{
    private const TYPES = ['soap', 'progress', 'examination', 'history', 'procedure', 'discharge_summary', 'nursing'];

    public function __construct(private readonly ClinicalAccess $access, private readonly ClinicalNoteService $notes, private readonly AuditLogger $audit) {}

    public function store(Request $request, string $encounterId): JsonResponse
    {
        $data = $request->validate(['type' => ['required', Rule::in(self::TYPES)], 'content' => ['required', 'string', 'min:1', 'max:50000']]);
        [$encounter] = $this->access->encounter($request->user(), $encounterId, $this->writePermission($data['type']), true);
        $note = $this->notes->create($encounter, $data['type'], $data['content'], $request->user());

        return response()->json(['data' => $this->present($note)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $note = ClinicalNote::query()->findOrFail($id);
        [$encounter, $mode] = $this->access->encounter($request->user(), $note->encounter_id, 'clinical-notes.view');
        $this->audit->record($mode === 'break_glass' ? 'clinical_note.viewed_break_glass' : 'clinical_note.viewed', [
            'entity_type' => 'clinical_note', 'entity_id' => $note->id, 'facility_id' => $encounter->facility_id, 'changes' => ['access' => $mode]]);

        return response()->json(['data' => $this->present($note, true)]);
    }

    public function addVersion(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['content' => ['required', 'string', 'min:1', 'max:50000'], 'base_version_no' => ['required', 'integer', 'min:1']]);
        $note = $this->writable($request, $id, $this->writePermissionFor($id));
        $this->notes->addDraftVersion($note, $data['content'], (int) $data['base_version_no'], $request->user());

        return response()->json(['data' => $this->present($note)]);
    }

    public function sign(Request $request, string $id): JsonResponse
    {
        $note = $this->writable($request, $id, $this->signPermissionFor($id));
        $this->notes->sign($note, $request->user());

        return response()->json(['data' => $this->present($note)]);
    }

    public function amend(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['content' => ['required', 'string', 'min:1', 'max:50000'], 'reason' => ['required', 'string', 'min:10', 'max:500']]);
        $note = $this->writable($request, $id, $this->signPermissionFor($id));
        $this->notes->amend($note, $data['content'], $data['reason'], $request->user());

        return response()->json(['data' => $this->present($note, true)]);
    }

    private function writable(Request $request, string $id, string $permission): ClinicalNote
    {
        $note = ClinicalNote::query()->findOrFail($id);
        $this->access->encounter($request->user(), $note->encounter_id, $permission, true);

        return $note;
    }

    /** Nursing notes are written/signed with nursing.manage; everything else needs the clinician permissions. */
    private function writePermission(string $type): string
    {
        return $type === 'nursing' ? 'nursing.manage' : 'clinical-notes.write';
    }

    private function writePermissionFor(string $noteId): string
    {
        return $this->writePermission(ClinicalNote::query()->findOrFail($noteId)->type);
    }

    private function signPermissionFor(string $noteId): string
    {
        return ClinicalNote::query()->findOrFail($noteId)->type === 'nursing' ? 'nursing.manage' : 'clinical-notes.sign';
    }

    private function present(ClinicalNote $note, bool $full = false): array
    {
        $latest = $this->notes->latest($note);
        $out = ['id' => $note->id, 'encounter_id' => $note->encounter_id, 'patient_id' => $note->patient_id, 'type' => $note->type,
            'author_user_id' => $note->author_user_id, 'latest_version_no' => $latest->version_no, 'signed' => $this->notes->isSigned($latest),
            'content' => $latest->content];
        if ($full) {
            $signatures = ClinicalNoteSignature::query()->whereIn('version_id', ClinicalNoteVersion::query()->where('note_id', $note->id)->select('id'))->get()->keyBy('version_id');
            $out['versions'] = ClinicalNoteVersion::query()->where('note_id', $note->id)->orderBy('version_no')->get()->map(fn ($v) => [
                'version_no' => $v->version_no, 'kind' => $v->kind, 'author_user_id' => $v->author_user_id, 'content' => $v->content,
                'content_hash' => $v->content_hash, 'created_at' => $v->created_at,
                'signed_by' => $signatures[$v->id]->signed_by ?? null, 'signed_at' => $signatures[$v->id]->signed_at ?? null,
            ]);
            $out['amendments'] = ClinicalAmendment::query()->where('note_id', $note->id)->get(['reason', 'amended_by', 'amends_version_id', 'new_version_id', 'created_at']);
            $out['chain'] = $this->notes->verifyChain($note);
        }

        return $out;
    }
}
