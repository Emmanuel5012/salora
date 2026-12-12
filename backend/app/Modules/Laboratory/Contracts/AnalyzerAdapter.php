<?php

namespace App\Modules\Laboratory\Contracts;

/**
 * Boundary for laboratory analyzer integrations (HL7 v2 / ASTM / vendor APIs).
 *
 * STATUS: contract only. No analyzer is connected and nothing in the application calls this yet; results are
 * entered manually through the API. An adapter must deliver results into LabWorkflow::enterResults() as
 * UNVERIFIED data so the normal verification rules still apply, and must never auto-verify.
 */
interface AnalyzerAdapter
{
    /** Stable identifier of the instrument/vendor integration, e.g. "sysmex-xn-hl7". */
    public function name(): string;

    /**
     * Parse an instrument message into results keyed by accession number.
     *
     * @return array<int, array{accession_number: string, parameter_code: string, value: string, unit: ?string, measured_at: ?string}>
     */
    public function parse(string $rawMessage): array;
}
