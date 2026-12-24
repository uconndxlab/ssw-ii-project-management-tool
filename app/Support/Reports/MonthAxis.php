<?php

namespace App\Support\Reports;

use Illuminate\Support\Carbon;

class MonthAxis
{
    /** @var array<int, string> */
    private const LABELS = [
        1 => 'Jan',
        2 => 'Feb',
        3 => 'Mar',
        4 => 'April',
        5 => 'May',
        6 => 'June',
        7 => 'July',
        8 => 'Aug',
        9 => 'Sept',
        10 => 'Oct',
        11 => 'Nov',
        12 => 'Dec',
    ];

    /**
     * @return array{months: list<array{key: string, year: int, month: int, label: string}>, years: list<array{year: int, colspan: int}>, truncated: bool}
     */
    public static function build(?Carbon $from, ?Carbon $to, int $maxMonths = 120): array
    {
        if ($from === null || $to === null || $from->gt($to)) {
            return [
                'months' => [],
                'years' => [],
                'truncated' => false,
            ];
        }

        if ($maxMonths < 1) {
            return [
                'months' => [],
                'years' => [],
                'truncated' => true,
            ];
        }

        $cursor = $from->copy()->startOfMonth();
        $end = $to->copy()->startOfMonth();
        $months = [];
        $truncated = false;

        while ($cursor->lte($end)) {
            if (count($months) >= $maxMonths) {
                $truncated = true;
                break;
            }

            $months[] = [
                'key' => $cursor->format('Y-m'),
                'year' => (int) $cursor->year,
                'month' => (int) $cursor->month,
                'label' => self::LABELS[(int) $cursor->month],
            ];
            $cursor->addMonth();
        }

        return [
            'months' => $months,
            'years' => self::yearSpans($months),
            'truncated' => $truncated,
        ];
    }

    /**
     * Split a month axis into tables of at most $size months, in order.
     *
     * An empty axis returns one empty chunk so a totals-only table can still render.
     *
     * @param  array{months: list<array{key: string, year: int, month: int, label: string}>, years: list<array{year: int, colspan: int}>, truncated: bool}  $axis
     * @return list<array{months: list<array{key: string, year: int, month: int, label: string}>, years: list<array{year: int, colspan: int}>}>
     */
    public static function chunks(array $axis, int $size = 6): array
    {
        $months = $axis['months'];
        if ($months === []) {
            return [[
                'months' => [],
                'years' => [],
            ]];
        }

        $chunks = [];
        foreach (array_chunk($months, max(1, $size)) as $slice) {
            $chunks[] = [
                'months' => $slice,
                'years' => self::yearSpans($slice),
            ];
        }

        return $chunks;
    }

    /**
     * @param  list<array{key: string, year: int, month: int, label: string}>  $months
     * @return list<array{year: int, colspan: int}>
     */
    private static function yearSpans(array $months): array
    {
        $years = [];
        foreach ($months as $month) {
            $index = count($years) - 1;
            if ($index < 0 || $years[$index]['year'] !== $month['year']) {
                $years[] = [
                    'year' => $month['year'],
                    'colspan' => 1,
                ];

                continue;
            }

            $years[$index]['colspan']++;
        }

        return $years;
    }
}
