<?php

namespace Tests\Feature;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    public function test_unauthenticated_api_request_without_accept_header_returns_401_json(): void
    {
        $response = $this->get('http://localhost/api/v1/students', ['Accept' => '*/*']);

        $response->assertStatus(401);
        $response->assertHeader('Content-Type', 'application/json');
        $response->assertJson(['message' => 'Unauthenticated.']);
    }

    public function test_cors_blocks_untrusted_origin(): void
    {
        $response = $this->options('http://localhost/api/v1/auth/login', [], [
            'Origin' => 'https://evil.example',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'content-type,authorization',
        ]);

        $allowOrigin = $response->headers->get('Access-Control-Allow-Origin');
        $this->assertNotSame('*', $allowOrigin);
        $this->assertNotSame('https://evil.example', $allowOrigin);
    }

    public function test_cors_allows_trusted_gyanam_origins(): void
    {
        foreach (['https://exam.gyanamindia.com', 'https://portal.gyanamindia.com'] as $origin) {
            $response = $this->options('http://localhost/api/v1/auth/login', [], [
                'Origin' => $origin,
                'Access-Control-Request-Method' => 'POST',
                'Access-Control-Request-Headers' => 'content-type,authorization',
            ]);

            $response->assertStatus(204);
            $response->assertHeader('Access-Control-Allow-Origin', $origin);
        }
    }

    public function test_login_rate_limiters_isolate_accounts_behind_shared_nat_ip(): void
    {
        $studentLimiter = RateLimiter::limiter('login-student');
        $portalLimiter = RateLimiter::limiter('login-portal');

        $this->assertNotNull($studentLimiter);
        $this->assertNotNull($portalLimiter);

        $reqA = Request::create('/api/v1/student/login', 'POST', ['identifier' => 'GYANAM100'], [], [], ['REMOTE_ADDR' => '203.0.113.10']);
        $reqB = Request::create('/api/v1/student/login', 'POST', ['identifier' => 'GYANAM101'], [], [], ['REMOTE_ADDR' => '203.0.113.10']);

        $limitsA = $studentLimiter($reqA);
        $limitsB = $studentLimiter($reqB);

        $this->assertIsArray($limitsA);
        $this->assertInstanceOf(Limit::class, $limitsA[0]);
        $this->assertNotSame($limitsA[0]->key, $limitsB[0]->key, 'Different students behind the same centre IP must have separate rate-limit buckets');
        $this->assertSame(10, $limitsA[0]->maxAttempts);
        $this->assertSame(120, $limitsA[1]->maxAttempts);
    }
}
