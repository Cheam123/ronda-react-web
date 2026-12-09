<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Product knowledge: what Ronda understands about each product (drinks it
 * makes, other uses, outlet types and customer groups), so
 * admin no longer tags products. Claude writes it when a product's details
 * change; this migration gives every product its starting knowledge from the
 * tags and drinks the database holds today (source "catalogue"), so nothing
 * is lost and suggestions keep working without an API key.
 *
 * The tags and drinks themselves are dropped by the next migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_knowledge', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id')->unique();
            $table->string('source', 20);
            $table->string('input_hash', 64)->nullable();
            $table->string('model', 80)->nullable();
            $table->json('knowledge');
            $table->text('text')->nullable();
            $table->longText('embedding')->nullable();
            $table->string('embedding_model', 80)->nullable();
            $table->timestamp('generated_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();

            $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
        });

        if (!Schema::hasColumn('products', 'outlet_types')) {
            return;
        }

        $products = DB::table('products')->whereNull('deleted_at')->get();
        $json     = fn ($value) => is_string($value) ? (json_decode($value, true) ?: []) : [];
        $clean    = fn (array $list) => array_values(array_filter($list, fn ($value) => $value !== null && $value !== ''));

        // The drinks each product goes into: active drinks whose products are all active.
        $drinksOf = [];
        if (Schema::hasTable('recipes')) {
            $lines = DB::table('recipe_ingredients')
                ->join('products', 'products.id', '=', 'recipe_ingredients.product_id')
                ->get(['recipe_ingredients.recipe_id', 'recipe_ingredients.product_id', 'products.is_active', 'products.is_halal', 'products.deleted_at']);
            foreach (DB::table('recipes')->where('is_active', true)->orderBy('name')->get() as $recipe) {
                $own = $lines->where('recipe_id', $recipe->id);
                if ($own->isEmpty() || $own->contains(fn ($line) => !$line->is_active || $line->deleted_at !== null)) {
                    continue;
                }
                $drink = [
                    'name'      => $recipe->name,
                    'non_halal' => $own->contains(fn ($line) => !$line->is_halal),
                    'types'     => array_map('intval', $clean($json($recipe->outlet_types))),
                    'groups'    => $clean($json($recipe->customer_groups)),
                ];
                foreach ($own->pluck('product_id')->unique() as $productId) {
                    $drinksOf[$productId][] = $drink;
                }
            }
        }

        // A drink tagged for no one suits anyone, so then the product does too.
        $fromDrinks = fn (array $lists) => in_array([], $lists, true) ? [] : array_values(array_unique(array_merge(...$lists)));
        $now        = now();

        foreach ($products as $product) {
            $drinks = $drinksOf[$product->id] ?? [];
            $types  = array_map('intval', $clean($json($product->outlet_types)));
            $groups = $clean($json($product->customer_groups));
            if ($types === [] && $drinks !== []) {
                $types = $fromDrinks(array_column($drinks, 'types'));
            }
            if ($groups === [] && $drinks !== []) {
                $groups = $fromDrinks(array_column($drinks, 'groups'));
            }

            DB::table('product_knowledge')->insert([
                'product_id'   => $product->id,
                'source'       => 'catalogue',
                'knowledge'    => json_encode([
                    'summary'         => null,
                    'drinks'          => array_map(fn ($drink) => ['name' => $drink['name'], 'non_halal' => $drink['non_halal']], array_slice($drinks, 0, 6)),
                    'other_uses'      => $clean($json($product->applications)),
                    'outlet_types'    => array_values($types),
                    'customer_groups' => array_values($groups),
                ]),
                'generated_at' => $now,
                'created_at'   => $now,
                'updated_at'   => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('product_knowledge');
    }
};
