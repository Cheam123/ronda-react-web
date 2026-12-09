<?php

namespace App\Services\Recommendation\Knowledge;

use App\Models\Leads;
use App\Models\Order;
use App\Models\OrderLine;
use App\Services\Ai\ClaudeClient;
use App\Support\OutletLists;
use Illuminate\Support\Carbon;

/**
 * Asks Claude what opportunities an outlet may have, from what Ronda knows
 * about it: its type, main customers, the owner's goals, whether it is
 * halal-only, the places around it and the kinds of product it orders. No
 * name, address or location leaves the app, and Claude never sees the
 * catalogue: it describes needs in words, and Laravel ranks the products.
 */
final class OutletOpportunityWriter
{
    public const MAX_LINES = 4;

    private const SYSTEM = <<<'TXT'
        You describe the sales opportunities of a food and drink outlet for Ronda, the sales app of a
        drink-ingredient supplier in Malaysia. A sales rep reads your lines before a visit, and Ronda
        compares them with its products to decide what to suggest.

        Work only from the facts given. Describe possibilities, not certainties. Never name a product,
        brand or supplier: describe ingredient needs in words (for example "a dairy-free milk for
        lattes"). Keep every line short, plain British English, under 15 words.
        TXT;

    public function __construct(private ClaudeClient $claude)
    {
    }

    public function isConfigured(): bool
    {
        return $this->claude->isConfigured();
    }

    /**
     * @return array{profile: array, model: string, input_tokens: int, output_tokens: int}
     * @throws \RuntimeException when Claude is not set up or its answer can't be used
     */
    public function write(Leads $lead): array
    {
        $answer = $this->claude->json(trim(self::SYSTEM), $this->prompt($lead), self::schema());

        return [
            'profile'       => self::checked($answer['data']),
            'model'         => $answer['model'],
            'input_tokens'  => $answer['input_tokens'],
            'output_tokens' => $answer['output_tokens'],
        ];
    }

    /** Claude's answer, trimmed: one summary sentence and short, distinct lines. */
    public static function checked(array $data): array
    {
        $text  = fn ($value, int $max) => mb_substr(trim(preg_replace('/\s+/', ' ', (string) $value)), 0, $max);
        $lines = fn ($list, int $count) => array_slice(array_values(array_unique(array_filter(array_map(fn ($line) => $text($line, 160), (array) $list)))), 0, $count);

        return [
            'summary'         => $text($data['summary'] ?? '', 300) ?: null,
            'characteristics' => $lines($data['characteristics'] ?? [], 3),
            'opportunities'   => $lines($data['opportunities'] ?? [], self::MAX_LINES),
            'needs'           => $lines($data['needs'] ?? [], self::MAX_LINES),
        ];
    }

    /** What Claude is told about the outlet. */
    public function prompt(Leads $lead): string
    {
        $types     = \App\Helpers\Helper::getBusinessCategoryListing();
        $customers = OutletLists::groupLabels($lead->main_customers ?? []);
        $goals     = array_values(array_filter(array_map(fn ($goal) => Leads::GOALS[$goal] ?? null, $lead->improvement_goals ?? [])));

        $lines = [
            'The outlet:',
            '- Type: ' . ($types[(int) $lead->business_category] ?? 'not recorded'),
            '- Halal only: ' . ($lead->is_halal ? 'yes' : 'no'),
            '- Main customers, from the rep: ' . ($customers ? implode(', ', $customers) : 'not recorded'),
            '- What the owner wants: ' . ($goals ? implode(', ', $goals) : 'not recorded'),
        ];

        $area = $lead->areaProfile();
        if ($area !== null && ($area['types'] !== [] || ($area['competitors'] ?? null) !== null)) {
            $radius  = $area['radius'] ? ' within ' . ($area['radius'] >= 1000 ? round($area['radius'] / 1000, 1) . ' km' : $area['radius'] . ' m') : '';
            $lines[] = '- Around it' . $radius . ', from a map lookup of nearby places:';
            foreach ($area['types'] as $type) {
                $level   = $type['level'] === 'present' ? 'present' : 'some presence';
                $nearest = $type['nearest'] !== null ? ', nearest ' . (int) $type['nearest'] . ' m' : '';
                $lines[] = "  - {$type['customers']} ({$type['label']}): {$level}, {$type['count']} places{$nearest}";
            }
            if (($area['competitors'] ?? null) !== null) {
                $lines[] = '  - Other cafes and restaurants nearby: ' . (int) (is_array($area['competitors']) ? ($area['competitors']['count'] ?? 0) : $area['competitors']);
            }
        } else {
            $lines[] = '- Around it: not looked up yet';
        }

        $kinds   = $this->orderedCategories($lead);
        $lines[] = '- Kinds of ingredient they ordered from us in the last 6 months: ' . ($kinds ? implode(', ', $kinds) : 'none yet');

        return implode("\n", $lines) . "\n\n" . implode("\n", [
            'Write:',
            '- summary: one sentence on what kind of outlet this is and who it serves.',
            '- characteristics: up to 3 short lines on what stands out about it.',
            '- opportunities: up to ' . self::MAX_LINES . ' short lines, each a drink or business opportunity it may have.',
            '- needs: up to ' . self::MAX_LINES . ' short lines, each an ingredient need described in words.',
        ]);
    }

    /** @return string[] product categories on its confirmed orders in the last 180 days */
    private function orderedCategories(Leads $lead): array
    {
        return OrderLine::query()
            ->join('orders', 'orders.id', '=', 'order_lines.order_id')
            ->join('products', 'products.id', '=', 'order_lines.product_id')
            ->where('orders.lead_id', $lead->id)
            ->where('orders.status', Order::STATUS_CONFIRMED)
            ->whereNull('orders.deleted_at')
            ->where('orders.order_date', '>=', Carbon::now()->subDays(180)->toDateString())
            ->whereNotNull('products.category')
            ->distinct()
            ->orderBy('products.category')
            ->pluck('products.category')
            ->all();
    }

    private static function schema(): array
    {
        $list = ['type' => 'array', 'items' => ['type' => 'string']];

        return [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => ['summary', 'characteristics', 'opportunities', 'needs'],
            'properties'           => [
                'summary'         => ['type' => 'string'],
                'characteristics' => $list,
                'opportunities'   => $list,
                'needs'           => $list,
            ],
        ];
    }
}
