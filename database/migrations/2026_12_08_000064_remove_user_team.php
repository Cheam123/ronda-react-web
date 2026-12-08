<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Users no longer have a team. It was a label (Admin, Operation, Sales and
 * so on) shown on the Users pages; nothing decided access or assigned work
 * by it. The user type (admin, manager, user) does that.
 *
 *   users.team  dropped, with its index
 *
 * down() puts the column back empty.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'team')) {
            return;
        }

        // MySQL drops a one-column index with its column, whatever it is called.
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('team'));
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->integer('team')->nullable()->index()->after('type'));
    }
};
