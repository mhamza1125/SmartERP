<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Next document numbers (F-16, D7: unique, gaps allowed). Every number is the highest existing
 * number of its series + 1, read with a locking read (SELECT ... FOR UPDATE) inside the caller's
 * transaction, so two saves never get the same number and deleting a record never makes its
 * number come back. Formats are unchanged:
 *
 *   order     SLE-O{NNN}-{YY}               (only when the user leaves Order No empty)
 *   job       {customer_no}/J{YY}-{NNN}      per customer and year
 *   delivery  SLE-D{NNN}-{YY}               (only when the user leaves Delivery No empty)
 *   issuance  I{YYMM}{NNNN}                  issuances, machine issues, material processing
 *   PTC       {YYMM}{NNN}
 *   adjust.   ADJ-{YYMM}{NNN}
 *   receipt   R{n}                           n-th receipt of one issuance
 *   purchase  P{YYMM}{NNN}
 *   receiving R{n}-{purchase_no}             purchase receipts;  return  Return{n}-{receive_no}
 *   del. ret. DR-{YYMM}-{NNN}
 *   wage slip WS-{YYMM}-{NNN}                wages paid to an employee / contractor
 *   parties   CU{NNNN} customer, E{NNNN} employee, V{NNNN} vendor, C{NNNN} contractor
 *   items     M{NNNN} material, M{NNNN} machine (separate tables, separate series)
 *   PTC docs  {ptcNo}-{NNN} issuance, [{ptcNo}-]R{n}-I{issuance} receipt, {ptcNo}-REL{n} release
 *
 * Years / months are taken in Asia/Karachi (the business's clock; config app.timezone stays UTC).
 * $preview = true reads without a lock (to pre-fill a form); the saved number is taken again, so
 * the number on a form is only a preview and never trusted. Never COUNT + 1: after a deletion a
 * count repeats a number that still exists (the duplicate purchase number of 2026-12-17).
 */
class DocumentNumbers
{
    public const TIMEZONE = 'Asia/Karachi';

    public static function now(): Carbon
    {
        return Carbon::now(self::TIMEZONE);
    }

    public function nextOrderNo(bool $preview = false): string
    {
        $yy = self::now()->format('y');

        return $this->next('orders', 'order_no', 'SLE-O', "-{$yy}", 3, $preview);
    }

    public function nextJobNo(string $customerNo, bool $preview = false): string
    {
        return $this->next('orders', 'job_no', $customerNo.'/J'.self::now()->format('y').'-', '', 3, $preview);
    }

    public function nextDeliveryNo(bool $preview = false): string
    {
        $yy = self::now()->format('y');

        return $this->next('deliveries', 'delivery_no', 'SLE-D', "-{$yy}", 3, $preview);
    }

    public function nextIssuanceNo(bool $preview = false): string
    {
        return $this->next('stocks', 'stock_no', 'I'.self::now()->format('ym'), '', 4, $preview);
    }

    public function nextPtcNo(bool $preview = false): string
    {
        return $this->next('stocks', 'stock_no', self::now()->format('ym'), '', 3, $preview, fn ($q) => $q->where('is_ptc_master', 1));
    }

    public function nextAdjustmentNo(bool $preview = false): string
    {
        return $this->next('stocks', 'stock_no', 'ADJ-'.self::now()->format('ym'), '', 3, $preview);
    }

    /** General issuance (material only, no PTC): GI-{YYMM}{NNN}. */
    public function nextGeneralIssuanceNo(bool $preview = false): string
    {
        return $this->next('stocks', 'stock_no', 'GI-'.self::now()->format('ym'), '', 3, $preview);
    }

    /** Material returned from a general issuance: GR-{YYMM}{NNN}. */
    public function nextGeneralReturnNo(bool $preview = false): string
    {
        return $this->next('stocks', 'stock_no', 'GR-'.self::now()->format('ym'), '', 3, $preview);
    }

    /** R{n}: the n-th receipt against one (non-PTC) issuance. */
    public function nextIssuanceReceiptNo(int $issueId, bool $preview = false): string
    {
        return $this->next('stocks', 'stock_no', 'R', '', 1, $preview, fn ($q) => $q->where('issue_id', $issueId)->where('stock_type', 1));
    }

    public function nextPurchaseNo(bool $preview = false): string
    {
        return $this->next('purchases', 'purchase_no', 'P'.self::now()->format('ym'), '', 3, $preview);
    }

    /** R{n}-{purchase_no}: the n-th receiving of one purchase (receive_no is unique table-wide). */
    public function nextReceiveNo(string $purchaseNo, bool $preview = false): string
    {
        return $this->next('receives', 'receive_no', 'R', '-'.$purchaseNo, 1, $preview);
    }

    /** Return{n}-{receive_no}: the n-th purchase return of one receiving. */
    public function nextPurchaseReturnNo(string $receiveNo, bool $preview = false): string
    {
        return $this->next('returns', 'return_no', 'Return', '-'.$receiveNo, 1, $preview);
    }

    public function nextDeliveryReturnNo(bool $preview = false): string
    {
        return $this->next('delivery_returns', 'return_no', 'DR-'.self::now()->format('ym').'-', '', 3, $preview);
    }

    /** WS-{YYMM}-{NNN}: a wage payment. $yymm = another month's series (numbering older payments). */
    public function nextWageSlipNo(bool $preview = false, ?string $yymm = null): string
    {
        return $this->next('transactions', 'wage_slip_no', 'WS-'.($yymm ?? self::now()->format('ym')).'-', '', 3, $preview);
    }

    public function nextCustomerNo(bool $preview = false): string
    {
        return $this->next('customers', 'customer_no', 'CU', '', 4, $preview);
    }

    public function nextEmployeeNo(bool $preview = false): string
    {
        return $this->next('employees', 'employee_no', 'E', '', 4, $preview);
    }

    public function nextVendorNo(bool $preview = false): string
    {
        return $this->next('vendors', 'vendor_no', 'V', '', 4, $preview);
    }

    public function nextContractorNo(bool $preview = false): string
    {
        return $this->next('vendors', 'vendor_no', 'C', '', 4, $preview);
    }

    public function nextMaterialNo(bool $preview = false): string
    {
        return $this->next('materials', 'material_no', 'M', '', 4, $preview);
    }

    public function nextMachineNo(bool $preview = false): string
    {
        return $this->next('machines', 'machine_no', 'M', '', 4, $preview);
    }

    /** {ptcNo}-{NNN}: an issuance of one PTC. */
    public function nextPtcIssuanceNo(string $ptcNo, bool $preview = false): string
    {
        return $this->next('stocks', 'stock_no', $ptcNo.'-', '', 3, $preview);
    }

    /** {prefix}R{n}-I{issuanceNo}: the n-th receipt of one PTC issuance. */
    public function nextPtcReceiptNo(string $prefix, string $issuanceNo, bool $preview = false): string
    {
        return $this->next('stocks', 'stock_no', $prefix.'R', '-I'.$issuanceNo, 1, $preview);
    }

    /** {ptcNo}-REL{n}: the n-th release of one PTC. */
    public function nextPtcReleaseNo(string $ptcNo, bool $preview = false): string
    {
        return $this->next('stocks', 'stock_no', $ptcNo.'-REL', '', 1, $preview);
    }

    /**
     * Runs a save that takes document numbers in its own transaction and, should the number still
     * clash with a record (unique index: a save that took the same number at the same moment), runs
     * the whole save again with a fresh number, so the user never sees a duplicate-number error.
     * Inside an outer transaction the save still runs in its own (nested: savepoint) transaction,
     * so a failure rolls back all of its writes; it is not retried there (only a whole transaction can be).
     *
     * @template T
     *
     * @param  callable(): T  $save
     * @return T
     */
    public static function saving(callable $save, int $attempts = 3): mixed
    {
        if (DB::transactionLevel() > 0) {
            return DB::transaction($save);
        }
        for ($try = 1; ; $try++) {
            try {
                return DB::transaction($save, 3);
            } catch (UniqueConstraintViolationException $e) {
                if ($try >= $attempts) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Highest "{prefix}{digits}{suffix}" in the column + 1, zero-padded to $width (wider numbers are
     * kept as they are). Values of another shape (typed by hand) are ignored.
     */
    private function next(string $table, string $column, string $prefix, string $suffix, int $width, bool $preview, ?\Closure $scope = null): string
    {
        if (! $preview && DB::transactionLevel() === 0) {
            throw new \LogicException('Document numbers must be taken inside the save\'s transaction.');
        }
        $escape = fn (string $text) => str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $text);
        $query = DB::table($table)->where($column, 'like', $escape($prefix).'%'.$escape($suffix))
            ->when($scope, $scope);
        if (! $preview) {
            $query->lockForUpdate();
        }
        $pattern = '/^'.preg_quote($prefix, '/').'(\d+)'.preg_quote($suffix, '/').'$/';
        $max = 0;
        foreach ($query->pluck($column) as $value) {
            if (preg_match($pattern, (string) $value, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        return $prefix.str_pad((string) ($max + 1), $width, '0', STR_PAD_LEFT).$suffix;
    }
}
