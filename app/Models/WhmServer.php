<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class WhmServer extends Model
{
    use HasFactory, HasUlids, SoftDeletes;

    protected $fillable = [
        'name',
        'hostname',
        'whm_url',
        'ssh_port',
        'whm_port',
        'whm_username',
        'encrypted_whm_token',
        'encrypted_root_password',
        'encrypted_ssh_private_key',
        'ssh_runner_user',
        'allowed_ip_cidr',
        'status',
        'provisioning_status',
        'provisioning_log',
        'backup_engine',
        'isolated_repo_prefix',
        'storage_repository_id',
        'backups_enabled',
        'size_filter_mode',
        'encrypted_sso_secret',
        'cpanel_plugin_installed',
        'max_load_threshold',
        'max_concurrent_backups',
        'account_size_limit_mb',
        'enforce_size_limit',
        'restic_version',
        'borg_version',
        'last_load_avg',
        'last_health_error',
        'last_synced_at',
        'last_health_check_at',
    ];

    /**
     * Never expose decrypted/raw credentials during serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'encrypted_whm_token',
        'encrypted_root_password',
        'encrypted_ssh_private_key',
        'encrypted_sso_secret',
    ];

    protected function casts(): array
    {
        return [
            'ssh_port' => 'integer',
            'whm_port' => 'integer',
            'encrypted_whm_token' => 'encrypted',
            'encrypted_root_password' => 'encrypted',
            'encrypted_ssh_private_key' => 'encrypted',
            'encrypted_sso_secret' => 'encrypted',
            'backups_enabled' => 'boolean',
            'cpanel_plugin_installed' => 'boolean',
            'max_load_threshold' => 'float',
            'max_concurrent_backups' => 'integer',
            'account_size_limit_mb' => 'integer',
            'enforce_size_limit' => 'boolean',
            'last_load_avg' => 'float',
            'last_synced_at' => 'datetime',
            'last_health_check_at' => 'datetime',
        ];
    }

    public function storageRepository(): BelongsTo
    {
        return $this->belongsTo(StorageRepository::class);
    }

    public function cpanelAccounts(): HasMany
    {
        return $this->hasMany(CpanelAccount::class);
    }

    public function isHealthy(): bool
    {
        return $this->status === 'active';
    }
}
