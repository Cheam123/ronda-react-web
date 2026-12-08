<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "How they found us" no longer lists sources from an earlier business:
 * ICBS (5), Outsource Marketing (6), Rise Academy (7), Trio Cafe (8),
 * Inhouse Marketing (9) and FHM (10). Outlets saved with one of them now
 * read Other (99). See Helper::getLeadSourceListing().
 *
 * down() does nothing: which outlet had which old source is not kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('leads')->whereIn('source', [5, 6, 7, 8, 9, 10])->update(['source' => 99]);
    }

    public function down(): void
    {
        //
    }
};
