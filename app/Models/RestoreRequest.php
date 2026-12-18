<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RestoreRequest extends Model
{
    use HasFactory, HasUlids;

    protected $fillable = [
        'cpanel_account_id',
        'backup_snapshot_id',
        'rollback_snapshot_id',
        'initiated_by_type',
        'initiated_by_id',
        'initiated_by_ip',
        'sso_jti',
        'restore_type',
        'restore_mode',
        'target_domain',
        'target_database',
        'target_paths',
        'alternate_path',
        'status',
        'error_log',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'target_paths' => 'array',
            'completed_at' => 'datetime',
        ];
    }

    public function cpanelAccount(): BelongsTo
    {
        return $this->belongsTo(CpanelAccount::class);
    }

    public function backupSnapshot(): BelongsTo
    {
        return $this->belongsTo(BackupSnapshot::class);
    }

    public function rollbackSnapshot(): BelongsTo
    {
        return $this->belongsTo(BackupSnapshot::class, 'rollback_snapshot_id');
    }

    public function scopeForAccount(Builder $query, string $cpanelAccountId): Builder
    {
        return $query->where('cpanel_account_id', $cpanelAccountId);
    }
}
