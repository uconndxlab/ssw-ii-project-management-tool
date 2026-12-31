<?php

namespace App\Support\Reports;

use App\Support\Reports\Contracts\ReportModule;
use App\Support\Reports\Modules\CertificationProgressModule;
use App\Support\Reports\Modules\ContactsByProviderModule;
use App\Support\Reports\Modules\CustomDeliverableModule;
use App\Support\Reports\Modules\DeliverablePageModule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class ReportModuleRegistry
{
    /** @var array<string, ReportModule> */
    private array $modules = [];

    public function register(ReportModule $module): void
    {
        $this->modules[$module->key()] = $module;
    }

    public function get(string $key): ReportModule
    {
        return $this->modules[$key] ?? throw new InvalidArgumentException("Unknown report module [{$key}].");
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->modules);
    }

    /**
     * @return Collection<string, ReportModule>
     */
    public function all(): Collection
    {
        return collect($this->modules);
    }

    /**
     * @return Collection<string, ReportModule>
     */
    public function forReportable(Model $reportable): Collection
    {
        return $this->all()->filter(fn (ReportModule $module): bool => $module->supports($reportable));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{type: string, config: array<string, mixed>}
     */
    public function makeBlock(string $key, ReportContext $context, array $overrides = []): array
    {
        $module = $this->get($key);

        return [
            'type' => $module->key(),
            'config' => ReportPicks::keep($module, $module->sanitizeConfig(array_replace($module->defaultConfig($context), $overrides), $context)),
        ];
    }

    /**
     * @return Collection<string, ReportModule>
     */
    public function starterModules(ReportContext $context): Collection
    {
        return $this->forReportable($context->reportable)->filter(fn (ReportModule $module): bool => match (true) {
            $module instanceof DeliverablePageModule => $context->agreement()->deliverables()->whereNull('retired_at')->exists(),
            $module instanceof CustomDeliverableModule => $context->agreement()->activities()->exists(),
            $module instanceof CertificationProgressModule => $context->agreement()->certificationCandidates()->exists(),
            $module instanceof ContactsByProviderModule => $context->agreement()->organizations()->exists(),
            default => true,
        });
    }

    /**
     * @param  list<string>|null  $types
     * @return list<array{type: string, config: array<string, mixed>}>
     */
    public function starterBlocks(ReportContext $context, ?array $types = null): array
    {
        $blocks = [];

        foreach ($this->starterModules($context) as $module) {
            if ($types !== null && ! in_array($module->key(), $types, true)) {
                continue;
            }

            if ($module instanceof DeliverablePageModule) {
                $deliverables = $context->agreement()->deliverables()
                    ->whereNull('retired_at')
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->get();

                foreach ($deliverables as $deliverable) {
                    $blocks[] = $this->makeBlock($module->key(), $context, [
                        'deliverable_id' => $deliverable->id,
                    ]);
                }

                continue;
            }

            $blocks[] = $this->makeBlock($module->key(), $context);
        }

        return $blocks;
    }
}
