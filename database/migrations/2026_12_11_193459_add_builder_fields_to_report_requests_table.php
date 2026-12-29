<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('report_requests', function (Blueprint $table) {
            $table->foreignId('report_id')->nullable()->after('agreement_id')->constrained('reports')->nullOnDelete();
            $table->string('title')->nullable()->after('format');
            $table->json('snapshot_json')->nullable()->after('title');
            $table->string('file_path')->nullable()->after('snapshot_json');
            $table->string('original_filename')->nullable()->after('file_path');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('report_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('report_id');
            $table->dropColumn(['title', 'snapshot_json', 'file_path', 'original_filename']);
        });
    }
};
