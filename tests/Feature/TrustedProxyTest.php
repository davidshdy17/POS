<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrustedProxyTest extends TestCase
{
    use RefreshDatabase;

    private function forwardedHeaders(string $remoteAddress = '127.0.0.1'): array
    {
        return [
            'REMOTE_ADDR' => $remoteAddress,
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'roundup-tactful-refill.ngrok-free.dev',
            'HTTP_X_FORWARDED_PORT' => '443',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.50',
        ];
    }

    public function test_login_assets_and_form_use_https_behind_local_ngrok(): void
    {
        $this->withServerVariables($this->forwardedHeaders())
            ->get('http://localhost:8000/login')
            ->assertOk()
            ->assertSee('href="https://roundup-tactful-refill.ngrok-free.dev/css/pos.css"', false)
            ->assertSee('action="https://roundup-tactful-refill.ngrok-free.dev/setup"', false)
            ->assertDontSee('http://roundup-tactful-refill.ngrok-free.dev', false);
    }

    public function test_authenticated_scripts_and_forms_use_https_behind_ngrok(): void
    {
        $this->actingAs(User::factory()->create())
            ->withServerVariables($this->forwardedHeaders())
            ->get('http://localhost:8000/kasir')
            ->assertOk()
            ->assertSee('src="https://roundup-tactful-refill.ngrok-free.dev/js/app.js?v=', false)
            ->assertSee('src="https://roundup-tactful-refill.ngrok-free.dev/js/register.js?v=', false)
            ->assertSee('action="https://roundup-tactful-refill.ngrok-free.dev/transaksi"', false)
            ->assertDontSee('http://roundup-tactful-refill.ngrok-free.dev', false);
    }

    public function test_direct_localhost_access_still_uses_http(): void
    {
        $this->get('http://localhost:8000/login')
            ->assertOk()
            ->assertSee('href="http://localhost:8000/css/pos.css"', false)
            ->assertSee('action="http://localhost:8000/setup"', false);
    }

    public function test_forwarded_headers_from_nonlocal_clients_are_ignored(): void
    {
        $this->withServerVariables($this->forwardedHeaders('192.0.2.40'))
            ->get('http://localhost:8000/login')
            ->assertOk()
            ->assertSee('href="http://localhost:8000/css/pos.css"', false)
            ->assertDontSee('https://roundup-tactful-refill.ngrok-free.dev', false);
    }

    public function test_ipv6_local_proxy_generates_https_assets(): void
    {
        $this->withServerVariables($this->forwardedHeaders('::1'))
            ->get('http://localhost:8000/login')
            ->assertOk()
            ->assertSee('href="https://roundup-tactful-refill.ngrok-free.dev/css/pos.css"', false);
    }
}
