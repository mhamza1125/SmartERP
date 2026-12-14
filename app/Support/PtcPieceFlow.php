<?php

namespace App\Support;

/**
 * Follows the pieces of a PTC through its documents, in the order they were entered, to tell
 * first-time work from re-work. A piece is re-worked at a stage when it is issued for a stage it was
 * already issued for (or is past): rejected pieces sent for re-work, good pieces sent back, and the
 * same pieces going through the following stages again.
 *
 * Documents record quantities, not single pieces: when a stage holds both kinds, the pieces that
 * repeat the stage are taken first (nearest stage first).
 *
 * Stages are positions (0, 1, 2...) in the product's stage order.
 */
class PtcPieceFlow
{
    private const EPSILON = 0.0001;

    /** @var array<string, array<int, array{qty: float, reached: int, passed: array<int, true>}>> pieces in PTC stock, by place */
    private array $stock = [];

    /** @var array<int, array> pieces with the worker, by issuance */
    private array $issued = [];

    /** @var array<int, int> issuance => stage position it was issued for */
    private array $target = [];

    private array $released = [];

    /** @var array<int, float> issuance => re-worked quantity */
    private array $reworkByIssuance = [];

    /** @var array<int, float> stage position => re-worked quantity */
    private array $reworkByStage = [];

    /**
     * @param  string  $place  where the pieces are taken from (product size + stage)
     * @param  bool  $fromPtc  taken from this PTC's own stock (false = general stock)
     * @param  int|null  $stage  position of the stage they are at; null = Rejected, unknown or the initial issuance
     * @param  int|null  $rejectedAt  for general rejection stock: position it was rejected at, when recorded
     */
    public function issue(int $issuanceId, int $target, string $place, bool $fromPtc, float $quantity, ?int $stage, bool $isRejected = false, ?int $rejectedAt = null): void
    {
        $this->target[$issuanceId] = $target;
        $lots = $fromPtc ? $this->take($this->stock[$place], $quantity, $target) : [];

        $rest = round($quantity - array_sum(array_column($lots, 'qty')), 4);
        if ($rest > self::EPSILON) {
            // General stock: work on rejected pieces, or on pieces past the stage, is re-work
            $reached = $isRejected ? ($rejectedAt ?? $target) : ($stage !== null && $stage > $target ? $stage : -1);
            $lots[] = ['qty' => $rest, 'reached' => $reached, 'passed' => []];
        }

        foreach ($lots as $lot) {
            if ($lot['reached'] >= $target) {
                $this->reworkByIssuance[$issuanceId] = ($this->reworkByIssuance[$issuanceId] ?? 0) + $lot['qty'];
                $this->reworkByStage[$target] = ($this->reworkByStage[$target] ?? 0) + $lot['qty'];
            }
            $lot['reached'] = max($lot['reached'], $target);
            // This stage and the ones after it have to be passed again
            $lot['passed'] = array_filter($lot['passed'], fn ($passed) => $passed < $target, ARRAY_FILTER_USE_KEY);
            $this->issued[$issuanceId][] = $lot;
        }
    }

    /** An issuance without product (materials only): what is received against it is new output. */
    public function issueMaterials(int $issuanceId, int $target): void
    {
        $this->target[$issuanceId] ??= $target;
    }

    public function receive(int $issuanceId, string $place, float $quantity, bool $isRejected): void
    {
        $target = $this->target[$issuanceId] ?? null;
        if ($target === null) {
            return;
        }

        $lots = $this->take($this->issued[$issuanceId], $quantity, $target);
        $rest = round($quantity - array_sum(array_column($lots, 'qty')), 4);
        if ($rest > self::EPSILON) {
            $lots[] = ['qty' => $rest, 'reached' => $target, 'passed' => []];
        }
        foreach ($lots as $lot) {
            if (! $isRejected) {
                $lot['passed'][$target] = true;
            }
            $this->stock[$place][] = $lot;
        }
    }

    public function release(string $place, float $quantity): void
    {
        array_push($this->released, ...$this->take($this->stock[$place], $quantity, 0));
    }

    /** Re-worked quantity issued for a stage. */
    public function reworkAt(int $stage): float
    {
        return round($this->reworkByStage[$stage] ?? 0, 2);
    }

    /** @return array<int, float> issuance => re-worked quantity (only issuances with re-work) */
    public function reworkByIssuance(): array
    {
        return array_map(fn ($quantity) => round($quantity, 2), $this->reworkByIssuance);
    }

    /** Pieces that have passed a stage, each counted once; pieces sent back count again once they pass again. */
    public function passedAt(int $stage): float
    {
        $lots = array_merge($this->released, ...array_values($this->stock), ...array_values($this->issued));

        return round(array_sum(array_map(fn ($lot) => isset($lot['passed'][$stage]) ? $lot['qty'] : 0, $lots)), 2);
    }

    /** Takes a quantity out of a pool: pieces that repeat the target stage first, nearest stage first. */
    private function take(?array &$pool, float $quantity, int $target): array
    {
        $pool ??= [];
        usort($pool, function ($a, $b) use ($target) {
            $rank = fn ($lot) => $lot['reached'] >= $target ? $lot['reached'] - $target : 1000 + $target - $lot['reached'];

            return $rank($a) <=> $rank($b);
        });

        $taken = [];
        foreach ($pool as $key => $lot) {
            if ($quantity <= self::EPSILON) {
                break;
            }
            $part = min($quantity, $lot['qty']);
            $taken[] = ['qty' => $part] + $lot;
            $pool[$key]['qty'] = round($lot['qty'] - $part, 4);
            $quantity = round($quantity - $part, 4);
        }
        $pool = array_values(array_filter($pool, fn ($lot) => $lot['qty'] > self::EPSILON));

        return $taken;
    }
}
