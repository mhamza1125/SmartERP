<?php

namespace App\Http\Requests;

use App\Repositories\WorkHolidayRepository;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * A company holiday period: From / To dates (one day: the same date twice; may cross months) and its
 * name. Periods may not share a date with another holiday, so no day is counted twice.
 * Authorization is done by the controller (Attendance policy).
 */
class WorkHolidayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'date_from' => 'required|date_format:Y-m-d',
            'date_to' => 'required|date_format:Y-m-d|after_or_equal:date_from',
            'description' => 'required|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'date_to.after_or_equal' => 'The To date cannot be before the From date.',
            'description.required' => 'Enter the holiday name (e.g. Eid ul Fitr, Independence Day, Annual closure).',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->any()) {
                return;
            }
            $from = Carbon::parse($this->input('date_from'));
            $to = Carbon::parse($this->input('date_to'));
            if ($from->diffInDays($to) + 1 > WorkHolidayRepository::MAX_DAYS) {
                $validator->errors()->add('date_to', 'One holiday period can cover at most '.WorkHolidayRepository::MAX_DAYS.' days. Check the dates.');

                return;
            }

            $exceptId = $this->route('id') ? (int) $this->route('id') : null;
            $other = app(WorkHolidayRepository::class)->overlapping($from->toDateString(), $to->toDateString(), $exceptId);
            if ($other) {
                $validator->errors()->add('date_from', 'These dates overlap the holiday "'.$other->description.'" ('
                    .formatDate($other->date_from).' to '.formatDate($other->date_to).'). Change that holiday instead, or pick other dates.');
            }
        });
    }
}
