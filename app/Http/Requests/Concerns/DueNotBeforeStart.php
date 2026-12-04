<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

/**
 * A task can't fall due before it starts. Without this a task saved with
 * the due time earlier than the start shows as overdue the moment it is
 * made, and its progress bar runs backwards.
 */
trait DueNotBeforeStart
{
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            // Missing dates already have their own "required" errors.
            if ($validator->errors()->hasAny(['task_start_date', 'task_start_time', 'task_due_date', 'task_due_time'])) {
                return;
            }

            try {
                $start = Carbon::parse($this->input('task_start_date') . ' ' . $this->input('task_start_time'));
                $due   = Carbon::parse($this->input('task_due_date') . ' ' . $this->input('task_due_time'));
            } catch (\Throwable) {
                $validator->errors()->add('task_due_date', 'Enter the start and due as a date and a time.');

                return;
            }

            if ($due->lt($start)) {
                $validator->errors()->add('task_due_date', 'The due time can’t be before the start. Move the due time later, or the start earlier.');
            }
        });
    }
}
