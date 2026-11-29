<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Sanctum\PersonalAccessToken;

/** @mixin PersonalAccessToken */
class PersonalAccessTokenResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $expiration = (int) config('sanctum.expiration');
        $systemDeadline = $expiration === 0 ? null : $this->created_at->copy()->addMinutes($expiration);
        $tokenDeadline = $this->expires_at;
        $systemDeadlineApplies = $systemDeadline !== null
            && ($tokenDeadline === null || $systemDeadline->lessThanOrEqualTo($tokenDeadline));
        $expiresAt = $systemDeadlineApplies ? $systemDeadline : $tokenDeadline;
        $now = now();
        $expired = $expiresAt !== null && ($systemDeadlineApplies
            ? $expiresAt->lessThanOrEqualTo($now)
            : $expiresAt->lessThan($now));

        return [
            'id' => (string) $this->getKey(),
            'name' => $this->name,
            'abilities' => $this->abilities,
            'created_at' => $this->created_at,
            'last_used_at' => $this->last_used_at,
            'expires_at' => $expiresAt,
            'status' => $expired ? 'EXPIRED' : 'ACTIVE',
        ];
    }
}
