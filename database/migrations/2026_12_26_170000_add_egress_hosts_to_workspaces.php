<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->json('egress_hosts')->nullable()->after('worker_service_config');
        });

        // Containers from before this version sit on the old network, out of
        // the manager's reach. Opening the workspace starts it anew.
        DB::table('workspaces')->whereIn('status', ['running', 'starting', 'provisioning'])->update(['status' => 'stopped']);
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->dropColumn('egress_hosts');
        });
    }
};
