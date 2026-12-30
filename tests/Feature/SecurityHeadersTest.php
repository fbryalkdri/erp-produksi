<?php

namespace Tests\Feature;

use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    public function test_security_headers_cover_login_redirect_and_error_responses(): void
    {
        foreach (['/login', '/dashboard', '/missing-page'] as $path) {
            $response = $this->get($path);
            $response->assertHeader('X-Content-Type-Options', 'nosniff');
            $response->assertHeader('X-Frame-Options', 'DENY');
            $response->assertHeader('Referrer-Policy', 'no-referrer');
            $response->assertHeader('X-Robots-Tag', 'noindex, nofollow');
            $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $this->assertStringContainsString("script-src 'self'", $response->headers->get('Content-Security-Policy'));
            $this->assertStringContainsString("frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
        }
    }

    public function test_hsts_is_sent_for_secure_requests(): void
    {
        $this->get('https://localhost/login')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }

    public function test_only_cloudflare_can_set_the_client_ip_and_scheme(): void
    {
        $headers = ['HTTP_X_FORWARDED_FOR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https'];
        $this->withServerVariables(['REMOTE_ADDR' => '104.16.0.1'] + $headers)->get('http://localhost/login');
        $this->assertSame('203.0.113.9', request()->ip());
        $this->assertTrue(request()->isSecure());
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'] + $headers)->get('http://localhost/login');
        $this->assertSame('198.51.100.7', request()->ip());
        $this->assertFalse(request()->isSecure());
    }
}
