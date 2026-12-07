<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * IFE areas are gone: outlets and visit reports are no longer filed under a
 * hand-picked sales area. Nothing assigned work by area, and product
 * suggestions read the outlet's map pin, never this list.
 *
 *   leads.ife_area_id    the outlet's area, dropped
 *   ife_report.ife_area  the visit report's area, dropped
 *   ife_area             the area list, dropped
 *
 * down() puts the table and columns back empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('leads', 'ife_area_id')) {
            Schema::table('leads', fn (Blueprint $table) => $table->dropConstrainedForeignId('ife_area_id'));
        }
        if (Schema::hasColumn('ife_report', 'ife_area')) {
            Schema::table('ife_report', fn (Blueprint $table) => $table->dropConstrainedForeignId('ife_area'));
        }

        Schema::dropIfExists('ife_area');
    }

    public function down(): void
    {
        Schema::create('ife_area', function (Blueprint $table) {
            $table->id();
            $table->string('area', 30);
            $table->string('description', 500);
            $table->timestamps();
        });

        Schema::table('leads', fn (Blueprint $table) => $table->foreignId('ife_area_id')->nullable()->after('postcode')->constrained('ife_area'));
        Schema::table('ife_report', fn (Blueprint $table) => $table->foreignId('ife_area')->nullable()->after('status')->constrained('ife_area')->cascadeOnDelete());
    }
};
