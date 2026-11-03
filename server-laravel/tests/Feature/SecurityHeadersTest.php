<?php

namespace Tests\Feature;

use Tests\TestCase;

/** This app previously sent no security headers at all - SecurityHeaders middleware fixes that globally. */
class SecurityHeadersTest extends TestCase
{
    public function test_an_api_response_carries_the_expected_security_headers(): void
    {
        $response = $this->getJson('/api/health');

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeaderMissing('Strict-Transport-Security');

        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertNotNull($csp);
        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
    }

    public function test_hsts_is_sent_only_over_a_secure_request(): void
    {
        // An https:// URI makes Symfony's Request::create() set the real
        // HTTPS server var itself - independent of trusted-proxy config,
        // unlike an X-Forwarded-Proto header would be.
        $response = $this->get('https://localhost/api/health');

        $response->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }
}
