<?php

namespace App\Support\Reports\Modules;

use App\Models\Activity;
use App\Models\ActivityLoggingFieldAnswer;
use App\Models\Agreement;
use App\Models\LoggingField;
use App\Models\Organization;
use App\Models\User;
use App\Support\Reports\Contracts\ReportModule;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportPagePacker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class ContactDetailsModule implements ReportModule
{
    use InterpretsReportConfig;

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

    public function allowsMultiple(): bool
    {
        return false;
    }

    public function orientation(): string
    {
        return 'portrait';
    }

    public function sharesPageByDefault(): bool
    {
        return false;
    }

    public function supports(Model $reportable): bool
    {
        return $reportable instanceof Agreement;
    }

    public function defaultConfig(ReportContext $context): array
    {
        $fields = $this->availableLoggingFields($context->agreement());

        return [
            'heading' => '',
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
                'loggingFieldAnswers.loggingField',
            ])
            ->orderBy('engagement_date')
            ->orderBy('id')
            ->get();

        $selectedExtras = $fields->whereInStrict('id', $config['extra_logging_field_ids']);
        $noExtras = $config['extra_logging_field_ids'] === [] && $fields->isNotEmpty();
        $entries = [];
        foreach ($activities as $activity) {
            $extra = [];
            foreach ($selectedExtras as $field) {
                $value = $this->fieldDisplay($activity, $field->id);
                $extra[] = ['label' => $field->name, 'value' => $value !== '' ? $value : '—'];
            }

            $entries[] = [
                'date' => $activity->engagement_date->format('M j, Y'),
                'title' => $activity->classificationLabel(),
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
            'no_extras' => $noExtras,
            'pages' => $this->packEntries($entries, $heading, $context->leadsWithBanner, $noExtras, $context->isLandscape()),
            'available_logging_fields' => $fields->map(fn (LoggingField $field): array => [
                'id' => $field->id,
                'name' => $field->name,
                'slug' => $field->slug,
            ])->values()->all(),
        ];
    }

    public function printView(): string
    {
        return 'reports.modules.print.contact-details';
    }

    public function editorView(): string
    {
        return 'reports.modules.editor.contact-details';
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

    /**
     * @param  list<array{date: string, title: string, organizations: string, attendees: string, summary: string, extra_fields: list<array{label: string, value: string}>}>  $entries
     * @return list<list<array{date: string, title: string, organizations: string, attendees: string, summary: string, extra_fields: list<array{label: string, value: string}>}>>
     */
    private function packEntries(array $entries, string $heading, bool $leadsWithBanner, bool $noExtras, bool $landscape): array
    {
        $heights = [];
        foreach ($entries as $entry) {
            $heights[] = $this->entryHeight($entry, $landscape);
        }

        [$first, $later] = ReportPagePacker::contentBudgets(ReportPagePacker::headingHeight($heading, $landscape), $leadsWithBanner, $landscape);
        if ($noExtras) {
            $first -= ReportPagePacker::linesHeight(1, 10, ReportPagePacker::px(6));
        }

        return ReportPagePacker::chunk($entries, $heights, $first, $later);
    }

    /**
     * @param  array{date: string, title: string, organizations: string, attendees: string, summary: string, extra_fields: list<array{label: string, value: string}>}  $entry
     */
    private function entryHeight(array $entry, bool $landscape): float
    {
        $width = ReportPagePacker::contentWidth($landscape);
        $labelWidth = ($width * 0.22) - ReportPagePacker::px(16);
        $valueWidth = ($width * 0.78) - ReportPagePacker::px(16);
        $titleWidth = ($width * 0.70) - ReportPagePacker::px(16);

        $height = ReportPagePacker::linesHeight(
            ReportPagePacker::textLines($entry['title'], $titleWidth, 11),
            11,
            ReportPagePacker::px(12),
            1.25,
        );

        $rows = [
            ['Attendees', $entry['attendees'] !== '' ? $entry['attendees'] : '—'],
            ['Summary', $entry['summary'] !== '' ? $entry['summary'] : '—'],
        ];
        if ($entry['organizations'] !== '') {
            array_unshift($rows, ['Organizations', $entry['organizations']]);
        }
        foreach ($entry['extra_fields'] as $field) {
            $rows[] = [$field['label'], $field['value']];
        }

        foreach ($rows as [$label, $value]) {
            $lines = max(
                ReportPagePacker::textLines($label, $labelWidth, 8),
                ReportPagePacker::textLines($value, $valueWidth, 10),
            );
            // mPDF sets table cells at about 1.2 line height; 1.25 keeps a little slack.
            $height += ReportPagePacker::linesHeight($lines, 10, ReportPagePacker::px(13), 1.25);
        }

        // The card's 12px bottom margin; measured cards land about 1mm under this estimate.
        return $height + ReportPagePacker::px(12);
    }
}
