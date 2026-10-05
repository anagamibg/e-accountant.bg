<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the real visitor IP from Cloudflare's edge before TrustProxies runs.
 *
 * Trusting multi-hop X-Forwarded-For across Cloudflare's full CIDR list lets a
 * caller originating from Cloudflare's own egress ranges (such as Workers under
 * 2a06:98c0::/29) have their real egress IP stripped as a trusted proxy,
 * promoting an attacker-supplied leftmost X-Forwarded-For entry to $request->ip().
 *
 * When REMOTE_ADDR belongs to Cloudflare's published ranges:
 *   1. If CF-Connecting-IP is present as a single valid IP, replace
 *      X-Forwarded-For with it (Cloudflare overwrites CF-Connecting-IP at the edge).
 *   2. If CF-Connecting-IP is present but malformed or multi-valued, clear
 *      X-Forwarded-For so TrustProxies fails closed to REMOTE_ADDR.
 *   3. If CF-Connecting-IP is absent, trim X-Forwarded-For to its single
 *      rightmost entry (the hop Cloudflare appended), discarding any
 *      visitor-supplied leftmost hops.
 *
 * Direct-to-origin requests whose REMOTE_ADDR is outside Cloudflare's ranges
 * are left untouched, so untrusted callers can never spoof CF-Connecting-IP.
 */
class NormalizeCloudflareClientIp
{
    /** @var array<int, string>|null */
    private static ?array $cloudflareCidrs = null;

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $remoteAddr = $request->server->get('REMOTE_ADDR');

        if (! is_string($remoteAddr) || $remoteAddr === '' || ! IpUtils::checkIp($remoteAddr, $this->cloudflareCidrs())) {
            return $next($request);
        }

        if ($request->headers->has('CF-Connecting-IP')) {
            $cfValues = $request->headers->all('CF-Connecting-IP');
            $single = count($cfValues) === 1 && is_string($cfValues[0]) ? trim($cfValues[0]) : '';

            if ($single !== '' && filter_var($single, FILTER_VALIDATE_IP) !== false) {
                $this->setForwardedFor($request, $single);
            } else {
                $this->clearForwardedFor($request);
            }

            return $next($request);
        }

        if ($request->headers->has('X-Forwarded-For')) {
            $rightmost = $this->rightmostForwardedIp($request->headers->all('X-Forwarded-For'));

            if ($rightmost !== null) {
                $this->setForwardedFor($request, $rightmost);
            } else {
                $this->clearForwardedFor($request);
            }
        }

        return $next($request);
    }

    /**
     * @param  array<int, string|null>  $headerValues
     */
    private function rightmostForwardedIp(array $headerValues): ?string
    {
        $parts = [];

        foreach ($headerValues as $value) {
            if (! is_string($value)) {
                continue;
            }

            foreach (explode(',', $value) as $candidate) {
                $trimmed = trim($candidate);

                if ($trimmed !== '') {
                    $parts[] = $trimmed;
                }
            }
        }

        $last = end($parts);

        if (! is_string($last) || filter_var($last, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        return $last;
    }

    private function setForwardedFor(Request $request, string $ip): void
    {
        $request->headers->set('X-Forwarded-For', $ip);
        $request->server->set('HTTP_X_FORWARDED_FOR', $ip);
    }

    private function clearForwardedFor(Request $request): void
    {
        $request->headers->remove('X-Forwarded-For');
        $request->server->remove('HTTP_X_FORWARDED_FOR');
    }

    /**
     * @return array<int, string>
     */
    private function cloudflareCidrs(): array
    {
        if (self::$cloudflareCidrs === null) {
            /** @var array{cloudflare: array<int, string>} $proxies */
            $proxies = require base_path('config/proxies.php');
            self::$cloudflareCidrs = $proxies['cloudflare'];
        }

        return self::$cloudflareCidrs;
    }
}
