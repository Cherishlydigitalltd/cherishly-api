<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class CloudflareRealIpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Route::get('/_test/ip', fn (\Illuminate\Http\Request $r) => response()->json(['ip' => $r->ip()]));
    }

    public function test_uses_visitor_ip_when_request_comes_from_cloudflare(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '172.70.1.5'])
            ->withHeaders(['CF-Connecting-IP' => '102.89.40.7'])
            ->getJson('/_test/ip')
            ->assertJson(['ip' => '102.89.40.7']);
    }

    public function test_ignores_header_sent_directly_to_the_server(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '41.58.10.20'])
            ->withHeaders(['CF-Connecting-IP' => '1.2.3.4'])
            ->getJson('/_test/ip')
            ->assertJson(['ip' => '41.58.10.20']);
    }

    public function test_ignores_invalid_header_value(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '172.70.1.5'])
            ->withHeaders(['CF-Connecting-IP' => 'not-an-ip'])
            ->getJson('/_test/ip')
            ->assertJson(['ip' => '172.70.1.5']);
    }
}
