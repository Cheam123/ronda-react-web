<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menus are no longer captured: no scans on the phone, no typed or photo
 * menus on the web, and product suggestions no longer read a menu.
 *
 *   menu_scans, menu_scan_items   the scans and their rows, dropped
 *   menu_ignored_lines            lines an admin marked "Not a drink", dropped
 *   document_uploads.menu_scan_id the photos stay as the outlet's documents
 *   recommendation_feedback.menu_scan_id
 *   recipes.aliases, everyday     other names and the everyday flag only
 *                                 served menu matching and the demo menus
 *   products.menu_tags            "suits menus with" only matched menus
 *
 * Where suggestion settings were saved, a new version takes the config's
 * weights, which have no menu part, so the change shows in the version list
 * with its reason. down() puts the tables and columns back empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['document_uploads', 'recommendation_feedback'] as $table) {
            if (Schema::hasColumn($table, 'menu_scan_id')) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropConstrainedForeignId('menu_scan_id'));
            }
        }

        Schema::dropIfExists('menu_scan_items');
        Schema::dropIfExists('menu_scans');
        Schema::dropIfExists('menu_ignored_lines');

        foreach (['aliases', 'everyday'] as $column) {
            if (Schema::hasColumn('recipes', $column)) {
                Schema::table('recipes', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
        if (Schema::hasColumn('products', 'menu_tags')) {
            Schema::table('products', fn (Blueprint $table) => $table->dropColumn('menu_tags'));
        }

        $this->newSettingsVersion();
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->json('menu_tags')->nullable()->after('applications'));
        Schema::table('recipes', function (Blueprint $table) {
            $table->json('aliases')->nullable()->after('slug');
            $table->boolean('everyday')->default(false);
        });

        Schema::create('menu_scans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained('leads')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->string('source', 10);
            $table->string('status', 10)->default('draft');
            $table->json('fragments');
            $table->decimal('median_price', 8, 2)->nullable();
            $table->string('price_level', 20)->nullable();
            $table->json('ideas')->nullable();
            $table->timestamps();
            $table->index(['lead_id', 'status', 'id']);
        });
        Schema::create('menu_scan_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('menu_scan_id')->constrained('menu_scans')->cascadeOnDelete();
            $table->string('row_text', 255);
            $table->unsignedTinyInteger('page')->default(0);
            $table->unsignedSmallInteger('position')->default(0);
            $table->decimal('price', 8, 2)->nullable();
            $table->string('kind', 15);
            $table->foreignId('recipe_id')->nullable()->constrained('recipes')->nullOnDelete();
            $table->boolean('kept')->default(true);
            $table->boolean('changed_by_rep')->default(false);
            $table->timestamps();
            $table->index(['recipe_id', 'kind']);
        });
        Schema::create('menu_ignored_lines', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->string('text', 120);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('document_uploads', fn (Blueprint $table) => $table->foreignId('menu_scan_id')->nullable()->after('lead_id')->constrained('menu_scans')->nullOnDelete());
        Schema::table('recommendation_feedback', fn (Blueprint $table) => $table->foreignId('menu_scan_id')->nullable()->after('recipe_id')->constrained('menu_scans')->nullOnDelete());
    }

    /** The settings in use, with the config's weights: version N+1. Nothing when no version was saved yet. */
    private function newSettingsVersion(): void
    {
        $current = DB::table('suggestion_versions')->orderByDesc('id')->first();
        if ($current === null) {
            return;
        }

        $settings = json_decode((string) $current->settings, true) ?: [];
        if (!array_key_exists('menu', (array) ($settings['weights'] ?? []))) {
            return;
        }

        $settings['weights'] = (array) config('ife.recommendation.products.weights');
        DB::table('suggestion_versions')->insert([
            'settings'   => json_encode($settings),
            'note'       => 'Menus are no longer captured: the menu part is gone, "goes with what they order" is a part of its own, and the weights are spread again.',
            'created_by' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
};
