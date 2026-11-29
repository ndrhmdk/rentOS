<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;
use Throwable;

class LocationsController extends Controller
{
    public function provinces(CacheRepository $cache): JsonResponse
    {
        return $this->cachedLookup(
            $cache,
            'provinces',
            'new-provinces',
            ['limit' => 100],
        );
    }

    public function wards(string $provinceCode, CacheRepository $cache): JsonResponse
    {
        abort_unless(preg_match('/^\d{1,6}$/', $provinceCode) === 1, 404);

        return $this->cachedLookup(
            $cache,
            "wards.{$provinceCode}",
            "new-provinces/{$provinceCode}/wards",
            ['limit' => 1000],
        );
    }

    /**
     * @param  array<string, int>  $query
     */
    private function cachedLookup(
        CacheRepository $cache,
        string $cacheKey,
        string $path,
        array $query,
    ): JsonResponse {
        $key = "tinhthanhpho.{$cacheKey}";

        try {
            $data = $cache->flexible($key, [now()->addDay(), now()->addDays(7)], function () use ($path, $query): array {
                $response = Http::acceptJson()
                    ->baseUrl((string) config('services.tinhthanhpho.url'))
                    ->timeout(5)
                    ->get($path, $query);

                $payload = $response->json();

                if (! $response->successful() || ! is_array($payload) || ($payload['success'] ?? false) !== true) {
                    throw new \RuntimeException('Location service returned an invalid response.');
                }

                return $payload;
            }, ['seconds' => 15]);
        } catch (Throwable) {
            // A failed refresh must not overwrite the last good stale value (including legacy pre-flexible entries).
            $fallback = $cache->get($key);
            $data = is_array($fallback) && ($fallback['success'] ?? false) === true
                ? $fallback
                : null;
        }

        if (! is_array($data)) {
            return response()->json([
                'success' => false,
                'message' => 'Location data is temporarily unavailable.',
                'data' => [],
            ], 503);
        }

        return response()->json($data);
    }
}
