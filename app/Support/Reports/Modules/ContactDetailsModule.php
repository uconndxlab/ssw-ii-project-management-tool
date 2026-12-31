<?php

namespace App\Support\Reports\Modules;

use App\Models\Activity;
use App\Models\ActivityLoggingFieldAnswer;
use App\Models\Agreement;
use App\Models\LoggingField;
use App\Models\Organization;
use App\Models\User;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportIssue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ContactDetailsModule extends BaseReportModule
{
    public function key(): string
    {
        return 'contact_details';
    }

    public function label(): string
    {
        return 'Contact Details';
    }

    public function description(): string
    {
        return 'Detailed activity entries with start date, attendees, summary, and optional logging fields.';
    }

    public function icon(): string
    {
        return 'bi-card-text';
    }

    public function pickFields(): array
    {
        return ['extra_logging_field_ids' => ['noun' => 'logging field', 'model' => LoggingField::class]];
    }

    public function issues(array $saved, array $config, array $data, ReportContext $context): array
    {
        $issues = parent::issues($saved, $config, $data, $context);
        if ($data['entries'] === []) {
            $issues[] = new ReportIssue('', 'No activities in this period', 'Only that message will print.');
        } elseif (! $config['show_family'] && ! $config['show_activity_type'] && ! $config['show_sub_activity']) {
            $issues[] = new ReportIssue('levels', 'No activity details selected', 'The entries will print without a title.');
        }

        return $issues;
    }

    public function defaultConfig(ReportContext $context): array
    {
        $fields = $this->availableLoggingFields($context->agreement());

        return [
            'heading' => '',
            'show_family' => false,
            'show_activity_type' => true,
            'show_sub_activity' => true,
            'attendees_field_id' => $this->matchingFieldId($fields, 'attendee'),
            'summary_field_id' => $this->matchingFieldId($fields, 'summary'),
            'include_internal_staff_in_attendees' => true,
            'extra_logging_field_ids' => [],
        ];
    }

    public function sanitizeConfig(array $config, ReportContext $context): array
    {
        return [
            'heading' => $this->textOverride($config['heading'] ?? null, $this->label()),
            'show_family' => $this->boolValue($config['show_family'] ?? false, false),
            'show_activity_type' => $this->boolValue($config['show_activity_type'] ?? true, true),
            'show_sub_activity' => $this->boolValue($config['show_sub_activity'] ?? true, true),
            'attendees_field_id' => $this->intOrNull($config['attendees_field_id'] ?? null),
            'summary_field_id' => $this->intOrNull($config['summary_field_id'] ?? null),
            'include_internal_staff_in_attendees' => $this->boolValue($config['include_internal_staff_in_attendees'] ?? true, true),
            'extra_logging_field_ids' => $this->selectionIds(
                $config['extra_logging_field_ids'] ?? [],
                $this->availableLoggingFields($context->agreement())->pluck('id')->all(),
            ),
        ];
    }

    public function resolveData(array $config, ReportContext $context): array
    {
        $config = $this->sanitizeConfig($config, $context);
        $heading = $this->outlineSubtitle($config, $context);
        $fields = $this->availableLoggingFields($context->agreement());
        $activities = $context->baseActivitiesQuery()
            ->with([
                'activityType.contactFamily',
                'subActivity',
                'user',
                'participants',
                'organizations',
                // A shared activity holds one set of agreement-context answers per agreement; print only this one's.
                'loggingFieldAnswers' => fn ($query) => $query
                    ->where(fn ($scope) => $scope->where('context_type', '!=', 'agreement')->orWhere('context_id', $context->agreement()->id))
                    ->with('loggingField'),
            ])
            ->orderBy('engagement_date')
            ->orderBy('id')
            ->get();

        $selectedExtras = $fields->whereInStrict('id', $config['extra_logging_field_ids']);
        $entries = [];
        foreach ($activities as $activity) {
            $extra = [];
            foreach ($selectedExtras as $field) {
                $value = $this->fieldDisplay($activity, $field->id);
                $extra[] = ['label' => $field->name, 'value' => $value !== '' ? $value : '—'];
            }

            // The lowest level that prints is the title; the levels above it go underneath.
            $levels = array_filter([
                $config['show_family'] ? $activity->activityType?->contactFamily?->name : null,
                $config['show_activity_type'] ? ($activity->activityType->name ?? 'Activity') : null,
                $config['show_sub_activity'] ? $activity->subActivity?->name : null,
            ], filled(...));

            $entries[] = [
                'date' => $activity->engagement_date->format('M j, Y'),
                'title' => array_pop($levels) ?? '',
                'parents' => implode(' › ', $levels),
                'organizations' => $activity->organizations
                    ->sortBy(fn (Organization $organization): string => mb_strtolower($organization->name))
                    ->pluck('name')
                    ->implode(', '),
                'attendees' => $this->attendees($activity, $config['attendees_field_id'], $config['include_internal_staff_in_attendees']),
                'summary' => $this->fieldDisplay($activity, $config['summary_field_id']),
                'extra_fields' => $extra,
            ];
        }

        return [
            'heading' => $heading,
            'include_internal_staff_in_attendees' => $config['include_internal_staff_in_attendees'],
            'entries' => $entries,
            'available_logging_fields' => $fields->map(fn (LoggingField $field): array => [
                'id' => $field->id,
                'name' => $field->name,
                'slug' => $field->slug,
            ])->values()->all(),
        ];
    }

    protected function viewName(): string
    {
        return 'contact-details';
    }

    /**
     * @return Collection<int, LoggingField>
     */
    private function availableLoggingFields(Agreement $agreement): Collection
    {
        return once(fn (): Collection => $this->queryLoggingFields($agreement));
    }

    /**
     * @return Collection<int, LoggingField>
     */
    private function queryLoggingFields(Agreement $agreement): Collection
    {
        $assigned = $agreement->loggingFields()->pluck('logging_fields.id');
        $answered = ActivityLoggingFieldAnswer::query()
            ->whereIn('activity_id', Activity::query()
                ->whereHas('agreements', fn (Builder $query) => $query->whereKey($agreement->id))
                ->select('activities.id'))
            ->where(fn (Builder $scope) => $scope->where('context_type', '!=', 'agreement')->orWhere('context_id', $agreement->id))
            ->distinct()
            ->pluck('logging_field_id');

        return LoggingField::query()
            ->whereIn('id', $assigned->merge($answered)->unique()->filter())
            ->ordered()
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, LoggingField>  $fields
     */
    private function matchingFieldId(Collection $fields, string $needle): ?int
    {
        $match = $fields->first(function (LoggingField $field) use ($needle): bool {
            return str_contains(mb_strtolower($field->name), $needle)
                || str_contains(mb_strtolower((string) $field->slug), $needle);
        });

        return $match instanceof LoggingField ? $match->id : null;
    }

    private function attendees(Activity $activity, ?int $fieldId, bool $includeStaff): string
    {
        $names = [];
        if ($includeStaff) {
            /** @var array<int, true> $seen */
            $seen = [];
            /** @var Collection<int, User> $people */
            $people = collect();
            if ($activity->user instanceof User) {
                $people->push($activity->user);
            }
            foreach ($activity->participants->sortBy(fn (User $user): string => mb_strtolower($user->name)) as $participant) {
                $people->push($participant);
            }

            foreach ($people as $person) {
                if (isset($seen[$person->id]) || $person->name === '') {
                    continue;
                }
                $seen[$person->id] = true;
                $names[] = $person->name;
            }
        }

        $fieldText = $this->fieldDisplay($activity, $fieldId);
        if ($fieldText !== '') {
            $names[] = $fieldText;
        }

        return implode(', ', $names);
    }

    private function fieldDisplay(Activity $activity, ?int $fieldId): string
    {
        if ($fieldId === null) {
            return '';
        }

        $parts = [];
        foreach ($activity->loggingFieldAnswers->where('logging_field_id', $fieldId)->sortBy('id') as $answer) {
            $text = $this->answerText($answer);
            if ($text !== '' && ! in_array($text, $parts, true)) {
                $parts[] = $text;
            }
        }

        return implode(', ', $parts);
    }

    private function answerText(ActivityLoggingFieldAnswer $answer): string
    {
        $field = $answer->loggingField;
        if (! $field instanceof LoggingField) {
            return '';
        }

        if ($field->field_type === 'document') {
            return $answer->originalFileName() ?? '';
        }

        $value = $answer->value;
        $labels = $field->optionLabelMap();
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $selected) {
                if (! is_scalar($selected)) {
                    continue;
                }
                $parts[] = $labels[(string) $selected] ?? (string) $selected;
            }

            return implode(', ', $parts);
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        if (! is_scalar($value)) {
            return '';
        }

        return trim($labels[(string) $value] ?? (string) $value);
    }
}
