<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use App\Models\User;

class DatabaseRequest extends Model
{
    public const ENGINE_MARIADB = 'mariadb';

    public const ENGINE_POSTGRESQL = 'postgresql';

    public const ENGINE_MONGODB = 'mongodb';

    /**
     * A file-backed database: no server, no user. The record's database_host
     * holds the absolute path of the .sqlite file inside the site's root.
     */
    public const ENGINE_SQLITE = 'sqlite';

    protected $fillable = [
        'id',
        'engine',
        'domain',
        'database_name',
        'database_user',
        'database_password',
        'database_host',
        'charset',
        'collation',
        'status',
        'assigned_user_id',
    ];

    public $incrementing = false;

    protected $keyType = 'string';

    public function isPostgresql(): bool
    {
        return $this->engine === self::ENGINE_POSTGRESQL;
    }

    public function isMongodb(): bool
    {
        return $this->engine === self::ENGINE_MONGODB;
    }

    public function isSqlite(): bool
    {
        return $this->engine === self::ENGINE_SQLITE;
    }

    /** Absolute path of the .sqlite file, for file-backed databases only. */
    public function sqliteFilePath(): string
    {
        return $this->isSqlite() ? (string) $this->database_host : '';
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function scopeVisibleTo(Builder $query, ?User $actor): Builder
    {
        if ($actor === null) {
            return $query->whereRaw('1 = 0');
        }

        if ($actor->hasRole('admin')) {
            return $query;
        }

        $visibleDomains = Website::query()
            ->visibleTo($actor)
            ->pluck('domain')
            ->filter(fn ($domain) => is_string($domain) && trim($domain) !== '')
            ->map(fn ($domain) => strtolower(trim($domain)))
            ->unique()
            ->values();

        return $query->where(function (Builder $q) use ($actor, $visibleDomains) {
            $q->where('assigned_user_id', $actor->id);

            if ($visibleDomains->isNotEmpty()) {
                $q->orWhereIn(DB::raw('LOWER(domain)'), $visibleDomains->all());
            }
        });
    }
}
