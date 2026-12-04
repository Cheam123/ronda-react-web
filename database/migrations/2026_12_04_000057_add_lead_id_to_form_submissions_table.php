<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The outlet a form record is about, for forms whose setting says records
 * are about an outlet (Form::asksOutlet()). Optional: other forms, records
 * made before this, and records the phone app sends without one have none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('form_submissions', function (Blueprint $table) {
            $table->foreignId('lead_id')
                ->nullable()
                ->after('parent_submission_id')
                ->comment('The outlet the record is about, when its form asks for one')
                ->constrained('leads')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('form_submissions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('lead_id');
        });
    }
};
