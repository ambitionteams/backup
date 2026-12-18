<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class CpanelAccount extends Model
{
    use HasFactory, HasUlids, SoftDeletes;

    protected $fillable = [
        'whm_server_id',
        'storage_repository_id',
        'username',
        'cpanel_uuid',
        'cpanel_created_at',
        'repo_dir',
        'domain',
        'email',
        'partition',
        'uid',
        'gid',
        'disk_used_mb',
        'disk_limit_mb',
        'is_suspended',
        'is_excluded_by_size',
        'exclusion_reason',
        'allow_oversize_override',
        'oversize_override_reason',
        'oversize_override_by',
        'encrypted_repo_password',
        'addon_domains',
        'databases_meta',
        'last_backup_at',
        'last_backup_status',
        'last_backup_error',
        'last_backup_attempt_at',
    ];

    protected $hidden = [
        'encrypted_repo_password',
    ];

    protected function casts(): array
    {
        return [
            'cpanel_created_at' => 'integer',
            'uid' => 'integer',
            'gid' => 'integer',
            'disk_used_mb' => 'integer',
            'disk_limit_mb' => 'integer',
            'is_suspended' => 'boolean',
            'is_excluded_by_size' => 'boolean',
            'allow_oversize_override' => 'boolean',
            'encrypted_repo_password' => 'encrypted',
            'addon_domains' => 'array',
            'databases_meta' => 'array',
            'last_backup_at' => 'datetime',
            'last_backup_attempt_at' => 'datetime',
        ];
    }

    /**
     * Seconds of clock difference allowed between the WHM server and this app
     * when judging an old record that has no stored identity yet.
     */
    public const IDENTITY_CLOCK_SKEW_SECONDS = 900;

    protected static function booted(): void
    {
        // New accounts get a folder that includes the record id, so a future account
        // reusing this username can never open this account's repository.
        static::creating(function (CpanelAccount $account): void {
            if (! $account->getKey()) {
                $account->setAttribute($account->getKeyName(), $account->newUniqueId());
            }
            $account->repo_dir ??= $account->username.'-'.strtolower((string) $account->getKey());
        });
    }

    /**
     * Folder name of this account's repository on the destination.
     */
    public function repositoryDirectory(): string
    {
        return $this->repo_dir ?: $this->username;
    }

    /**
     * Does this record belong to the cPanel account that WHM reports right now?
     * A username freed by termination and taken by a new client must not inherit
     * the old client's backups.
     */
    public function identityMatches(?string $uuid, ?int $createdAt): bool
    {
        $uuid = $uuid !== null && $uuid !== '' ? $uuid : null;
        $createdAt = $createdAt ?: null;

        if ($this->cpanel_uuid && $uuid) {
            return hash_equals($this->cpanel_uuid, $uuid);
        }

        if ($this->cpanel_created_at && $createdAt) {
            return (int) $this->cpanel_created_at === $createdAt;
        }

        // Record from before identities were stored: an account created after we
        // first saw this username is a different account.
        if ($createdAt && $this->created_at) {
            return $createdAt <= $this->created_at->getTimestamp() + self::IDENTITY_CLOCK_SKEW_SECONDS;
        }

        return true;
    }

    public function whmServer(): BelongsTo
    {
        return $this->belongsTo(WhmServer::class);
    }

    public function storageRepository(): BelongsTo
    {
        return $this->belongsTo(StorageRepository::class);
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(BackupSnapshot::class)->orderByDesc('snapshot_time');
    }

    public function restoreRequests(): HasMany
    {
        return $this->hasMany(RestoreRequest::class)->latest();
    }

    public function homeDirectory(): string
    {
        $partition = trim($this->partition ?: 'home', '/');

        return "/{$partition}/{$this->username}";
    }

    public function diskUsedGb(): float
    {
        return round($this->disk_used_mb / 1024, 2);
    }

    public function isEligibleForBackup(): bool
    {
        if ($this->trashed()) {
            return false;
        }

        if ($this->is_excluded_by_size && ! $this->allow_oversize_override) {
            return false;
        }

        return true;
    }
}
