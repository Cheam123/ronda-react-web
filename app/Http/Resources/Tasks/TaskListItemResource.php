<?php

namespace App\Http\Resources\Tasks;

use App\Helpers\Helper;
use App\Models\Tasks;
use App\Models\User;
use App\Services\TaskRisk;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A row of the task list, with everything its activity panel (Activity
 * and Details tabs) shows.
 *
 * ROLE: 1 creator, 2 subscriber, 3 checker, 4 owner, 5 viewer, 6 sub-subscriber
 *
 * @mixin Tasks
 */
class TaskListItemResource extends JsonResource
{
    private const DATE_TIME = 'j M Y, g:i A';

    public function toArray($request): array
    {
        /** @var User $user */
        $user       = $request->user();
        $subscriber = $this->users->firstWhere('role', 2);
        $comments   = $this->comments->sortByDesc('created_at')->values();
        $namesFor   = fn (int $role) => $this->users->where('role', $role)
            ->map(fn ($taskUser) => optional($taskUser->user)->name)
            ->filter()
            ->values()
            ->all();

        return [
            'id'           => $this->id,
            'reference'    => $this->task_reference,
            'title'        => $this->title,
            'flagged'      => $this->alert == 2,
            'status'       => (int) $this->status,
            'status_label' => Tasks::getTaskStatus($this->status),
            'due'          => $this->due(),
            'appointment'  => $this->format($this->appointment_date),
            'created_at'   => $this->format($this->created_at),
            'last_updated' => $this->format($this->last_follow_up),
            'aging'        => $this->aging(),
            'sales'        => $this->sales > 0 ? 'RM ' . number_format($this->sales, 2) : null,
            'lead'         => [
                'id'            => $this->lead_id,
                'name'          => optional($this->lead)->name,
                'mobile'        => optional($this->lead)->mobile,
                'customer_id'   => optional($this->lead)->customer_id,
                'business_name' => optional($this->lead)->business_name,
                'ife_area'      => optional(optional($this->lead)->ifearea)->area,
                'source'        => Helper::getLeadSource(optional($this->lead)->source),
            ],
            'subscriber'   => $subscriber ? [
                'id'           => $subscriber->user_id,
                'name'         => optional($subscriber->user)->name,
                'initials'     => $this->initials(optional($subscriber->user)->name),
                // [date, outlet] of each open appointment the subscriber has.
                'appointments' => optional($subscriber->user)->active_appointment ?? [],
            ] : null,
            'sub_subscribers' => $namesFor(6),
            'owners'          => $namesFor(4),
            'activities'      => TaskCommentResource::collection($comments)->resolve(),
            'can'             => $this->resource->permissionsFor($user),
        ];
    }


    /**
     * How long since the last follow-up: tone picks the Last contact chip's
     * colour, label is what it says. Only follow-ups count, not the task
     * being made or accepted, so a task nobody has contacted says so: grey
     * on its first day, then amber, then red as it waits. A flagged task is
     * always red.
     */
    private function aging(): array
    {
        $daysSince   = fn ($at) => $at ? (int) floor((time() - strtotime((string) $at)) / 86400) : null;
        $lastContact = $daysSince($this->comments->max('created_at'));

        if ($lastContact === null) {
            $waiting = $daysSince($this->creation_date ?: $this->created_at) ?? 0;

            if ($waiting <= 1) {
                [$tone, $label] = ['none', 'No contact yet'];
            } elseif ($waiting <= 7) {
                [$tone, $label] = ['warn', 'No contact · ' . $waiting . ' days'];
            } else {
                [$tone, $label] = ['danger', 'No contact · ' . $waiting . ' days'];
            }
        } elseif ($lastContact <= 1) {
            [$tone, $label] = ['good', $lastContact === 0 ? 'Today' : 'Yesterday'];
        } elseif ($lastContact <= 3) {
            [$tone, $label] = ['good', $lastContact . ' days ago'];
        } elseif ($lastContact <= 7) {
            [$tone, $label] = ['warn', $lastContact . ' days ago'];
        } else {
            [$tone, $label] = ['danger', 'Stale · ' . $lastContact . ' days'];
        }

        if ($this->alert == 2) {
            $tone = 'danger';
        }

        return ['tone' => $tone, 'label' => $label];
    }

    /**
     * The due date and time apart, for the list's Due column, with
     * TaskRisk's flag: overdue, or at risk with the reason.
     */
    private function due(): ?array
    {
        $at = TaskRisk::combine($this->due_date, $this->due_time, '23:59:59');

        if (!$at) {
            return null;
        }

        $flag = TaskRisk::fromConfig()->flag($this->resource, now());

        return [
            'date'        => $at->format('j M Y'),
            'time'        => $this->due_time ? $at->format('g:i A') : null,
            'overdue'     => ($flag['level'] ?? null) === TaskRisk::OVERDUE,
            'at_risk'     => ($flag['level'] ?? null) === TaskRisk::AT_RISK,
            'risk_reason' => $flag['reason'] ?? null,
        ];
    }

    /** "Aiman Rahman" -> "AR" */
    private function initials(?string $name): string
    {
        if (!$name) {
            return '?';
        }

        $words = explode(' ', $name);
        $first = preg_replace('/[^A-Za-z]/', '', $words[0] ?? '');
        $last  = preg_replace('/[^A-Za-z]/', '', $words[1] ?? '');

        return strtoupper(substr($first, 0, 1) . substr($last, 0, 1));
    }

    private function format($value): ?string
    {
        return $value ? date(self::DATE_TIME, strtotime($value)) : null;
    }
}
