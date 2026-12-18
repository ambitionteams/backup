<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BackupSnapshot extends Model
{
    use HasFactory, HasUlids;

    protected $fillable = [
        'cpanel_account_id',
        'storage_repository_id',
        'engine',
        'restic_snapshot_id',
        'short_id',
        'size_bytes',
        'files_new',
        'files_changed',
        'duration_seconds',
        'status',
        'is_rollback_point',
        'checksum_verified_at',
        'domain_manifest',
        'database_manifest',
        'tags',
        'error_message',
        'snapshot_time',
    ];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'files_new' => 'integer',
            'files_changed' => 'integer',
            'duration_seconds' => 'integer',
            'is_rollback_point' => 'boolean',
            'checksum_verified_at' => 'datetime',
            'domain_manifest' => 'array',
            'database_manifest' => 'array',
            'tags' => 'array',
            'snapshot_time' => 'datetime',
        ];
    }

    public function cpanelAccount(): BelongsTo
    {
        return $this->belongsTo(CpanelAccount::class);
    }

    public function storageRepository(): BelongsTo
    {
        return $this->belongsTo(StorageRepository::class);
    }

    public function restoreRequests(): HasMany
    {
        return $this->hasMany(RestoreRequest::class);
    }

    public function scopeForAccount(Builder $query, string $cpanelAccountId): Builder
    {
        return $query->where('cpanel_account_id', $cpanelAccountId);
    }

    public function scopeVerified(Builder $query): Builder
    {
        return $query->where('status', 'verified');
    }

    public function formattedSize(): string
    {
        $bytes = $this->size_bytes;
        if ($bytes >= 1073741824) {
            return round($bytes / 1073741824, 2).' GB';
        }
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 2).' MB';
        }

        return round($bytes / 1024, 2).' KB';
    }
}
