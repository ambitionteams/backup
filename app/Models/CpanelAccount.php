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
    ];

    protected $hidden = [
        'encrypted_repo_password',
    ];

    protected function casts(): array
    {
        return [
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
        ];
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
