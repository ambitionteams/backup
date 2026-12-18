<?php

namespace Tests\Feature;

use App\Models\WhmServer;
use App\Services\Provisioning\ServerAutoProvisioner;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhmTokenHttpsFallbackTest extends TestCase
{
    private function createToken(WhmServer $server): string
    {
        $method = new \ReflectionMethod(ServerAutoProvisioner::class, 'createTokenOverHttps');

        return $method->invoke(app(ServerAutoProvisioner::class), $server, 'backupguard_abc');
    }

    private function server(): WhmServer
    {
        return new WhmServer([
            'hostname' => 'whm.example.test', 'whm_url' => 'https://whm.example.test:2087',
            'whm_port' => 2087, 'whm_username' => 'root', 'encrypted_root_password' => 'rootpw',
        ]);
    }

    public function test_token_is_created_over_https_with_root_basic_auth(): void
    {
        Http::fake([
            '*api_token_revoke*' => Http::response(['metadata' => ['result' => 0]]),
            '*api_token_create*' => Http::response(['data' => ['token' => 'TOKEN123'], 'metadata' => ['result' => 1]]),
        ]);

        $this->assertSame('TOKEN123', $this->createToken($this->server()));
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://whm.example.test:2087/json-api/api_token_create')
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('root:rootpw')));
    }

    public function test_clear_error_when_https_api_refuses(): void
    {
        Http::fake(['*' => Http::response(['metadata' => ['result' => 0, 'reason' => 'Access denied']], 403)]);

        $this->expectExceptionMessage('Access denied');
        $this->createToken($this->server());
    }
}
