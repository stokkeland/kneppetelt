<?php

declare(strict_types=1);

namespace Kneppetelt\Core;

/**
 * Security headers added to every response PHP sends.
 * See docs/plan/02-architecture.md ("Web-root protection").
 */
final class SecurityHeaders
{
    /**
     * Strict CSP: only our own scripts and styles, no inline code, no framing.
     * Pages must never use inline <script> or style="" attributes.
     */
    public const CONTENT_SECURITY_POLICY = "default-src 'self'; script-src 'self'; style-src 'self'; "
        . "img-src 'self' data:; font-src 'self'; connect-src 'self'; object-src 'none'; "
        . "base-uri 'none'; frame-ancestors 'none'; form-action 'self'";

    public static function apply(Response $response, bool $https): Response
    {
        $defaults = [
            'Content-Security-Policy' => self::CONTENT_SECURITY_POLICY,
            'X-Content-Type-Options' => 'nosniff',
            // Tokens are in URL paths: never leak them to other sites.
            'Referrer-Policy' => 'no-referrer',
            'X-Frame-Options' => 'DENY',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
        ];
        if ($https) {
            $defaults['Strict-Transport-Security'] = 'max-age=63072000; includeSubDomains';
        }

        foreach ($defaults as $name => $value) {
            if (!$response->hasHeader($name)) {
                $response->setHeader($name, $value);
            }
        }

        return $response;
    }
}
