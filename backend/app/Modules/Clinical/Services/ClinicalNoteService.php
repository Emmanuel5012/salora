<?php

namespace App\Modules\Clinical\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Exceptions\ClinicalException;
use App\Modules\Clinical\Models\ClinicalAmendment;
use App\Modules\Clinical\Models\ClinicalNote;
use App\Modules\Clinical\Models\ClinicalNoteSignature;
use App\Modules\Clinical\Models\ClinicalNoteVersion;
use App\Modules\Clinical\Models\Encounter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Clinical documentation that is never silently overwritten:
 *  - a note is a header; its text lives only in append-only VERSIONS (DB triggers block UPDATE/DELETE);
 *  - editing a draft adds a new version, and the client must say which version it edited (409 on a stale edit);
 *  - signing records an immutable signature over a hash of the content;
 *  - a signed note can only be corrected by an AMENDMENT (new version + reason), and the signed text stays.
 * Each version's hash covers the previous version's hash, so the chain is verifiable.
 */
class ClinicalNoteService
{
    private const ZERO_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

    public function __construct(private readonly AuditLogger $audit, private readonly EncounterService $encounters) {}

    public function create(Encounter $encounter, string $type, string $content, User $author): ClinicalNote
    {
        $this->encounters->assertOpen($encounter);

        return DB::transaction(function () use ($encounter, $type, $content, $author) {
            $note = new ClinicalNote(['encounter_id' => $encounter->id, 'patient_id' => $encounter->patient_id, 'type' => $type, 'author_user_id' => $author->id]);
            $note->save();
            $this->appendVersion($note, 1, $content, 'draft', $author, self::ZERO_HASH);

            return $note;
        });
    }

    public function addDraftVersion(ClinicalNote $note, string $content, int $baseVersionNo, User $author): ClinicalNoteVersion
    {
        $this->encounters->assertOpen(Encounter::query()->findOrFail($note->encounter_id));
        if ($note->author_user_id !== $author->id) {
            throw new ClinicalException('not_author', 'Only the author can revise a draft. Other clinicians add their own note.', 403);
        }

        return DB::transaction(function () use ($note, $content, $baseVersionNo, $author) {
            $latest = $this->latest($note);
            if ($this->isSigned($latest)) {
                throw new ClinicalException('note_signed', 'This note is signed. Use an amendment to change it.', 409);
            }
            if ($latest->version_no !== $baseVersionNo) {
                throw new ClinicalException('stale_version', 'The note changed since you opened it. Reload and reapply your edit.', 409,
                    ['current_version_no' => $latest->version_no]);
            }

            return $this->appendVersion($note, $latest->version_no + 1, $content, 'draft', $author, $latest->content_hash);
        });
    }

    public function sign(ClinicalNote $note, User $signer): ClinicalNoteSignature
    {
        if ($note->author_user_id !== $signer->id) {
            throw new ClinicalException('not_author', 'Only the author can sign their note.', 403);
        }

        return DB::transaction(function () use ($note, $signer) {
            $latest = $this->latest($note);
            if ($this->isSigned($latest)) {
                throw new ClinicalException('already_signed', 'This version is already signed.', 409);
            }
            $signature = $this->signVersion($latest, $signer);
            $this->audit->record('clinical_note.signed', ['entity_type' => 'clinical_note', 'entity_id' => $note->id,
                'facility_id' => Encounter::query()->find($note->encounter_id)?->facility_id,
                'changes' => ['version_no' => $latest->version_no, 'content_hash' => $latest->content_hash]]);

            return $signature;
        });
    }

    /** Correct a SIGNED note. The original signed version is untouched; the correction is a new, signed version with a reason. */
    public function amend(ClinicalNote $note, string $content, string $reason, User $amender): ClinicalNoteVersion
    {
        return DB::transaction(function () use ($note, $content, $reason, $amender) {
            $latest = $this->latest($note);
            if (! $this->isSigned($latest)) {
                throw new ClinicalException('not_signed', 'Only a signed note can be amended. Edit the draft instead.', 409);
            }
            $version = $this->appendVersion($note, $latest->version_no + 1, $content, 'amendment', $amender, $latest->content_hash);
            $this->signVersion($version, $amender);
            ClinicalAmendment::query()->create(['note_id' => $note->id, 'amends_version_id' => $latest->id, 'new_version_id' => $version->id,
                'reason' => $reason, 'amended_by' => $amender->id]);
            $this->audit->record('clinical_note.amended', ['entity_type' => 'clinical_note', 'entity_id' => $note->id, 'justification' => $reason,
                'facility_id' => Encounter::query()->find($note->encounter_id)?->facility_id,
                'changes' => ['amends_version_no' => $latest->version_no, 'new_version_no' => $version->version_no]]);

            return $version;
        });
    }

    public function latest(ClinicalNote $note): ClinicalNoteVersion
    {
        return ClinicalNoteVersion::query()->where('note_id', $note->id)->orderByDesc('version_no')->firstOrFail();
    }

    public function isSigned(ClinicalNoteVersion $version): bool
    {
        return ClinicalNoteSignature::query()->where('version_id', $version->id)->exists();
    }

    /** Recompute the whole hash chain. @return array{valid: bool, broken_at_version: int|null} */
    public function verifyChain(ClinicalNote $note): array
    {
        $prev = self::ZERO_HASH;
        foreach (ClinicalNoteVersion::query()->where('note_id', $note->id)->orderBy('version_no')->get() as $version) {
            if ($version->prev_hash !== $prev || $version->content_hash !== $this->hash($prev, $version->version_no, $version->content)) {
                return ['valid' => false, 'broken_at_version' => $version->version_no];
            }
            $prev = $version->content_hash;
        }

        return ['valid' => true, 'broken_at_version' => null];
    }

    private function appendVersion(ClinicalNote $note, int $no, string $content, string $kind, User $author, string $prevHash): ClinicalNoteVersion
    {
        try {
            return ClinicalNoteVersion::query()->create(['note_id' => $note->id, 'version_no' => $no, 'content' => $content, 'kind' => $kind,
                'author_user_id' => $author->id, 'prev_hash' => $prevHash, 'content_hash' => $this->hash($prevHash, $no, $content)]);
        } catch (UniqueConstraintViolationException) {
            // A concurrent editor took this version number first: refuse rather than overwrite.
            throw new ClinicalException('stale_version', 'The note was changed by someone else at the same time. Reload and retry.', 409);
        }
    }

    private function signVersion(ClinicalNoteVersion $version, User $signer): ClinicalNoteSignature
    {
        $signature = new ClinicalNoteSignature(['version_id' => $version->id, 'signed_by' => $signer->id, 'signed_at' => now(), 'content_hash' => $version->content_hash]);
        $signature->save();

        return $signature;
    }

    private function hash(string $prev, int $versionNo, string $content): string
    {
        return hash('sha256', $prev.'|'.$versionNo.'|'.$content);
    }
}
