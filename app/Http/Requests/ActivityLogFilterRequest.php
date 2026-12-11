<?php

namespace App\Http\Requests;

use App\Repositories\ActivityLogRepository;
use App\Support\ActivitySubjects;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Filters of the Activity Log page (activityLog.index). Authorization is checked in
 * ActivityLogController.
 */
class ActivityLogFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'user_id' => ['nullable', 'integer', 'min:1'],
            'module' => ['nullable', Rule::in(array_keys(ActivitySubjects::MODULES))],
            'event' => ['nullable', Rule::in(array_keys(ActivityLogRepository::EVENTS))],
            'dfrom' => ['nullable', 'date_format:Y-m-d'],
            'dto' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:dfrom'],
            'q' => ['nullable', 'string', 'max:100'],
            'record' => ['nullable', 'string', 'regex:/^[A-Za-z]+:\d+$/'],
        ];
    }

    public function attributes(): array
    {
        return ['dfrom' => 'Date From', 'dto' => 'Date To', 'user_id' => 'User', 'q' => 'Search'];
    }
}
