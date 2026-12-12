<?php

namespace Database\Factories;

use App\Enums\ReportStatus;
use App\Models\Agreement;
use App\Models\Report;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Report>
 */
class ReportFactory extends Factory
{
    protected $model = Report::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'reportable_type' => Agreement::class,
            'reportable_id' => Agreement::factory(),
            'title' => fake()->sentence(3),
            'status' => ReportStatus::Draft,
            'period_start' => null,
            'period_end' => null,
            'settings_json' => null,
            'blocks_json' => null,
            'created_by_user_id' => User::factory(),
            'updated_by_user_id' => fn (array $attributes) => $attributes['created_by_user_id'],
        ];
    }

    public function forAgreement(Agreement $agreement): static
    {
        return $this->state(fn (): array => [
            'reportable_type' => $agreement->getMorphClass(),
            'reportable_id' => $agreement->getKey(),
        ]);
    }
}
