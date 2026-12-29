<?php

namespace App\Support\Reports;

use App\Support\Reports\Contracts\ReportModule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Picks from the agreement's lists (people, certificates, activity types) that can disappear after they were saved.
 * A missing one stays in the section, with its name, until the author removes it.
 */
class ReportPicks
{
    /** Config key holding each pick's name, so a deleted record can still be named. */
    private const NAMES = 'pick_names';

    /**
     * What sanitizeConfig allowed, plus the missing picks that were already saved and are still in the form.
     *
     * @param  array<string, mixed>  $config  From sanitizeConfig.
     * @param  array<string, mixed>  $posted
     * @param  array<string, mixed>  $saved
     * @return array<string, mixed>
     */
    public static function keep(ReportModule $module, array $config, array $posted = [], array $saved = []): array
    {
        $names = [];
        foreach ($module->pickFields() as $field => $pick) {
            $current = self::ids($config[$field] ?? []);
            $missing = array_diff(array_intersect(self::ids($posted[$field] ?? []), self::ids($saved[$field] ?? [])), $current);
            $config[$field] = [...$current, ...$missing];
            $names[$field] = self::names($pick['model'], $config[$field], $saved[self::NAMES][$field] ?? []);
        }

        return $names === [] ? $config : [...$config, self::NAMES => $names];
    }

    /**
     * One issue per list in the editor that has missing picks.
     *
     * @param  array<string, mixed>  $saved
     * @param  array<string, mixed>  $config  $saved after sanitizeConfig, which leaves out what's no longer offered.
     * @return list<ReportIssue>
     */
    public static function issues(ReportModule $module, array $saved, array $config): array
    {
        $lists = [];
        foreach ($module->pickFields() as $field => $pick) {
            $missing = array_values(array_diff(self::ids($saved[$field] ?? []), self::ids($config[$field] ?? [])));
            if ($missing === []) {
                continue;
            }

            $names = self::names($pick['model'], $missing, $saved[self::NAMES][$field] ?? []);
            $list = $pick['list'] ?? $field;
            $lists[$list]['noun'] = $pick['noun'];
            foreach ($missing as $id) {
                $lists[$list]['picks'][] = ['field' => $field, 'id' => $id, 'name' => $names[$id] ?? null];
            }
        }

        return array_values(Arr::map($lists, fn (array $list, string $field): ReportIssue => self::issue($field, $list['noun'], $list['picks'])));
    }

    /**
     * @param  non-empty-list<array{field: string, id: int, name: ?string}>  $picks
     */
    private static function issue(string $field, string $noun, array $picks): ReportIssue
    {
        $one = count($picks) === 1;
        $names = array_map(fn (array $pick): string => $pick['name'] ?? 'Deleted '.$noun, $picks);

        return new ReportIssue(
            field: $field,
            title: match (true) {
                ! $one => count($picks).' '.Str::plural($noun).' are no longer on this agreement',
                $picks[0]['name'] === null => '1 '.$noun.' is no longer on this agreement',
                default => $names[0].' is no longer on this agreement',
            },
            detail: $one ? 'Remove this '.$noun.' from the section.' : Arr::join($names, ', ', ' and ').'. Remove them from this section.',
            stops: true,
            picks: array_map(fn (array $pick, string $name): array => ['field' => $pick['field'], 'id' => $pick['id'], 'name' => $name], $picks, $names),
        );
    }

    /**
     * @param  class-string<Model>  $model
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private static function names(string $model, array $ids, mixed $saved): array
    {
        $current = $ids === [] ? [] : $model::query()->findMany($ids)
            ->mapWithKeys(fn (Model $record): array => [(int) $record->getKey() => $record->getAttribute('name')])
            ->all();

        return array_filter(array_intersect_key($current + (is_array($saved) ? $saved : []), array_flip($ids)), is_string(...));
    }

    /**
     * @return list<int>
     */
    private static function ids(mixed $value): array
    {
        $ids = array_filter(is_array($value) ? $value : [], fn (mixed $id): bool => is_int($id) || (is_string($id) && ctype_digit($id)));

        return array_values(array_unique(array_map(intval(...), $ids)));
    }
}
