<?php

namespace App\Services\Recommendation;

use App\Helpers\Helper;
use App\Models\AreaRule;
use App\Models\Leads;
use App\Models\MenuScan;
use App\Models\MenuScanItem;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Product;
use App\Models\ProductSuggestion;
use App\Models\Recipe;
use App\Models\RecommendationFeedback;
use App\Models\SuggestionVersion;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Product suggestions for an outlet, from the database: gathers what is known
 * about the outlet and the catalogue, asks ProductFit (the rules) to rank the
 * products, saves the ones shown to a rep, and records the rep's answers.
 *
 * The suggestions are worked out fresh every time, so they follow the outlet:
 * a new menu, a purchase or an answer changes them straight away.
 */
final class ProductSuggestions
{
    private ?array $productFacts = null;
    private ?array $drinkFacts = null;
    private ?array $areaRules = null;

    /**
     * The outlet's suggestions for its page, the app or Ask Ronda.
     *
     * With $record, the first `limit` are saved as shown (ProductSuggestion),
     * so the rep's answers and later orders can be traced back to them.
     */
    public function forLead(Leads $lead, bool $record = false): array
    {
        $version = SuggestionVersion::current();
        $inputs  = $this->inputs($lead);
        $ranked  = self::spread($this->rank($inputs, $version), max(1, (int) $version->setting('limit')));
        $limit   = max(1, (int) $version->setting('limit'));
        $ids     = $record ? $this->record($lead, array_slice($ranked, 0, $limit), $inputs, $version) : [];
        $answers = RecommendationFeedback::answersFor($lead);
        $groups  = Product::GROUPS;

        $present = fn (array $item) => $item + [
            'suggestion_id' => $ids[$item['product_id']] ?? null,
            'level_label'   => $item['level'] === 'strong' ? 'Strong fit' : 'Possible fit',
            'group_label'   => $groups[$item['group']] ?? null,
            'answer'        => $answers['product_feedback'][$item['product_id']] ?? null,
            'reason'        => $answers['product_reasons'][$item['product_id']] ?? null,
            'note'          => $answers['product_notes'][$item['product_id']] ?? null,
        ];

        return [
            'suggestions'  => array_map($present, array_slice($ranked, 0, $limit)),
            'more'         => array_map($present, array_slice($ranked, $limit)),
            'version'      => $version->number(),
            'menu_scan_id' => $inputs['menu']['scan_id'],
            'based_on'     => $this->basedOn($inputs),
            'missing'      => $this->missing($lead, $inputs),
            'answers'      => $answers,
            'statuses'     => RecommendationFeedback::STATUSES,
            'reasons'      => RecommendationFeedback::REASONS,
        ];
    }

    /**
     * Keeps consumables from filling the first list: they suit nearly every
     * outlet, so at most top_consumables of them come before "Show more"
     * while other products can fill the first list (with too few others,
     * consumables fill the rest). Nothing is dropped; the others keep their
     * order after the first list.
     */
    public static function spread(array $ranked, int $limit): array
    {
        $cap   = (int) config('ife.recommendation.products.top_consumables', 1);
        $top   = [];
        $later = [];
        $count = 0;

        foreach ($ranked as $item) {
            if (count($top) < $limit && ($item['group'] !== 'consumable' || $count < $cap)) {
                $top[]  = $item;
                $count += $item['group'] === 'consumable' ? 1 : 0;
            } else {
                $later[] = $item;
            }
        }

        return array_merge($top, $later);
    }

    /**
     * Everything the rules need to know about one outlet.
     *
     * @return array{outlet: array, menu: array{known: bool, drinks: int[], lines: string[], price_level: ?string, scan_id: ?int}, hidden: int[], bought: int[], area_source: ?string}
     */
    public function inputs(Leads $lead): array
    {
        $settings = (array) config('ife.recommendation.products', []);

        $outlet = [
            'type'          => $lead->business_category !== null ? (int) $lead->business_category : null,
            // Who it serves, in the rep's words. What is around it is the area part, on its own.
            'customers'     => array_values($lead->main_customers ?? []),
            'best_sellers'  => array_values($lead->best_selling_kinds ?? []),
            'goals'         => array_values($lead->improvement_goals ?? []),
            'typical_price' => $lead->typical_drink_price,
            'area'          => $lead->areaForRanking(),
            'halal_only'    => (bool) $lead->is_halal,
            'seats'         => $lead->seats,
            'segment'       => $lead->segment,
        ];

        $since  = Carbon::now()->subDays((int) ($settings['hide_days'] ?? 90));
        $hidden = [];
        foreach (RecommendationFeedback::latestProductsByLead([$lead->id])[$lead->id] ?? [] as $productId => $row) {
            if (in_array($row->status, RecommendationFeedback::HIDES, true) && $row->created_at->gte($since)) {
                $hidden[] = (int) $productId;
            }
        }

        return [
            'outlet'      => $outlet,
            'menu'        => $this->menuFor($lead),
            'hidden'      => $hidden,
            'bought'      => $this->boughtBy([$lead->id], (int) ($settings['bought_days'] ?? 180))[$lead->id] ?? [],
            'area_source' => $lead->area_source,
        ];
    }

    /** Ranks every product for one outlet's inputs (see inputs()). */
    public function rank(array $inputs, ?SuggestionVersion $version = null, array $overrides = []): array
    {
        return $this->fit($version, $overrides)->rank(
            $inputs['outlet'],
            $inputs['menu'],
            $this->productFacts(),
            $this->drinkFacts(),
            $inputs['hidden'],
            $inputs['bought'],
        );
    }

    /** The rules with a version's settings; $overrides replaces any of them (a check tries draft weights). */
    public function fit(?SuggestionVersion $version = null, array $overrides = []): ProductFit
    {
        $version ??= SuggestionVersion::current();

        return new ProductFit(
            $overrides + [
                'weights'      => (array) $version->setting('weights'),
                'min_score'    => (float) $version->setting('min_score'),
                'strong_score' => (float) config('ife.recommendation.products.strong_score', 0.8),
                'min_coverage' => (float) config('ife.recommendation.products.min_coverage', 0.4),
                'price_levels' => (array) config('ife.recommendation.menu.price_levels', []),
                'area_rules'   => $this->areaRules ??= AreaRule::forRanking(),
            ],
            [
                'types'      => Helper::getBusinessCategoryListing(),
                'groups'     => Recipe::customerGroups(),
                'tiers'      => Recipe::PRICE_TIERS,
                'categories' => Recipe::CATEGORIES,
                'menu_tags'  => Product::MENU_TAGS,
            ],
        );
    }

    /**
     * The outlet's menu as the rules read it: the newest confirmed scan's
     * drinks and every row kept on it (food included), or an unknown menu.
     *
     * @return array{known: bool, drinks: int[], lines: string[], price_level: ?string, scan_id: ?int}
     */
    public function menuFor(Leads $lead): array
    {
        $scan = MenuScan::with('items')
            ->where('lead_id', $lead->id)
            ->where('status', MenuScan::STATUS_CONFIRMED)
            ->latest('id')
            ->first();

        if ($scan === null) {
            return ['known' => false, 'drinks' => [], 'lines' => [], 'price_level' => null, 'scan_id' => null];
        }

        $kept = $scan->items->where('kept', true);

        return [
            'known'       => true,
            'drinks'      => $kept->where('kind', MenuScanItem::KIND_MATCHED)->pluck('recipe_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all(),
            'lines'       => $kept->pluck('row_text')->map(fn ($text) => (string) $text)->values()->all(),
            'price_level' => $scan->price_level,
            'scan_id'     => $scan->id,
        ];
    }

    /**
     * Products each outlet ordered on confirmed orders within $days.
     *
     * @param int[] $leadIds
     * @return array<int, int[]> lead id => product ids
     */
    public function boughtBy(array $leadIds, int $days, ?Carbon $until = null): array
    {
        $until ??= Carbon::now();

        return OrderLine::query()
            ->join('orders', 'orders.id', '=', 'order_lines.order_id')
            ->whereIn('orders.lead_id', $leadIds)
            ->where('orders.status', Order::STATUS_CONFIRMED)
            ->whereNull('orders.deleted_at')
            ->where('orders.order_date', '>=', $until->copy()->subDays($days)->toDateString())
            ->where('orders.order_date', '<=', $until->toDateString())
            ->distinct()
            ->get(['orders.lead_id', 'order_lines.product_id'])
            ->groupBy('lead_id')
            ->map(fn ($rows) => $rows->pluck('product_id')->map(fn ($id) => (int) $id)->values()->all())
            ->all();
    }

    /**
     * Every product as the rules read it, loaded once. A product a drink goes
     * into takes outlet types and customers from its drinks when it has none
     * of its own; what it goes with counts both ways.
     */
    public function productFacts(): array
    {
        if ($this->productFacts !== null) {
            return $this->productFacts;
        }

        $products = Product::query()->orderBy('name')->get();

        // The drinks each product goes into: active drinks whose products are all on sale.
        $drinksOf = [];
        $tagsOf   = [];
        foreach (Recipe::active()->with('ingredients.product')->get() as $recipe) {
            if ($recipe->ingredients->isEmpty() || $recipe->ingredients->contains(fn ($ingredient) => !optional($ingredient->product)->is_active)) {
                continue;
            }
            $drink = [
                'id'       => $recipe->id,
                'name'     => $recipe->name,
                'category' => $recipe->category,
                'serve'    => $recipe->serve,
                'is_halal' => $recipe->isHalal(),
            ];
            foreach ($recipe->ingredients->pluck('product_id')->unique() as $productId) {
                $drinksOf[$productId][]         = $drink;
                $tagsOf[$productId]['types'][]  = array_map('intval', $recipe->outlet_types ?? []);
                $tagsOf[$productId]['groups'][] = array_values($recipe->customer_groups ?? []);
            }
        }

        $ids        = $products->pluck('id')->flip();
        $complement = [];
        foreach ($products as $product) {
            foreach ($product->complements ?? [] as $other) {
                if (isset($ids[(int) $other]) && (int) $other !== $product->id) {
                    $complement[$product->id][(int) $other] = true;
                    $complement[(int) $other][$product->id] = true;
                }
            }
        }

        // A drink tagged for no one suits anyone, so then the product does too.
        $fromDrinks = fn (array $lists) => in_array([], $lists, true) ? [] : array_values(array_unique(array_merge(...$lists)));

        return $this->productFacts = $products->map(function (Product $product) use ($drinksOf, $tagsOf, $complement, $fromDrinks) {
            $drinks = $drinksOf[$product->id] ?? [];
            $own    = fn (?array $list) => array_values(array_filter($list ?? [], fn ($value) => $value !== null && $value !== ''));

            return [
                'id'               => $product->id,
                'name'             => $product->name,
                'category'         => $product->category,
                'description'      => $product->description,
                'unit'             => $product->unit,
                'unit_price'       => (float) $product->unit_price,
                'base_monthly_qty' => $product->base_monthly_qty,
                'is_halal'         => $product->is_halal,
                'is_active'        => (bool) $product->is_active,
                'drinks'           => $drinks,
                'outlet_types'     => $own($product->outlet_types) !== [] ? array_map('intval', $own($product->outlet_types)) : ($drinks !== [] ? $fromDrinks($tagsOf[$product->id]['types']) : []),
                'customer_groups'  => $own($product->customer_groups) !== [] ? $own($product->customer_groups) : ($drinks !== [] ? $fromDrinks($tagsOf[$product->id]['groups']) : []),
                'price_tier'       => $product->price_tier ?: null,
                'applications'     => $own($product->applications),
                'menu_tags'        => $own($product->menu_tags),
                'complements'      => array_keys($complement[$product->id] ?? []),
                'group'            => Product::groupFor($product->category, $drinks !== [], $own($product->menu_tags) !== []),
            ];
        })->values()->all();
    }

    /** @return array<int, array{name: string, category: ?string, serve: ?string}> every active drink by id */
    public function drinkFacts(): array
    {
        return $this->drinkFacts ??= Recipe::active()->get(['id', 'name', 'category', 'serve'])
            ->mapWithKeys(fn (Recipe $recipe) => [$recipe->id => ['name' => $recipe->name, 'category' => $recipe->category, 'serve' => $recipe->serve]])
            ->all();
    }

    /**
     * Saves what was shown. The same product with the same fit under the same
     * version only moves last_shown_at; anything else is a new row, so a
     * record always says what the rep actually saw.
     *
     * @return array<int, int> product id => suggestion id
     */
    public function record(Leads $lead, array $shown, array $inputs, SuggestionVersion $version): array
    {
        if ($shown === []) {
            return [];
        }

        $now    = Carbon::now();
        $latest = ProductSuggestion::query()
            ->where('lead_id', $lead->id)
            ->whereIn('product_id', array_column($shown, 'product_id'))
            ->orderBy('id')
            ->get()
            ->keyBy('product_id');

        $ids = [];
        DB::transaction(function () use ($lead, $shown, $inputs, $version, $now, $latest, &$ids) {
            foreach (array_values($shown) as $index => $item) {
                $last = $latest->get($item['product_id']);
                if ($last !== null && $last->suggestion_version_id === $version->id && abs($last->score - $item['score']) < 0.0005) {
                    $last->forceFill(['last_shown_at' => $now])->saveQuietly();
                    $ids[$item['product_id']] = $last->id;
                    continue;
                }

                $ids[$item['product_id']] = ProductSuggestion::create([
                    'lead_id'               => $lead->id,
                    'product_id'            => $item['product_id'],
                    'suggestion_version_id' => $version->id,
                    'score'                 => $item['score'],
                    'rank'                  => min(255, $index + 1),
                    'parts'                 => $item['parts'],
                    'reasons'               => $item['reasons'],
                    'inputs'                => $this->inputsSnapshot($inputs),
                    'quantity'              => $item['quantity'],
                    'monthly_value'         => $item['monthly_value'],
                    'first_shown_at'        => $now,
                    'last_shown_at'         => $now,
                ])->id;
            }
        });

        return $ids;
    }

    /**
     * Saves a rep's answer about a product at an outlet, tied to the newest
     * suggestion of it there. A product answered from "Show more" is saved as
     * shown first, so every answer has the suggestion it was about.
     *
     * @param array{product_id: int, status: string, reason?: ?string, note?: ?string} $data validated input
     */
    public function answer(Leads $lead, User $user, array $data): RecommendationFeedback
    {
        $productId  = (int) $data['product_id'];
        $suggestion = ProductSuggestion::query()->where('lead_id', $lead->id)->where('product_id', $productId)->latest('id')->first();

        if ($suggestion === null && $data['status'] !== 'cleared') {
            $version = SuggestionVersion::current();
            $inputs  = $this->inputs($lead);
            $ranked  = $this->rank($inputs, $version);
            $index   = array_search($productId, array_column($ranked, 'product_id'), true);
            if ($index !== false) {
                $ids        = $this->record($lead, [$ranked[$index]], $inputs, $version);
                $suggestion = ProductSuggestion::find($ids[$productId] ?? 0);
                $suggestion?->forceFill(['rank' => min(255, $index + 1)])->saveQuietly();
            }
        }

        $note = trim((string) ($data['note'] ?? ''));

        return RecommendationFeedback::create([
            'lead_id'               => $lead->id,
            'product_id'            => $productId,
            'product_suggestion_id' => $suggestion?->id,
            'menu_scan_id'          => $suggestion?->inputs['menu_scan_id'] ?? null,
            'user_id'               => $user->id,
            'status'                => $data['status'],
            'reason'                => $data['status'] === 'not_interested' ? ($data['reason'] ?? null) : null,
            'note'                  => $data['status'] === 'cleared' || $note === '' ? null : mb_substr($note, 0, 500),
        ]);
    }

    /** What a suggestion was based on, kept with it. */
    private function inputsSnapshot(array $inputs): array
    {
        $outlet = $inputs['outlet'];

        return [
            'menu_scan_id' => $inputs['menu']['scan_id'],
            'price_level'  => $inputs['menu']['price_level']
                ?? ProductFit::priceLevel($outlet['typical_price'], (array) config('ife.recommendation.menu.price_levels', []))
                ?? $outlet['segment'],
            'area_source'  => $inputs['area_source'],
            'area_types'   => array_keys($outlet['area']['shares'] ?? []),
            'type'         => $outlet['type'],
            'customers'    => $outlet['customers'],
            'best_sellers' => $outlet['best_sellers'],
            'goals'        => $outlet['goals'],
            'seats'        => $outlet['seats'],
            'halal_only'   => $outlet['halal_only'],
            'bought'       => count($inputs['bought']),
        ];
    }

    /** @return string[] "their menu", "what the owner told you"… */
    private function basedOn(array $inputs): array
    {
        $outlet = $inputs['outlet'];

        return array_keys(array_filter([
            'their menu'               => $inputs['menu']['known'],
            'what the owner told you'  => $outlet['best_sellers'] !== [] || $outlet['goals'] !== [] || $outlet['typical_price'] !== null,
            'their main customers'     => $outlet['customers'] !== [],
            'the places around them'   => ($outlet['area']['shares'] ?? []) !== [],
            'what they already order'  => $inputs['bought'] !== [],
        ]));
    }

    /** @return string[] what would make the suggestions closer, most useful first */
    private function missing(Leads $lead, array $inputs): array
    {
        $outlet = $inputs['outlet'];

        return array_values(array_filter([
            $inputs['menu']['known'] ? null : 'No menu yet: scan it for a closer match.',
            $outlet['customers'] !== [] ? null : 'Add their main customers.',
            $outlet['best_sellers'] !== [] || $outlet['goals'] !== [] ? null : 'Record what the owner needs.',
            $lead->latitude !== null && $lead->longitude !== null ? null : 'Put the outlet on the map to see who is around it.',
        ]));
    }
}
