<?php

declare(strict_types=1);

namespace Frekvens;

use SplFixedArray;

/**
 * Tidsserie i RAM: en ringbuffert med fast kapacitet där punkter äldre än
 * retentionstiden rensas bort. Allt försvinner vid omstart, med avsikt.
 */
final class RingBuffer
{
    /**
     * Diagrammets punkter skickas med fler decimaler än vad som visas som
     * text (två), så att kurvan blir mjuk i stället för att gå i trappsteg
     * om 0,01 Hz. Webbsidan avrundar själv till två decimaler i allt som
     * visas som siffror.
     */
    public const CHART_DECIMALS = 4;

    /** @var SplFixedArray<float> */
    private SplFixedArray $t;
    /** @var SplFixedArray<float> */
    private SplFixedArray $v;
    private int $head = 0;   // index för äldsta punkten
    private int $count = 0;

    public function __construct(
        private readonly int $capacity,
        private readonly float $retentionSeconds,
    ) {
        $this->t = new SplFixedArray($capacity);
        $this->v = new SplFixedArray($capacity);
    }

    /** Lägger till en punkt. $t är unix-tid i sekunder (float). */
    public function add(float $t, float $value): float
    {
        // Håll tidsstämplarna strikt stigande så att binärsökning fungerar
        if ($this->count > 0) {
            $last = $this->t[($this->head + $this->count - 1) % $this->capacity];
            if ($t <= $last) {
                $t = $last + 0.001;
            }
        }

        if ($this->count === $this->capacity) {
            $this->t[$this->head] = $t;
            $this->v[$this->head] = $value;
            $this->head = ($this->head + 1) % $this->capacity;
        } else {
            $idx = ($this->head + $this->count) % $this->capacity;
            $this->t[$idx] = $t;
            $this->v[$idx] = $value;
            $this->count++;
        }

        $this->prune($t);

        return $t;
    }

    public function prune(?float $now = null): void
    {
        $cutoff = ($now ?? microtime(true)) - $this->retentionSeconds;
        while ($this->count > 0 && $this->t[$this->head] < $cutoff) {
            $this->head = ($this->head + 1) % $this->capacity;
            $this->count--;
        }
    }

    public function count(): int
    {
        return $this->count;
    }

    /** @return array{0: float, 1: float}|null */
    public function last(): ?array
    {
        if ($this->count === 0) {
            return null;
        }
        $i = ($this->head + $this->count - 1) % $this->capacity;

        return [$this->t[$i], $this->v[$i]];
    }

    /**
     * Hämtar punkter från och med $from. Om fler än $maxPoints finns delas
     * intervallet in i lika långa tidshinkar med min/max/medel per hink, så
     * att diagrammet fortfarande visar toppar och dalar.
     *
     * @return array{raw: bool, t: list<int>, avg: list<float>, lo: list<float>, hi: list<float>,
     *               stats: array{count:int, min:?float, max:?float, mean:?float}}
     */
    public function query(float $from, float $to, int $maxPoints): array
    {
        $this->prune($to);
        $start = $this->lowerBound($from);
        $n = $this->count - $start;

        $out = ['raw' => true, 't' => [], 'avg' => [], 'lo' => [], 'hi' => []];
        $min = INF;
        $max = -INF;
        $sum = 0.0;

        if ($n <= $maxPoints) {
            for ($k = $start; $k < $this->count; $k++) {
                $i = ($this->head + $k) % $this->capacity;
                $val = $this->v[$i];
                $out['t'][] = (int) round($this->t[$i] * 1000);
                $out['avg'][] = round($val, self::CHART_DECIMALS);
                $min = min($min, $val);
                $max = max($max, $val);
                $sum += $val;
            }
            $out['lo'] = $out['hi'] = $out['avg'];
        } else {
            $out['raw'] = false;
            $width = ($to - $from) / $maxPoints;
            $bucket = -1;
            $bLo = $bHi = $bSum = 0.0;
            $bN = 0;
            $flush = function () use (&$out, &$bucket, &$bLo, &$bHi, &$bSum, &$bN, $from, $width): void {
                if ($bN === 0) {
                    return;
                }
                $out['t'][] = (int) round(($from + ($bucket + 0.5) * $width) * 1000);
                $out['avg'][] = round($bSum / $bN, self::CHART_DECIMALS);
                $out['lo'][] = round($bLo, self::CHART_DECIMALS);
                $out['hi'][] = round($bHi, self::CHART_DECIMALS);
            };

            for ($k = $start; $k < $this->count; $k++) {
                $i = ($this->head + $k) % $this->capacity;
                $val = $this->v[$i];
                $b = min($maxPoints - 1, (int) floor(($this->t[$i] - $from) / $width));
                if ($b !== $bucket) {
                    $flush();
                    $bucket = $b;
                    $bLo = $bHi = $val;
                    $bSum = 0.0;
                    $bN = 0;
                }
                $bLo = min($bLo, $val);
                $bHi = max($bHi, $val);
                $bSum += $val;
                $bN++;
                $min = min($min, $val);
                $max = max($max, $val);
                $sum += $val;
            }
            $flush();
        }

        $out['stats'] = [
            'count' => $n,
            'min' => $n > 0 ? round($min, 2) : null,
            'max' => $n > 0 ? round($max, 2) : null,
            'mean' => $n > 0 ? round($sum / $n, 2) : null,
        ];

        return $out;
    }

    /** Första logiska index med tid >= $t. */
    private function lowerBound(float $t): int
    {
        $lo = 0;
        $hi = $this->count;
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($this->t[($this->head + $mid) % $this->capacity] < $t) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        return $lo;
    }
}
