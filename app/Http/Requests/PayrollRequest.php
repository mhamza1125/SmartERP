<?php

namespace App\Http\Requests;

use App\Models\Bank;
use App\Repositories\WorkHolidayRepository;
use App\Support\FinancialDate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Payroll sheet: the period header (working days, hours per day, overtime / late multipliers,
 * payment date and account) and the selected employees' own total days, attendance, paid leaves,
 * overtime hours, late hours and advances. Days, hours, rates and amounts take up to 2 decimals.
 * Authorization is done by the controller (Transaction policy).
 */
class PayrollRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** Pay Remaining (payroll.payStore): adds employees to a started month's payroll. */
    private function paying(): bool
    {
        return $this->routeIs('payroll.payStore');
    }

    /**
     * Pay Remaining: the month and its period (total days, overtime / late rates) are the saved
     * payroll's, never the form's, so the lines already paid and the new ones use the same.
     */
    protected function prepareForValidation(): void
    {
        if (! $this->paying()) {
            return;
        }
        $payroll = \App\Models\Payroll::where('month', (string) $this->route('month'))->first();
        if ($payroll) {
            $this->merge([
                'month' => $payroll->month,
                'total_working_days' => (float) $payroll->total_working_days,
                'overtime_multiplier' => (float) $payroll->overtime_multiplier,
                'late_multiplier' => (float) $payroll->late_multiplier,
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'month' => 'required|date_format:Y-m',
            'total_working_days' => 'required|numeric|min:1|max:31|decimal:0,2',
            'overtime_multiplier' => 'required|numeric|min:0|max:10|decimal:0,2',
            'late_multiplier' => 'required|numeric|min:0|max:10|decimal:0,2',
            // Yesterday or today only; re-saving a payroll keeps its own saved payment date allowed
            'payment_date' => ['bail', 'required', 'date', FinancialDate::rule($this->savedPaymentDate())],
            'bank_id' => 'required|integer|min:0',
            'description' => 'nullable|string|max:1000',
            'employee_ids' => 'required|array|min:1',
            'employee_ids.*' => 'integer|exists:employees,employee_id',
            'employees' => 'required|array',
            'employees.*.total_working_days' => 'nullable|numeric|min:0|max:31|decimal:0,2',
            'employees.*.actual_working_days' => 'nullable|numeric|min:0|max:31|decimal:0,2',
            'employees.*.paid_leaves' => 'nullable|numeric|min:0|max:31|decimal:0,2',
            'employees.*.overtime_hours' => 'nullable|numeric|min:0|decimal:0,2',
            'employees.*.late_hours' => 'nullable|numeric|min:0|decimal:0,2',
            'employees.*.temp_advance' => 'nullable|numeric|min:0|decimal:0,2',
            'employees.*.fixed_advance' => 'nullable|numeric|min:0|decimal:0,2',
            'employees.*.fixed_advance_deduction' => 'nullable|numeric|min:0|decimal:0,2',
        ];
    }

    /** Payment date of the payroll being saved again (edit: the route's month; create: the form's month). */
    private function savedPaymentDate(): ?string
    {
        if ($this->paying()) {
            return null; // a new payment: yesterday or today only
        }
        $month = (string) ($this->route('month') ?? $this->input('month'));

        return $month !== '' ? \App\Models\Payroll::where('month', $month)->value('payment_date') : null;
    }

    public function messages(): array
    {
        return [
            'employee_ids.required' => 'Select at least one employee.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $bankId = (int) $this->input('bank_id');
            if ($bankId !== 0 && ! Bank::where('bank_id', $bankId)->exists()) {
                $validator->errors()->add('bank_id', 'The selected bank / cash account is invalid.');
            }

            $headerDays = (float) $this->input('total_working_days');
            // Company holidays of the month (Work Holidays), paid on top of worked days and leaves
            $month = (string) $this->input('month');
            $holidayDays = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)
                ? app(WorkHolidayRepository::class)->paidHolidayDays($month) : 0;
            foreach ((array) $this->input('employee_ids', []) as $employeeId) {
                $row = $this->input("employees.{$employeeId}", []);
                if (($row['actual_working_days'] ?? '') === '' || ! isset($row['actual_working_days'])) {
                    $validator->errors()->add("employees.{$employeeId}.actual_working_days", 'Enter the actual working days of every selected employee.');
                }
                // The employee's own total days (default: the header's) bound worked days + paid leaves + paid holidays
                $ownDays = ($row['total_working_days'] ?? '') === '' ? $headerDays : (float) $row['total_working_days'];
                $holidays = min($holidayDays, max(0, $ownDays));
                if ((float) ($row['actual_working_days'] ?? 0) + (float) ($row['paid_leaves'] ?? 0) + $holidays > $ownDays + 0.001) {
                    $name = \App\Models\Employee::where('employee_id', $employeeId)->value('name') ?? 'Employee '.$employeeId;
                    $maxWorked = max(0, round($ownDays - (float) ($row['paid_leaves'] ?? 0) - $holidays, 2));
                    $validator->errors()->add("employees.{$employeeId}.actual_working_days", $holidays > 0
                        ? "{$name}: Worked can be at most {$maxWorked} ({$ownDays} total days - leaves - {$holidays} paid holidays). Holidays are paid automatically: do not add them to Worked."
                        : "{$name}: Worked plus paid leaves cannot be more than the total days ({$ownDays}).");
                }
                if ((float) ($row['fixed_advance_deduction'] ?? 0) > (float) ($row['fixed_advance'] ?? 0)) {
                    $validator->errors()->add("employees.{$employeeId}.fixed_advance_deduction", 'Fixed advance deduction cannot be more than the fixed advance.');
                }
            }
        });
    }

    /**
     * Header values plus the selected employees' rows, in the shape PayrollRepository::store() takes.
     */
    public function payroll(): array
    {
        $data = $this->validated();
        $selected = array_map('intval', $data['employee_ids']);
        $data['employees'] = array_intersect_key($data['employees'], array_flip($selected));
        unset($data['employee_ids']);

        return $data;
    }
}
