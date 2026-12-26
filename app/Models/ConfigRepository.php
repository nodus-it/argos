<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Workspace\EgressPolicy;
use Database\Factories\ConfigRepositoryFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A repository with shared instructions for Claude (CLAUDE.md, rules,
 * skills), see ConfigRepositoryService.
 *
 * @property string $id
 * @property string $name
 * @property string $repo_url
 * @property string $branch
 * @property string|null $token
 * @property bool $is_default
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ConfigRepository extends Model
{
    /** @use HasFactory<ConfigRepositoryFactory> */
    use HasFactory;

    use HasUlids;

    /** A workspace's or task's choice to go without one. */
    public const OFF = 'off';

    protected $fillable = ['name', 'repo_url', 'branch', 'token', 'is_default'];

    protected $hidden = ['token'];

    protected static function booted(): void
    {
        // Its host has to be on the proxy's allowlist before a task fetches it.
        static::saved(fn () => app(EgressPolicy::class)->sync());
    }

    protected function casts(): array
    {
        return ['token' => 'encrypted', 'is_default' => 'boolean'];
    }
}
