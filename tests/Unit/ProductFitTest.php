<?php

namespace Tests\Unit;

use App\Services\Recommendation\ProductFit;
use PHPUnit\Framework\TestCase;

/** Which catalogue products fit an outlet, in what order and why: the rules on their own, no database. */
class ProductFitTest extends TestCase
{
    private const CAFE = 2;
    private const BAKERY = 7;

    private const WEIGHTS = ['match' => 40, 'type' => 15, 'customers' => 15, 'area' => 15];

    private function fit(array $settings = []): ProductFit
    {
        return new ProductFit($settings + ['weights' => self::WEIGHTS, 'min_score' => 0.5, 'strong_score' => 0.8, 'min_coverage' => 0.45, 'match_reason' => 0.75], [
            'types'  => [self::CAFE => 'Cafe', self::BAKERY => 'Bakery'],
            'groups' => ['university' => 'Students', 'office' => 'Office workers', 'retail' => 'Shoppers'],
        ]);
    }

    private function product(int $id, string $name, array $overrides = []): array
    {
        return $overrides + [
            'id' => $id, 'name' => $name, 'category' => null, 'description' => null, 'unit' => 'kg', 'unit_price' => 30.0,
            'is_halal' => true, 'is_active' => true, 'drinks' => [], 'other_uses' => [], 'outlet_types' => [self::CAFE],
            'customer_groups' => ['university'], 'vector' => null,
        ];
    }

    private function drink(string $name, bool $nonHalal = false): array
    {
        return ['name' => $name, 'non_halal' => $nonHalal];
    }

    private function outlet(array $overrides = []): array
    {
        return $overrides + [
            'type'        => self::CAFE,
            'customers'   => ['university'],
            'halal_only'  => false,
            'area'        => ['shares' => ['university' => 0.6, 'office' => 0.4], 'evidence' => ['university' => ['count' => 3, 'nearest' => 420]], 'radius' => 1000],
            'opportunity' => [],
        ];
    }

    private function catalogue(): array
    {
        return [
            $this->product(1, 'Espresso Blend', ['drinks' => [$this->drink('Latte'), $this->drink('Cappuccino'), $this->drink('Rum Latte', true), $this->drink('Flat White')]]),
            $this->product(2, 'Vanilla Syrup', ['drinks' => [$this->drink('Vanilla Latte')], 'other_uses' => ['vanilla latte', 'drizzle']]),
            $this->product(3, 'Matcha Powder', ['drinks' => [$this->drink('Matcha Latte')]]),
            $this->product(4, 'Robusta Beans', ['outlet_types' => [self::CAFE, self::BAKERY], 'customer_groups' => ['office'], 'other_uses' => ['long black', 'kopi']]),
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

    public function test_a_product_for_their_type_customers_and_area_comes_first_with_why_and_how_to_use_it(): void
    {
        $ranked = $this->fit()->rank($this->outlet(), $this->catalogue());
        $first  = $ranked[0];

        $this->assertSame('Espresso Blend', $first['name']);
        $this->assertSame(['type' => 1.0, 'customers' => 1.0, 'area' => 0.6], $first['parts']);
        $this->assertSame([
            'For their customers: Students',
            'Students nearby: 3 places within 1 km, the nearest 420 m away',
            'Suits a cafe like theirs',
        ], $first['reasons']);
        $this->assertSame(['drinks' => ['Latte', 'Cappuccino', 'Rum Latte'], 'other' => []], $first['uses']);
        $this->assertSame('Espresso Blend suits the students who come to you, in drinks like Latte.', $first['talking_point']);
        $this->assertArrayNotHasKey('quantity', $first);
        $this->assertArrayNotHasKey('goes_with', $first);
    }

    public function test_a_halal_only_outlet_sees_no_non_halal_drinks_and_uses_skip_what_the_drinks_name(): void
    {
        $ranked = $this->fit()->rank($this->outlet(['halal_only' => true]), $this->catalogue());

        $this->assertSame(['Latte', 'Cappuccino', 'Flat White'], $this->find($ranked, 'Espresso Blend')['uses']['drinks']);
        $this->assertSame(['drizzle'], $this->find($ranked, 'Vanilla Syrup')['uses']['other']);
    }

    public function test_bought_hidden_inactive_and_non_halal_products_are_never_suggested(): void
    {
        $products = $this->catalogue();
        $products[1]['is_active'] = false;
        $products[2]['is_halal']  = false;

        $this->assertNotContains('Espresso Blend', $this->names($this->fit()->rank($this->outlet(), $products, [], [1])));
        $this->assertNotContains('Espresso Blend', $this->names($this->fit()->rank($this->outlet(), $products, [1])));
        $this->assertNotContains('Vanilla Syrup', $this->names($this->fit()->rank($this->outlet(), $products)));
        $this->assertNotContains('Matcha Powder', $this->names($this->fit()->rank($this->outlet(['halal_only' => true]), $products)));
        $this->assertContains('Matcha Powder', $this->names($this->fit()->rank($this->outlet(), $products)));
    }

    public function test_a_part_that_is_not_known_is_left_out_and_the_weights_follow(): void
    {
        // No area profile: the fit is type and customers only, which is not enough on its own…
        $this->assertSame([], $this->fit()->rank($this->outlet(['area' => []]), $this->catalogue()));

        // …until the area is known again. A product for anyone says nothing about
        // its customers or the area, so the outlet type alone can't carry it.
        $ranked = $this->fit()->rank($this->outlet(), $this->catalogue());
        $this->assertNotNull($this->find($ranked, 'Espresso Blend'));
        $this->assertNull($this->find($ranked, 'Sumatra Beans'));
    }

    public function test_the_match_part_scales_cosines_across_products_and_names_the_line_it_matched(): void
    {
        $products = $this->catalogue();
        $products[0]['vector'] = [1.0, 0.0];
        $products[1]['vector'] = [0.6, 0.8];
        $products[2]['vector'] = [0.0, 1.0];

        $outlet = $this->outlet(['opportunity' => [['line' => 'more coffee for office workers', 'vector' => [1.0, 0.0]]]]);
        $ranked = $this->fit()->rank($outlet, $products);

        $this->assertSame(1.0, $this->find($ranked, 'Espresso Blend')['parts']['match']);
        $this->assertSame('Fits what Ronda sees: More coffee for office workers', $this->find($ranked, 'Espresso Blend')['reasons'][0]);
        $this->assertSame(0.6, $this->find($ranked, 'Vanilla Syrup')['parts']['match']);
        $this->assertNotContains('Fits what Ronda sees: More coffee for office workers', $this->find($ranked, 'Vanilla Syrup')['reasons']);
        // The furthest product scores 0 on the match and drops below the minimum.
        $this->assertNull($this->find($ranked, 'Matcha Powder'));
    }

    public function test_the_match_is_left_out_without_vectors_or_when_nothing_tells_products_apart(): void
    {
        $products              = $this->catalogue();
        $products[0]['vector'] = [1.0, 0.0];
        $line                  = [['line' => 'coffee', 'vector' => [1.0, 0.0]]];

        // Only one product has a vector: nothing to compare it with.
        $ranked = $this->fit()->rank($this->outlet(['opportunity' => $line]), $products);
        $this->assertArrayNotHasKey('match', $this->find($ranked, 'Espresso Blend')['parts']);

        // Every product as close as the others.
        $products[1]['vector'] = [1.0, 0.0];
        $ranked = $this->fit()->rank($this->outlet(['opportunity' => $line]), $products);
        $this->assertArrayNotHasKey('match', $this->find($ranked, 'Espresso Blend')['parts']);

        // No vectors for the outlet.
        $ranked = $this->fit()->rank($this->outlet(), $products);
        $this->assertArrayNotHasKey('match', $this->find($ranked, 'Espresso Blend')['parts']);
    }

    public function test_the_same_score_goes_by_name(): void
    {
        $products = [
            $this->product(9, 'Zebra Beans'),
            $this->product(8, 'Alpha Beans'),
        ];

        $this->assertSame(['Alpha Beans', 'Zebra Beans'], $this->names($this->fit()->rank($this->outlet(), $products)));
    }
}
