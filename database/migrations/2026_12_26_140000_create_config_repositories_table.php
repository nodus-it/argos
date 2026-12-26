<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('config_repositories', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('name', 80)->unique();
            $table->string('repo_url', 500);
            $table->string('branch')->default('main');
            $table->text('token')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });
        Schema::table('workspaces', function (Blueprint $table): void {
            // null: the installation's default, `off`, or a config repository's id.
            $table->string('config_repository', 26)->nullable()->after('worker_service_config');
        });
        Schema::table('tasks', function (Blueprint $table): void {
            $table->foreignUlid('config_repository_id')->nullable()->after('external_ref')->constrained()->nullOnDelete();
            $table->string('config_commit', 64)->nullable()->after('config_repository_id');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('config_repository_id');
            $table->dropColumn('config_commit');
        });
        Schema::table('workspaces', function (Blueprint $table): void {
            $table->dropColumn('config_repository');
        });
        Schema::dropIfExists('config_repositories');
    }
};
