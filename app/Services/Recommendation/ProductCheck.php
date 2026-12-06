<?php

namespace App\Services\Recommendation;

use App\Models\Leads;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Product;
use App\Models\SuggestionVersion;
use Illuminate\Support\Carbon;

/**
 * How well product suggestions find what outlets actually buy, offline,
 * against two simple picks (the method the Investigation Report set out):
 *
 *   For every outlet that has ordered at least MIN_PRODUCTS different
 *   products, a quarter of them (at least one) are hidden, chosen the same
 *   way every run. The suggestions are worked out as if the outlet had never
 *   ordered the hidden ones, and the top K are compared with them.
 *
 *   precision@K  hidden products in the top K, out of K
 *   recall@K     hidden products in the top K, out of all hidden ones
 *
 *   popularity   the K products most outlets order, leaving out what this
 *                outlet still orders and what it couldn't be offered
 *   random       K products drawn at random from those it could be offered:
 *                its expected hits, K x hidden / offerable, so no luck is
 *                involved
 *
 * It also reports how often the area around the outlet (Amazon Location)
 * changes the top K, how many different products the top lists hold, and
 * which come up most.
 *
 * The orders in the demo database were made by a generator, so on that data
 * the check shows how closely the rules agree with the generator, not how
 * well they would sell. Real orders are the real test.
 */
final class ProductCheck
{
    public const K = 5;

    /** An outlet needs this many different ordered products to hide some and keep some. */
    public const MIN_PRODUCTS = 3;

    public function __construct(private ProductSuggestions $suggestions)
    {
    }

    /**
     * @param Leads[]|null $leads null for every outlet
     * @param array $overrides draft settings to try instead of the version in use (weights, min_score)
     */
    public function run(?array $leads = null, array $overrides = []): array
    {
        $version = SuggestionVersion::current();
        $leads   = $leads ?? Leads::query()->get()->all();
        $orders  = $this->ordered(array_map(fn (Leads $lead) => $lead->id, $leads));

        // How many outlets order each product: the popularity pick.
        $popular = [];
        foreach ($orders as $products) {
            foreach ($products as $productId) {
                $popular[$productId] = ($popular[$productId] ?? 0) + 1;
            }
        }

        $facts    = collect($this->suggestions->productFacts())->keyBy('id');
        $settings = array_intersect_key($overrides, array_flip(['weights', 'min_score']));
        $noArea   = ['weights' => array_map(fn (array $weights) => ['area' => 0] + $weights, $settings['weights'] ?? (array) $version->setting('weights'))] + $settings;

        $engine  = ['precision' => [], 'recall' => []];
        $popPick = ['precision' => [], 'recall' => []];
        $random  = ['precision' => [], 'recall' => []];
        $tops    = [];
        $areaChanged = 0;
        $withArea    = 0;
        $evaluated   = 0;

        foreach ($leads as $lead) {
            $products = $orders[$lead->id] ?? [];
            if (count($products) < self::MIN_PRODUCTS) {
                continue;
            }

            $hidden = self::hide($lead->id, $products);
            $kept   = array_values(array_diff($products, $hidden));

            $inputs           = $this->suggestions->inputs($lead);
            $inputs['bought'] = $kept;
            $inputs['hidden'] = [];

            $top  = array_column(array_slice(ProductSuggestions::spread($this->suggestions->rank($inputs, $version, $settings), self::K), 0, self::K), 'product_id');
            $hits = count(array_intersect($top, $hidden));

            $engine['precision'][] = $hits / self::K;
            $engine['recall'][]    = $hits / count($hidden);
            foreach ($top as $productId) {
                $tops[$productId] = ($tops[$productId] ?? 0) + 1;
            }

            // What it could be offered at all: active, halal when it must be, not still ordered.
            $offerable = $facts->filter(fn (array $product) => $product['is_active']
                && (!$inputs['outlet']['halal_only'] || $product['is_halal'] === true)
                && !in_array($product['id'], $kept, true))->keys()->all();

            $pool = array_intersect_key($popular, array_flip($offerable));
            // This outlet's own hidden orders don't count towards popularity.
            foreach ($hidden as $productId) {
                if (isset($pool[$productId])) {
                    $pool[$productId]--;
                }
            }
            uksort($pool, fn ($a, $b) => [$pool[$b], $a] <=> [$pool[$a], $b]);
            $popTop  = array_slice(array_keys($pool), 0, self::K);
            $popHits = count(array_intersect($popTop, $hidden));

            $popPick['precision'][] = $popHits / self::K;
            $popPick['recall'][]    = $popHits / count($hidden);

            $reachable = count(array_intersect($hidden, $offerable));
            $expected  = $offerable === [] ? 0.0 : min(self::K, count($offerable)) * $reachable / count($offerable);

            $random['precision'][] = $expected / self::K;
            $random['recall'][]    = $expected / count($hidden);

            if (($inputs['outlet']['area']['shares'] ?? []) !== []) {
                $withArea++;
                $plain = array_column(array_slice(ProductSuggestions::spread($this->suggestions->rank($inputs, $version, $noArea), self::K), 0, self::K), 'product_id');
                $areaChanged += $plain !== $top ? 1 : 0;
            }

            $evaluated++;
        }

        arsort($tops);
        $names = $facts->map(fn (array $product) => $product['name']);

        return [
            'checked_at'  => Carbon::now()->toIso8601String(),
            'version'     => $version->number(),
            'draft'       => $overrides !== [],
            'k'           => self::K,
            'outlets'     => $evaluated,
            'engine'      => self::means($engine),
            'popularity'  => self::means($popPick),
            'random'      => self::means($random),
            'area'        => [
                'outlets' => $withArea,
                'changed' => $withArea > 0 ? round($areaChanged / $withArea, 3) : null,
            ],
            'variety'     => [
                'products'  => count($tops),
                'active'    => $facts->where('is_active', true)->count(),
                'top'       => array_map(fn ($productId, $count) => [
                    'name'    => $names[$productId] ?? '?',
                    'outlets' => $count,
                    'share'   => $evaluated > 0 ? round($count / $evaluated, 3) : 0,
                ], array_keys(array_slice($tops, 0, 5, true)), array_slice($tops, 0, 5, true)),
            ],
        ];
    }

    /**
     * The quarter of an outlet's products to hide (at least one), chosen by a
     * hash of the outlet and product, so every run hides the same ones.
     *
     * @param int[] $products
     * @return int[]
     */
    public static function hide(int $leadId, array $products): array
    {
        $sorted = $products;
        usort($sorted, fn (int $a, int $b) => [crc32("{$leadId}:{$a}"), $a] <=> [crc32("{$leadId}:{$b}"), $b]);

        return array_slice($sorted, 0, max(1, (int) floor(count($products) / 4)));
    }

    /**
     * Every product each outlet has ordered on confirmed orders.
     *
     * @param int[] $leadIds
     * @return array<int, int[]>
     */
    private function ordered(array $leadIds): array
    {
        $rows = OrderLine::query()
            ->join('orders', 'orders.id', '=', 'order_lines.order_id')
            ->where('orders.status', Order::STATUS_CONFIRMED)
            ->whereNull('orders.deleted_at')
            ->whereIn('orders.lead_id', $leadIds)
            ->whereIn('order_lines.product_id', Product::query()->select('id'))
            ->distinct()
            ->get(['orders.lead_id', 'order_lines.product_id']);

        $ordered = [];
        foreach ($rows as $row) {
            $ordered[(int) $row->lead_id][] = (int) $row->product_id;
        }

        return $ordered;
    }

    /** @param array{precision: float[], recall: float[]} $scores */
    private static function means(array $scores): array
    {
        $mean = fn (array $values) => $values === [] ? null : round(array_sum($values) / count($values), 3);

        return ['precision' => $mean($scores['precision']), 'recall' => $mean($scores['recall'])];
    }
}
