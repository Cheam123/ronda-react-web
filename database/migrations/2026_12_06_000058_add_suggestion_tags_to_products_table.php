<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What product suggestions need to know about a product: who it suits, what
 * it is used for on a menu and what it goes with. All optional: a product a
 * drink recipe uses takes outlet types, customers and uses from its drinks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->json('outlet_types')->nullable()->after('description')->comment('Business category ids it suits; empty = from its drinks, or any');
            $table->json('customer_groups')->nullable()->after('outlet_types')->comment('Customer group keys it suits; empty = from its drinks, or any');
            $table->string('price_tier', 20)->nullable()->after('customer_groups')->comment('budget | mid_range | premium; empty = any price level');
            $table->json('applications')->nullable()->after('price_tier')->comment('Words naming menu items it is used in: croissant, burger');
            $table->json('menu_tags')->nullable()->after('applications')->comment('Menus it suits: drinks, hot_drinks, iced_drinks, espresso, food');
            $table->json('complements')->nullable()->after('menu_tags')->comment('Ids of products it goes with');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['outlet_types', 'customer_groups', 'price_tier', 'applications', 'menu_tags', 'complements']);
        });
    }
};
