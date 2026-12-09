<?php

namespace App\Support;

use App\Helpers\Helper;

/**
 * The fixed lists outlets and product suggestions share: the outlet types a
 * drink ingredient can suit, and the customer groups (which are also the area
 * types the area profile counts). Claude picks only from these when it writes
 * a product's knowledge, so its answer always lines up with an outlet.
 */
final class OutletLists
{
    /** Outlet types that serve drinks, in the order forms list them. */
    public const OUTLET_TYPES = [2, 14, 5, 9, 3, 1, 7, 4, 13];

    /** @return array<int, string> outlet type id => label, for the types above */
    public static function outletTypes(): array
    {
        $labels = Helper::getBusinessCategoryListing();

        return array_combine(self::OUTLET_TYPES, array_map(fn (int $id) => $labels[$id], self::OUTLET_TYPES));
    }

    /** @return array<string, string> customer group (area type) => label */
    public static function customerGroups(): array
    {
        return (array) config('ife.recommendation.customer_groups', []);
    }

    /** @param int[] $ids @return string[] the labels of the known ones */
    public static function typeLabels(array $ids): array
    {
        $labels = self::outletTypes();

        return array_values(array_filter(array_map(fn ($id) => $labels[(int) $id] ?? null, $ids)));
    }

    /** @param string[] $keys @return string[] the labels of the known ones */
    public static function groupLabels(array $keys): array
    {
        $labels = self::customerGroups();

        return array_values(array_filter(array_map(fn ($key) => $labels[$key] ?? null, $keys)));
    }
}
