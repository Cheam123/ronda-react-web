<?php

use App\Models\Tasks;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The person a task is assigned to (role 2) only does it: they are no longer
 * one of its owners (role 4), who sign it off, or one of the people helping
 * (role 6). Tasks saved before that rule lose those rows, and a task left
 * with no owner is owned by the managers (Tasks::signOffPeopleFor), as a
 * rep's own task now is. down() can't tell which rows were removed, so it
 * leaves them out.
 */
return new class extends Migration
{
    public function up(): void
    {
        $assignees = DB::table('task_users')->where('role', 2)->pluck('user_id', 'task_id');

        foreach ($assignees as $taskId => $userId) {
            DB::table('task_users')
                ->where('task_id', $taskId)
                ->where('user_id', $userId)
                ->whereIn('role', [4, 6])
                ->delete();

            if (DB::table('task_users')->where('task_id', $taskId)->where('role', 4)->doesntExist()) {
                $rows = array_map(
                    fn (int $ownerId) => ['task_id' => $taskId, 'user_id' => $ownerId, 'role' => 4],
                    Tasks::signOffPeopleFor((int) $userId),
                );
                DB::table('task_users')->insert($rows);
            }
        }
    }

    public function down(): void
    {
    }
};
