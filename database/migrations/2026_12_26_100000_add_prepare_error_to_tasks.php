<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Why the working copy of a task could not be prepared; null while it is fine or still running. */
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->text('prepare_error')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropColumn('prepare_error');
        });
    }
};
