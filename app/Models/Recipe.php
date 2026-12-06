<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A drink an outlet could make from catalogue products.
 *
 * Who it suits is tagged on the drink, not on its syrups: a bottle of
 * strawberry syrup doesn't suit students, an iced strawberry matcha might.
 */
class Recipe extends Model
{
    /** How a drink is served. */
    public const SERVES = [
        'hot'    => 'Hot',
        'iced'   => 'Iced',
        'either' => 'Hot or iced',
    ];

    /** The kind of drink, as best sellers and area rules name them. */
    public const CATEGORIES = [
        'coffee'           => 'Coffee',
        'flavoured_coffee' => 'Flavoured coffee',
        'kopitiam'         => 'Kopitiam classics',
        'tea'              => 'Tea',
        'fruit_tea'        => 'Fruit tea',
        'matcha'           => 'Matcha',
        'chocolate'        => 'Chocolate, malt and milk',
        'sparkling'        => 'Sparkling and mocktails',
    ];

    /** Price levels a drink can be aimed at. None means any. */
    public const PRICE_TIERS = [
        'budget'    => 'Budget',
        'mid_range' => 'Mid-range',
        'premium'   => 'Premium',
    ];

    protected $fillable = [
        'name',
        'slug',
        'category',
        'description',
        'serve',
        'outlet_types',
        'customer_groups',
        'price_tier',
        'is_active',
    ];

    protected $casts = [
        'outlet_types'    => 'array',
        'customer_groups' => 'array',
        'is_active'       => 'boolean',
    ];

    /** @return array<string, string> area kind => label */
    public static function customerGroups(): array
    {
        return config('ife.recommendation.customer_groups', []);
    }

    public function ingredients()
    {
        return $this->hasMany(RecipeIngredient::class)->orderBy('sort')->orderBy('id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /** Halal only when every ingredient is. Needs ingredients.product loaded or loadable. */
    public function isHalal(): bool
    {
        return $this->ingredients->every(fn (RecipeIngredient $ingredient) => (bool) optional($ingredient->product)->is_halal);
    }

    /**
     * Why product suggestions can't show an active drink as a use ("Decaf
     * Blend is inactive"), or null when they can. ProductSuggestions skips a
     * drink with no products or with an inactive one. An inactive drink says so itself,
     * so it gets null too.
     */
    public function notSuggestedReason(): ?string
    {
        if (!$this->is_active) {
            return null;
        }

        if ($this->ingredients->isEmpty()) {
            return 'It has no products';
        }

        $off = $this->ingredients
            ->reject(fn (RecipeIngredient $ingredient) => (bool) optional($ingredient->product)->is_active)
            ->map(fn (RecipeIngredient $ingredient) => optional($ingredient->product)->name ?? 'A removed product')
            ->values()
            ->all();

        if ($off === []) {
            return null;
        }

        $last  = array_pop($off);
        $names = $off === [] ? $last : implode(', ', $off) . ' and ' . $last;

        return $names . ($off === [] ? ' is inactive' : ' are inactive');
    }

    /** RM for one serve, from each ingredient's share of its product's unit price. */
    public function costPerServe(): float
    {
        return round($this->ingredients->sum(
            fn (RecipeIngredient $ingredient) => $ingredient->quantity * (float) optional($ingredient->product)->unit_price
        ), 2);
    }
}
