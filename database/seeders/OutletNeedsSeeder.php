<?php

namespace Database\Seeders;

use App\Models\Leads;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Demo answers for "What the outlet needs", so product suggestions on a demo
 * database use them: main customers and the owner's goals, made up to fit
 * each outlet's type and area.
 *
 * About one outlet in five is left blank, and either answer is sometimes
 * missing, as when a rep didn't ask. An outlet that already has an answer is
 * never touched, so a rep's own answers stay.
 *
 * NOT part of DatabaseSeeder. Run it on a development database only:
 *     php artisan db:seed --class=OutletNeedsSeeder
 * Deterministic (fixed random seed) and safe to re-run. It writes the columns
 * directly, so outlets keep their "last updated" dates.
 */
class OutletNeedsSeeder extends Seeder
{
    /** Outlet type => who it serves when nothing is known about its area. */
    private const CUSTOMERS = [
        1  => ['residential', 'tourist'],
        2  => ['university', 'office'],
        3  => ['tourist'],
        4  => ['office'],
        5  => ['residential', 'office'],
        7  => ['residential', 'retail'],
        14 => ['transit', 'office'],
    ];

    /** Outlet type => goals an owner there tends to name, most likely first. */
    private const GOALS = [
        1  => ['expand_menu', 'average_spend', 'new_customers'],
        2  => ['new_customers', 'expand_menu', 'improve_drinks', 'average_spend'],
        3  => ['improve_drinks', 'average_spend', 'expand_menu'],
        4  => ['ingredient_cost', 'improve_drinks'],
        5  => ['expand_menu', 'new_customers', 'ingredient_cost'],
        7  => ['expand_menu', 'average_spend', 'new_customers'],
        14 => ['ingredient_cost', 'new_customers', 'expand_menu'],
    ];

    public function run()
    {
        mt_srand(20261119);

        $groups = array_keys((array) config('ife.recommendation.customer_groups', []));
        $goals  = array_keys(Leads::GOALS);
        $filled = 0;

        Leads::query()->orderBy('id')->chunkById(100, function ($leads) use ($groups, $goals, &$filled) {
            foreach ($leads as $lead) {
                // Draw for every outlet, so one outlet's answers don't depend on whether another was skipped.
                $answers = $this->answersFor($lead, $groups, $goals);

                if ($lead->main_customers || $lead->improvement_goals || $answers === null) {
                    continue;
                }

                DB::table('leads')->where('id', $lead->id)->update(array_map(
                    fn ($value) => is_array($value) ? json_encode($value) : $value,
                    $answers
                ));
                $filled++;
            }
        });

        $this->command?->info("Demo needs filled on {$filled} outlets.");
    }

    /**
     * One outlet's made-up answers, or null to leave it blank.
     *
     * @return array{main_customers: ?string[], improvement_goals: ?string[]}|null
     */
    private function answersFor(Leads $lead, array $groups, array $goals): ?array
    {
        $blank = $this->chance(20);
        $type  = $lead->business_category !== null ? (int) $lead->business_category : null;

        // Main customers: the strongest one or two groups around it, now and then one more the type suggests.
        $shares = $lead->areaForRanking()['shares'];
        arsort($shares);
        $customers = array_slice(array_keys($shares), 0, mt_rand(1, 2));
        $byType    = self::CUSTOMERS[$type] ?? ['residential'];
        if ($customers === [] || $this->chance(30)) {
            $customers[] = $byType[mt_rand(0, count($byType) - 1)];
        }
        $customers = array_values(array_intersect(array_unique($customers), $groups));

        $wants = $this->pick(self::GOALS[$type] ?? $goals, mt_rand(1, 2));

        // Each answer is sometimes missing.
        $answers = [
            'main_customers'    => $this->chance(10) || $customers === [] ? null : $customers,
            'improvement_goals' => $this->chance(10) ? null : array_values(array_intersect($wants, $goals)),
        ];

        return $blank ? null : $answers;
    }

    /**
     * $count different items, the earlier ones more likely.
     *
     * @return string[]
     */
    private function pick(array $items, int $count): array
    {
        $picked = [];
        while (count($picked) < min($count, count($items))) {
            // Weights 4, 3, 2, 1… for the items in order.
            $weights = [];
            foreach ($items as $i => $item) {
                if (!in_array($item, $picked, true)) {
                    $weights[$item] = max(1, 4 - $i);
                }
            }
            $roll = mt_rand(1, array_sum($weights));
            foreach ($weights as $item => $weight) {
                if (($roll -= $weight) <= 0) {
                    $picked[] = $item;
                    break;
                }
            }
        }

        return $picked;
    }

    private function chance(int $percent): bool
    {
        return mt_rand(1, 100) <= $percent;
    }
}
