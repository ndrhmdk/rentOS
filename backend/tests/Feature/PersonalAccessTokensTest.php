<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Support\EnforcingCsrfMiddleware;
use Tests\Support\PublicListingFixture;
use Tests\TestCase;

class PersonalAccessTokensTest extends TestCase
{
    use RefreshDatabase;

    private const string PATH = '/api/v1/personal-access-tokens';

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('rentos_test', config('database.connections.pgsql.database'));
    }

    public function test_sanctum_expiration_minutes_is_configured(): void
    {
        $this->assertSame(10080, (int) config('sanctum.expiration'));
    }

    public function test_browser_can_create_list_and_revoke_a_scoped_token(): void
    {
        $user = User::factory()->create();
        $payload = [
            'name' => ' Postman ',
            'abilities' => ['account:read', 'favourites:read', 'rental-requests:read'],
            'expires_at' => now()->addDays(7)->toDateString(),
        ];

        $response = $this->actingAs($user, 'web')->postJson(self::PATH, $payload)->assertCreated();
        $plainTextToken = $response->json('plain_text_token');
        $this->assertIsString($plainTextToken);
        $this->assertSame('Postman', $response->json('data.name'));
        $this->assertSame(['account:read', 'favourites:read', 'rental-requests:read'], $response->json('data.abilities'));
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));

        $token = PersonalAccessToken::query()->firstOrFail();
        $secret = explode('|', $plainTextToken, 2)[1];
        $this->assertSame(hash('sha256', $secret), $token->token);
        $this->assertNotSame($plainTextToken, $token->token);
        $this->assertSame('Postman', $token->name);
        $this->assertSame(now()->addDays(7)->toDateString(), $token->expires_at->toDateString());

        Auth::forgetGuards();
        $this->actingAs($user, 'web')->getJson(self::PATH)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(1, 'data')->assertJsonMissing(['plain_text_token' => $plainTextToken]);
        $this->deleteJson(self::PATH.'/'.$token->getKey())->assertNoContent();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->getKey()]);

        Auth::forgetGuards();
        $this->withToken($plainTextToken)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_creation_rejects_invalid_abilities_and_expiry_and_allows_no_expiry(): void
    {
        $user = User::factory()->create();
        $payload = [
            'name' => 'Postman',
            'abilities' => ['account:read'],
            'expires_at' => now()->addDays(7)->toDateString(),
        ];

        $this->actingAs($user, 'web')->postJson(self::PATH, $payload)->assertCreated();
        $this->postJson(self::PATH, [...$payload, 'abilities' => ['admin:*']])->assertUnprocessable()->assertJsonValidationErrors('abilities.0');
        $this->postJson(self::PATH, [...$payload, 'abilities' => ['favourites:write']])->assertUnprocessable()->assertJsonValidationErrors('abilities.0');
        $this->postJson(self::PATH, [...$payload, 'expires_at' => now()->subDay()->toDateString()])->assertUnprocessable()->assertJsonValidationErrors('expires_at');
        $this->postJson(self::PATH, [...$payload, 'expires_at' => null])->assertCreated();
        $this->assertDatabaseCount('personal_access_tokens', 2);
        $this->assertDatabaseHas('personal_access_tokens', ['name' => 'Postman', 'expires_at' => null]);
    }

    public function test_personal_access_tokens_cannot_manage_tokens_and_cannot_revoke_another_users_token(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $token = $user->createToken('cli', ['account:read'], now()->addDay())->plainTextToken;
        $otherToken = $other->createToken('other', ['account:read'], now()->addDay());

        $this->withToken($token)->getJson(self::PATH)->assertForbidden();
        $this->withToken($token)->postJson(self::PATH, [])->assertForbidden();
        $this->withToken($token)->deleteJson(self::PATH.'/'.$otherToken->accessToken->getKey())->assertForbidden();

        Auth::forgetGuards();
        $this->actingAs($user, 'web')->deleteJson(self::PATH.'/'.$otherToken->accessToken->getKey())->assertNotFound();
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $otherToken->accessToken->getKey()]);
    }

    public function test_token_management_requires_csrf_for_browser_mutations(): void
    {
        $this->withCredentials();
        config([
            'sanctum.stateful' => ['localhost:3000'],
            'sanctum.middleware.validate_csrf_token' => EnforcingCsrfMiddleware::class,
        ]);
        $router = app(Router::class);
        $router->middlewareGroup('web', array_map(
            fn ($middleware): string => $middleware === PreventRequestForgery::class ? EnforcingCsrfMiddleware::class : $middleware,
            $router->getMiddlewareGroups()['web'],
        ));

        $user = User::factory()->create();
        $this->actingAs($user, 'web');
        $origin = ['Origin' => 'http://localhost:3000', 'Referer' => 'http://localhost:3000/api-tokens/new'];
        $this->withHeaders($origin)->postJson(self::PATH, [
            'name' => 'csrf', 'abilities' => ['account:read'], 'expires_at' => now()->addDay()->toDateString(),
        ])->assertStatus(419);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_created_token_can_read_allowed_resources_and_unauthenticated_requests_are_rejected(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user, 'web')
            ->postJson(self::PATH, [
                'name' => 'Integration test',
                'abilities' => [
                    'account:read',
                    'favourites:read',
                    'rental-requests:read',
                ],
                'expires_at' => now()->addDay()->toDateString(),
            ])
            ->assertCreated();

        $token = $response->json('plain_text_token');
        $this->assertIsString($token);

        Auth::forgetGuards();

        $this->withToken($token)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);

        $this->getJson('/api/v1/favourite-properties')->assertOk();

        Auth::forgetGuards();
        $this->withoutToken();

        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->getJson('/api/v1/notifications')->assertUnauthorized();
        $this->getJson('/api/v1/favourite-properties')->assertUnauthorized();
        $this->getJson('/api/v1/owner/properties')->assertUnauthorized();
        $this->getJson('/api/v1/tenant/tenancies')->assertUnauthorized();
        $this->getJson('/api/v1/tenant/reports')->assertUnauthorized();
    }

    public function test_token_status_and_reported_deadline_follow_the_authentication_limit(): void
    {
        $this->freezeSecond();
        config(['sanctum.expiration' => 10080]);
        $user = User::factory()->create();
        $shortDeadline = now()->addDay();
        $systemDeadline = now()->addDays(7);
        $short = $user->createToken('short', ['account:read'], $shortDeadline);
        $long = $user->createToken('long', ['account:read'], now()->addDays(30));
        $system = $user->createToken('system', ['account:read']);

        $before = $this->actingAs($user, 'web')->getJson(self::PATH)->assertOk();
        $beforeByName = collect($before->json('data'))->keyBy('name');
        $this->assertSame($shortDeadline->toJSON(), $beforeByName->get('short')['expires_at']);
        foreach (['long', 'system'] as $name) {
            $this->assertSame($systemDeadline->toJSON(), $beforeByName->get($name)['expires_at']);
            $this->assertSame('ACTIVE', $beforeByName->get($name)['status']);
        }

        $this->travelTo($systemDeadline);
        foreach ([$short, $long, $system] as $token) {
            Auth::forgetGuards();
            $this->withToken($token->plainTextToken)->getJson('/api/v1/me')->assertUnauthorized();
        }

        Auth::forgetGuards();
        $this->withoutToken();
        $this->actingAs($user, 'web')->getJson(self::PATH)->assertOk()
            ->assertJsonPath('data.*.status', ['EXPIRED', 'EXPIRED', 'EXPIRED']);
    }

    public function test_token_without_required_ability_is_forbidden(): void
    {
        $user = User::factory()->create();

        $token = $user->createToken(
            'account only',
            ['account:read'],
            now()->addDay()
        )->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/favourite-properties')
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to perform this action.');

        $this->getJson('/api/v1/notifications')->assertForbidden();
        $this->getJson('/api/v1/tenant/tenancies')->assertForbidden();
        $this->getJson('/api/v1/tenant/reports')->assertForbidden();
        $this->getJson('/api/v1/owner/properties')->assertForbidden();
    }

    public function test_revoked_token_cannot_access_allowed_resources(): void
    {
        $user = User::factory()->create();
        $created = $user->createToken('live', ['account:read', 'favourites:read'], now()->addDay());
        $token = $created->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/me')->assertOk();

        $created->accessToken->delete();
        Auth::forgetGuards();

        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
        $this->withToken($token)->getJson('/api/v1/favourite-properties')->assertUnauthorized();
    }

    public function test_personal_token_cannot_read_owner_tenancy_timeline(): void
    {
        $listing = PublicListingFixture::published();
        $unitId = $listing->unitIds[0];
        PublicListingFixture::blockUnit($unitId, now()->addDays(30)->toDateString(), now()->addDays(120)->toDateString());
        $tenancyId = DB::table('tenancies')->where('unit_id', $unitId)->value('id');

        $token = $listing->owner->createToken(
            'rental request reader',
            ['account:read', 'rental-requests:read'],
            now()->addDay(),
        )->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/owner/tenancies/'.$tenancyId)
            ->assertForbidden();
    }

    public function test_personal_token_is_denied_on_every_authenticated_route_outside_the_allow_list(): void
    {
        $allowed = config('personal_access_tokens.routes');
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route): bool => str_starts_with((string) $route->getName(), 'api.')
                && in_array('auth:sanctum', $route->gatherMiddleware(), true));

        $this->assertEqualsCanonicalizing(
            array_keys($allowed),
            $routes->map->getName()->intersect(array_keys($allowed))->values()->all(),
            'Every allow-listed route name must exist.',
        );

        $user = User::factory()->create(['is_admin' => true]);
        $token = $user->createToken('everything', array_values(array_unique($allowed)), now()->addDay())->plainTextToken;

        $routes->reject(fn ($route): bool => array_key_exists($route->getName(), $allowed))
            ->each(function ($route) use ($token): void {
                $uri = preg_replace_callback(
                    '/\{(\w+)\??\}/',
                    fn (array $match): string => ($route->wheres[$match[1]] ?? null) === '[0-9]+' ? '1' : (string) Str::uuid(),
                    $route->uri(),
                );
                $method = collect($route->methods())->first(fn (string $verb): bool => $verb !== 'HEAD');

                $status = $this->withToken($token)->json($method, '/'.$uri)->getStatusCode();

                $this->assertSame(403, $status, "{$method} /{$uri} ({$route->getName()}) must reject personal access tokens.");
            });
    }
}
