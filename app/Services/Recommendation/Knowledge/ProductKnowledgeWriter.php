<?php

namespace App\Services\Recommendation\Knowledge;

use App\Models\Product;
use App\Models\ProductKnowledge;
use App\Services\Ai\ClaudeClient;
use App\Support\OutletLists;

/**
 * Asks Claude what a product is for, from the details admin gave it, and
 * turns the answer into the product's knowledge. Claude can only pick outlet
 * types and customer groups from Ronda's own lists (the JSON schema says
 * so); anything else it returns is dropped here.
 *
 * Claude never sees an outlet here and never decides who gets the product:
 * it only describes the product. Halal comes from admin's field, never from
 * Claude.
 */
final class ProductKnowledgeWriter
{
    public const MAX_DRINKS = 6;
    public const MAX_USES = 4;

    private const SYSTEM = <<<'TXT'
        You write product knowledge for Ronda, the sales app of a drink-ingredient supplier in Malaysia.
        Sales reps use it to see which outlets (cafes, kiosks, restaurants, hotels and the like) a
        catalogue product suits and how an outlet could use it.

        Work only from the product details you are given and common trade knowledge about drink
        ingredients. Never invent specifications, certifications, brands, pack sizes or prices. The
        supplier decides whether a product is halal; that is not yours to judge.

        Pick outlet types and customer groups only from the lists you are given.
        Leave a list empty when nothing in it clearly fits. Write short, plain British English.
        TXT;

    public function __construct(private ClaudeClient $claude)
    {
    }

    public function isConfigured(): bool
    {
        return $this->claude->isConfigured();
    }

    /**
     * Claude's knowledge of the product, checked against Ronda's lists.
     *
     * @return array{knowledge: array, model: string, input_tokens: int, output_tokens: int}
     * @throws \RuntimeException when Claude is not set up or its answer can't be used
     */
    public function write(Product $product): array
    {
        $types  = OutletLists::outletTypes();
        $groups = OutletLists::customerGroups();

        $answer = $this->claude->json(
            trim(self::SYSTEM),
            $this->prompt($product, $types, $groups),
            $this->schema($types, $groups),
        );

        return [
            'knowledge'     => self::checked($answer['data'], $types, $groups),
            'model'         => $answer['model'],
            'input_tokens'  => $answer['input_tokens'],
            'output_tokens' => $answer['output_tokens'],
        ];
    }

    /**
     * Claude's answer as knowledge: labels turned back into Ronda's keys,
     * anything not on a list dropped, every list cut to its size.
     *
     * @param array<int, string> $types outlet type id => label
     * @param array<string, string> $groups customer group => label
     */
    public static function checked(array $data, array $types, array $groups): array
    {
        $byLabel = fn (array $labels, array $picked) => array_values(array_unique(array_filter(array_map(
            fn ($label) => array_search(mb_strtolower(trim((string) $label)), array_map('mb_strtolower', $labels), true) ?: null,
            $picked
        ), fn ($key) => $key !== null)));
        $text = fn ($value, int $max) => mb_substr(trim(preg_replace('/\s+/', ' ', (string) $value)), 0, $max);

        $drinks = [];
        foreach ((array) ($data['drinks'] ?? []) as $drink) {
            $name = $text($drink['name'] ?? '', 60);
            if ($name !== '' && !in_array(mb_strtolower($name), array_map(fn ($d) => mb_strtolower($d['name']), $drinks), true)) {
                $drinks[] = ['name' => $name, 'non_halal' => (bool) ($drink['non_halal'] ?? false)];
            }
        }

        $uses = array_values(array_unique(array_filter(array_map(fn ($use) => $text($use, 40), (array) ($data['other_uses'] ?? [])))));

        return ProductKnowledge::normalise([
            'summary'         => $text($data['summary'] ?? '', 300) ?: null,
            'drinks'          => array_slice($drinks, 0, self::MAX_DRINKS),
            'other_uses'      => array_slice($uses, 0, self::MAX_USES),
            'outlet_types'    => $byLabel($types, (array) ($data['outlet_types'] ?? [])),
            'customer_groups' => $byLabel($groups, (array) ($data['customer_groups'] ?? [])),
        ]);
    }

    private function prompt(Product $product, array $types, array $groups): string
    {
        $facts = array_filter([
            'Name'        => $product->name,
            'Category'    => $product->category,
            'Sold per'    => $product->unit,
            'Price'       => 'RM ' . number_format((float) $product->unit_price, 2) . ($product->unit ? " per {$product->unit}" : ''),
            'Description' => trim((string) $product->description) ?: null,
        ]);

        $lines = ['The product, as the supplier\'s admin entered it:'];
        foreach ($facts as $label => $value) {
            $lines[] = "- {$label}: {$value}";
        }

        return implode("\n", $lines) . "\n\n" . implode("\n", [
            'Write its product knowledge:',
            '- summary: one or two sentences on what it is and what an outlet uses it for.',
            '- drinks: up to ' . self::MAX_DRINKS . ' drinks a Malaysian cafe, kiosk or kopitiam could make with it, most common first. Set non_halal to true when the drink usually contains alcohol or another non-halal ingredient.',
            '- other_uses: up to ' . self::MAX_USES . ' short uses that are not drink names (for example "cheese foam" or "drizzle"), or none.',
            '- outlet_types: the outlet types that would order it regularly. Choose from: ' . implode('; ', $types) . '.',
            '- customer_groups: the customers whose drinks it suits. Choose from: ' . implode('; ', $groups) . '.',
        ]);
    }

    private function schema(array $types, array $groups): array
    {
        $pick = fn (array $values) => $values === []
            ? ['type' => 'array', 'items' => ['type' => 'string']]
            : ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_values($values)]];

        return [
            'type'                 => 'object',
            'additionalProperties' => false,
            'required'             => ['summary', 'drinks', 'other_uses', 'outlet_types', 'customer_groups'],
            'properties'           => [
                'summary'         => ['type' => 'string'],
                'drinks'          => [
                    'type'  => 'array',
                    'items' => [
                        'type'                 => 'object',
                        'additionalProperties' => false,
                        'required'             => ['name', 'non_halal'],
                        'properties'           => ['name' => ['type' => 'string'], 'non_halal' => ['type' => 'boolean']],
                    ],
                ],
                'other_uses'      => ['type' => 'array', 'items' => ['type' => 'string']],
                'outlet_types'    => $pick($types),
                'customer_groups' => $pick($groups),
            ],
        ];
    }
}
