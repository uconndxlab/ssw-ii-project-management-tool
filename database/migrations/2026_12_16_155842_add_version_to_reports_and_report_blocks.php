<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table): void {
            $table->unsignedInteger('version')->default(1)->after('status');
        });

        Schema::table('report_blocks', function (Blueprint $table): void {
            $table->unsignedInteger('version')->default(1)->after('position');
        });
    }

    public function down(): void
    {
        Schema::table('report_blocks', function (Blueprint $table): void {
            $table->dropColumn('version');
        });

        Schema::table('reports', function (Blueprint $table): void {
            $table->dropColumn('version');
        });
    }
};
