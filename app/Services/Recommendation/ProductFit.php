<?php

namespace App\Services\Recommendation;

/**
 * Which catalogue products fit an outlet, best first, each with why, how the
 * outlet could use it and a starting monthly quantity. Rules only: no model
 * is trained and no AI is asked.
 *
 * A product can be suggested when it is active, the outlet hasn't ordered it
 * lately, the rep hasn't turned it down there lately, it is halal when the
 * outlet only stocks halal, and something is known about who or what it is
 * for (outlet types, uses, the menus it suits or the drinks it goes into).
 *
 * Its fit is the weighted average of the parts that are known; a part that
 * isn't known (no menu yet, no main customers, nothing about the area) is
 * left out rather than counted as a miss. Each product group (drink
 * ingredients, food ingredients, consumables) weighs the parts its own way.
 *
 *   type       the outlet's type is one the product suits
 *   menu       1 when an item on the menu uses it; 0.75 when the menu has
 *              what it suits as a whole (iced drinks for straws) or it goes
 *              with a product they already order; 0.5 when it would add a
 *              drink next to a kind they already sell; 0 otherwise. Known with
 *              a menu, or when it goes with something they order.
 *   customers  the rep's main customers and the product's overlap
 *   price      the outlet's price level against the product's; one step apart
 *              is half. A product with no price level suits any.
 *   needs      what the owner told the rep: the average of the checks below
 *   area       how well the product suits the area types around the outlet
 *              (Amazon Location's nearby places): for each type, the share of
 *              checks it passes, averaged by the types' shares of the places.
 *              Known only for a product tagged with customer groups: one for
 *              anyone says nothing about who is around.
 *
 * A product needs known parts worth at least min_coverage of its group's
 * weights: the outlet type alone is not enough to suggest anything.
 *
 * The needs checks, one per answer the rep gave:
 *
 *   best sellers           it goes into a kind of drink that sells best there
 *                          (left out when the owner wants to expand the menu or
 *                          improve their drinks, which judge that themselves)
 *   Expand the menu        the share of the kinds of drink it goes into that
 *                          the menu lacks (milk goes into everything, so little;
 *                          matcha powder into one kind, so all or nothing), or
 *                          for food, whether it adds something new
 *   Attract new customers  its share of the area's customer groups that aren't
 *                          among the outlet's main customers
 *   Increase average spend one price level above theirs (1), the same or two
 *                          above (0.5), below (0); at premium, premium is 1
 *   Reduce ingredient cost how cheap it is against the other products in its
 *                          category sold in the same unit
 *   Improve existing drinks it goes into what they already sell
 *
 * Plain PHP with no database, so the rules can be tested on their own.
 */
final class ProductFit
{
    private const TIER_RANK = ['budget' => 0, 'mid_range' => 1, 'premium' => 2];

    /** The order a suggestion's reasons are listed in: what on their menu it goes into first, then what the owner said, the outlet type last. */
    public const REASON_ORDER = ['menu', 'needs', 'customers', 'area', 'price', 'type'];

    /** How a menu tag reads in a sentence: "the iced drinks on their menu". */
    private const MENU_TAG_PHRASES = [
        'drinks'      => 'drinks',
        'hot_drinks'  => 'hot drinks',
        'iced_drinks' => 'iced drinks',
        'espresso'    => 'espresso coffee',
        'food'        => 'food',
    ];

    /** Monthly quantities are worked out for an outlet of this many seats. */
    private const BASE_SEATS = 50;

    /**
     * Words that name a meat or seafood, in English and Malay, and the one
     * kind each means. A product named after one (Beef Patties) is not used in
     * a menu item named after another (Chicken Burger).
     */
    private const MEAT_WORDS = [
        'chicken' => 'chicken', 'ayam' => 'chicken',
        'beef'    => 'beef', 'daging' => 'beef', 'lembu' => 'beef',
        'pork'    => 'pork', 'babi' => 'pork', 'bacon' => 'pork', 'ham' => 'pork',
        'lamb'    => 'lamb', 'mutton' => 'lamb', 'kambing' => 'lamb',
        'fish'    => 'fish', 'ikan' => 'fish',
        'salmon'  => 'salmon', 'tuna' => 'tuna',
        'prawn'   => 'prawn', 'shrimp' => 'prawn', 'udang' => 'prawn',
        'duck'    => 'duck', 'itik' => 'duck', 'turkey' => 'turkey',
    ];

    /**
     * @param array{min_score?: float, strong_score?: float, weights?: array<string, array<string, float>>, price_levels?: array{budget_below?: float, premium_above?: float}, area_rules?: array<string, array{categories?: string[], tiers?: string[]}>} $settings
     * @param array{types?: array<int, string>, groups?: array<string, string>, tiers?: array<string, string>, categories?: array<string, string>, menu_tags?: array<string, string>} $labels
     */
    public function __construct(private array $settings = [], private array $labels = [])
    {
    }

    /**
     * @param array{type: ?int, customers: string[], halal_only: bool, seats: ?int, segment: ?string, best_sellers?: string[], goals?: string[], typical_price?: ?float, area?: array} $outlet
     * @param array{known: bool, drinks: int[], lines: string[], price_level: ?string} $menu
     *        drinks: drink ids on the menu; lines: every row on it, as read
     * @param array<int, array> $products every product, as ProductSuggestions::productFacts() gives it
     * @param array<int, array{name: string, category: ?string, serve: ?string}> $drinks every active drink by id
     * @param int[] $hidden products the rep turned down here lately
     * @param int[] $bought products the outlet has ordered lately
     * @return array<int, array> every product that fits, best first
     */
    public function rank(array $outlet, array $menu, array $products, array $drinks, array $hidden = [], array $bought = []): array
    {
        $hidden = array_flip($hidden);
        $bought = array_flip($bought);
        $level  = $menu['price_level']
            ?? self::priceLevel($outlet['typical_price'] ?? null, $this->settings['price_levels'] ?? [])
            ?? $outlet['segment']
            ?? null;

        $menuInfo = $this->readMenu($menu, $drinks);
        $names    = array_column($products, 'name', 'id');
        $cheap    = self::cheapness($products);

        $suggestions = [];
        foreach ($products as $product) {
            if (!$this->eligible($product, $outlet, $hidden, $bought)) {
                continue;
            }

            $parts = [];
            $why   = [];

            if ($outlet['type'] !== null && $product['outlet_types'] !== []) {
                $parts['type'] = in_array($outlet['type'], $product['outlet_types'], true) ? 1.0 : 0.0;
                if ($parts['type'] === 1.0) {
                    $why['type'][] = 'Suits a ' . mb_strtolower($this->label('types', $outlet['type'], 'outlet')) . ' like theirs';
                }
            }

            $menuPart = $this->menuPart($product, $menuInfo, $bought, $names);
            if ($menuPart !== null) {
                $parts['menu'] = $menuPart['score'];
                if ($menuPart['reason'] !== null) {
                    $why['menu'][] = $menuPart['reason'];
                }
            }

            if ($outlet['customers'] !== [] && $product['customer_groups'] !== []) {
                $shared             = array_values(array_intersect($outlet['customers'], $product['customer_groups']));
                $parts['customers'] = count($shared) / min(count($outlet['customers']), count($product['customer_groups']));
                if ($shared !== []) {
                    $why['customers'][] = 'For their customers: ' . implode(', ', array_map(fn ($group) => $this->label('groups', $group, ucfirst($group)), $shared));
                }
            }

            if ($level !== null && isset(self::TIER_RANK[$level], self::TIER_RANK[$product['price_tier'] ?? ''])) {
                $steps          = abs(self::TIER_RANK[$level] - self::TIER_RANK[$product['price_tier']]);
                $parts['price'] = $steps === 0 ? 1.0 : ($steps === 1 ? 0.5 : 0.0);
                if ($steps === 0) {
                    $why['price'][] = 'Fits their ' . mb_strtolower($this->label('tiers', $level, $level)) . ' prices';
                }
            }

            $needs = $this->needsPart($product, $outlet, $menuInfo, $level, $cheap[$product['id']] ?? null);
            if ($needs !== null) {
                $parts['needs'] = $needs['score'];
                $why['needs']   = $needs['reasons'];
            }

            $area = $this->areaPart($product, $outlet['area'] ?? []);
            if ($area !== null) {
                $parts['area'] = $area['score'];
                if ($area['reason'] !== null) {
                    $why['area'][] = $area['reason'];
                }
            }

            if ($parts === []) {
                continue;
            }

            $score = $this->weighted($parts, $product['group']);
            if ($score < (float) ($this->settings['min_score'] ?? 0.5) || $this->coverage($parts, $product['group']) < (float) ($this->settings['min_coverage'] ?? 0.4)) {
                continue;
            }

            $quantity = self::quantity($product['base_monthly_qty'] ?? null, $outlet['seats']);
            $reasons  = array_merge(...array_map(fn (string $part) => $why[$part] ?? [], self::REASON_ORDER));

            $suggestions[] = [
                'product_id'    => $product['id'],
                'name'          => $product['name'],
                'category'      => $product['category'],
                'group'         => $product['group'],
                'description'   => $product['description'] ?? null,
                'score'         => round($score, 3),
                'level'         => $score >= (float) ($this->settings['strong_score'] ?? 0.8) ? 'strong' : 'possible',
                'parts'         => array_map(fn (float $part) => round($part, 3), $parts),
                'reasons'       => $reasons,
                'uses'          => $this->uses($product, $menuInfo, $outlet['halal_only'], $menuPart['on_menu'] ?? []),
                'goes_with'     => array_values(array_filter(array_map(fn ($id) => $names[$id] ?? null, array_slice($product['complements'], 0, 3)))),
                'talking_point' => $this->talkingPoint($product, $why, $menuPart, $outlet),
                'unit'          => $product['unit'],
                'unit_price'    => round((float) $product['unit_price'], 2),
                'quantity'      => $quantity,
                'monthly_value' => $quantity === null ? null : round($quantity * (float) $product['unit_price'], 2),
            ];
        }

        // Best first; the same score goes by name, never by id.
        usort($suggestions, fn ($a, $b) => [$b['score'], $a['name']] <=> [$a['score'], $b['name']]);

        return $suggestions;
    }

    /** A category as a plural noun: "coffee beans", "syrups", but "frozen & protein products". */
    private static function kindOf(?string $category): string
    {
        $kind = mb_strtolower(trim((string) $category));

        return $kind === '' ? 'products' : (str_ends_with($kind, 's') ? $kind : $kind . ' products');
    }

    /** The price level a drink price points to, as for a menu's middle price; null for no price. */
    public static function priceLevel(?float $price, array $levels = []): ?string
    {
        if ($price === null) {
            return null;
        }

        return match (true) {
            $price < (float) ($levels['budget_below'] ?? 8)   => 'budget',
            $price > (float) ($levels['premium_above'] ?? 14) => 'premium',
            default                                           => 'mid_range',
        };
    }

    /** A starting monthly quantity scaled to the outlet's seats (never below half or above double the typical one). */
    public static function quantity(?float $typical, ?int $seats): ?float
    {
        $scale   = $seats ? min(2.0, max(0.5, $seats / self::BASE_SEATS)) : 1.0;
        $typical = (float) $typical;

        // No typical month on the product: no guess, the rep picks the amount.
        return $typical > 0 ? max(1.0, round($typical * $scale)) : null;
    }

    private function eligible(array $product, array $outlet, array $hidden, array $bought): bool
    {
        if (!$product['is_active'] || isset($hidden[$product['id']]) || isset($bought[$product['id']])) {
            return false;
        }
        if ($outlet['halal_only'] && $product['is_halal'] !== true) {
            return false;
        }

        // Nothing to judge it on: an admin hasn't said who or what it is for.
        return $product['outlet_types'] !== [] || $product['applications'] !== [] || $product['menu_tags'] !== [] || $product['drinks'] !== [];
    }

    /**
     * What the menu shows, once: its drinks, their kinds and how they are
     * served, every row's words, and whether it has food.
     */
    private function readMenu(array $menu, array $drinks): array
    {
        $onMenu = [];
        $kinds  = [];
        $serves = [];
        foreach ($menu['drinks'] as $id) {
            if (!isset($drinks[$id])) {
                continue;
            }
            $onMenu[$id] = $drinks[$id]['name'];
            if ($drinks[$id]['category'] !== null) {
                $kinds[$drinks[$id]['category']] = ($kinds[$drinks[$id]['category']] ?? 0) + 1;
            }
            $serves[$drinks[$id]['serve'] ?? 'either'] = true;
        }

        $lines = [];
        $food  = false;
        foreach ($menu['lines'] as $line) {
            $words = self::words($line);
            if ($words === []) {
                continue;
            }
            $lines[] = ['text' => self::rowName($line), 'words' => $words];
            $food    = $food || array_intersect($words, self::FOOD_WORDS) !== [];
        }

        $known = $menu['known'] && ($onMenu !== [] || $lines !== []);

        return [
            'known'  => $known,
            'drinks' => $onMenu,
            'kinds'  => $kinds,
            'lines'  => $lines,
            'tags'   => [
                'drinks'      => $onMenu !== [],
                'hot_drinks'  => isset($serves['hot']) || isset($serves['either']),
                'iced_drinks' => isset($serves['iced']) || isset($serves['either']),
                'espresso'    => isset($kinds['coffee']) || isset($kinds['flavoured_coffee']),
                'food'        => $food,
            ],
        ];
    }

    /**
     * The menu part, with its reason and the menu items it supports. Null
     * when no menu is known and it goes with nothing they order.
     *
     * @return array{score: float, reason: ?string, on_menu: string[], kind: string, extends: ?array{drink: string, kind: string}}|null
     */
    private function menuPart(array $product, array $menu, array $bought, array $names): ?array
    {
        $onMenu = [];
        if ($menu['known']) {
            foreach ($product['drinks'] as $drink) {
                if (isset($menu['drinks'][$drink['id']])) {
                    $onMenu[] = $drink['name'];
                }
            }
            foreach ($menu['lines'] as $line) {
                if ($this->usedIn($product, $line['words']) && !in_array($line['text'], $onMenu, true)) {
                    $onMenu[] = $line['text'];
                }
            }
        }

        if ($onMenu !== []) {
            return [
                'score'   => 1.0,
                'reason'  => sprintf('Their menu has %s, which %s it', self::listNames(array_slice($onMenu, 0, 2)), count($onMenu) === 1 ? 'uses' : 'use'),
                'on_menu' => $onMenu,
                'kind'    => 'uses',
                'extends' => null,
            ];
        }

        if ($menu['known']) {
            foreach ($product['menu_tags'] as $tag) {
                if ($menu['tags'][$tag] ?? false) {
                    return [
                        'score'   => 0.75,
                        'reason'  => 'Needed for the ' . (self::MENU_TAG_PHRASES[$tag] ?? $tag) . ' on their menu',
                        'on_menu' => [],
                        'kind'    => 'tags',
                        'extends' => null,
                    ];
                }
            }
        }

        $partner = array_values(array_filter($product['complements'], fn ($id) => isset($bought[$id])))[0] ?? null;
        if ($partner !== null) {
            return [
                'score'   => 0.75,
                'reason'  => 'Goes with ' . ($names[$partner] ?? 'a product') . ', which they already order',
                'on_menu' => [],
                'kind'    => 'goes_with',
                'extends' => null,
            ];
        }

        if (!$menu['known']) {
            return null;
        }

        foreach ($product['drinks'] as $drink) {
            if ($drink['category'] !== null && isset($menu['kinds'][$drink['category']])) {
                $kind = $this->kindName($drink['category']);

                return [
                    'score'   => 0.5,
                    'reason'  => "Could add {$drink['name']} next to their {$kind} drinks",
                    'on_menu' => [],
                    'kind'    => 'extends',
                    'extends' => ['drink' => $drink['name'], 'kind' => $kind],
                ];
            }
        }

        return ['score' => 0.0, 'reason' => null, 'on_menu' => [], 'kind' => 'none', 'extends' => null];
    }

    /**
     * How the outlet could use it: what on their menu it goes into, drinks it
     * makes that they don't sell yet, and what else it is used for.
     *
     * @return array{on_menu: string[], new_drinks: string[], other: string[]}
     */
    private function uses(array $product, array $menu, bool $halalOnly, array $onMenu): array
    {
        $kinds  = $menu['kinds'];
        $drinks = array_values(array_filter(
            $product['drinks'],
            fn (array $drink) => !isset($menu['drinks'][$drink['id']]) && (!$halalOnly || $drink['is_halal']),
        ));
        // Drinks of a kind they already sell first: the easiest to add.
        usort($drinks, fn ($a, $b) => [isset($kinds[$b['category'] ?? '']), $a['name']] <=> [isset($kinds[$a['category'] ?? '']), $b['name']]);

        // What else it is used for: the uses no item on their menu already names.
        $other = array_values(array_filter(
            $product['applications'],
            fn (string $use) => array_filter($onMenu, fn (string $item) => $this->usesWord([$use], self::words($item))) === [],
        ));

        return [
            'on_menu'    => array_slice($onMenu, 0, 4),
            'new_drinks' => array_slice(array_column($drinks, 'name'), 0, 3),
            'other'      => array_slice($other, 0, 4),
        ];
    }

    /**
     * One line a rep could say, from the strongest reason: built from facts
     * only, never a claim about quality or cost.
     */
    private function talkingPoint(array $product, array $why, ?array $menuPart, array $outlet): string
    {
        $name = $product['name'];

        if (($menuPart['kind'] ?? null) === 'uses') {
            return sprintf('Since you already serve %s, %s could go straight into it.', $menuPart['on_menu'][0], $name);
        }
        if (($menuPart['kind'] ?? null) === 'extends') {
            return sprintf('With %s you could add %s next to your %s drinks.', $name, $menuPart['extends']['drink'], $menuPart['extends']['kind']);
        }
        if (($menuPart['kind'] ?? null) === 'goes_with') {
            return sprintf('%s goes well with what you already order from us.', $name);
        }
        if (($menuPart['kind'] ?? null) === 'tags') {
            $tag = array_values(array_filter($product['menu_tags'], fn ($tag) => isset(self::MENU_TAG_PHRASES[$tag])))[0] ?? null;

            return sprintf('With %s on your menu, %s is an easy add to your next order.', self::MENU_TAG_PHRASES[$tag] ?? 'drinks', $name);
        }
        if (isset($why['customers'])) {
            $groups = array_values(array_intersect($outlet['customers'], $product['customer_groups']));

            return sprintf('%s suits the %s who come to you.', $name, mb_strtolower($this->label('groups', $groups[0], $groups[0])));
        }
        if (isset($why['area'])) {
            return sprintf('%s suits the people around your outlet.', $name);
        }

        return sprintf('%s is a good fit for %s.', $name, $outlet['type'] !== null ? 'a ' . mb_strtolower($this->label('types', $outlet['type'], 'outlet')) . ' like yours' : 'outlets like yours');
    }

    /**
     * How well a product meets what the owner told the rep, averaged over the
     * checks that can be made. Null when the rep recorded none, or none can
     * be checked for this product.
     *
     * @return array{score: float, reasons: string[]}|null
     */
    private function needsPart(array $product, array $outlet, array $menu, ?string $level, ?float $cheap): ?array
    {
        $sellers = array_values($outlet['best_sellers'] ?? []);
        $goals   = array_values($outlet['goals'] ?? []);
        $kinds   = array_values(array_unique(array_filter(array_column($product['drinks'], 'category'))));
        $checks  = [];

        if ($sellers !== [] && $kinds !== [] && array_intersect($goals, ['expand_menu', 'improve_drinks']) === []) {
            $hit      = array_values(array_intersect($kinds, $sellers));
            $checks[] = ['score' => $hit !== [] ? 1.0 : 0.0, 'reason' => $hit !== [] ? 'Goes into their best sellers: ' . $this->kindName($hit[0]) : null];
        }

        foreach ($goals as $goal) {
            $checks[] = match ($goal) {
                'expand_menu'     => $this->widensMenu($product, $kinds, $sellers, $menu),
                'new_customers'   => $this->drawsNewCustomers($product, $outlet),
                'average_spend'   => $this->raisesSpend($product, $level),
                'ingredient_cost' => $cheap === null ? null : ['score' => $cheap, 'reason' => $cheap >= 0.75 ? 'One of the cheaper ' . self::kindOf($product['category'] ?? null) . ' we sell' : null],
                'improve_drinks'  => $this->improvesDrinks($product, $kinds, $sellers, $menu),
                default           => null,
            };
        }

        $checks = array_values(array_filter($checks));
        if ($checks === []) {
            return null;
        }

        return [
            'score'   => array_sum(array_column($checks, 'score')) / count($checks),
            'reasons' => array_values(array_unique(array_filter(array_column($checks, 'reason')))),
        ];
    }

    /** Expand the menu: something the menu lacks (a kind of drink, or what it is used for). */
    private function widensMenu(array $product, array $kinds, array $sellers, array $menu): ?array
    {
        if ($kinds !== []) {
            if ($menu['known']) {
                $new   = array_values(array_filter($kinds, fn ($kind) => !isset($menu['kinds'][$kind])));
                $share = count($new) / count($kinds);

                return ['score' => $share, 'reason' => $share >= 0.5 ? 'Adds ' . $this->kindName($new[0]) . ' drinks, which their menu lacks' : null];
            }
            if ($sellers === []) {
                return null;
            }
            $new   = array_values(array_diff($kinds, $sellers));
            $share = count($new) / count($kinds);

            return ['score' => $share, 'reason' => $share >= 0.5 ? 'Adds ' . $this->kindName($new[0]) . ' drinks to widen the menu' : null];
        }

        if ($product['applications'] === [] || !$menu['known']) {
            return null;
        }
        foreach ($menu['lines'] as $line) {
            if ($this->usedIn($product, $line['words'])) {
                return ['score' => 0.0, 'reason' => null];
            }
        }

        return ['score' => 1.0, 'reason' => 'Adds ' . $product['applications'][0] . ' to their menu'];
    }

    /** Attract new customers: the product's share of the area's groups that aren't the outlet's main customers. */
    private function drawsNewCustomers(array $product, array $outlet): ?array
    {
        $shares = array_filter($outlet['area']['shares'] ?? [], fn ($share) => $share > 0);
        $new    = array_diff_key($shares, array_flip($outlet['customers']));
        if ($new === [] || $product['customer_groups'] === []) {
            return null;
        }

        $reached = array_intersect_key($new, array_flip($product['customer_groups']));
        arsort($reached);
        $names = array_map(fn ($group) => mb_strtolower($this->label('groups', $group, (string) $group)), array_slice(array_keys($reached), 0, 2));

        return [
            'score'  => array_sum($reached) / array_sum($new),
            'reason' => $names === [] ? null : 'Could bring in ' . self::listNames($names) . ' from nearby',
        ];
    }

    /** Increase average spend: one price level above theirs is best. */
    private function raisesSpend(array $product, ?string $level): ?array
    {
        if ($level === null || !isset(self::TIER_RANK[$level], self::TIER_RANK[$product['price_tier'] ?? ''])) {
            return null;
        }

        $step  = self::TIER_RANK[$product['price_tier']] - self::TIER_RANK[$level];
        $score = match (true) {
            $step === 1, $step === 0 && $level === 'premium' => 1.0,
            $step === 0, $step === 2                         => 0.5,
            default                                          => 0.0,
        };

        return [
            'score'  => $score,
            'reason' => $step === 1 ? 'A step up from their ' . mb_strtolower($this->label('tiers', $level, $level)) . ' prices, to raise spend' : null,
        ];
    }

    /** Improve existing drinks: it goes into what they already sell or sell most. */
    private function improvesDrinks(array $product, array $kinds, array $sellers, array $menu): ?array
    {
        if ($kinds !== [] && $sellers !== []) {
            $hit = array_values(array_intersect($kinds, $sellers));

            return ['score' => $hit !== [] ? 1.0 : 0.0, 'reason' => $hit !== [] ? 'Can improve the ' . $this->kindName($hit[0]) . ' drinks they sell most' : null];
        }
        if (!$menu['known']) {
            return null;
        }
        // The menu part already says what on their menu it goes into, so these give no reason of their own.
        if ($kinds !== []) {
            $hit = array_filter($kinds, fn ($kind) => isset($menu['kinds'][$kind]));

            return ['score' => $hit !== [] ? 1.0 : 0.0, 'reason' => null];
        }
        if ($product['applications'] === []) {
            return null;
        }
        foreach ($menu['lines'] as $line) {
            if ($this->usedIn($product, $line['words'])) {
                return ['score' => 1.0, 'reason' => null];
            }
        }

        return ['score' => 0.0, 'reason' => null];
    }

    /**
     * How well a product suits the area types around the outlet, and the one
     * it suits best as a reason. Null when nothing is known about the area.
     *
     * @return array{score: float, reason: ?string}|null
     */
    private function areaPart(array $product, array $area): ?array
    {
        $shares = array_filter($area['shares'] ?? [], fn ($share) => $share > 0);
        if ($shares === [] || $product['customer_groups'] === []) {
            return null;
        }

        $sum       = 0.0;
        $best      = null;
        $bestValue = 0.0;
        foreach ($shares as $kind => $share) {
            $fit  = $this->areaFit($product, (string) $kind);
            $sum += $share * $fit;
            if ($fit > 0 && $share * $fit > $bestValue) {
                $best      = (string) $kind;
                $bestValue = $share * $fit;
            }
        }

        return [
            'score'  => $sum / array_sum($shares),
            'reason' => $best === null ? null : $this->areaReason($best, $area),
        ];
    }

    /**
     * Share of the checks a product passes for one area type: its customers,
     * then the area rule's kinds of drink (for a product that goes into
     * drinks) and price levels, when the rule names any.
     */
    private function areaFit(array $product, string $kind): float
    {
        $rule   = $this->settings['area_rules'][$kind] ?? [];
        $kinds  = array_filter(array_column($product['drinks'], 'category'));
        $checks = [in_array($kind, $product['customer_groups'], true)];
        if (!empty($rule['categories']) && $kinds !== []) {
            $checks[] = array_intersect($kinds, $rule['categories']) !== [];
        }
        if (!empty($rule['tiers']) && ($product['price_tier'] ?? null) !== null) {
            $checks[] = in_array($product['price_tier'], $rule['tiers'], true);
        }

        return count(array_filter($checks)) / count($checks);
    }

    /** "Students nearby: 3 places within 1 km, the nearest 400 m away" */
    private function areaReason(string $kind, array $area): string
    {
        $who     = $this->label('groups', $kind, ucfirst($kind));
        $count   = (int) ($area['evidence'][$kind]['count'] ?? 0);
        $nearest = $area['evidence'][$kind]['nearest'] ?? null;
        $radius  = $area['radius'] ?? null;

        if ($count === 0) {
            return "{$who} nearby";
        }

        $text = sprintf('%s nearby: %d %s', $who, $count, $count === 1 ? 'place' : 'places');
        if ($radius !== null) {
            $text .= ' within ' . self::distance((int) $radius);
        }
        if ($nearest !== null) {
            $text .= ', the nearest ' . self::distance((int) $nearest) . ' away';
        }

        return $text;
    }

    /** The share of the group's weights that the known parts carry. */
    private function coverage(array $parts, string $group): float
    {
        $weights = $this->settings['weights'][$group] ?? [];
        $all     = array_sum(array_map(fn ($weight) => max(0.0, (float) $weight), $weights));
        if ($all <= 0) {
            return 1.0;
        }

        $known = 0.0;
        foreach (array_keys($parts) as $name) {
            $known += max(0.0, (float) ($weights[$name] ?? 0));
        }

        return $known / $all;
    }

    /** @param array<string, float> $parts */
    private function weighted(array $parts, string $group): float
    {
        $weights = $this->settings['weights'][$group] ?? [];
        $sum     = 0.0;
        $total   = 0.0;

        foreach ($parts as $name => $value) {
            $weight = max(0.0, (float) ($weights[$name] ?? 1.0));
            $sum   += $weight * $value;
            $total += $weight;
        }

        return $total > 0 ? $sum / $total : 0.0;
    }

    /**
     * How cheap each product is against the active products in its category
     * sold in the same unit: 1 the cheapest, 0 the dearest. Missing for a
     * product with nothing to compare with.
     *
     * @return array<int, float>
     */
    private static function cheapness(array $products): array
    {
        $groups = [];
        foreach ($products as $product) {
            if ($product['is_active'] && $product['category'] !== null) {
                $groups[$product['category'] . '|' . $product['unit']][$product['id']] = (float) $product['unit_price'];
            }
        }

        $cheap = [];
        foreach ($groups as $prices) {
            if (count($prices) < 2) {
                continue;
            }
            $min    = min($prices);
            $spread = max($prices) - $min;
            foreach ($prices as $id => $price) {
                $cheap[$id] = $spread > 0 ? 1 - ($price - $min) / $spread : 1.0;
            }
        }

        return $cheap;
    }

    /**
     * Whether a menu row is something the product goes into: one of its uses
     * names the row, and the row names no other meat than the product's own.
     *
     * @param string[] $rowWords
     */
    private function usedIn(array $product, array $rowWords): bool
    {
        if (!$this->usesWord($product['applications'], $rowWords)) {
            return false;
        }

        $own = self::meats(self::words((string) $product['name']));
        $row = self::meats($rowWords);

        return $own === [] || $row === [] || array_intersect($own, $row) !== [];
    }

    /**
     * @param string[] $words
     * @return string[] the kinds of meat or seafood the words name
     */
    private static function meats(array $words): array
    {
        return array_values(array_unique(array_filter(array_map(fn (string $word) => self::MEAT_WORDS[$word] ?? null, $words))));
    }

    /**
     * Whether a menu row names one of the product's uses: every word of the
     * use is in the row ("fish and chips" in "Fish & Chips Basket"), a plural
     * counting as the word.
     *
     * @param string[] $uses
     * @param string[] $rowWords
     */
    private function usesWord(array $uses, array $rowWords): bool
    {
        foreach ($uses as $use) {
            $words = array_diff(self::words($use), ['and']);
            if ($words !== [] && array_diff($words, $rowWords) === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * A row's words in lower case, plurals made singular ("croissants" ->
     * "croissant"), with prices and "&" left out.
     *
     * @return string[]
     */
    public static function words(string $text): array
    {
        $words = preg_split('/[^\p{L}0-9]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_filter($words, fn (string $word) => !preg_match('/^\d+([.,]\d+)?$/', $word) && $word !== 'rm');

        return array_values(array_unique(array_map(fn (string $word) => self::singular($word), $words)));
    }

    /** Only ever compared with words made singular the same way, so "fries" -> "frie" is fine. */
    private static function singular(string $word): string
    {
        if (mb_strlen($word) > 3 && str_ends_with($word, 's') && !str_ends_with($word, 'ss')) {
            return mb_substr($word, 0, -1);
        }

        return $word;
    }

    /** A menu row without its price: "Almond Croissant 9.50" -> "Almond Croissant". */
    private static function rowName(string $line): string
    {
        $name = trim((string) preg_replace('/\s*(rm)?\s*\d+([.,]\d{1,2})?\s*$/iu', '', $line));

        return $name !== '' ? $name : trim($line);
    }

    /**
     * Words that mark a menu line as food (MenuScanService::FOOD_WORDS, made
     * singular as words() makes them).
     */
    private const FOOD_WORDS = [
        'nasi', 'roti', 'toast', 'bread', 'bun', 'pau', 'cake', 'brownie', 'croissant', 'sandwich',
        'burger', 'frie', 'mee', 'noodle', 'rice', 'laksa', 'kuih', 'puff', 'waffle',
        'pancake', 'muffin', 'cookie', 'tart', 'pie', 'scone', 'bagel', 'pasta',
        'spaghetti', 'soup', 'salad', 'satay', 'curry', 'kari', 'goreng',
        'carbonara', 'lasagna', 'risotto', 'pizza', 'quiche', 'benedict', 'egg', 'omelette',
        'chicken', 'ayam', 'beef', 'daging', 'fish', 'ikan', 'lamb', 'mutton', 'kambing', 'prawn', 'udang',
        'sausage', 'bacon', 'steak', 'wing', 'nugget', 'hotdog', 'wrap', 'kebab',
        'burrito', 'taco', 'nacho', 'dumpling', 'dimsum', 'bao', 'ramen', 'udon', 'sushi',
        'bihun', 'kuey', 'teow', 'murtabak', 'rendang', 'porridge', 'bubur', 'fritter',
        'pastry', 'danish', 'brioche', 'focaccia', 'bruschetta', 'donut', 'doughnut',
        'cheesecake', 'tiramisu', 'macaron', 'croffle', 'granola', 'dessert',
    ];

    /** "400 m" under a kilometre (to the nearest 10 m), "1.2 km" from there. */
    private static function distance(int $metres): string
    {
        if ($metres < 1000) {
            return ((int) round($metres / 10) * 10) . ' m';
        }

        $km = round($metres / 100) / 10;

        return ($km == floor($km) ? (string) (int) $km : number_format($km, 1)) . ' km';
    }

    /** "fruit tea" */
    private function kindName(string $kind): string
    {
        return mb_strtolower($this->label('categories', $kind, str_replace('_', ' ', $kind)));
    }

    private function label(string $set, int|string $key, string $fallback): string
    {
        return (string) ($this->labels[$set][$key] ?? $fallback);
    }

    private static function listNames(array $names): string
    {
        return count($names) > 1 ? implode(', ', array_slice($names, 0, -1)) . ' and ' . end($names) : ($names[0] ?? '');
    }
}
