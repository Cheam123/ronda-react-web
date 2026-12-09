<?php

namespace Database\Seeders;

use App\Models\Product;
use App\Models\ProductKnowledge;
use App\Support\OutletLists;
use Illuminate\Database\Seeder;

/**
 * Adds the products in database/data/products.json that the catalogue doesn't
 * have yet, matched by name, and gives a product with no knowledge yet its
 * starting knowledge from the file (source "catalogue"). Never changes a
 * product's details or knowledge that is already there, so an admin's edits
 * and Claude's knowledge stay and it is safe to re-run.
 *
 *     php artisan db:seed --class=ProductCatalogueSeeder
 */
class ProductCatalogueSeeder extends Seeder
{
    /** @var string[] names added by the last run */
    public array $added = [];

    /** @var string[] names given starting knowledge by the last run */
    public array $known = [];

    public function __construct(private ?string $path = null)
    {
    }

    /** @return array<int, array{name: string, category: string, unit: string, unit_price: float, halal: bool, description?: string, knowledge?: array}> */
    public static function products(?string $path = null): array
    {
        $file = $path ?? database_path('data/products.json');

        return json_decode((string) file_get_contents($file), true)['products'] ?? [];
    }

    public function run()
    {
        $products = self::products($this->path);
        $existing = Product::withTrashed()->pluck('name')
            ->map(fn ($name) => mb_strtolower(trim($name)))
            ->flip();
        $next = (int) Product::withTrashed()->max('id') + 1;

        foreach ($products as $product) {
            if ($existing->has(mb_strtolower($product['name']))) {
                continue;
            }

            Product::create([
                'sku'         => sprintf('CAT-%05d', $next++),
                'name'        => $product['name'],
                'category'    => $product['category'],
                'unit'        => $product['unit'],
                'unit_price'  => $product['unit_price'],
                'is_halal'    => $product['halal'],
                'description' => $product['description'] ?? null,
                'is_active'   => true,
            ]);
            $this->added[] = $product['name'];
        }

        $this->giveKnowledge($products);

        $this->command?->info(sprintf(
            'Products: %d added, %d already there; starting knowledge given to %d.',
            count($this->added),
            count($products) - count($this->added),
            count($this->known),
        ));
    }

    /** Starting knowledge for every listed product that has none (outlet types listed by label). */
    private function giveKnowledge(array $products): void
    {
        $byName  = Product::query()->get()->keyBy(fn (Product $product) => mb_strtolower(trim($product->name)));
        $typeIds = array_flip(OutletLists::outletTypes());
        $known   = ProductKnowledge::query()->pluck('product_id')->flip();

        foreach ($products as $row) {
            $product = $byName[mb_strtolower($row['name'])] ?? null;
            if ($product === null || $known->has($product->id)) {
                continue;
            }

            $knowledge = $row['knowledge'] ?? [];
            ProductKnowledge::create([
                'product_id'   => $product->id,
                'source'       => ProductKnowledge::SOURCE_CATALOGUE,
                'knowledge'    => ProductKnowledge::normalise([
                    'summary'         => null,
                    'drinks'          => $knowledge['drinks'] ?? [],
                    'other_uses'      => $knowledge['other_uses'] ?? [],
                    'outlet_types'    => array_values(array_filter(array_map(fn ($label) => $typeIds[$label] ?? null, $knowledge['outlet_types'] ?? []))),
                    'customer_groups' => $knowledge['customer_groups'] ?? [],
                ]),
                'generated_at' => now(),
            ]);
            $this->known[] = $product->name;
        }
    }
}
