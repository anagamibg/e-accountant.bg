<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted proxies
    |--------------------------------------------------------------------------
    |
    | The site sits behind Cloudflare, so every request reaches the origin from
    | a Cloudflare address. Without trusting those addresses Laravel would see
    | Cloudflare as the client, which would:
    |
    |   - throttle every visitor under one shared rate-limit key, so five bad
    |     sign-in attempts from anyone would lock out everybody;
    |   - record Cloudflare's address in the audit trail instead of the user's;
    |   - drop HTTPS detection (and the HSTS header) if an internal reverse
    |     proxy in front of LSPHP terminates TLS and passes X-Forwarded-Proto.
    |
    | Cloudflare SSL/TLS MUST remain on "Full (strict)" with a valid Let's
    | Encrypt certificate on the origin so traffic between Cloudflare and the
    | VPS is always encrypted end-to-end.
    |
    | The origin is reachable directly, so the list is Cloudflare's published
    | ranges rather than a blanket "*", which anyone could spoof. Additionally,
    | App\Http\Middleware\NormalizeCloudflareClientIp replaces X-Forwarded-For
    | with Cloudflare's single-hop CF-Connecting-IP (or trims multi-hop XFF to
    | its rightmost entry) when REMOTE_ADDR matches these ranges, so callers
    | originating from Cloudflare egress CIDRs (e.g. Workers under 2a06:98c0::/29)
    | cannot promote a spoofed leftmost X-Forwarded-For address.
    |
    | Refresh from https://www.cloudflare.com/ips/ if Cloudflare changes them.
    |
    */

    'cloudflare' => [
        // IPv4
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',

        // IPv6
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ],

];
