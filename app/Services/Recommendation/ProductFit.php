<?php

namespace App\Services\Recommendation;

use App\Services\Recommendation\Knowledge\Embedder;

/**
 * Which catalogue products fit an outlet, best first, each with why and how
 * the outlet could use it. This is Laravel's scoring and ranking: Claude
 * describes products and outlets beforehand, but never ranks anything here,
 * and nothing here calls Claude or the embedding model.
 *
 * A product can be suggested when it is active, has knowledge, the outlet
 * hasn't ordered it lately, the rep hasn't turned it down there lately, and
 * it is halal when the outlet only stocks halal.
 *
 * Its fit is the weighted average of the parts that are known; a part that
 * isn't known (no main customers, no area profile, no vectors) is left out
 * rather than counted as a miss.
 *
 *   match      how close the product's knowledge is to the outlet's
 *              opportunity profile: the best cosine between the product's
 *              vector and the vectors of the outlet's opportunity and need
 *              lines, scaled across this outlet's products (the closest 1,
 *              the furthest 0)
 *   type       the outlet's type is one the product suits
 *   customers  the rep's main customers and the product's overlap
 *   area       how well the product suits the customer groups around the
 *              outlet (Amazon Location's nearby places), weighted by their
 *              shares of the places
 *
 * A product needs known parts worth at least min_coverage of the weights,
 * and a fit of at least min_score (config sets both to 0, so any known part
 * is enough and the list is always filled).
 *
 * Plain PHP with no database, so the rules can be tested on their own.
 */
final class ProductFit
{
    /** The order a suggestion's reasons are listed in: Claude's reading of the outlet first, the outlet type last. */
    public const REASON_ORDER = ['match', 'customers', 'area', 'type'];

    /**
     * @param array{min_score?: float, strong_score?: float, min_coverage?: float, match_reason?: float, weights?: array<string, float>} $settings
     * @param array{types?: array<int, string>, groups?: array<string, string>} $labels
     */
    public function __construct(private array $settings = [], private array $labels = [])
    {
    }

    /**
     * @param array{type: ?int, customers: string[], halal_only: bool, area?: array, opportunity?: array<int, array{line: string, vector: float[]}>} $outlet
     * @param array<int, array> $products every product with knowledge, as ProductSuggestions::productFacts() gives it
     * @param int[] $hidden products the rep turned down here lately
     * @param int[] $bought products the outlet has ordered lately
     * @return array<int, array> every product that fits, best first
     */
    public function rank(array $outlet, array $products, array $hidden = [], array $bought = []): array
    {
        $hidden   = array_flip($hidden);
        $bought   = array_flip($bought);
        $eligible = array_values(array_filter($products, fn (array $product) => $this->eligible($product, $outlet, $hidden, $bought)));
        $matches  = $this->matches($eligible, $outlet['opportunity'] ?? []);

        $suggestions = [];
        foreach ($eligible as $product) {
            $parts = [];
            $why   = [];

            if (isset($matches[$product['id']])) {
                $parts['match'] = $matches[$product['id']]['score'];
                if ($parts['match'] >= (float) ($this->settings['match_reason'] ?? 0.75)) {
                    $why['match'][] = 'Fits what Ronda sees: ' . self::sentence($matches[$product['id']]['line']);
                }
            }

            if ($outlet['type'] !== null && $product['outlet_types'] !== []) {
                $parts['type'] = in_array($outlet['type'], $product['outlet_types'], true) ? 1.0 : 0.0;
                if ($parts['type'] === 1.0) {
                    $why['type'][] = 'Suits a ' . mb_strtolower($this->label('types', $outlet['type'], 'outlet')) . ' like theirs';
                }
            }

            if ($outlet['customers'] !== [] && $product['customer_groups'] !== []) {
                $shared             = array_values(array_intersect($outlet['customers'], $product['customer_groups']));
                $parts['customers'] = count($shared) / min(count($outlet['customers']), count($product['customer_groups']));
                if ($shared !== []) {
                    $why['customers'][] = 'For their customers: ' . implode(', ', array_map(fn ($group) => $this->label('groups', $group, ucfirst($group)), $shared));
                }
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

            $score = $this->weighted($parts);
            if ($score < (float) ($this->settings['min_score'] ?? 0) || $this->coverage($parts) < (float) ($this->settings['min_coverage'] ?? 0)) {
                continue;
            }

            $suggestions[] = [
                'product_id'    => $product['id'],
                'name'          => $product['name'],
                'category'      => $product['category'],
                'description'   => $product['description'] ?? null,
                'score'         => round($score, 3),
                'level'         => $score >= (float) ($this->settings['strong_score'] ?? 0.8) ? 'strong' : 'possible',
                'parts'         => array_map(fn (float $part) => round($part, 3), $parts),
                'reasons'       => array_merge(...array_map(fn (string $part) => $why[$part] ?? [], self::REASON_ORDER)),
                'uses'          => self::uses($product, $outlet),
                'talking_point' => $this->talkingPoint($product, $why, $outlet),
                'unit'          => $product['unit'],
                'unit_price'    => round((float) $product['unit_price'], 2),
            ];
        }

        // Best first; the same score goes by name, never by id.
        usort($suggestions, fn ($a, $b) => [$b['score'], $a['name']] <=> [$a['score'], $b['name']]);

        return $suggestions;
    }

    private function eligible(array $product, array $outlet, array $hidden, array $bought): bool
    {
        if (!$product['is_active'] || isset($hidden[$product['id']]) || isset($bought[$product['id']])) {
            return false;
        }

        return !$outlet['halal_only'] || $product['is_halal'] === true;
    }

    /**
     * The match part for each product that has a vector: its best cosine
     * against the outlet's lines, scaled across these products so the
     * closest is 1 and the furthest 0, with the line it matched best. Empty
     * when the outlet has no vectors or fewer than two products can be
     * compared (nothing to tell apart).
     *
     * @param array<int, array{line: string, vector: float[]}> $lines
     * @return array<int, array{score: float, line: string}>
     */
    private function matches(array $products, array $lines): array
    {
        if ($lines === []) {
            return [];
        }

        $raw = [];
        foreach ($products as $product) {
            if (empty($product['vector'])) {
                continue;
            }
            $best = null;
            foreach ($lines as $line) {
                $cosine = Embedder::cosine($product['vector'], $line['vector']);
                if ($best === null || $cosine > $best['cosine']) {
                    $best = ['cosine' => $cosine, 'line' => $line['line']];
                }
            }
            $raw[$product['id']] = $best;
        }

        if (count($raw) < 2) {
            return [];
        }

        $values = array_column($raw, 'cosine');
        $low    = min($values);
        $spread = max($values) - $low;
        if ($spread < 1e-6) {
            return [];
        }

        return array_map(fn (array $best) => ['score' => ($best['cosine'] - $low) / $spread, 'line' => $best['line']], $raw);
    }

    /**
     * How the outlet could use it: up to three drinks it makes (none that
     * aren't halal for a halal-only outlet) and other uses those drinks don't
     * already name.
     *
     * @return array{drinks: string[], other: string[]}
     */
    private static function uses(array $product, array $outlet): array
    {
        $drinks = array_values(array_filter($product['drinks'], fn (array $drink) => !$outlet['halal_only'] || !$drink['non_halal']));
        $shown  = array_slice(array_column($drinks, 'name'), 0, 3);
        $named  = mb_strtolower(implode(' | ', $shown));
        $other  = array_values(array_filter($product['other_uses'], fn (string $use) => !str_contains($named, mb_strtolower($use))));

        return ['drinks' => $shown, 'other' => array_slice($other, 0, 4)];
    }

    /**
     * One line a rep could say, from the strongest evidence: built from facts
     * only, never a claim about quality or cost.
     */
    private function talkingPoint(array $product, array $why, array $outlet): string
    {
        $name = $product['name'];

        $drink = array_values(array_filter($product['drinks'], fn (array $drink) => !$outlet['halal_only'] || !$drink['non_halal']))[0]['name'] ?? null;
        if (isset($why['customers'])) {
            $groups = array_values(array_intersect($outlet['customers'], $product['customer_groups']));

            return sprintf('%s suits the %s who come to you%s.', $name, mb_strtolower($this->label('groups', $groups[0], $groups[0])), $drink ? ", in drinks like {$drink}" : '');
        }
        if (isset($why['area'])) {
            return sprintf('%s suits the people around your outlet%s.', $name, $drink ? ", in drinks like {$drink}" : '');
        }

        return sprintf('%s is a good fit for %s.', $name, $outlet['type'] !== null ? 'a ' . mb_strtolower($this->label('types', $outlet['type'], 'outlet')) . ' like yours' : 'outlets like yours');
    }

    /**
     * How well a product suits the customer groups around the outlet, and
     * the one it suits best as a reason. Null when nothing is known about the
     * area or who the product is for.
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
        $bestShare = 0.0;
        foreach ($shares as $kind => $share) {
            if (in_array((string) $kind, $product['customer_groups'], true)) {
                $sum += $share;
                if ($share > $bestShare) {
                    $best      = (string) $kind;
                    $bestShare = $share;
                }
            }
        }

        return [
            'score'  => $sum / array_sum($shares),
            'reason' => $best === null ? null : $this->areaReason($best, $area),
        ];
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

    /** The share of the weights that the known parts carry. */
    private function coverage(array $parts): float
    {
        $weights = $this->settings['weights'] ?? [];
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
    private function weighted(array $parts): float
    {
        $weights = $this->settings['weights'] ?? [];
        $sum     = 0.0;
        $total   = 0.0;

        foreach ($parts as $name => $value) {
            $weight = max(0.0, (float) ($weights[$name] ?? 1.0));
            $sum   += $weight * $value;
            $total += $weight;
        }

        return $total > 0 ? $sum / $total : 0.0;
    }

    /** "Add more iced fruit teas for students" from "add more iced fruit teas for students." */
    private static function sentence(string $line): string
    {
        $line = rtrim(trim($line), '.');

        return mb_strtoupper(mb_substr($line, 0, 1)) . mb_substr($line, 1);
    }

    /** "400 m" under a kilometre (to the nearest 10 m), "1.2 km" from there. */
    private static function distance(int $metres): string
    {
        if ($metres < 1000) {
            return ((int) round($metres / 10) * 10) . ' m';
        }

        $km = round($metres / 100) / 10;

        return ($km == floor($km) ? (string) (int) $km : number_format($km, 1)) . ' km';
    }

    private function label(string $set, int|string $key, string $fallback): string
    {
        return (string) ($this->labels[$set][$key] ?? $fallback);
    }
}
