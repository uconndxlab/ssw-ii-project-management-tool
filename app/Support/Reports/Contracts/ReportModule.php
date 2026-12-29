<?php

namespace App\Support\Reports\Contracts;

use App\Support\Reports\ReportContext;
use App\Support\Reports\ReportIssue;
use Illuminate\Database\Eloquent\Model;

interface ReportModule
{
    public function key(): string;

    public function label(): string;

    public function description(): string;

    public function icon(): string;

    public function allowsMultiple(): bool;

    public function orientation(): string;

    public function sharesPageByDefault(): bool;

    public function supports(Model $reportable): bool;

    /**
     * @return array<string, mixed>
     */
    public function defaultConfig(ReportContext $context): array;

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public function sanitizeConfig(array $config, ReportContext $context): array;

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public function resolveData(array $config, ReportContext $context): array;

    /**
     * @param  array<string, mixed>  $config
     */
    public function outlineSubtitle(array $config, ReportContext $context): ?string;

    /**
     * Settings that hold ids picked from the agreement, which can stop being offered later.
     * `list` is the field whose list in the editor shows them, when that isn't the field itself.
     *
     * @return array<string, array{noun: string, model: class-string<Model>, list?: string}>
     */
    public function pickFields(): array;

    /**
     * What's wrong with the section.
     *
     * @param  array<string, mixed>  $saved  As saved, before sanitizeConfig drops anything.
     * @param  array<string, mixed>  $config  From sanitizeConfig.
     * @param  array<string, mixed>  $data  From resolveData.
     * @return list<ReportIssue>
     */
    public function issues(array $saved, array $config, array $data, ReportContext $context): array;

    public function printView(): string;

    public function editorView(): string;
}
