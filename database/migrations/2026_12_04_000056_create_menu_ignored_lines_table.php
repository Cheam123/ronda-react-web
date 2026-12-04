<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Menu lines an admin marked "Not a drink" (Nasi Lemak Ayam, Kaya Toast).
 * Admin > Drinks leaves them out of "Menu lines we didn't recognise" until
 * someone puts them back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_ignored_lines', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique()->comment('The line\'s name in lower case, as the list compares it');
            $table->string('text', 120)->comment('The line as the admin saw it');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_ignored_lines');
    }
};
