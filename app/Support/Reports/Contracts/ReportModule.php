<?php

namespace App\Support\Reports\Contracts;

use App\Support\Reports\ReportContext;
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

    public function printView(): string;

    public function editorView(): string;
}
