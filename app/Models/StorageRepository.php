<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class StorageRepository extends Model
{
    use HasFactory, HasUlids, SoftDeletes;

    protected $fillable = [
        'name',
        'driver',
        'bucket',
        'endpoint',
        'region',
        'base_path',
        'ssh_host',
        'ssh_port',
        'ssh_username',
        'encrypted_ssh_private_key',
        'encrypted_ssh_password',
        'encrypted_access_key',
        'encrypted_secret_key',
        'encrypted_restic_password',
        'retention_policy',
        'is_default',
        'is_active',
        'provisioning_status',
        'provisioning_log',
    ];

    /**
     * Never expose repository secrets in JSON/Inertia/API responses.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'encrypted_ssh_private_key',
        'encrypted_ssh_password',
        'encrypted_access_key',
        'encrypted_secret_key',
        'encrypted_restic_password',
    ];

    protected function casts(): array
    {
        return [
            'ssh_port' => 'integer',
            'encrypted_ssh_private_key' => 'encrypted',
            'encrypted_ssh_password' => 'encrypted',
            'encrypted_access_key' => 'encrypted',
            'encrypted_secret_key' => 'encrypted',
            'encrypted_restic_password' => 'encrypted',
            'retention_policy' => 'array',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(BackupSnapshot::class);
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(CpanelAccount::class);
    }

    /**
     * Build the strictly isolated per-account repository URI (SEC-0.1) so
     * existing backup folders on the storage target are never disturbed.
     */
    public function accountRepositoryUri(CpanelAccount $account, string $engine = 'restic'): string
    {
        $server = $account->whmServer;
        $base = trim($this->base_path ?: 'cpanel-backup-dashboard', '/');
        $prefix = trim($server?->isolated_repo_prefix ?: "servers/{$account->whm_server_id}", '/');
        $subPath = "{$base}/{$prefix}/accounts/{$account->repositoryDirectory()}";

        if ($this->driver === 'local_ssh' || $engine === 'borg') {
            $user = $this->ssh_username ?: 'backup-runner';
            $host = $this->ssh_host ?: 'localhost';
            $port = $this->ssh_port ?: 22;
            $bucketRoot = trim($this->bucket, '/');

            if ($engine === 'borg') {
                return "ssh://{$user}@{$host}:{$port}/{$bucketRoot}/{$subPath}";
            }

            return "sftp:{$user}@{$host}:/{$bucketRoot}/{$subPath}";
        }

        $endpoint = $this->endpoint ? rtrim($this->endpoint, '/') : 's3.amazonaws.com';
        $scheme = str_starts_with($endpoint, 'http') ? $endpoint : "https://{$endpoint}";

        return "s3:{$scheme}/{$this->bucket}/{$subPath}";
    }

    public function keepWithinDays(): int
    {
        return (int) ($this->retention_policy['keep_within_days'] ?? 7);
    }
}
