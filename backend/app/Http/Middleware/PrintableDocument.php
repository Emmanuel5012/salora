<?php

namespace App\Http\Middleware;

use App\Support\PrintRenderer;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `?format=html` on a document route returns the same record as a print-ready page. The controller has already checked access and written its audit entry,
 * so a printed copy is exactly as authorised as the JSON; nothing is cached, and the page can load no script or outside file.
 */
class PrintableDocument
{
    public function handle(Request $request, Closure $next, string $type): Response
    {
        $response = $next($request);
        if ($request->query('format') !== 'html' || ! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }
        $data = $response->getData(true)['data'] ?? null;
        if (! is_array($data)) {
            return $response;
        }

        return response(PrintRenderer::render($type, $data), 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store, private',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src 'none'; frame-ancestors 'none'", 'X-Content-Type-Options' => 'nosniff']);
    }
}
