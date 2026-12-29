<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_blocks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('report_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('type');
            $table->json('config');
            $table->timestamps();
            $table->index(['report_id', 'position']);
        });

        $usedIds = [];
        $now = now();
        $reports = DB::table('reports')->select('id', 'blocks_json')->whereNotNull('blocks_json')->lazyById();

        foreach ($reports as $report) {
            $blocks = json_decode($report->blocks_json, true, flags: JSON_THROW_ON_ERROR);
            $rows = [];

            foreach (is_array($blocks) ? $blocks : [] as $block) {
                if (! is_array($block) || ! is_string($block['type'] ?? null) || $block['type'] === '') {
                    continue;
                }

                $id = $block['id'] ?? null;
                if (! Str::isUuid($id) || isset($usedIds[strtolower($id)])) {
                    $id = (string) Str::uuid();
                }
                $usedIds[strtolower($id)] = true;

                $config = is_array($block['config'] ?? null)
                    ? array_filter($block['config'], 'is_string', ARRAY_FILTER_USE_KEY)
                    : [];
                $rows[] = [
                    'id' => $id,
                    'report_id' => $report->id,
                    'position' => count($rows),
                    'type' => $block['type'],
                    'config' => json_encode($config, JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            DB::table('report_blocks')->insert($rows);
        }

        Schema::table('reports', function (Blueprint $table) {
            $table->dropColumn('blocks_json');
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->json('blocks_json')->nullable()->after('settings_json');
        });

        foreach (DB::table('reports')->select('id')->lazyById() as $report) {
            $blocks = DB::table('report_blocks')
                ->where('report_id', $report->id)
                ->orderBy('position')
                ->get(['id', 'type', 'config'])
                ->map(fn (object $block): array => [
                    'id' => $block->id,
                    'type' => $block->type,
                    'config' => json_decode($block->config, true, flags: JSON_THROW_ON_ERROR),
                ]);

            DB::table('reports')->where('id', $report->id)->update([
                'blocks_json' => json_encode($blocks, JSON_THROW_ON_ERROR),
            ]);
        }

        Schema::dropIfExists('report_blocks');
    }
};
