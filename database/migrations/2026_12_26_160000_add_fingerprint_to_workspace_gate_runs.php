<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspace_gate_runs', function (Blueprint $table): void {
            $table->string('fingerprint', 40)->nullable()->after('base_commit');
        });
    }

    public function down(): void
    {
        Schema::table('workspace_gate_runs', function (Blueprint $table): void {
            $table->dropColumn('fingerprint');
        });
    }
};
