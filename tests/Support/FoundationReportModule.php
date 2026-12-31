<?php

namespace Tests\Support;

use App\Models\Agreement;
use App\Support\Reports\Contracts\ReportModule;
use App\Support\Reports\ReportContext;
use Illuminate\Database\Eloquent\Model;

final class FoundationReportModule implements ReportModule
{
    public function __construct(
        private readonly string $moduleKey,
        private readonly bool $supportsAgreements = true,
        private readonly string $moduleOrientation = 'portrait',
        private readonly bool $sharesPage = false,
    ) {}

    public function key(): string
    {
        return $this->moduleKey;
    }

    public function label(): string
    {
        return 'Summary';
    }

    public function description(): string
    {
        return 'Stub module';
    }

    public function icon(): string
    {
        return 'document';
    }

    public function allowsMultiple(): bool
    {
        return false;
    }

    public function orientation(): string
    {
        return $this->moduleOrientation;
    }

    public function sharesPageByDefault(): bool
    {
        return $this->sharesPage;
    }

    public function supports(Model $reportable): bool
    {
        return $this->supportsAgreements && $reportable instanceof Agreement;
    }

    public function defaultConfig(ReportContext $context): array
    {
        return ['body' => 'Summary'];
    }

    public function sanitizeConfig(array $config, ReportContext $context): array
    {
        $body = $config['body'] ?? null;

        return [
            'body' => is_string($body) ? $body : 'Summary',
        ];
    }

    public function resolveData(array $config, ReportContext $context): array
    {
        $body = $config['body'] ?? null;

        return [
            'body' => is_string($body) ? $body : 'Summary',
            'pdf' => $context->isPdf,
        ];
    }

    public function outlineSubtitle(array $config, ReportContext $context): ?string
    {
        return null;
    }

    public function pickFields(): array
    {
        return [];
    }

    public function issues(array $saved, array $config, array $data, ReportContext $context): array
    {
        return [];
    }

    public function printView(): string
    {
        return 'report-fixtures::stub-module';
    }

    public function editorView(): string
    {
        return 'report-fixtures::stub-module';
    }
}
