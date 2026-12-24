<?php

namespace App\Support\Reports\Modules;

use App\Models\Agreement;
use App\Support\Reports\ReportContext;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;

trait InterpretsReportConfig
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function outlineSubtitle(array $config, ReportContext $context): string
    {
        return $this->filledString($config['heading'] ?? null, $this->label());
    }

    protected function stringValue(mixed $value, string $default = ''): string
    {
        return is_string($value) ? trim($value) : $default;
    }

    protected function textOverride(mixed $value, string $default): string
    {
        $text = $this->stringValue($value);

        return $text === $default ? '' : $text;
    }

    protected function filledString(mixed $value, string $default): string
    {
        $text = $this->stringValue($value);

        return $text !== '' ? $text : $default;
    }

    protected function boolValue(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === 1 || $value === '1' || $value === 'true' || $value === 'on') {
            return true;
        }

        if ($value === 0 || $value === '0' || $value === 'false' || $value === 'off') {
            return false;
        }

        return $default;
    }

    protected function intOrNull(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && preg_match('/^\d+$/', $value) === 1 && (int) $value > 0) {
            return (int) $value;
        }

        return null;
    }

    /**
     * @return list<int>
     */
    protected function intList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $ids = [];
        foreach ($value as $item) {
            $id = $this->intOrNull($item);
            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return list<string>
     */
    protected function cleanLines(mixed $value): array
    {
        if (is_string($value)) {
            $items = preg_split('/\R/u', $value) ?: [];
        } elseif (is_array($value)) {
            $items = $value;
        } else {
            $items = [];
        }

        $lines = [];
        foreach ($items as $item) {
            // Rows posted by x-inline-string-list: {value, _delete}.
            if (is_array($item)) {
                if (($item['_delete'] ?? '0') === '1') {
                    continue;
                }
                $item = $item['value'] ?? null;
            }
            if (! is_string($item) && ! is_int($item) && ! is_float($item)) {
                continue;
            }

            $text = trim((string) $item);
            if ($text === '') {
                continue;
            }

            $lines[] = $text;
        }

        return $lines;
    }

    /**
     * @param  array<int, mixed>  $available
     * @return list<int>
     */
    protected function selectionIds(mixed $value, array $available): array
    {
        return array_values(array_intersect($this->intList($value), $available));
    }

    protected function configDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $parsed = Carbon::createFromFormat('!Y-m-d', $value);
        if (! $parsed instanceof Carbon || $parsed->format('Y-m-d') !== $value) {
            return null;
        }

        return $parsed->startOfDay();
    }

    protected function dateString(mixed $value): string
    {
        return $this->configDate($value)?->toDateString() ?? '';
    }

    protected function carbonDate(mixed $value): ?Carbon
    {
        if ($value instanceof Carbon) {
            return $value->copy()->startOfDay();
        }

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance(DateTimeImmutable::createFromInterface($value))->startOfDay();
        }

        if (is_string($value) && $value !== '') {
            return Carbon::parse($value)->startOfDay();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    protected function reportingWindow(array $config, ReportContext $context): array
    {
        $agreement = $context->agreement();
        $from = $this->configDate($config['window_start'] ?? null)
            ?? $this->carbonDate($context->periodStart)
            ?? $this->carbonDate($agreement->start_date);
        $to = $this->configDate($config['window_end'] ?? null)
            ?? $this->carbonDate($context->periodEnd)
            ?? $this->carbonDate($agreement->extension_end_date ?? $agreement->end_date);

        return [$from, $to];
    }

    protected function rangeLabel(?Carbon $from, ?Carbon $to): string
    {
        if ($from !== null && $to !== null) {
            return $from->format('F j, Y').' – '.$to->format('F j, Y');
        }

        if ($from !== null) {
            return $from->format('F j, Y');
        }

        if ($to !== null) {
            return $to->format('F j, Y');
        }

        return '';
    }

    protected function agreementWindowHint(Agreement $agreement): string
    {
        $start = $this->carbonDate($agreement->start_date);
        $end = $this->carbonDate($agreement->extension_end_date ?? $agreement->end_date);
        $range = $this->rangeLabel($start, $end);

        if ($range === '') {
            return 'Leave blank to use the report period. This agreement has no start or end date.';
        }

        return 'Leave blank to use the report period. Agreement runs '.$range.'.';
    }
}
