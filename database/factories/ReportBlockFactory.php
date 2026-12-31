<?php

namespace Database\Factories;

use App\Models\Report;
use App\Models\ReportBlock;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReportBlock>
 */
class ReportBlockFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'report_id' => Report::factory(),
            'type' => 'title_page',
            'config' => [],
        ];
    }
}
