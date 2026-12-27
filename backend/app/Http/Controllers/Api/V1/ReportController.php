<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Operations\Services\ReportService;
use App\Modules\Platform\Models\Organization;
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
        $zone = Organization::query()->find($this->tenant->requireId())?->timezone ?: config('app.timezone');
        $day = fn (?string $date, Carbon $otherwise) => $date ? Carbon::parse(Carbon::parse($date)->toDateString(), $zone) : $otherwise->startOfDay();
        $from = $day($f['from'] ?? null, now($zone)->subDays(29));
        $to = $day($f['to'] ?? null, now($zone));
        abort_if($to->lt($from), 422, 'A report ends on the day it begins, or later.');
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

    /**
     * One line for every figure: which part of the report, what it is about, what was counted, and the number. Money is written in naira, not in kobo.
     * Cells that could be read as a spreadsheet formula are neutralized.
     */
    private function csv(array $data): string
    {
        $rows = [['Section', 'Item', 'Figure', 'Value']];
        $words = fn (string $key) => ucfirst(str_replace('_', ' ', preg_replace('/_minor$/', '', $key)));
        $walk = function (array $node, array $section, string $item) use (&$walk, &$rows, $words) {
            foreach ($node as $key => $value) {
                if (is_array($value) && is_int($key)) {
                    // A line of a list is called what its first column says: "confirmed", "I10", a date.
                    $name = (string) reset($value);
                    $walk(array_slice($value, 1, null, true), $section, $name);
                } elseif (is_array($value)) {
                    $walk($value, [...$section, $words($key)], $item);
                } else {
                    $money = str_ends_with((string) $key, '_minor');
                    $rows[] = [implode(': ', $section) ?: 'Report', $item, $words((string) $key).($money ? ' (NGN)' : ''),
                        is_bool($value) ? ($value ? 'yes' : 'no') : ($money ? number_format($value / 100, 2, '.', '') : (string) ($value ?? ''))];
                }
            }
        };
        $walk($data, [], '');
        $safe = fn ($c) => preg_match('/^[=+\-@\t\r]/', (string) $c) ? "'".$c : (string) $c;
        $out = "\u{FEFF}";      // tells spreadsheet programs that the file is UTF-8
        foreach ($rows as $row) {
            $out .= implode(',', array_map(fn ($c) => '"'.str_replace('"', '""', $safe($c)).'"', $row))."\n";
        }

        return $out;
    }
}
