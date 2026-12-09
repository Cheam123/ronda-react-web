<?php

namespace App\Models;

use App\Support\OutletLists;
use Illuminate\Database\Eloquent\Model;

/**
 * What Ronda understands about a product, for product suggestions: the
 * drinks it makes, its other uses, and the outlet types and customer groups
 * it suits. Admin never sees or edits
 * it. Claude writes it from the admin's product details whenever those change
 * (source "claude"); until then a product has the starting knowledge from the
 * catalogue file (source "catalogue").
 *
 * The facts stay on the product (name, price, halal); everything here is an
 * inference about how it is used.
 *
 * @property array{summary: ?string, drinks: array<int, array{name: string, non_halal: bool}>, other_uses: string[], outlet_types: int[], customer_groups: string[]} $knowledge
 */
class ProductKnowledge extends Model
{
    protected $table = 'product_knowledge';

    public const SOURCE_CLAUDE    = 'claude';
    public const SOURCE_CATALOGUE = 'catalogue';

    protected $fillable = [
        'product_id', 'source', 'input_hash', 'model', 'knowledge', 'text',
        'embedding', 'embedding_model', 'generated_at', 'error',
    ];

    protected $casts = [
        'knowledge'    => 'array',
        'embedding'    => 'array',
        'generated_at' => 'datetime',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * A fingerprint of the product details Claude reads. Knowledge whose hash
     * differs (or has none) is out of date and is written again.
     */
    public static function inputHash(Product $product): string
    {
        return sha1(json_encode([
            trim((string) $product->name),
            trim((string) $product->category),
            trim((string) $product->unit),
            number_format((float) $product->unit_price, 2, '.', ''),
            trim((string) $product->description),
            $product->is_halal,
        ]));
    }

    /** The knowledge with every list present, whatever an older row stored. */
    public static function normalise(?array $knowledge): array
    {
        $knowledge ??= [];

        return [
            'summary'         => ($knowledge['summary'] ?? null) ?: null,
            'drinks'          => array_values(array_map(fn ($drink) => [
                'name'      => (string) ($drink['name'] ?? ''),
                'non_halal' => (bool) ($drink['non_halal'] ?? false),
            ], array_filter($knowledge['drinks'] ?? [], fn ($drink) => trim((string) ($drink['name'] ?? '')) !== ''))),
            'other_uses'      => array_values(array_filter(array_map('strval', $knowledge['other_uses'] ?? []))),
            'outlet_types'    => array_values(array_map('intval', $knowledge['outlet_types'] ?? [])),
            'customer_groups' => array_values(array_map('strval', $knowledge['customer_groups'] ?? [])),
        ];
    }

    /**
     * The text the embedding model reads for this product: who it is, what
     * it is for and how it is used, in plain sentences.
     */
    public static function passage(Product $product, array $knowledge): string
    {
        $knowledge = self::normalise($knowledge);
        $types     = OutletLists::typeLabels($knowledge['outlet_types']);
        $groups    = OutletLists::groupLabels($knowledge['customer_groups']);

        $lines = [trim($product->name . ($product->category ? ", {$product->category}" : '') . '.')];
        foreach ([
            $knowledge['summary'],
            trim((string) $product->description) ?: null,
            $knowledge['drinks'] ? 'Drinks it makes: ' . implode(', ', array_column($knowledge['drinks'], 'name')) . '.' : null,
            $knowledge['other_uses'] ? 'Also used for: ' . implode(', ', $knowledge['other_uses']) . '.' : null,
            $types ? 'Suits: ' . implode(', ', $types) . '.' : null,
            $groups ? 'For: ' . implode(', ', $groups) . '.' : null,
        ] as $line) {
            if ($line !== null && $line !== '') {
                $lines[] = $line;
            }
        }

        return implode(' ', $lines);
    }
}

