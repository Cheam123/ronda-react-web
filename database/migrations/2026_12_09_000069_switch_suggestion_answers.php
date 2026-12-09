<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reps answer a product suggestion with one of five answers now: Interested,
 * Not interested, Not applicable, Already using, Follow up later. Old "Not
 * pitched" answers become Follow up later (both mean "not put to the outlet
 * yet"), and Not interested because it was "Not relevant to the menu"
 * becomes Not applicable (the suggestion didn't fit).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('recommendation_feedback')->where('status', 'not_pitched')->update(['status' => 'follow_up']);
        DB::table('recommendation_feedback')
            ->where('status', 'not_interested')
            ->where('reason', 'not_relevant')
            ->update(['status' => 'not_applicable', 'reason' => null]);
    }

    public function down(): void
    {
        DB::table('recommendation_feedback')->where('status', 'follow_up')->update(['status' => 'not_pitched']);
        DB::table('recommendation_feedback')->where('status', 'not_applicable')->update(['status' => 'not_interested', 'reason' => 'not_relevant']);
    }
};
