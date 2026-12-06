<?php

namespace Tests\Unit;

use App\Services\Recommendation\ProductFit;
use PHPUnit\Framework\TestCase;

/** Which catalogue products fit an outlet, in what order and why: the rules on their own, no database. */
class ProductFitTest extends TestCase
{
    private const CAFE = 2;
    private const BAKERY = 7;

    private const WEIGHTS = ['type' => 20, 'goes_with' => 15, 'customers' => 20, 'price' => 15, 'needs' => 20, 'area' => 10];

    private function fit(array $settings = []): ProductFit
    {
        return new ProductFit($settings + ['weights' => self::WEIGHTS, 'min_score' => 0.5, 'strong_score' => 0.8, 'min_coverage' => 0.45], [
            'types'      => [self::CAFE => 'Cafe', self::BAKERY => 'Bakery'],
            'groups'     => ['university' => 'Students', 'office' => 'Office workers', 'retail' => 'Shoppers'],
            'tiers'      => ['budget' => 'Budget', 'mid_range' => 'Mid-range', 'premium' => 'Premium'],
            'categories' => ['coffee' => 'Coffee', 'flavoured_coffee' => 'Flavoured coffee', 'matcha' => 'Matcha'],
        ]);
    }

    private function product(int $id, string $name, array $overrides = []): array
    {
        return $overrides + [
            'id' => $id, 'name' => $name, 'category' => null, 'description' => null, 'unit' => 'kg', 'unit_price' => 30.0,
            'base_monthly_qty' => 4.0, 'is_halal' => true, 'is_active' => true, 'drinks' => [], 'outlet_types' => [self::CAFE],
            'customer_groups' => ['university'], 'price_tier' => null, 'applications' => [], 'complements' => [],
        ];
    }

    private function drink(int $id, string $name, string $category, bool $halal = true): array
    {
        return ['id' => $id, 'name' => $name, 'category' => $category, 'serve' => 'iced', 'is_halal' => $halal];
    }

    private function outlet(array $overrides = []): array
    {
        return $overrides + ['type' => self::CAFE, 'customers' => ['university'], 'halal_only' => false, 'seats' => 50, 'segment' => null];
    }

    private function catalogue(): array
    {
        return [
            $this->product(1, 'Espresso Blend', ['drinks' => [$this->drink(1, 'Latte', 'coffee'), $this->drink(2, 'Cappuccino', 'coffee'), $this->drink(3, 'Vanilla Latte', 'flavoured_coffee')]]),
            $this->product(2, 'Vanilla Syrup', ['drinks' => [$this->drink(3, 'Vanilla Latte', 'flavoured_coffee')]]),
            $this->product(3, 'Matcha Powder', ['drinks' => [$this->drink(4, 'Matcha Latte', 'matcha')], 'price_tier' => 'premium']),
            $this->product(4, 'Robusta Beans', ['outlet_types' => [self::CAFE, self::BAKERY], 'customer_groups' => ['office'], 'applications' => ['long black', 'kopi']]),
            $this->product(5, 'Sumatra Beans', ['customer_groups' => []]),
        ];
    }

    private function names(array $suggestions): array
    {
        return array_column($suggestions, 'name');
    }

    private function find(array $suggestions, string $name): ?array
    {
        return collect($suggestions)->firstWhere('name', $name);
    }

    public function test_a_product_for_their_best_sellers_comes_first_with_why_and_how_to_use_it(): void
    {
        $first = $this->fit()->rank($this->outlet(['best_sellers' => ['coffee']]), $this->catalogue())[0];

        $this->assertSame('Espresso Blend', $first['name']);
        $this->assertSame(1.0, $first['score']);
        $this->assertSame('strong', $first['level']);
        // What the owner said first, the outlet type last.
        $this->assertSame(['Goes into their best sellers: coffee', 'For their customers: Students', 'Suits a cafe like theirs'], $first['reasons']);
        // The drinks of a kind that sells best there come first.
        $this->assertSame(['Cappuccino', 'Latte', 'Vanilla Latte'], $first['uses']['drinks']);
        $this->assertSame('Your coffee drinks sell best, and Espresso Blend goes straight into them.', $first['talking_point']);
        $this->assertSame(4.0, $first['quantity']);
        $this->assertSame(120.0, $first['monthly_value']);
    }

    public function test_a_product_with_no_typical_month_gets_no_starting_quantity(): void
    {
        $catalogue    = $this->catalogue();
        $catalogue[0] = ['base_monthly_qty' => null] + $catalogue[0];

        $first = $this->fit()->rank($this->outlet(['best_sellers' => ['coffee']]), $catalogue)[0];

        $this->assertSame('Espresso Blend', $first['name']);
        $this->assertNull($first['quantity']);
        $this->assertNull($first['monthly_value']);
    }

    public function test_how_they_can_use_it_lists_halal_drinks_and_uses_the_drinks_do_not_name(): void
    {
        $oat = $this->product(6, 'Oat Milk', [
            'drinks'       => [$this->drink(5, 'Oat Latte', 'coffee'), $this->drink(6, 'Rum Oat Latte', 'coffee', false)],
            'applications' => ['latte', 'cappuccino', 'smoothie'],
        ]);

        $uses = $this->find($this->fit()->rank($this->outlet(['halal_only' => true, 'best_sellers' => ['coffee']]), [$oat]), 'Oat Milk')['uses'];

        $this->assertSame(['Oat Latte'], $uses['drinks']);
        // "latte" is in "Oat Latte" already.
        $this->assertSame(['cappuccino', 'smoothie'], $uses['other']);
    }

    public function test_the_price_level_comes_from_the_typical_drink_price_else_the_segment(): void
    {
        $matcha = fn (array $outlet) => $this->find($this->fit()->rank($this->outlet($outlet), $this->catalogue()), 'Matcha Powder');

        $this->assertSame(1.0, $matcha(['typical_price' => 16.0])['parts']['price']);
        $this->assertContains('Fits their premium prices', $matcha(['typical_price' => 16.0])['reasons']);
        // RM 6 is budget, two steps below premium, whatever the segment says.
        $this->assertSame(0.0, $matcha(['typical_price' => 6.0, 'segment' => 'premium'])['parts']['price']);
        $this->assertSame(1.0, $matcha(['segment' => 'premium'])['parts']['price']);
    }

    public function test_bought_hidden_inactive_and_non_halal_products_are_never_suggested(): void
    {
        $catalog   = $this->catalogue();
        $catalog[] = $this->product(7, 'Rum Syrup', ['is_halal' => false, 'drinks' => [$this->drink(1, 'Latte', 'coffee')]]);
        $catalog[] = $this->product(8, 'Old Syrup', ['is_active' => false, 'drinks' => [$this->drink(1, 'Latte', 'coffee')]]);
        $outlet    = ['best_sellers' => ['coffee', 'flavoured_coffee']];

        $all = $this->names($this->fit()->rank($this->outlet($outlet), $catalog));
        $this->assertContains('Rum Syrup', $all);
        $this->assertNotContains('Old Syrup', $all);

        $halal = $this->names($this->fit()->rank($this->outlet(['halal_only' => true] + $outlet), $catalog));
        $this->assertNotContains('Rum Syrup', $halal);

        $names = $this->names($this->fit()->rank($this->outlet($outlet), $catalog, hidden: [2], bought: [1]));
        $this->assertNotContains('Vanilla Syrup', $names, 'turned down lately');
        $this->assertNotContains('Espresso Blend', $names, 'already ordered');
    }

    public function test_a_part_that_is_not_known_is_left_out_and_the_weights_follow(): void
    {
        // Nothing about the area or the owner's needs: matcha is judged on type, customers and price only.
        $matcha = $this->find($this->fit()->rank($this->outlet(['segment' => 'premium']), $this->catalogue()), 'Matcha Powder');

        $this->assertSame(['type' => 1.0, 'customers' => 1.0, 'price' => 1.0], $matcha['parts']);
        $this->assertSame(1.0, $matcha['score']);

        // The area, once known, weighs in: students around a cafe that doesn't name them.
        $area   = ['shares' => ['office' => 0.6, 'university' => 0.4], 'evidence' => ['university' => ['count' => 3, 'nearest' => 400]], 'radius' => 1000];
        $matcha = $this->find($this->fit()->rank($this->outlet(['segment' => 'premium', 'area' => $area]), $this->catalogue()), 'Matcha Powder');

        $this->assertSame(0.4, $matcha['parts']['area']);
        // (20 + 20 + 15 + 0.4 x 10) / 65
        $this->assertSame(round(59 / 65, 3), $matcha['score']);
        $this->assertContains('Students nearby: 3 places within 1 km, the nearest 400 m away', $matcha['reasons']);
    }

    public function test_a_product_tagged_for_anyone_says_nothing_about_the_area(): void
    {
        $area    = ['shares' => ['office' => 1.0], 'evidence' => [], 'radius' => 1000];
        $beans   = $this->product(5, 'Sumatra Beans', ['customer_groups' => [], 'price_tier' => 'mid_range', 'drinks' => [$this->drink(9, 'Long Black', 'coffee')]]);
        $sumatra = $this->find($this->fit()->rank($this->outlet(['area' => $area, 'segment' => 'mid_range', 'best_sellers' => ['coffee']]), [$beans]), 'Sumatra Beans');

        // Suggested on its type, price and the best sellers; neither the area nor the main customers are asked.
        $this->assertSame(['type' => 1.0, 'price' => 1.0, 'needs' => 1.0], $sumatra['parts']);
    }

    public function test_the_outlet_type_alone_or_with_main_customers_is_not_enough(): void
    {
        $this->assertSame([], $this->fit()->rank($this->outlet(['customers' => []]), $this->catalogue()));
        // Type and main customers carry 40 of 100: under the 45 the gate asks for.
        $this->assertSame([], $this->fit()->rank($this->outlet(), $this->catalogue()));
    }

    public function test_a_product_that_goes_with_one_they_buy_rises(): void
    {
        $catalog    = $this->catalogue();
        $catalog[1] = $this->product(2, 'Vanilla Syrup', ['drinks' => [$this->drink(3, 'Vanilla Latte', 'flavoured_coffee')], 'complements' => [3]]);
        $catalog[2] = $this->product(3, 'Matcha Powder', ['drinks' => [$this->drink(4, 'Matcha Latte', 'matcha')], 'price_tier' => 'premium', 'complements' => [2]]);

        $before = $this->find($this->fit()->rank($this->outlet(), $catalog), 'Vanilla Syrup');
        $after  = $this->find($this->fit()->rank($this->outlet(), $catalog, bought: [3]), 'Vanilla Syrup');

        $this->assertNull($before, 'type and customers alone are too little');
        $this->assertSame(1.0, $after['parts']['goes_with']);
        $this->assertSame('Goes with Matcha Powder, which they already order', $after['reasons'][0]);
        $this->assertSame(['Matcha Powder'], $after['goes_with']);
        $this->assertSame('Vanilla Syrup goes well with what you already order from us.', $after['talking_point']);
    }

    public function test_the_owners_needs_are_checked_per_goal(): void
    {
        $outlet = $this->outlet(['best_sellers' => ['coffee'], 'goals' => ['average_spend'], 'segment' => 'mid_range']);
        $result = $this->fit()->rank($outlet, $this->catalogue());

        // Best sellers: coffee. Spend: matcha is a step up from mid-range.
        $this->assertSame(0.5, $this->find($result, 'Matcha Powder')['parts']['needs']);
        $this->assertContains('A step up from their mid-range prices, to raise spend', $this->find($result, 'Matcha Powder')['reasons']);
        $this->assertSame(1.0, $this->find($result, 'Espresso Blend')['parts']['needs']);
        $this->assertContains('Goes into their best sellers: coffee', $this->find($result, 'Espresso Blend')['reasons']);

        // Expand the menu: the share of a product's kinds that aren't among their best sellers.
        $expand = $this->fit()->rank($this->outlet(['best_sellers' => ['coffee'], 'goals' => ['expand_menu']]), $this->catalogue());
        $this->assertSame(1.0, $this->find($expand, 'Matcha Powder')['parts']['needs']);
        $this->assertContains('Adds matcha drinks to widen the menu', $this->find($expand, 'Matcha Powder')['reasons']);
        $this->assertSame(0.5, $this->find($expand, 'Espresso Blend')['parts']['needs']);

        // Improve existing drinks: it goes into the kinds they sell most.
        $improve = $this->fit()->rank($this->outlet(['best_sellers' => ['matcha'], 'goals' => ['improve_drinks']]), $this->catalogue());
        $this->assertContains('Can improve the matcha drinks they sell most', $this->find($improve, 'Matcha Powder')['reasons']);
    }

    public function test_the_same_score_goes_by_name(): void
    {
        $catalog = [
            $this->product(2, 'Zesty Syrup', ['drinks' => [$this->drink(1, 'Latte', 'coffee')]]),
            $this->product(1, 'Amber Syrup', ['drinks' => [$this->drink(1, 'Latte', 'coffee')]]),
        ];

        $this->assertSame(['Amber Syrup', 'Zesty Syrup'], $this->names($this->fit()->rank($this->outlet(['best_sellers' => ['coffee']]), $catalog)));
    }
}
