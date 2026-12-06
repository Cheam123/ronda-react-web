<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An item in the product catalogue. Admins maintain it; order lines and
 * drink recipes point at it. Inactive products stay on old orders but are
 * no longer offered.
 */
class Product extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'sku',
        'name',
        'category',
        'unit',
        'unit_price',
        'is_halal',
        'base_monthly_qty',
        'description',
        'is_active',
        'outlet_types',
        'customer_groups',
        'price_tier',
        'applications',
        'menu_tags',
        'complements',
    ];

    protected $casts = [
        'unit_price'       => 'float',
        'is_halal'         => 'boolean',
        'base_monthly_qty' => 'float',
        'is_active'        => 'boolean',
        'outlet_types'     => 'array',
        'customer_groups'  => 'array',
        'applications'     => 'array',
        'menu_tags'        => 'array',
        'complements'      => 'array',
    ];

    /** Products with no confirmed order this many days are flagged for review. */
    public const STALE_DAYS = 90;

    /**
     * Menus a product suits as a whole, rather than through named items: cups
     * suit any menu with drinks, straws one with iced drinks.
     */
    public const MENU_TAGS = [
        'drinks'      => 'Any drinks',
        'hot_drinks'  => 'Hot drinks',
        'iced_drinks' => 'Iced drinks',
        'espresso'    => 'Espresso coffee',
        'food'        => 'Food',
    ];

    /** The groups product suggestions weigh differently (see ife.recommendation.products). */
    public const GROUPS = [
        'drink'      => 'Drink ingredients',
        'food'       => 'Food ingredients',
        'consumable' => 'Consumables',
    ];

    /**
     * Which group a product's fit is weighed as: its category's, else an
     * ingredient of a drink, a consumable (it names the menus it suits), or food.
     */
    public static function groupFor(?string $category, bool $makesDrinks, bool $hasMenuTags): string
    {
        $group = config('ife.recommendation.products.category_groups', [])[(string) $category] ?? null;
        if (isset(self::GROUPS[$group])) {
            return $group;
        }

        return $makesDrinks ? 'drink' : ($hasMenuTags ? 'consumable' : 'food');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Active products that have been in the catalogue for STALE_DAYS and
     * were not on a confirmed order in that time. A product added last week
     * is not stale just because nobody has ordered it yet.
     */
    public function scopeStale($query, ?\Carbon\CarbonInterface $now = null)
    {
        $cutoff = ($now ? $now->copy() : now())->subDays(self::STALE_DAYS);

        return $query->active()
            ->where('created_at', '<=', $cutoff)
            ->whereDoesntHave('orderLines', fn ($lines) => $lines->whereHas(
                'order',
                fn ($orders) => $orders->confirmed()->where('order_date', '>=', $cutoff->toDateString())
            ));
    }

    public function orderLines()
    {
        return $this->hasMany(OrderLine::class, 'product_id');
    }

    /** Every drink whose recipe uses it, retired drinks included. */
    public function recipes()
    {
        return $this->belongsToMany(Recipe::class, 'recipe_ingredients');
    }

    /**
     * The active drinks whose recipe uses it, by name: the uses product
     * suggestions stop showing while it is inactive (ProductSuggestions skips
     * a drink with an inactive product).
     */
    public function drinks()
    {
        return $this->recipes()->where('recipes.is_active', true)->orderBy('recipes.name');
    }

    /** Distinct categories in use, for the catalogue filter and form suggestions. */
    public static function categories(): array
    {
        return static::whereNotNull('category')
            ->distinct()
            ->orderBy('category')
            ->pluck('category')
            ->all();
    }
}
