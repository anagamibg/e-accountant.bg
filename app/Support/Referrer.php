<?php

namespace App\Support;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Where the reader came from, when a screen wants to send them back.
 *
 * `url()->previous()` is the `Referer` header, which is the browser's word
 * and nothing else: `Referer: https://evil.example/x` passes through
 * `UrlGenerator::to()` unchanged and becomes a redirect off the site. Checking
 * only `parse_url(..., PHP_URL_HOST)` is not enough either — backslash
 * authority confusion (`https://evil.example\@host/`), non-HTTP schemes,
 * userinfo, alternate ports, and double-slash paths can all bypass it.
 *
 * So the candidate URL is validated strictly against the current request's
 * origin (scheme, host, port, no userinfo, no backslashes or control bytes)
 * and reconstructed as a relative path plus optional query string rather than
 * ever echoing the raw header back.
 */
final class Referrer
{
    public static function within(Request $request, string $fallback): string
    {
        $candidate = $request->headers->get('referer');

        if (! is_string($candidate) || trim($candidate) === '') {
            $candidate = $request->hasSession() ? $request->session()->previousUrl() : null;
        }

        if (! is_string($candidate) || $candidate === '') {
            return $fallback;
        }

        if (str_contains($candidate, '\\') || preg_match('/[\x00-\x1F\x7F]/', $candidate) === 1) {
            return $fallback;
        }

        $parts = parse_url($candidate);

        if (! is_array($parts)) {
            return $fallback;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return $fallback;
        }

        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : null;
        $requestScheme = strtolower($request->getScheme());

        if (! in_array($scheme, ['http', 'https'], true) || $scheme !== $requestScheme) {
            return $fallback;
        }

        $host = isset($parts['host']) ? strtolower($parts['host']) : null;

        if ($host === null || $host === '' || $host !== strtolower($request->getHost())) {
            return $fallback;
        }

        $defaultPort = $scheme === 'https' ? 443 : 80;
        $requestPort = $request->getPort();
        $expectedPort = $requestPort !== null ? (int) $requestPort : $defaultPort;
        $candidatePort = $parts['port'] ?? $defaultPort;

        if ($candidatePort !== $expectedPort) {
            return $fallback;
        }

        $path = $parts['path'] ?? '/';

        if ($path === '') {
            $path = '/';
        }

        // A leading '//' would be interpreted by UrlGenerator::to() and
        // browsers as a protocol-relative external URL.
        if (! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return $fallback;
        }

        $query = isset($parts['query']) && $parts['query'] !== ''
            ? '?'.$parts['query']
            : '';

        return $path.$query;
    }

    public static function back(Request $request, string $fallback): RedirectResponse
    {
        return redirect()->to(self::within($request, $fallback));
    }
}
