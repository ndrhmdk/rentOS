<?php

namespace App\Domain\Discovery;

use App\Actions\OwnerProperties\AmenityCatalog;
use App\Domain\Media\MarketedUnitPhotoQuery;
use App\Models\Listing;
use App\Models\Unit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

final class EligibleUnitQuery
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>|QueryBuilder  $unitQuery
     */
    public static function apply(Builder|QueryBuilder $unitQuery, ListingSearchCriteria $criteria, bool $requireFree = false): void
    {
        self::useWordSimilarityThreshold();
        self::constrain($unitQuery, $criteria, $requireFree);
        self::order($unitQuery, $criteria);
    }

    public static function useWordSimilarityThreshold(): void
    {
        DB::select(
            'select set_config(?, ?, true)',
            ['pg_trgm.word_similarity_threshold', (string) LocationQuery::MIN_WORD_SIMILARITY],
        );
    }

    /**
     * @return array{ids: list<string>, total: int}
     */
    public static function matchingListingPage(ListingSearchCriteria $criteria): array
    {
        self::useWordSimilarityThreshold();

        $total = (int) DB::query()
            ->fromSub(self::matchingListingIdBaseQuery($criteria)->toBase(), 'matched_listings')
            ->count();

        $ids = self::matchingListingIdPageQuery($criteria)
            ->offset(($criteria->page - 1) * $criteria->perPage)
            ->limit($criteria->perPage)
            ->pluck('listing_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        return ['ids' => $ids, 'total' => $total];
    }

    /**
     * Grouped listing ids without ordering (for counting matches).
     *
     * @return Builder<Unit>
     */
    private static function matchingListingIdBaseQuery(ListingSearchCriteria $criteria): Builder
    {
        $query = Unit::query()->select('discovery_listings.id as listing_id');
        self::constrain($query, $criteria, true);
        $query->groupBy('discovery_listings.id');

        return $query;
    }

    /**
     * Grouped listing ids with stable discovery order.
     *
     * @return Builder<Unit>
     */
    private static function matchingListingIdPageQuery(ListingSearchCriteria $criteria): Builder
    {
        $query = self::matchingListingIdBaseQuery($criteria);

        if ($criteria->street !== null) {
            $needle = $criteria->street->value();
            $query->selectRaw(
                'MAX('.self::streetRelevanceExpression().') as relevance',
                [$needle],
            );
            $query->orderByDesc('relevance')->orderBy('discovery_listings.id');
        } elseif ($criteria->location !== null) {
            $needle = $criteria->location->value();
            $query->selectRaw(
                'MAX('.self::relevanceExpression().') as relevance',
                [$needle, $needle, $needle],
            );
            $query->orderByDesc('relevance')->orderBy('discovery_listings.id');
        } else {
            $query->selectRaw('MAX(discovery_listings.created_at) as published_at');
            $query->orderByDesc('published_at')->orderBy('discovery_listings.id');
        }

        return $query;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>|QueryBuilder  $unitQuery
     */
    public static function constrain(Builder|QueryBuilder $unitQuery, ListingSearchCriteria $criteria, bool $requireFree): void
    {
        $unitQuery
            ->join('properties as discovery_properties', 'discovery_properties.id', '=', 'units.property_id')
            ->join('listings as discovery_listings', 'discovery_listings.property_id', '=', 'discovery_properties.id')
            ->where('discovery_listings.publication_status', 'PUBLISHED')
            ->whereIn('discovery_listings.id', Listing::query()->publiclyVisible()->select('listings.id'))
            ->where('discovery_listings.moderation_status', 'APPROVED')
            ->whereNull('discovery_listings.archived_at')
            ->whereNull('discovery_listings.admin_suspended_at')
            ->whereNull('discovery_properties.archived_at')
            ->whereRaw("btrim(discovery_properties.address_line) <> ''")
            ->whereRaw("btrim(discovery_properties.city) <> ''")
            ->whereRaw("btrim(discovery_properties.description) <> ''")
            ->where('units.operational_status', 'READY')
            ->where('units.is_marketed', true)
            ->whereNull('units.archived_at')
            ->whereRaw("btrim(units.description) <> ''")
            ->whereNotNull('units.area_m2')
            ->whereNotNull('units.advertised_monthly_rent')
            ->whereNotNull('units.deposit')
            ->whereNotNull('units.max_occupants');
        MarketedUnitPhotoQuery::whereHasSelectedPhoto($unitQuery);

        if ($criteria->ward !== null) {
            $unitQuery->whereRaw(
                self::folded('discovery_properties.ward').' = '.self::folded('?'),
                [$criteria->ward->value()],
            );
        }

        if ($criteria->street !== null) {
            $unitQuery->whereRaw(
                self::folded('?').' <% '.self::folded('discovery_properties.address_line'),
                [$criteria->street->value()],
            );
        }

        if ($criteria->location !== null) {
            $needle = $criteria->location->value();
            $unitQuery->whereRaw(
                '('.self::folded('?').' <% '.self::folded("COALESCE(discovery_properties.address_line, '')")
                .' OR '.self::folded('?').' <% '.self::folded("COALESCE(discovery_properties.ward, '')")
                .' OR '.self::folded('?').' <% '.self::folded("COALESCE(discovery_properties.city, '')").')',
                [$needle, $needle, $needle],
            );
        }

        if ($criteria->minRent !== null) {
            $unitQuery->where('units.advertised_monthly_rent', '>=', $criteria->minRent);
        }

        if ($criteria->maxRent !== null) {
            $unitQuery->where('units.advertised_monthly_rent', '<=', $criteria->maxRent);
        }

        if ($criteria->unitKind !== null) {
            $unitQuery->where('units.unit_kind', $criteria->unitKind);
        }

        if ($criteria->bedrooms !== null) {
            $unitQuery->where('units.bedrooms', '>=', $criteria->bedrooms);
        }

        if ($criteria->bathrooms !== null) {
            $unitQuery->where('units.bathrooms', '>=', $criteria->bathrooms);
        }

        if ($criteria->occupants !== null) {
            $unitQuery->where('units.max_occupants', '>=', $criteria->occupants);
        }

        if ($criteria->pets !== null) {
            $unitQuery->whereRaw(
                "COALESCE(units.policy_overrides->>'pets', discovery_properties.policies->>'pets') = ?",
                [$criteria->pets],
            );
        }

        foreach ($criteria->amenityKeys as $key) {
            $unitQuery->where(function (Builder|QueryBuilder $match) use ($key): void {
                foreach (AmenityCatalog::scopesFor($key) as $scope) {
                    $document = $scope === 'shared'
                        ? 'discovery_properties.shared_amenities'
                        : 'units.amenities';
                    $match->orWhereRaw(
                        "({$document}->'standard'->?->>'enabled') = 'true'",
                        [$key],
                    );
                }
            });
        }

        if ($requireFree) {
            $availabilityStart = $criteria->moveInDate ?? CarbonImmutable::today()->toDateString();
            $nowUtc = CarbonImmutable::now()->utc()->toDateTimeString();
            $unitQuery->whereRaw(
                "NOT EXISTS (
                    SELECT 1
                    FROM tenancies blocking
                    WHERE blocking.unit_id = units.id
                      AND (
                        blocking.status IN ('CONFIRMED', 'ACTIVE', 'AWAITING_REVISION')
                        OR (
                          blocking.status = 'PENDING_CONFIRMATION'
                          AND (blocking.confirmation_expires_at IS NULL OR blocking.confirmation_expires_at > ?)
                        )
                      )
                      AND blocking.blocked_start_date IS NOT NULL
                      AND blocking.blocked_end_date IS NOT NULL
                      AND daterange(blocking.blocked_start_date, blocking.blocked_end_date + 1, '[)')
                          && daterange(?::date, (?::date + make_interval(months => units.minimum_rental_months))::date, '[)')
                )",
                [$nowUtc, $availabilityStart, $availabilityStart],
            );
        }
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>|QueryBuilder  $unitQuery
     */
    private static function order(Builder|QueryBuilder $unitQuery, ListingSearchCriteria $criteria): void
    {
        if ($criteria->street !== null) {
            $needle = $criteria->street->value();
            $unitQuery->orderByRaw(self::streetRelevanceExpression().' DESC', [$needle])
                ->orderBy('discovery_listings.id');

            return;
        }

        if ($criteria->location !== null) {
            $needle = $criteria->location->value();
            $unitQuery->orderByRaw(self::relevanceExpression().' DESC', [$needle, $needle, $needle])
                ->orderBy('discovery_listings.id');

            return;
        }

        $unitQuery->orderByDesc('discovery_listings.created_at')->orderBy('discovery_listings.id');
    }

    public static function streetRelevanceExpression(): string
    {
        return 'word_similarity('.self::folded('?').', '.self::folded("COALESCE(discovery_properties.address_line, '')").')';
    }

    /** @deprecated Prefer streetRelevanceExpression() */
    public static function relevanceExpression(): string
    {
        return 'GREATEST(
            '.self::streetRelevanceExpression().',
            word_similarity('.self::folded('?').', '.self::folded("COALESCE(discovery_properties.ward, '')").'),
            word_similarity('.self::folded('?').', '.self::folded("COALESCE(discovery_properties.city, '')").')
        )';
    }

    private static function folded(string $expression): string
    {
        return "lower(public.immutable_unaccent({$expression}))";
    }
}
