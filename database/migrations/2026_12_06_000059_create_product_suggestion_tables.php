<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Product suggestions from start to finish:
 *
 *   suggestion_versions      the settings the suggestions were worked out with;
 *                            every save on Admin > Products > Suggestion
 *                            settings adds one, with a note saying why
 *   product_suggestions      a product shown to a rep for an outlet: its fit and
 *                            what it was based on, never changed afterwards
 *                            (a new score or version is a new row)
 *   recommendation_feedback  the rep's answer, now about a product suggestion
 *                            (old answers about drink ideas keep their drink)
 *   order_lines              the suggestion an order line was started from
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suggestion_versions', function (Blueprint $table) {
            $table->id();
            $table->json('settings')->comment('Weights per part of the fit, min score, limit, purchase window, flag limits');
            $table->string('note', 500)->comment('Why the settings changed');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('product_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lead_id')->constrained('leads')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('suggestion_version_id')->constrained('suggestion_versions');
            $table->decimal('score', 4, 3);
            $table->unsignedTinyInteger('rank')->comment('Its place on the list when first shown, 1 = top');
            $table->json('parts')->comment('Each part of the fit, 0 to 1');
            $table->json('reasons');
            $table->json('inputs')->comment('What it was based on: menu scan, area source, the outlet facts used');
            $table->decimal('quantity', 10, 2)->nullable()->comment('The starting monthly quantity shown; null when the product has no typical month');
            $table->decimal('monthly_value', 12, 2)->nullable();
            $table->dateTime('first_shown_at');
            $table->dateTime('last_shown_at');
            $table->timestamps();

            $table->index(['lead_id', 'product_id', 'id']);
            $table->index(['suggestion_version_id', 'first_shown_at']);
        });

        Schema::table('recommendation_feedback', function (Blueprint $table) {
            $table->unsignedBigInteger('recipe_id')->nullable()->change();
            $table->foreignId('product_id')->nullable()->after('recipe_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('product_suggestion_id')->nullable()->after('product_id')->constrained('product_suggestions')->nullOnDelete();
            $table->string('note', 500)->nullable()->after('reason');
            $table->index(['lead_id', 'product_id', 'id']);
        });

        Schema::table('order_lines', function (Blueprint $table) {
            $table->foreignId('product_suggestion_id')->nullable()->after('suggested')->constrained('product_suggestions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('order_lines', fn (Blueprint $table) => $table->dropConstrainedForeignId('product_suggestion_id'));

        Schema::table('recommendation_feedback', function (Blueprint $table) {
            $table->dropIndex(['lead_id', 'product_id', 'id']);
            $table->dropConstrainedForeignId('product_suggestion_id');
            $table->dropConstrainedForeignId('product_id');
            $table->dropColumn('note');
        });

        Schema::dropIfExists('product_suggestions');
        Schema::dropIfExists('suggestion_versions');
    }
};
