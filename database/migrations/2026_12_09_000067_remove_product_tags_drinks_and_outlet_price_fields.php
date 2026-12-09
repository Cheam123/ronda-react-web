<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin manages only the catalogue now, and outlets record only what product
 * suggestions use. After product knowledge took over (000066):
 *
 *   products              the suggestion tags and typical monthly quantity go
 *   recipes, recipe_ingredients, area_rules   the Drinks module goes
 *   recommendation_feedback.recipe_id         answers about drink ideas from
 *                                             before product suggestions go
 *   leads                 typical drink price, best-selling drink kinds,
 *                         segment and seats go
 *   product_suggestions   no starting quantity; the rep who saw it is kept
 */
return new class extends Migration
{
    public function up(): void
    {
        $productColumns = array_values(array_filter(
            ['base_monthly_qty', 'outlet_types', 'customer_groups', 'price_tier', 'applications', 'complements'],
            fn ($column) => Schema::hasColumn('products', $column)
        ));
        if ($productColumns !== []) {
            Schema::table('products', fn (Blueprint $table) => $table->dropColumn($productColumns));
        }

        if (Schema::hasColumn('recommendation_feedback', 'recipe_id')) {
            DB::table('recommendation_feedback')->whereNull('product_id')->delete();
            Schema::table('recommendation_feedback', function (Blueprint $table) {
                $table->dropForeign(['recipe_id']);
                $table->dropIndex(['lead_id', 'recipe_id', 'id']);
                $table->dropColumn('recipe_id');
            });
        }

        Schema::dropIfExists('recipe_ingredients');
        Schema::dropIfExists('recipes');
        Schema::dropIfExists('area_rules');

        $leadColumns = array_values(array_filter(
            ['typical_drink_price', 'best_selling_kinds', 'segment', 'seats'],
            fn ($column) => Schema::hasColumn('leads', $column)
        ));
        if ($leadColumns !== []) {
            Schema::table('leads', fn (Blueprint $table) => $table->dropColumn($leadColumns));
        }

        Schema::table('product_suggestions', function (Blueprint $table) {
            if (Schema::hasColumn('product_suggestions', 'quantity')) {
                $table->dropColumn(['quantity', 'monthly_value']);
            }
            if (!Schema::hasColumn('product_suggestions', 'user_id')) {
                $table->foreignId('user_id')->nullable()->after('product_id')->comment('The rep who saw it')->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        // One way: the old tags, drinks and outlet fields live on in the backups
        // taken before this ran (storage/app/backups/*-before-ai-knowledge-*.sql).
        Schema::table('product_suggestions', function (Blueprint $table) {
            if (Schema::hasColumn('product_suggestions', 'user_id')) {
                $table->dropConstrainedForeignId('user_id');
            }
        });
    }
};
