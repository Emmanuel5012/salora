<?php

namespace App\Support;

/**
 * Turns the JSON of a document (receipt, prescription slip, referral letter, claim form, lab report) into a plain, print-ready HTML page.
 * No scripts and no external files: the page is sent with a locked-down policy, so what is printed is only what the record holds. Everything is escaped.
 * Amounts named *_minor are shown as naira with kobo. The browser's (or the app's web view's) own print function produces paper or a PDF.
 */
class PrintRenderer
{
    public const TITLES = [
        'payment_receipt' => 'Payment receipt', 'refund_receipt' => 'Refund receipt', 'sale_receipt' => 'Sales receipt', 'prescription' => 'Prescription',
        'referral_letter' => 'Referral letter', 'claim_form' => 'Insurance claim form', 'lab_report' => 'Laboratory report',
    ];

    public static function render(string $type, array $data): string
    {
        $title = self::TITLES[$type] ?? 'Document';
        $body = self::section($data, 0);

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.e($title).'</title><style>'
            .'@page{size:A4;margin:16mm}body{font:13px/1.45 Arial,Helvetica,sans-serif;color:#111;margin:0 auto;max-width:780px;padding:16px}h1{font-size:20px;margin:0 0 2px}h2{font-size:15px;margin:18px 0 6px;border-bottom:1px solid #999;padding-bottom:2px}'
            .'h3{font-size:13px;margin:12px 0 4px}dl{display:grid;grid-template-columns:200px 1fr;gap:3px 12px;margin:6px 0}dt{color:#444}dd{margin:0;word-break:break-word}table{border-collapse:collapse;width:100%;margin:6px 0}'
            .'th,td{border:1px solid #bbb;padding:4px 6px;text-align:left;vertical-align:top}th{background:#eee}td.n{text-align:right;white-space:nowrap}footer{margin-top:24px;font-size:11px;color:#555;border-top:1px solid #999;padding-top:6px}'
            .'@media print{body{padding:0}}</style></head><body><h1>'.e($title).'</h1>'.$body
            .'<footer>Printed '.e(now()->utc()->format('Y-m-d H:i')).' UTC from the hospital record. A printed copy is not a substitute for the electronic record.</footer></body></html>';
    }

    private static function section(array $data, int $depth): string
    {
        $scalars = [];
        $blocks = '';
        foreach ($data as $key => $value) {
            if (self::hidden((string) $key)) {
                continue;
            }
            if (is_array($value)) {
                if ($value === []) {
                    continue;
                }
                $label = self::label((string) $key);
                $h = $depth === 0 ? 'h2' : 'h3';
                $blocks .= "<{$h}>".e($label)."</{$h}>".(array_is_list($value) ? self::list($value, $depth) : self::section($value, $depth + 1));
            } elseif ($value !== null && $value !== '') {
                $scalars[(string) $key] = $value;
            }
        }
        $out = '';
        if ($scalars !== []) {
            $out .= '<dl>';
            foreach ($scalars as $k => $v) {
                $out .= '<dt>'.e(self::label($k)).'</dt><dd>'.e(self::value($k, $v)).'</dd>';
            }
            $out .= '</dl>';
        }

        return $out.$blocks;
    }

    private static function list(array $rows, int $depth): string
    {
        if ($rows === []) {
            return '';
        }
        if (! is_array($rows[0] ?? null)) {
            return '<ul>'.implode('', array_map(fn ($v) => '<li>'.e((string) (is_scalar($v) ? $v : json_encode($v))).'</li>', $rows)).'</ul>';
        }
        $cols = [];
        foreach ($rows as $r) {
            foreach ($r as $k => $v) {
                if (! is_array($v) && ! self::hidden((string) $k) && ! in_array($k, $cols, true)) {
                    $cols[] = $k;
                }
            }
        }
        $html = '<table><thead><tr>'.implode('', array_map(fn ($c) => '<th>'.e(self::label((string) $c)).'</th>', $cols)).'</tr></thead><tbody>';
        foreach ($rows as $r) {
            $html .= '<tr>';
            foreach ($cols as $c) {
                $v = $r[$c] ?? null;
                $numeric = str_ends_with((string) $c, '_minor') || is_int($v) || is_float($v);
                $html .= '<td'.($numeric ? ' class="n"' : '').'>'.e($v === null ? '' : self::value((string) $c, $v)).'</td>';
            }
            $html .= '</tr>';
            foreach ($r as $k => $v) {   // nested lists (a prescription's items inside a row, a panel's results) follow the row
                if (is_array($v) && $v !== [] && ! self::hidden((string) $k)) {
                    $html .= '<tr><td colspan="'.max(1, count($cols)).'"><strong>'.e(self::label((string) $k)).'</strong>'.(array_is_list($v) ? self::list($v, $depth + 1) : self::section($v, $depth + 1)).'</td></tr>';
                }
            }
        }

        return $html.'</tbody></table>';
    }

    private static function hidden(string $key): bool
    {
        return $key === 'id' || str_ends_with($key, '_id') || str_ends_with($key, '_ids') || in_array($key, ['organization_id', 'password', 'token'], true);
    }

    private static function label(string $key): string
    {
        $key = preg_replace('/_minor$/', '', $key);

        return ucfirst(trim(str_replace('_', ' ', $key)));
    }

    private static function value(string $key, mixed $v): string
    {
        if (is_bool($v)) {
            return $v ? 'Yes' : 'No';
        }
        if (str_ends_with($key, '_minor') && is_numeric($v)) {
            return '₦'.number_format(((int) $v) / 100, 2);
        }
        if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $v)) {
            try {
                return \Illuminate\Support\Carbon::parse($v)->utc()->format('Y-m-d H:i').' UTC';
            } catch (\Throwable) {
            }
        }

        return is_scalar($v) ? (string) $v : (string) json_encode($v);
    }
}
