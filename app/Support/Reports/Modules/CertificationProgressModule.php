<?php

namespace App\Support\Reports\Modules;

use App\Enums\CertificateRequirementKind;
use App\Enums\CertificateRequirementPhase;
use App\Models\ActivityCertificationCandidate;
use App\Models\Agreement;
use App\Models\Certificate;
use App\Models\CertificateAttestation;
use App\Models\CertificateAward;
use App\Models\CertificateEnrollment;
use App\Models\CertificateRequirement;
use App\Models\CertificationCandidate;
use App\Services\CertificateProgressService;
use App\Support\Reports\Contracts\ReportModule;
use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportPagePacker;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class CertificationProgressModule implements ReportModule
{
    use InterpretsReportConfig;

    public function key(): string
    {
        return 'certification_progress';
    }

    public function label(): string
    {
        return 'Certification Progress';
    }

    public function description(): string
    {
        return 'Combined requirements and candidate quarterly completion matrix.';
    }

    public function icon(): string
    {
        return 'bi-award';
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
        $agreement = $context->agreement();
        $agreement->loadMissing('certificationCandidates.candidate.enrollments');
        $candidates = $agreement->certificationCandidates->pluck('candidate')->filter();

        return [
            'heading' => '',
            'year' => ($context->periodEnd ?? now())->year,
            'certificate_ids' => $this->intList($candidates->pluck('enrollments')->collapse()->pluck('certificate_id')->all()),
            'candidate_ids' => $candidates->pluck('id')->all(),
            'candidates_per_page' => 2,
        ];
    }

    public function sanitizeConfig(array $config, ReportContext $context): array
    {
        $available = $this->defaultConfig($context);

        return [
            'heading' => $this->textOverride($config['heading'] ?? null, $this->label()),
            'year' => $this->reportYear($config['year'] ?? null, $context),
            'certificate_ids' => $this->selectionIds($config['certificate_ids'] ?? [], $available['certificate_ids']),
            'candidate_ids' => $this->selectionIds($config['candidate_ids'] ?? [], $available['candidate_ids']),
            'candidates_per_page' => $this->candidatesPerPage($config['candidates_per_page'] ?? null),
        ];
    }

    public function resolveData(array $config, ReportContext $context): array
    {
        $config = $this->sanitizeConfig($config, $context);
        $heading = $this->outlineSubtitle($config, $context);
        $agreement = $context->agreement();
        $year = $config['year'];
        $cutoff = $this->cutoff($year, $context);
        $agreement->loadMissing([
            'certificationCandidates.candidate.enrollments.certificate.requirements',
            'certificationCandidates.candidate.enrollments.awards',
        ]);

        /** @var list<array{id: int, name: string}> $availableCandidates */
        $availableCandidates = [];
        /** @var array<int, Certificate> $certificatesById */
        $certificatesById = [];
        /** @var list<CertificationCandidate> $selectedCandidates */
        $selectedCandidates = [];
        /** @var array<int, array<int, CertificateEnrollment>> $enrollments */
        $enrollments = [];

        foreach ($agreement->certificationCandidates as $link) {
            $candidate = $link->candidate;
            if (! $candidate instanceof CertificationCandidate) {
                continue;
            }

            $availableCandidates[] = ['id' => $candidate->id, 'name' => $candidate->name];
            foreach ($candidate->enrollments as $enrollment) {
                $certificate = $enrollment->certificate;
                if ($certificate instanceof Certificate) {
                    $certificatesById[$certificate->id] = $certificate;
                }
            }

            if (! in_array($candidate->id, $config['candidate_ids'], true)) {
                continue;
            }

            $selectedCandidates[] = $candidate;
            foreach ($candidate->enrollments as $enrollment) {
                $enrollments[$candidate->id][$enrollment->certificate_id] ??= $enrollment;
            }
        }

        $certificateModels = collect($certificatesById)
            ->sortBy(fn (Certificate $certificate): string => sprintf('%010d-%s', $certificate->sort_order, mb_strtolower($certificate->name)))
            ->values();
        $availableCertificates = $certificateModels
            ->map(fn (Certificate $certificate): array => ['id' => $certificate->id, 'name' => $certificate->name])
            ->all();

        $certificateModels = $certificateModels->whereInStrict('id', $config['certificate_ids'])->values();

        $progress = app(CertificateProgressService::class);
        /** @var array<int, array<int, Collection<int, array<string, mixed>>>> $resultsByCandidate */
        $resultsByCandidate = [];
        foreach ($certificateModels as $certificate) {
            foreach ($selectedCandidates as $candidate) {
                $enrollment = $enrollments[$candidate->id][$certificate->id] ?? null;
                if (! $enrollment instanceof CertificateEnrollment) {
                    continue;
                }

                $previousAwardDate = $enrollment->cycle > 1 ? $this->previousAwardDate($enrollment) : null;
                $resultsByCandidate[$candidate->id][$certificate->id] = $progress->evaluate($enrollment, $previousAwardDate)['requirements'];
            }
        }

        /** @var list<array{heading: string, rows: list<array{label: string, cert: string, recert: string, cells: list<array{not_enrolled: bool, prev: int, q1: int, q2: int, q3: int, q4: int, total: int, percent: int|null}>}>}> $sections */
        $sections = [];
        foreach ($certificateModels as $certificate) {
            $rows = [];
            foreach ($this->unifiedRequirements($certificate) as $pair) {
                $cells = [];
                foreach ($selectedCandidates as $candidate) {
                    $enrollment = $enrollments[$candidate->id][$certificate->id] ?? null;
                    if (! $enrollment instanceof CertificateEnrollment) {
                        $cells[] = $this->emptyCell(true);

                        continue;
                    }

                    $active = $this->activeRequirement($pair['initial'], $pair['renewal'], $enrollment, $certificate->renewal_matches_initial);
                    $result = null;
                    if ($active instanceof CertificateRequirement) {
                        $found = ($resultsByCandidate[$candidate->id][$certificate->id] ?? null)?->get($active->id);
                        $result = is_array($found) ? $found : null;
                    }
                    $cells[] = $this->progressCell($result, $active, $year, $cutoff);
                }

                $rows[] = [
                    'label' => $this->requirementRowLabel($pair['initial'], $pair['renewal']),
                    'cert' => $this->targetText($pair['initial']),
                    'recert' => $certificate->renewal_matches_initial ? $this->targetText($pair['initial']) : $this->targetText($pair['renewal']),
                    'cells' => $cells,
                ];
            }

            $sections[] = [
                'heading' => mb_strtoupper($certificate->name),
                'rows' => $rows,
            ];
        }

        $candidateRows = array_map(fn (CertificationCandidate $candidate): array => [
            'id' => $candidate->id,
            'name' => $candidate->name,
        ], $selectedCandidates);
        $bands = $this->candidateBands($candidateRows, $sections, $config['candidates_per_page']);
        $footnotes = [
            'Q1 - Jan. - March, Q2 - Apr. - Jun., Q3 - Jul. - Sep., Q4 - Oct. - Dec. '.$year,
            '"Prev." denotes any requirements met prior to the current calendar year.',
        ];

        return [
            'heading' => $heading,
            'year' => $year,
            'candidates_per_page' => $config['candidates_per_page'],
            'available_candidates' => $availableCandidates,
            'available_certificates' => $availableCertificates,
            'empty_message' => match (true) {
                $config['candidate_ids'] === [] => 'No candidates selected.',
                $config['certificate_ids'] === [] => 'No certificates selected.',
                default => 'No certification requirements in this report.',
            },
            'candidate_bands' => $bands,
            'pages' => $this->packBands($bands, $footnotes, $heading, $context->leadsWithBanner, $context->isLandscape()),
            'footnotes' => $footnotes,
        ];
    }

    public function printView(): string
    {
        return 'reports.modules.print.certification-progress';
    }

    public function editorView(): string
    {
        return 'reports.modules.editor.certification-progress';
    }

    private function reportYear(mixed $value, ReportContext $context): int
    {
        $default = ($context->periodEnd ?? now())->year;
        $year = null;
        if (is_int($value)) {
            $year = $value;
        } elseif (is_string($value) && preg_match('/^\d{4}$/', $value) === 1) {
            $year = (int) $value;
        }

        if ($year === null || $year < 1900 || $year > 2200) {
            return $default;
        }

        return $year;
    }

    private function candidatesPerPage(mixed $value): int
    {
        $number = null;
        if (is_int($value)) {
            $number = $value;
        } elseif (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $number = (int) $value;
        }

        if ($number === null) {
            return 2;
        }

        return min(3, max(1, $number));
    }

    private function cutoff(int $year, ReportContext $context): CarbonInterface
    {
        $cutoff = Carbon::parse($year.'-12-31')->endOfDay();
        $periodEnd = $context->periodEnd?->copy()->endOfDay();
        if ($periodEnd !== null && $periodEnd->lt($cutoff)) {
            return $periodEnd;
        }

        return $cutoff;
    }

    private function previousAwardDate(CertificateEnrollment $enrollment): ?CarbonInterface
    {
        $award = $enrollment->awards
            ->whereNotNull('awarded_at')
            ->whereNull('revoked_at')
            ->sortByDesc(fn (CertificateAward $award): int => $award->awarded_at?->getTimestamp() ?? 0)
            ->first();

        return $award instanceof CertificateAward ? $award->awarded_at : null;
    }

    /**
     * @return list<array{initial: ?CertificateRequirement, renewal: ?CertificateRequirement}>
     */
    private function unifiedRequirements(Certificate $certificate): array
    {
        $requirements = $certificate->requirements;
        $initials = $requirements
            ->filter(fn (CertificateRequirement $requirement): bool => $requirement->phase === CertificateRequirementPhase::Initial)
            ->sortBy(fn (CertificateRequirement $requirement): string => sprintf('%010d-%010d', $requirement->sort_order, $requirement->id))
            ->values();
        $renewals = $requirements
            ->filter(fn (CertificateRequirement $requirement): bool => $requirement->phase === CertificateRequirementPhase::Renewal)
            ->sortBy(fn (CertificateRequirement $requirement): string => sprintf('%010d-%010d', $requirement->sort_order, $requirement->id))
            ->values();

        /** @var array<int, true> $used */
        $used = [];
        $rows = [];
        foreach ($initials as $initial) {
            $renewal = $this->matchRenewal($initial, $renewals, $used);
            if ($renewal instanceof CertificateRequirement) {
                $used[$renewal->id] = true;
            }
            $rows[] = ['initial' => $initial, 'renewal' => $renewal];
        }

        foreach ($renewals as $renewal) {
            if (isset($used[$renewal->id])) {
                continue;
            }
            $rows[] = ['initial' => null, 'renewal' => $renewal];
        }

        return $rows;
    }

    /**
     * @param  Collection<int, CertificateRequirement>  $renewals
     * @param  array<int, true>  $used
     */
    private function matchRenewal(CertificateRequirement $initial, Collection $renewals, array $used): ?CertificateRequirement
    {
        $label = $this->normalizedRequirementLabel($initial->label);
        if ($label !== '') {
            $byLabel = $renewals->first(function (CertificateRequirement $renewal) use ($label, $used): bool {
                return ! isset($used[$renewal->id]) && $this->normalizedRequirementLabel($renewal->label) === $label;
            });
            if ($byLabel instanceof CertificateRequirement) {
                return $byLabel;
            }
        }

        $key = $this->requirementMatchKey($initial);
        $byKey = $renewals->first(function (CertificateRequirement $renewal) use ($key, $used): bool {
            return ! isset($used[$renewal->id]) && $this->requirementMatchKey($renewal) === $key;
        });

        return $byKey instanceof CertificateRequirement ? $byKey : null;
    }

    private function normalizedRequirementLabel(mixed $label): string
    {
        if (! is_string($label)) {
            return '';
        }

        $collapsed = preg_replace('/\s+/u', ' ', mb_strtolower(trim($label)));

        return is_string($collapsed) ? $collapsed : '';
    }

    private function requirementMatchKey(CertificateRequirement $requirement): string
    {
        return implode('|', [
            $requirement->kind->value,
            (string) ($requirement->activity_type_id ?? ''),
            (string) ($requirement->certification_instrument_id ?? ''),
            (string) ($requirement->certification_role_id ?? ''),
        ]);
    }

    private function activeRequirement(?CertificateRequirement $initial, ?CertificateRequirement $renewal, CertificateEnrollment $enrollment, bool $renewalMatchesInitial): ?CertificateRequirement
    {
        if ($enrollment->phase === CertificateRequirementPhase::Renewal && ! $renewalMatchesInitial) {
            return $renewal;
        }

        return $initial;
    }

    private function requirementRowLabel(?CertificateRequirement $initial, ?CertificateRequirement $renewal): string
    {
        $label = $this->requirementLabel($initial);
        if ($label === '') {
            $label = $this->requirementLabel($renewal);
        }
        if ($label !== '') {
            return $label;
        }

        $requirement = $initial ?? $renewal;

        return $requirement instanceof CertificateRequirement ? $requirement->kind->label() : 'Requirement';
    }

    private function requirementLabel(?CertificateRequirement $requirement): string
    {
        if (! $requirement instanceof CertificateRequirement) {
            return '';
        }

        return trim((string) $requirement->label);
    }

    private function targetText(?CertificateRequirement $requirement): string
    {
        return $requirement instanceof CertificateRequirement ? (string) $requirement->target_count : 'NA';
    }

    /**
     * @param  array<string, mixed>|null  $result
     * @return array{not_enrolled: bool, prev: int, q1: int, q2: int, q3: int, q4: int, total: int, percent: int|null}
     */
    private function progressCell(?array $result, ?CertificateRequirement $requirement, int $year, CarbonInterface $cutoff): array
    {
        $cell = $this->emptyCell(false);
        if ($result === null || ! $requirement instanceof CertificateRequirement) {
            return $cell;
        }

        if ($requirement->kind === CertificateRequirementKind::Attestation) {
            $attestation = $result['attestation'] ?? null;
            if ($attestation instanceof CertificateAttestation && $attestation->satisfied) {
                $satisfiedAt = $this->carbonDate($attestation->satisfied_at);
                if ($satisfiedAt === null) {
                    $cell['prev'] = 1;
                } else {
                    $this->addUnits($cell, $satisfiedAt, $year, $cutoff, 1);
                }
            }
        } else {
            $evidence = $result['evidence'] ?? null;
            if ($evidence instanceof Collection) {
                foreach ($evidence as $item) {
                    if (! is_array($item) || ($item['reason'] ?? null) !== null) {
                        continue;
                    }

                    $tag = $item['tag'] ?? null;
                    if (! $tag instanceof ActivityCertificationCandidate) {
                        continue;
                    }

                    $units = $this->evidenceUnits($requirement->kind, $item['submission'] ?? null, (int) $tag->completion_units);
                    if ($units !== 0) {
                        $this->addUnits($cell, $tag->activity->engagement_date, $year, $cutoff, $units);
                    }
                }
            }
        }

        $cell['total'] = $cell['prev'] + $cell['q1'] + $cell['q2'] + $cell['q3'] + $cell['q4'];
        $cell['percent'] = $requirement->target_count > 0
            ? (int) round(min(100, ($cell['total'] / $requirement->target_count) * 100))
            : null;

        return $cell;
    }

    private function evidenceUnits(CertificateRequirementKind $kind, mixed $submission, int $completionUnits): int
    {
        return match ($kind) {
            CertificateRequirementKind::ActivityCount => $completionUnits,
            CertificateRequirementKind::ToolSubmission, CertificateRequirementKind::TrainingSections => $submission !== null ? 1 : 0,
            CertificateRequirementKind::Attestation => 0,
        };
    }

    /**
     * @param  array{not_enrolled: bool, prev: int, q1: int, q2: int, q3: int, q4: int, total: int, percent: int|null}  $cell
     */
    private function addUnits(array &$cell, CarbonInterface $date, int $year, CarbonInterface $cutoff, int $units): void
    {
        if ($date->gt($cutoff)) {
            return;
        }

        if ($date->year < $year) {
            $cell['prev'] += $units;

            return;
        }

        if ($date->year !== $year) {
            return;
        }

        if ($date->month <= 3) {
            $cell['q1'] += $units;
        } elseif ($date->month <= 6) {
            $cell['q2'] += $units;
        } elseif ($date->month <= 9) {
            $cell['q3'] += $units;
        } else {
            $cell['q4'] += $units;
        }
    }

    /**
     * @return array{not_enrolled: bool, prev: int, q1: int, q2: int, q3: int, q4: int, total: int, percent: int|null}
     */
    private function emptyCell(bool $notEnrolled): array
    {
        return [
            'not_enrolled' => $notEnrolled,
            'prev' => 0,
            'q1' => 0,
            'q2' => 0,
            'q3' => 0,
            'q4' => 0,
            'total' => 0,
            'percent' => null,
        ];
    }

    /**
     * @param  list<array{id: int, name: string}>  $candidates
     * @param  list<array{heading: string, rows: list<array{label: string, cert: string, recert: string, cells: list<array{not_enrolled: bool, prev: int, q1: int, q2: int, q3: int, q4: int, total: int, percent: int|null}>}>}>  $sections
     * @return list<array{candidates: list<array{id: int, name: string}>, sections: list<array{heading: string, rows: list<array{label: string, cert: string, recert: string, cells: list<array{not_enrolled: bool, prev: int, q1: int, q2: int, q3: int, q4: int, total: int, percent: int|null}>}>}>}>
     */
    private function candidateBands(array $candidates, array $sections, int $perPage): array
    {
        if ($sections === []) {
            return [];
        }

        $chunks = array_chunk($candidates, max(1, $perPage));
        $bands = [];
        $offset = 0;

        foreach ($chunks as $chunk) {
            $count = count($chunk);
            $bandSections = [];
            foreach ($sections as $section) {
                $rows = [];
                foreach ($section['rows'] as $row) {
                    $rows[] = [
                        'label' => $row['label'],
                        'cert' => $row['cert'],
                        'recert' => $row['recert'],
                        'cells' => array_slice($row['cells'], $offset, $count),
                    ];
                }
                $bandSections[] = ['heading' => $section['heading'], 'rows' => $rows];
            }

            $bands[] = ['candidates' => $chunk, 'sections' => $bandSections];
            $offset += $count;
        }

        return $bands;
    }

    /**
     * @param  list<array{candidates: list<array{id: int, name: string}>, sections: list<array{heading: string, rows: list<array{label: string, cert: string, recert: string, cells: list<array{not_enrolled: bool, prev: int, q1: int, q2: int, q3: int, q4: int, total: int, percent: int|null}>}>}>}>  $bands
     * @param  list<string>  $footnotes
     * @return list<list<array{candidates: list<array{id: int, name: string}>, sections: list<array{heading: string, rows: list<array{label: string, cert: string, recert: string, cells: list<array{not_enrolled: bool, prev: int, q1: int, q2: int, q3: int, q4: int, total: int, percent: int|null}>}>}>}>>
     */
    private function packBands(array $bands, array $footnotes, string $heading, bool $leadsWithBanner, bool $landscape): array
    {
        $heights = [];
        $last = array_key_last($bands);
        foreach ($bands as $index => $band) {
            $height = $this->bandHeight($band, $landscape);
            if ($index === $last) {
                $height += $this->footnoteHeight($footnotes, $landscape);
            }
            $heights[] = $height;
        }

        [$first, $later] = ReportPagePacker::contentBudgets(ReportPagePacker::headingHeight($heading, $landscape), $leadsWithBanner, $landscape);

        return ReportPagePacker::chunk($bands, $heights, $first, $later);
    }

    /**
     * @param  array{candidates: list<array{id: int, name: string}>, sections: list<array{heading: string, rows: list<array{label: string, cert: string, recert: string, cells: list<mixed>}>}>}  $band
     */
    private function bandHeight(array $band, bool $landscape): float
    {
        $nameWidth = $this->candidateNameWidth(count($band['candidates']), $landscape);
        $labelWidth = 36.0;
        $headerLines = 1;
        foreach ($band['candidates'] as $candidate) {
            $headerLines = max($headerLines, ReportPagePacker::textLines($candidate['name'], $nameWidth, 7));
        }

        $height = ReportPagePacker::linesHeight($headerLines, 7, ReportPagePacker::px(8))
            + ReportPagePacker::linesHeight(1, 7, ReportPagePacker::px(8));

        foreach ($band['sections'] as $section) {
            $height += ReportPagePacker::linesHeight(
                ReportPagePacker::textLines($section['heading'], ReportPagePacker::contentWidth($landscape) - 8, 7),
                7,
                ReportPagePacker::px(6),
            );

            foreach ($section['rows'] as $row) {
                $lines = ReportPagePacker::textLines($row['label'], $labelWidth, 7);
                $height += ReportPagePacker::linesHeight($lines, 7, ReportPagePacker::px(6));
            }
        }

        return $height + 3.0;
    }

    private function candidateNameWidth(int $candidates, bool $landscape): float
    {
        $remaining = max(24.0, ReportPagePacker::contentWidth($landscape) - 78.0);

        return max(16.0, ($remaining / max(1, $candidates)) - 4.0);
    }

    /**
     * @param  list<string>  $footnotes
     */
    private function footnoteHeight(array $footnotes, bool $landscape): float
    {
        $height = 2.0;
        foreach ($footnotes as $note) {
            $height += ReportPagePacker::linesHeight(
                ReportPagePacker::textLines($note, ReportPagePacker::contentWidth($landscape) - 4, 8),
                8,
                ReportPagePacker::px(8),
            );
        }

        return $height;
    }
}
