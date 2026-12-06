<?php

namespace App\Services;

use App\Models\IFEReport;
use App\Models\Leads;
use App\Models\Order;
use App\Models\User;
use App\Services\Recommendation\ProductSuggestions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A field rep's round for the day: their outlets whose latest visit report
 * filed before today set a next follow-up on or before today. Worked out
 * from saved reports and orders alone, nothing is planned by hand.
 *
 * Basing it on reports filed before today keeps the list steady through the
 * day: an outlet visited today stays on it, marked visited, at the end.
 *
 * Shared by the web dashboard and the phone's /home, so they never disagree.
 */
final class TodaysRound
{
    /** Product suggestions are worked out for at most this many outlets still to visit. */
    public const IDEAS_FOR = 12;

    public function __construct(private ProductSuggestions $suggestions)
    {
    }

    /**
     * @return array{
     *     outlets: array<int, array<string, mixed>>,
     *     total: int,
     *     visited: int,
     *     next: ?array{lead_id: int, name: string, date: string, date_label: string},
     *     has_reports: bool
     * }
     */
    public function for(User $user, ?Carbon $now = null): array
    {
        $today = ($now ? $now->copy() : Carbon::now())->startOfDay();
        $leads = Leads::with('ifearea')->where('assign_to', $user->id)->get()->keyBy('id');

        $reports = IFEReport::query()
            ->whereIn('lead_id', $leads->keys())
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'lead_id', 'next_followup_date', 'next_followup_plan', 'created_at']);

        // Ordered oldest first, so keyBy keeps each outlet's newest report.
        $before  = $reports->where('created_at', '<', $today)->keyBy('lead_id');
        $latest  = $reports->keyBy('lead_id');
        $visited = $reports->where('created_at', '>=', $today)->pluck('lead_id')->flip();

        $due = $before->filter(fn (IFEReport $report) => $this->followUp($report)?->lte($today));

        $lastOrders = Order::confirmed()
            ->whereIn('lead_id', $due->keys())
            ->groupBy('lead_id')
            ->selectRaw('lead_id, MAX(order_date) AS last_order')
            ->pluck('last_order', 'lead_id');

        $rows = $due
            ->map(fn (IFEReport $report, $leadId) => $this->row($leads[$leadId], $report, $today, isset($visited[$leadId]), $lastOrders[$leadId] ?? null))
            // Still to visit first, the longest overdue at the top; visited ones last.
            ->sortBy(fn (array $row) => [$row['visited'] ? 1 : 0, $row['due_date'], mb_strtolower($row['name'])])
            ->values();

        return [
            'outlets'     => $this->withIdeas($rows, $leads)->all(),
            'total'       => $rows->count(),
            'visited'     => $rows->where('visited', true)->count(),
            'next'        => $this->next($latest, $leads, $today, $due->keys()->all()),
            'has_reports' => $reports->isNotEmpty(),
        ];
    }

    private function row(Leads $lead, IFEReport $report, Carbon $today, bool $visited, ?string $lastOrder): array
    {
        $due  = $this->followUp($report);
        $plan = trim(preg_replace('/\s+/', ' ', strip_tags((string) $report->next_followup_plan)));

        return [
            'lead_id'         => $lead->id,
            'name'            => $lead->business_name ?: ($lead->name ?: 'Unnamed outlet'),
            'customer'        => (bool) $lead->customer_id,
            'area'            => $lead->ifearea ? ['id' => $lead->ifearea->id, 'label' => $lead->ifearea->area] : null,
            'due_date'        => $due->toDateString(),
            'due_label'       => $due->format('j M'),
            'overdue'         => $due->lt($today),
            'plan'            => $plan !== '' ? $plan : null,
            'last_order'       => $lastOrder,
            'last_order_label' => $lastOrder ? Carbon::parse($lastOrder)->format('j M') : null,
            'visited'         => $visited,
            'idea'            => null,
        ];
    }

    /** The top product suggestion each (its name and first reason) for the outlets still to visit, the first few only. */
    private function withIdeas(Collection $rows, Collection $leads): Collection
    {
        $left = self::IDEAS_FOR;

        return $rows->map(function (array $row) use (&$left, $leads) {
            if ($row['visited'] || $left <= 0) {
                return $row;
            }
            $left--;

            $top = $this->suggestions->forLead($leads[$row['lead_id']])['suggestions'][0] ?? null;
            $row['idea'] = $top ? ['name' => $top['name'], 'reason' => $top['reasons'][0] ?? null] : null;

            return $row;
        });
    }

    /** The soonest follow-up after today among the rep's other outlets, for an empty round. */
    private function next(Collection $latest, Collection $leads, Carbon $today, array $onRound): ?array
    {
        $soonest = $latest
            ->reject(fn (IFEReport $report, $leadId) => in_array($leadId, $onRound, true))
            ->filter(fn (IFEReport $report) => $this->followUp($report)?->gt($today))
            ->sortBy(fn (IFEReport $report) => $this->followUp($report)->toDateString())
            ->first();

        if (!$soonest) {
            return null;
        }

        $lead = $leads[$soonest->lead_id];
        $date = $this->followUp($soonest);

        return [
            'lead_id'    => $lead->id,
            'name'       => $lead->business_name ?: ($lead->name ?: 'Unnamed outlet'),
            'date'       => $date->toDateString(),
            'date_label' => $date->format('j M'),
        ];
    }

    private function followUp(IFEReport $report): ?Carbon
    {
        return $report->next_followup_date ? Carbon::parse($report->next_followup_date)->startOfDay() : null;
    }
}
