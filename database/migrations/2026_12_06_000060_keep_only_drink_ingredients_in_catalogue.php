<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The catalogue keeps drink ingredients only (database/data/products.json):
 * the food, kitchen ingredients, packaging, cleaning products and drinks sold
 * as they come are taken out, with what refers to them.
 *
 *   products              the ones listed below, by name, deleted for good
 *   order_lines           their lines; each order's total is worked out again
 *                         from the lines left, and an order with none left goes
 *   product_suggestions,  theirs (they cascade with the product)
 *   recommendation_feedback
 *   recipe_ingredients    theirs (no drink in recipes.json uses one)
 *   products.complements  links to them
 *
 * Four products that drinks use move to a drink category, and the "uses"
 * words the catalogue gave a few products are swapped for drink words, where
 * an admin hasn't changed them. Suggestion settings had weights per product
 * group; they keep the drink ingredients' weights.
 *
 * There is no way back: down() changes nothing. Take a database backup first.
 */
return new class extends Migration
{
    private const REMOVED = [
        'Salted Butter',
        '12oz Paper Cups (1,000)', '12oz Cup Lids (1,000)', '8oz Paper Cups (1,000)', 'Paper Straws (5,000)',
        'Kraft Takeaway Boxes (500)', 'Espresso Cleaning Tabs', 'Espresso Machine Cleaning Tabs', 'Biodegradable Napkins', 'Food Grade Gloves',
        'Bread Flour', 'Cake Flour', 'Instant Yeast', 'Dark Couverture Chocolate', 'Compound Chocolate',
        'French Butter Sheets', 'Vanilla Bean Paste', 'Almond Flour',
        'Basmati Rice', 'Local White Rice', 'Extra Virgin Olive Oil', 'Cooking Oil Blend', 'Sambal Paste',
        'Italian Pasta', 'Truffle Oil', 'Soy Sauce Premium', 'Tomato Passata',
        'Chicken Breast Frozen', 'Beef Patties', 'Smoked Salmon', 'Streaky Bacon', 'Pork Sausages',
        'French Fries Frozen', 'Frozen Croissant Dough', 'Fish Fillet Frozen',
        'Bottled Water 500ml', 'Orange Juice NFC', 'Kombucha Original', 'Soda Syrup Cola', 'Isotonic Drink Powder',
        'Cooking Red Wine', 'Draught Line Cleaner',
    ];

    /** Products drinks use, out of a food or ready-drink category. */
    private const MOVED = [
        'Cream Cheese'          => ['Bakery Ingredients', 'Dairy & Alt'],
        'Coconut Cream'         => ['Kitchen Staples', 'Dairy & Alt'],
        'Pandan Essence'        => ['Bakery Ingredients', 'Syrups & Sauces'],
        'Sparkling Water Glass' => ['Beverages', 'Bar & Mixers'],
    ];

    /** One name for the syrups: the demo data's older "Syrups" joins the catalogue's. */
    private const RENAMED_CATEGORIES = ['Syrups' => 'Syrups & Sauces'];

    /** The uses the catalogue first gave these products, and the drink words that replace them. */
    private const USES = [
        'Cream Cheese'             => [['cheesecake', 'bagel', 'red velvet', 'cheese tart'], ['cheese foam', 'cheese tea']],
        'Coconut Cream'            => [['nasi lemak', 'curry', 'rendang', 'laksa', 'cendol'], ['coconut latte', 'coconut coffee', 'coconut shake']],
        'Pandan Essence'           => [['pandan', 'kuih', 'chiffon', 'kaya'], ['pandan latte', 'pandan tea']],
        'Almond Milk'              => [['latte', 'cappuccino', 'flat white', 'almond', 'smoothie'], ['latte', 'cappuccino', 'flat white', 'almond latte', 'smoothie']],
        'Oat Milk Barista Edition' => [['latte', 'cappuccino', 'flat white', 'oat'], ['latte', 'cappuccino', 'flat white', 'oat latte']],
        'Soy Milk'                 => [['latte', 'cappuccino', 'soy'], ['latte', 'cappuccino', 'soy latte']],
    ];

    public function up(): void
    {
        DB::transaction(function () {
            $this->removeProducts();
            $this->tidyCategories();
            $this->flattenWeights();
        });
    }

    public function down(): void
    {
        // The removed products and order lines are gone; restore a backup to get them back.
    }

    private function removeProducts(): void
    {
        $ids = DB::table('products')->whereIn('name', self::REMOVED)->pluck('id')->all();
        if ($ids === []) {
            return;
        }

        $orderIds = DB::table('order_lines')->whereIn('product_id', $ids)->distinct()->pluck('order_id')->all();
        DB::table('order_lines')->whereIn('product_id', $ids)->delete();
        DB::table('recipe_ingredients')->whereIn('product_id', $ids)->delete();
        DB::table('recommendation_feedback')->whereIn('product_id', $ids)->delete();
        DB::table('product_suggestions')->whereIn('product_id', $ids)->delete();

        foreach (array_chunk($orderIds, 500) as $chunk) {
            $totals = DB::table('order_lines')->whereIn('order_id', $chunk)
                ->groupBy('order_id')
                ->pluck(DB::raw('SUM(line_total)'), 'order_id');

            $empty = array_values(array_diff($chunk, $totals->keys()->map(fn ($id) => (int) $id)->all()));
            if ($empty !== []) {
                DB::table('orders')->whereIn('id', $empty)->delete();
            }
            foreach ($totals as $orderId => $total) {
                DB::table('orders')->where('id', $orderId)->update(['total_amount' => round((float) $total, 2)]);
            }
        }

        // Links from the products that stay.
        $gone = array_flip($ids);
        DB::table('products')->whereNotNull('complements')->get(['id', 'complements'])->each(function ($product) use ($gone) {
            $links = json_decode((string) $product->complements, true);
            if (!is_array($links)) {
                return;
            }
            $kept = array_values(array_filter($links, fn ($id) => !isset($gone[(int) $id])));
            if (count($kept) !== count($links)) {
                DB::table('products')->where('id', $product->id)->update(['complements' => $kept === [] ? null : json_encode($kept)]);
            }
        });

        DB::table('products')->whereIn('id', $ids)->delete();
    }

    private function tidyCategories(): void
    {
        foreach (self::MOVED as $name => [$from, $to]) {
            DB::table('products')->where('name', $name)->where('category', $from)->update(['category' => $to]);
        }
        foreach (self::RENAMED_CATEGORIES as $from => $to) {
            DB::table('products')->where('category', $from)->update(['category' => $to]);
        }
        foreach (self::USES as $name => [$old, $new]) {
            DB::table('products')->where('name', $name)->get(['id', 'applications'])->each(function ($product) use ($old, $new) {
                if (json_decode((string) $product->applications, true) === $old) {
                    DB::table('products')->where('id', $product->id)->update(['applications' => json_encode($new)]);
                }
            });
        }
    }

    /** Weights per product group become one set: the drink ingredients'. */
    private function flattenWeights(): void
    {
        DB::table('suggestion_versions')->get(['id', 'settings'])->each(function ($version) {
            $settings = json_decode((string) $version->settings, true);
            $weights  = $settings['weights'] ?? null;
            if (!is_array($weights) || !is_array($weights['drink'] ?? null)) {
                return;
            }
            $settings['weights'] = $weights['drink'];
            DB::table('suggestion_versions')->where('id', $version->id)->update(['settings' => json_encode($settings)]);
        });
    }
};
