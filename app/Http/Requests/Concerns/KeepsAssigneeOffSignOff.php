<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Validation\Validator;

/**
 * The person a task is assigned to only does it. They can't also be one of
 * its owners, who sign it off, and they can't be helping on their own task.
 */
trait KeepsAssigneeOffSignOff
{
    protected function keepAssigneeOffSignOff(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $assignee = (string) $this->input('subscriber', '');
            if ($assignee === '') {
                return;
            }

            $holds = fn (string $key) => in_array($assignee, array_map('strval', (array) $this->input($key, [])), true);

            if ($holds('owner')) {
                $validator->errors()->add('owner', 'The person assigned can’t also be an owner. Owners sign the task off, so choose someone else.');
            }
            if ($holds('sub_subscriber')) {
                $validator->errors()->add('sub_subscriber', 'The person assigned is already doing the task, so they can’t also be helping.');
            }
        });
    }
}
