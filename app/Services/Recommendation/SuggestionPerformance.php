<?php

namespace App\Services\Recommendation;

use App\Helpers\Helper;
use App\Models\Leads;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Product;
use App\Models\ProductKnowledge;
use App\Models\ProductSuggestion;
use App\Models\RecommendationFeedback;
use App\Models\SuggestionVersion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * How product suggestions are doing with reps and outlets, from what was
 * saved: each product shown at an outlet, the rep's newest answer about it,
 * and the orders that followed.
 *
 *   suggested    products shown at an outlet (one per outlet and product)
 *   answered     with any answer, Not applicable and Follow up later included
 *   pitched      Interested, Not interested or Already using, or ordered from
 *                the card's order button (that is a pitch too, answered or not)
 *   interested   the newest answer is Interested
 *   not applicable  the rep marked it as not fitting the outlet
 *   purchased    pitched, then ordered: from the card's order button
 *                (direct), or on a confirmed order within window_days of the
 *                pitch (in the window)
 *
 *   pitch rate        pitched / suggested: do reps use the suggestions?
 *   rep acceptance    pitched / answered: do reps think they fit?
 *   interest rate     interested / pitched
 *   not-applicable rate  not applicable / answered: how often a suggestion
 *                     didn't fit at all
 *   conversion rate   purchased / pitched, counting only pitches whose window
 *                     is over, so a recent pitch is not yet a miss
 *
 * Nothing here changes a score, and nobody tunes the suggestions from here:
 * the report is view only.
 */
final class SuggestionPerformance
{
    /**
     * @param array{category?: ?string, type?: ?int} $filters
     */
    public function report(array $filters = []): array
    {
        $current = SuggestionVersion::current();
        $window  = (int) $current->setting('window_days');
        $flags   = (array) $current->setting('flags');

        $products   = Product::withTrashed()->get(['id', 'name', 'category', 'is_active'])->keyBy('id');
        $known      = ProductKnowledge::query()->pluck('product_id')->flip();
        $categories = $products->map(fn (Product $product) => $product->category ?: null);
        $types      = Helper::getBusinessCategoryListing();

        // Only one product category, or one type of outlet, when asked.
        $narrow = fn (Collection $rows) => $rows
            ->when($filters['category'] ?? null, fn ($set, $category) => $set->filter(fn (array $row) => ($categories[$row['product_id']] ?? null) === $category))
            ->when($filters['type'] ?? null, fn ($set, $type) => $set->filter(fn (array $row) => $row['type'] === (string) $type))
            ->values();
        $rows = $narrow($this->rows($filters, $window));

        $byProduct = $rows->groupBy('product_id')->map(function (Collection $set, $productId) use ($products, $categories) {
            return ['product_id' => (int) $productId, 'name' => $products[$productId]->name ?? '?', 'category' => $categories[$productId] ?? null] + $this->totals($set);
        })->sortByDesc('suggested')->values();

        $byCategory = $rows->groupBy(fn (array $row) => $categories[$row['product_id']] ?? '')
            ->map(fn (Collection $set, $category) => ['category' => $category, 'label' => $category !== '' ? $category : 'No category'] + $this->totals($set))
            ->sortByDesc('suggested')->values();

        $byType = $rows->groupBy('type')
            ->map(fn (Collection $set, $type) => ['type' => $type === '' ? null : (int) $type, 'label' => $types[(int) $type] ?? 'No type'] + $this->totals($set))
            ->sortByDesc('suggested')->values();

        return [
            'totals'      => $this->totals($rows),
            'reasons'     => $this->reasons($rows),
            'by_product'  => $byProduct->all(),
            'by_category' => $byCategory->all(),
            'by_type'     => $byType->all(),
            'improve'     => $this->improve($byProduct, $rows, $flags, $types),
            // Active products Ronda can't suggest yet: what they are for hasn't been worked out.
            'unknown'     => $products->filter(fn (Product $product) => $product->is_active && !$known->has($product->id))
                ->map(fn (Product $product) => ['id' => $product->id, 'name' => $product->name])->values()->all(),
            'window_days' => $window,
        ];
    }

    /**
     * One row per outlet and product shown: the newest answer about it, and
     * whether it was bought because of it.
     *
     * @return Collection<int, array{lead_id: int, product_id: int, type: string, answer: ?string, reason: ?string, pitched_at: ?Carbon, purchased: ?string, settled: bool}>
     */
    private function rows(array $filters, int $window): Collection
    {
        $shown = ProductSuggestion::query()
            ->orderBy('id')
            ->get(['id', 'lead_id', 'product_id', 'suggestion_version_id', 'first_shown_at']);

        if ($shown->isEmpty()) {
            return collect();
        }

        $leadIds = $shown->pluck('lead_id')->unique()->values()->all();
        $types   = Leads::withTrashed()->whereIn('id', $leadIds)->pluck('business_category', 'id');
        $answers = RecommendationFeedback::latestProductsByLead($leadIds);

        // Lines started from a suggestion's order button, on confirmed orders.
        $direct = OrderLine::query()
            ->join('orders', 'orders.id', '=', 'order_lines.order_id')
            ->where('orders.status', Order::STATUS_CONFIRMED)
            ->whereNull('orders.deleted_at')
            ->whereIn('order_lines.product_suggestion_id', $shown->pluck('id'))
            ->pluck('order_lines.product_suggestion_id')
            ->flip();

        // Every confirmed order date per outlet and product, for the window.
        $orderDates = OrderLine::query()
            ->join('orders', 'orders.id', '=', 'order_lines.order_id')
            ->where('orders.status', Order::STATUS_CONFIRMED)
            ->whereNull('orders.deleted_at')
            ->whereIn('orders.lead_id', $leadIds)
            ->get(['orders.lead_id', 'order_lines.product_id', 'orders.order_date'])
            ->groupBy(fn ($line) => $line->lead_id . ':' . $line->product_id)
            ->map(fn ($lines) => $lines->pluck('order_date')->map(fn ($date) => Carbon::parse($date)->startOfDay())->all());

        $now = Carbon::now();

        return $shown->groupBy(fn (ProductSuggestion $row) => $row->lead_id . ':' . $row->product_id)
            ->map(function (Collection $set) use ($types, $answers, $direct, $orderDates, $window, $now) {
                $first  = $set->first();
                $answer = $answers[$first->lead_id][$first->product_id] ?? null;
                if ($answer && $answer->status === 'cleared') {
                    $answer = null;
                }

                $ordered  = $set->pluck('id')->contains(fn ($id) => $direct->has($id));
                $pitched  = $ordered || ($answer && in_array($answer->status, RecommendationFeedback::PITCHED, true));
                $pitchAt  = $answer && in_array($answer->status, RecommendationFeedback::PITCHED, true) ? $answer->created_at : null;
                $boughtBy = null;
                if ($ordered) {
                    $boughtBy = 'direct';
                } elseif ($pitchAt) {
                    $from  = $pitchAt->copy()->startOfDay();
                    $until = $from->copy()->addDays($window);
                    foreach ($orderDates[$first->lead_id . ':' . $first->product_id] ?? [] as $date) {
                        if ($date->gte($from) && $date->lte($until)) {
                            $boughtBy = 'window';
                            break;
                        }
                    }
                }

                return [
                    'lead_id'    => (int) $first->lead_id,
                    'product_id' => (int) $first->product_id,
                    'type'       => (string) ($types[$first->lead_id] ?? ''),
                    'answer'     => $answer?->status,
                    'reason'     => $answer?->reason,
                    'pitched'    => $pitched,
                    'pitched_at' => $pitchAt,
                    'purchased'  => $pitched ? $boughtBy : null,
                    // A pitch whose window is over, or that was already bought: it can be counted either way.
                    'settled'    => $pitched && ($boughtBy !== null || ($pitchAt !== null && $pitchAt->copy()->addDays($window)->lte($now))),
                ];
            })
            ->values();
    }

    /** The funnel and the rates for a set of rows. */
    private function totals(Collection $rows): array
    {
        $suggested  = $rows->count();
        $answered   = $rows->filter(fn ($row) => $row['answer'] !== null || $row['pitched'])->count();
        $pitched    = $rows->where('pitched', true)->count();
        $interested = $rows->where('answer', 'interested')->count();
        $notFit     = $rows->where('answer', 'not_applicable')->count();
        $settled    = $rows->where('settled', true);
        $purchased  = $rows->whereNotNull('purchased')->count();
        $rate       = fn (int $part, int $whole) => $whole > 0 ? round($part / $whole, 3) : null;

        return [
            'suggested'      => $suggested,
            'answered'       => $answered,
            'pitched'        => $pitched,
            'interested'     => $interested,
            'not_applicable' => $notFit,
            'follow_up'      => $rows->where('answer', 'follow_up')->count(),
            'purchased'      => $purchased,
            'direct'         => $rows->where('purchased', 'direct')->count(),
            'waiting'        => $pitched - $settled->count(),
            'pitch_rate'     => $rate($pitched, $suggested),
            'acceptance'     => $rate($pitched, $answered),
            'interest_rate'  => $rate($interested, $pitched),
            'not_applicable_rate' => $rate($notFit, $answered),
            'conversion'     => $rate($settled->whereNotNull('purchased')->count(), $settled->count()),
        ];
    }

    /** Why pitched products were turned down: each reason's count, Already using as its own. */
    private function reasons(Collection $rows): array
    {
        $labels = RecommendationFeedback::REASONS;
        $counts = [];
        foreach ($rows as $row) {
            if ($row['answer'] === 'not_interested') {
                $label          = $row['reason'] ? ($labels[$row['reason']] ?? $row['reason']) : 'No reason given';
                $counts[$label] = ($counts[$label] ?? 0) + 1;
            } elseif ($row['answer'] === 'already_using') {
                $counts['Already using a similar product'] = ($counts['Already using a similar product'] ?? 0) + 1;
            }
        }
        arsort($counts);
        $total = array_sum($counts);

        return array_map(fn ($label, $count) => ['label' => $label, 'count' => $count, 'share' => $total > 0 ? round($count / $total, 3) : 0], array_keys($counts), $counts);
    }

    /**
     * Patterns worth knowing about, product by product, once it has been
     * answered often enough to tell.
     *
     * @return array<int, array{product_id: int, name: string, kind: string, title: string, detail: string}>
     */
    private function improve(Collection $byProduct, Collection $rows, array $flags, array $types): array
    {
        $min   = (int) ($flags['min_pitches'] ?? 5);
        $share = (float) ($flags['reason_share'] ?? 0.4);
        $out   = [];

        foreach ($byProduct as $product) {
            $set = $rows->where('product_id', $product['product_id']);

            if ($product['suggested'] >= 10 && $product['pitch_rate'] !== null && $product['pitch_rate'] < 0.2) {
                $out[] = $this->flag($product, 'rarely_pitched', 'Reps rarely pitch it', sprintf('Pitched at %d of %d outlets it was suggested to.', $product['pitched'], $product['suggested']));
            }
            if ($product['answered'] >= $min && $product['not_applicable_rate'] !== null && $product['not_applicable_rate'] >= $share) {
                $mostAt = $set->where('answer', 'not_applicable')->countBy('type')->sortDesc()->keys()->first();
                $where  = $mostAt !== null && $mostAt !== '' ? ' Most of them at ' . mb_strtolower($types[(int) $mostAt] ?? 'one type of outlet') . 's.' : '';
                $out[]  = $this->flag($product, 'fit', 'Reps often mark it Not applicable', sprintf('%d%% of answers say it doesn\'t fit the outlet.%s A clearer description helps Ronda work out what it is for.', round($product['not_applicable_rate'] * 100), $where));
            }
            if ($product['pitched'] < $min) {
                continue;
            }

            $turned  = $set->filter(fn ($row) => in_array($row['answer'], RecommendationFeedback::HIDES, true));
            $reasons = $turned->map(fn ($row) => $row['answer'] === 'already_using' ? 'has_supplier' : ($row['reason'] ?? 'none'))->countBy();
            $top     = $reasons->sortDesc()->keys()->first();
            if ($turned->count() > 0 && $top !== null && $top !== 'none' && $reasons[$top] / $turned->count() >= $share) {
                $pct    = round($reasons[$top] / $turned->count() * 100);
                $mostAt = $turned->filter(fn ($row) => ($row['answer'] === 'already_using' ? 'has_supplier' : $row['reason']) === $top)->countBy('type')->sortDesc()->keys()->first();
                $where  = $mostAt !== null && $mostAt !== '' ? ' Most of them at ' . mb_strtolower($types[(int) $mostAt] ?? 'one type of outlet') . 's.' : '';

                $out[] = match ($top) {
                    'too_expensive' => $this->flag($product, 'price', 'Often too expensive', "{$pct}% of turn-downs say it is too expensive.{$where}"),
                    'no_demand'     => $this->flag($product, 'customers', 'Not enough demand', "{$pct}% of turn-downs say there isn't enough demand.{$where}"),
                    'has_supplier'  => $this->flag($product, 'supplier', 'Outlets already buy it elsewhere', "{$pct}% of turn-downs say they already have a supplier or a similar product.{$where}"),
                    default         => $this->flag($product, 'other', 'Turned down for other reasons', "{$pct}% of turn-downs give \"Other\". Ask the reps what they hear."),
                };
            }

            $settled = $set->where('settled', true);
            if ($product['interest_rate'] !== null && $product['interest_rate'] >= 0.5 && $settled->count() >= $min && ($product['conversion'] ?? 0) <= 0.2) {
                $out[] = $this->flag($product, 'follow_up', 'Follow up: interest is not turning into orders', sprintf('%d%% of pitches got interest, %d%% were ordered.', round($product['interest_rate'] * 100), round(($product['conversion'] ?? 0) * 100)));
            }
            if ($settled->count() >= $min && ($product['conversion'] ?? 0) >= 0.5) {
                $bestAt = $set->whereNotNull('purchased')->countBy('type')->sortDesc()->keys()->first();
                $out[]  = $this->flag($product, 'converts', 'Converts well' . ($bestAt ? ' at ' . mb_strtolower($types[(int) $bestAt] ?? 'outlet') . 's' : ''), sprintf('%d%% of pitches were ordered.', round($product['conversion'] * 100)));
            }
        }

        return $out;
    }

    private function flag(array $product, string $kind, string $title, string $detail): array
    {
        return ['product_id' => $product['product_id'], 'name' => $product['name'], 'kind' => $kind, 'title' => $title, 'detail' => $detail];
    }
}
