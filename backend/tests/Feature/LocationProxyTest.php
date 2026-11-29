<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LocationProxyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_it_proxies_and_caches_province_lookups(): void
    {
        Http::fake([
            'www.tinhthanhpho.com/api/v1/new-provinces*' => Http::response([
                'success' => true,
                'data' => [['code' => '48', 'name' => 'Đà Nẵng']],
            ]),
        ]);

        $this->getJson('/api/v1/locations/provinces')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Đà Nẵng');
        $this->getJson('/api/v1/locations/provinces')
            ->assertOk()
            ->assertJsonPath('data.0.code', '48');

        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://www.tinhthanhpho.com/api/v1/new-provinces?limit=100');
        Http::assertSentCount(1);
    }

    public function test_it_serves_stale_location_data_while_refreshing_it(): void
    {
        Http::fakeSequence()
            ->push(['success' => true, 'data' => [['code' => '48', 'name' => 'Đà Nẵng']]])
            ->push(['success' => true, 'data' => [['code' => '48', 'name' => 'Đà Nẵng mới']]]);

        $this->getJson('/api/v1/locations/provinces')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Đà Nẵng');

        $this->travel(2)->days();
        $this->withoutDefer();

        $this->getJson('/api/v1/locations/provinces')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Đà Nẵng');

        $this->getJson('/api/v1/locations/provinces')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Đà Nẵng mới');

        Http::assertSentCount(2);
    }

    public function test_failed_location_refresh_preserves_the_last_good_stale_value(): void
    {
        Http::fakeSequence()
            ->push(['success' => true, 'data' => [['code' => '48', 'name' => 'Đà Nẵng']]])
            ->push(['success' => false], 503);

        $this->getJson('/api/v1/locations/provinces')->assertOk();
        $this->travel(2)->days();
        $this->withoutDefer();

        $this->getJson('/api/v1/locations/provinces')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Đà Nẵng');

        $this->assertSame(
            ['success' => true, 'data' => [['code' => '48', 'name' => 'Đà Nẵng']]],
            Cache::get('tinhthanhpho.provinces'),
        );

        $this->travel(6)->days();

        $this->getJson('/api/v1/locations/provinces')
            ->assertStatus(503)
            ->assertJsonPath('data', []);
    }

    public function test_legacy_cached_location_data_is_served_when_upstream_fails(): void
    {
        Cache::put('tinhthanhpho.provinces', [
            'success' => true,
            'data' => [['code' => '48', 'name' => 'Đà Nẵng']],
        ], now()->addDay());

        Http::fake([
            'www.tinhthanhpho.com/api/v1/new-provinces*' => Http::response(['success' => false], 503),
        ]);

        $this->getJson('/api/v1/locations/provinces')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Đà Nẵng');
    }

    public function test_it_proxies_ward_lookups_and_rejects_invalid_province_codes(): void
    {
        Http::fake([
            'www.tinhthanhpho.com/api/v1/new-provinces/48/wards*' => Http::response([
                'success' => true,
                'data' => [['code' => '20194', 'name' => 'Phường Hải Châu']],
            ]),
        ]);

        $this->getJson('/api/v1/locations/provinces/48/wards')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Phường Hải Châu');
        $this->getJson('/api/v1/locations/provinces/not-a-code/wards')->assertNotFound();

        Http::assertSent(fn (ClientRequest $request): bool => str_contains($request->url(), '/new-provinces/48/wards?limit=1000'));
        Http::assertSentCount(1);
    }

    public function test_it_returns_a_safe_error_when_the_location_service_fails(): void
    {
        Http::fake([
            'www.tinhthanhpho.com/*' => Http::response(['success' => false], 503),
        ]);

        $this->getJson('/api/v1/locations/provinces')
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data', []);
    }
}
