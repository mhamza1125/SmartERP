<?php

namespace App\Support;

use Carbon\Carbon;
use Closure;

/**
 * Date window of financial entries (payments, expenses, journal vouchers, transfers, balance
 * adjustments, payroll payments, asset / liability entries that move cash or bank, delivery
 * expenses): only yesterday or today, never earlier and never in the future.
 *
 * "Today" is the company's day (Asia/Karachi, as for document numbers), worked out on every call,
 * so the window moves at the company's midnight. The app itself runs in UTC.
 *
 * Editing an older entry is still possible: its own stored date ($keep) stays allowed as long as
 * it is not changed; a changed date must be inside the window.
 */
final class FinancialDate
{
    public const TIMEZONE = 'Asia/Karachi';

    /** Today's date (Y-m-d) in the company's time zone. */
    public static function today(): string
    {
        return Carbon::now(self::TIMEZONE)->toDateString();
    }

    /** The earliest date allowed (Y-m-d): yesterday. */
    public static function earliest(): string
    {
        return Carbon::now(self::TIMEZONE)->subDay()->toDateString();
    }

    /** Whether a date may be used; $keep = the entry's stored date (edits), also allowed unchanged. */
    public static function allows($date, $keep = null): bool
    {
        $day = self::normalize($date);
        if ($day === null) {
            return false;
        }
        if ($keep !== null && $day === self::normalize($keep)) {
            return true;
        }

        return $day >= self::earliest() && $day <= self::today();
    }

    /** Validation rule (use after "date"); $keep as in allows(). */
    public static function rule($keep = null): Closure
    {
        return function (string $attribute, $value, Closure $fail) use ($keep) {
            if (self::normalize($value) !== null && ! self::allows($value, $keep)) {
                $fail(self::message());
            }
        };
    }

    public static function message(): string
    {
        return 'The date must be yesterday ('.formatDate(self::earliest()).') or today ('.formatDate(self::today()).'). '
            .'Earlier or future dates cannot be used for financial entries.';
    }

    /**
     * min / max for a date field (Y-m-d). On an edit the entry's own older date stays selectable
     * (min goes down to it), otherwise the browser would refuse to submit the unchanged form.
     *
     * @return array{min: string, max: string}
     */
    public static function inputRange($keep = null): array
    {
        $min = self::earliest();
        $kept = self::normalize($keep);
        if ($kept !== null && $kept < $min) {
            $min = $kept;
        }

        return ['min' => $min, 'max' => self::today()];
    }

    /** "Y-m-d" of a date value, or null when it is not a date. */
    private static function normalize($value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->toDateString();
        }
        $value = trim((string) $value);
        if ($value === '' || strtotime($value) === false) {
            return null;
        }

        return Carbon::parse($value)->toDateString();
    }
}
