<?php

namespace Database\Seeders;

use App\Helpers\Helper;
use App\Models\Product;
use Illuminate\Database\Seeder;

/**
 * Adds the products in database/data/products.json that the catalogue doesn't
 * have yet, matched by name, and fills in the suggestion tags a product
 * doesn't have yet (who it suits, what it is used for, what it goes with).
 * Never changes a field that already has a value, so an admin's edits stay
 * and it is safe to re-run. The drinks in recipes.json are made from these.
 *
 *     php artisan db:seed --class=ProductCatalogueSeeder
 *     php artisan db:seed --class=RecipeSeeder
 */
class ProductCatalogueSeeder extends Seeder
{
    /** @var string[] names added by the last run */
    public array $added = [];

    /** @var string[] names whose tags the last run filled in */
    public array $tagged = [];

    public function __construct(private ?string $path = null)
    {
    }

    /** @return array<int, array{name: string, category: string, unit: string, unit_price: float, monthly_quantity: float, halal: bool, for?: string[], customers?: string[], price_tier?: string, uses?: string[], menu_tags?: string[], goes_with?: string[]}> */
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
                'sku'              => sprintf('CAT-%05d', $next++),
                'name'             => $product['name'],
                'category'         => $product['category'],
                'unit'             => $product['unit'],
                'unit_price'       => $product['unit_price'],
                'is_halal'         => $product['halal'],
                'base_monthly_qty' => $product['monthly_quantity'],
                'is_active'        => true,
            ]);
            $this->added[] = $product['name'];
        }

        $this->fillTags($products);

        $this->command?->info(sprintf(
            'Products: %d added, %d already there; tags filled in on %d.',
            count($this->added),
            count($products) - count($this->added),
            count($this->tagged),
        ));
    }

    /** Fills each empty tag field, and an empty typical month, from the list. A field that has a value is left alone. */
    private function fillTags(array $products): void
    {
        $byName  = Product::query()->get()->keyBy(fn (Product $product) => mb_strtolower(trim($product->name)));
        $typeIds = array_flip(Helper::getBusinessCategoryListing());

        foreach ($products as $row) {
            $product = $byName[mb_strtolower($row['name'])] ?? null;
            if ($product === null) {
                continue;
            }

            $tags = array_filter([
                'base_monthly_qty' => isset($row['monthly_quantity']) ? (float) $row['monthly_quantity'] : null,
                'outlet_types'    => array_values(array_filter(array_map(fn ($name) => $typeIds[$name] ?? null, $row['for'] ?? []))),
                'customer_groups' => array_values($row['customers'] ?? []),
                'price_tier'      => $row['price_tier'] ?? null,
                'applications'    => array_values($row['uses'] ?? []),
                'menu_tags'       => array_values($row['menu_tags'] ?? []),
                'complements'     => array_values(array_filter(array_map(
                    fn ($name) => $byName[mb_strtolower($name)]->id ?? null,
                    $row['goes_with'] ?? [],
                ))),
            ], fn ($value) => $value !== null && $value !== []);

            $missing = array_filter($tags, fn ($value, string $field) => empty($product->{$field}), ARRAY_FILTER_USE_BOTH);
            if ($missing === []) {
                continue;
            }

            $product->forceFill($missing)->save();
            $this->tagged[] = $product->name;
        }
    }
}
