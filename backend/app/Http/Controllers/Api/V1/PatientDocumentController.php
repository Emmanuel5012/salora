<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Models\PatientDocument;
use App\Modules\Patients\Services\PatientAccess;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PatientDocumentController extends Controller
{
    private const MIME_TO_EXT = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    public function __construct(private readonly TenantContext $tenant, private readonly PatientAccess $access, private readonly AuditLogger $audit) {}

    public function index(Request $request, string $id): JsonResponse
    {
        $patient = $this->patient($request, $id, false);

        return response()->json(['data' => $patient->documents()->latest()->get()]);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $patient = $this->patient($request, $id, true);
        $request->validate([
            'file' => ['required', 'file', 'max:10240', 'mimetypes:application/pdf,image/jpeg,image/png'],
            'category' => ['sometimes', Rule::in(['referral', 'lab_report', 'imaging', 'consent_form', 'id', 'other'])],
        ]);
        $file = $request->file('file');
        // Extension comes from the SNIFFED mime type, never from the client-supplied file name.
        $ext = self::MIME_TO_EXT[$file->getMimeType()] ?? abort(422, 'Unsupported file type.');
        $path = Storage::disk('local')->putFileAs("patients/{$patient->organization_id}/{$patient->id}", $file, (string) \Illuminate\Support\Str::ulid().'.'.$ext);

        $doc = $patient->documents()->create([
            'category' => $request->input('category', 'other'), 'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 200),
            'mime' => $file->getMimeType(), 'size_bytes' => $file->getSize(), 'sha256' => hash_file('sha256', $file->getRealPath()),
            'storage_path' => $path, 'uploaded_by' => $request->user()->id,
        ]);

        return response()->json(['data' => $doc], 201);
    }

    public function download(Request $request, string $id, string $documentId): StreamedResponse
    {
        $patient = $this->patient($request, $id, false);
        $doc = PatientDocument::query()->where('patient_id', $patient->id)->findOrFail($documentId);
        $this->audit->record('patient.document.downloaded', ['entity_type' => 'patient_document', 'entity_id' => $doc->id,
            'facility_id' => $patient->registered_facility_id]);

        return Storage::disk('local')->download($doc->storage_path, preg_replace('/[^A-Za-z0-9._ -]/', '_', $doc->original_name), [
            'Content-Type' => $doc->mime, 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function patient(Request $request, string $id, bool $write): Patient
    {
        Gate::authorize($write ? 'patient-history.manage' : 'patient-history.view');
        $patient = Patient::query()->findOrFail($id);
        $mode = $this->access->clinicalAccess($request->user(), $this->tenant->membership(), $patient);
        abort_if($mode === null, 404);
        abort_if($write && $mode !== 'normal', 403, 'Emergency access is read-only.');

        return $patient;
    }
}
