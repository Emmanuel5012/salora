<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Operations\Services\ReportService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/**
 * Aggregate reports (operations, clinical, finance) for a period and the caller's facilities, as JSON or CSV. No patient appears in any of them.
 * Operations and clinical need `reports.view`; finance needs `finance.reports`.
 */
class ReportController extends Controller
{
    public function __construct(private readonly TenantContext $tenant, private readonly ReportService $reports, private readonly AuditLogger $audit) {}

    public function operations(Request $request): JsonResponse|Response
    {
        Gate::authorize('reports.view');

        return $this->respond($request, 'operations', fn ($from, $to, $ids) => $this->reports->operations($from, $to, $ids));
    }

    public function clinical(Request $request): JsonResponse|Response
    {
        Gate::authorize('reports.view');

        return $this->respond($request, 'clinical', fn ($from, $to, $ids) => $this->reports->clinical($from, $to, $ids));
    }

    public function finance(Request $request): JsonResponse|Response
    {
        Gate::authorize('finance.reports');

        return $this->respond($request, 'finance', fn ($from, $to, $ids) => $this->reports->finance($from, $to, $ids));
    }

    private function respond(Request $request, string $name, callable $build): JsonResponse|Response
    {
        $f = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'], 'facility_id' => ['nullable', 'string', 'size:26'], 'format' => ['nullable', 'in:json,csv']]);
        $from = Carbon::parse($f['from'] ?? now()->subDays(29));
        $to = Carbon::parse($f['to'] ?? now());
        abort_if($from->diffInDays($to) > 366, 422, 'A report covers at most a year.');
        $ids = $this->tenant->membership()->accessibleFacilityIds();
        if (! empty($f['facility_id'])) {
            abort_unless($this->tenant->membership()->canAccessFacility($f['facility_id']), 404);
            $ids = [$f['facility_id']];
        }
        $data = $build($from, $to, $ids);
        $this->audit->record("report.{$name}_viewed", ['entity_type' => 'report', 'entity_id' => $name, 'changes' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'format' => $f['format'] ?? 'json']]);

        if (($f['format'] ?? 'json') === 'csv') {
            return response($this->csv($data), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"{$name}-report-{$from->toDateString()}-{$to->toDateString()}.csv\""]);
        }

        return response()->json(['data' => $data]);
    }

    /** Flatten the nested report into section,value rows (the path to each figure and the figure). Cells that could be read as a spreadsheet formula are neutralized. */
    private function csv(array $data): string
    {
        $rows = [['section', 'value']];
        $walk = function ($node, string $path) use (&$walk, &$rows) {
            if (is_array($node)) {
                foreach ($node as $k => $v) {
                    $label = is_int($k) ? (is_array($v) && isset($v[array_key_first($v)]) && is_scalar($v[array_key_first($v)]) ? (string) $v[array_key_first($v)] : (string) $k) : (string) $k;
                    $walk($v, $path === '' ? $label : "{$path} > {$label}");
                }

                return;
            }
            $rows[] = [$path, is_bool($node) ? ($node ? 'true' : 'false') : (string) ($node ?? '')];
        };
        $walk($data, '');
        $safe = fn ($c) => preg_match('/^[=+\-@\t\r]/', (string) $c) ? "'".$c : (string) $c;
        $out = '';
        foreach ($rows as $row) {
            $out .= implode(',', array_map(fn ($c) => '"'.str_replace('"', '""', $safe($c)).'"', $row))."\n";
        }

        return $out;
    }
}
