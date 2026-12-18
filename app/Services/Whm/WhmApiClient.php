<?php

namespace App\Services\Whm;

use App\Models\WhmServer;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

class WhmApiClient
{
    private ?Client $mockClient = null;

    /** @var array<string, Client> one reused HTTP client (and connection) per server and token */
    private array $clients = [];

    public function setClient(Client $client): self
    {
        $this->mockClient = $client;

        return $this;
    }

    protected function clientFor(WhmServer $server): Client
    {
        if ($this->mockClient !== null) {
            return $this->mockClient;
        }

        $cacheKey = $server->id.'|'.$server->hostname.'|'.md5((string) $server->encrypted_whm_token);
        if (isset($this->clients[$cacheKey])) {
            return $this->clients[$cacheKey];
        }

        $stack = HandlerStack::create();
        $stack->push(Middleware::retry(
            function (int $retries, RequestInterface $request, ?ResponseInterface $response = null, ?\Throwable $exception = null): bool {
                if ($retries >= 2) {
                    return false;
                }
                if ($exception !== null) {
                    return true;
                }

                return $response !== null && $response->getStatusCode() >= 500;
            },
            fn (int $retries): int => 500 * ($retries + 1)
        ));

        return $this->clients[$cacheKey] = new Client([
            'base_uri' => "https://{$server->hostname}:{$server->whm_port}/json-api/",
            'handler' => $stack,
            'verify' => true, // SEC: Mandatory TLS certificate validation
            'timeout' => 25,
            'connect_timeout' => 10,
            'headers' => [
                'Authorization' => "whm {$server->whm_username}:{$server->encrypted_whm_token}",
                'Accept' => 'application/json',
            ],
        ]);
    }

    public function verifyVersion(WhmServer $server): array
    {
        $data = $this->get($server, 'version', ['api.version' => 1]);

        return [
            'version' => $data['data']['version'] ?? ($data['version'] ?? 'unknown'),
            'raw' => $data,
        ];
    }

    /**
     * Query WHM API v1 listaccts and map to normalized DTOs.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listAccounts(WhmServer $server): array
    {
        $data = $this->get($server, 'listaccts', ['api.version' => 1]);
        $accounts = $data['data']['acct'] ?? [];

        return array_map(function (array $acct): array {
            return [
                'username' => (string) ($acct['user'] ?? ''),
                // Who this account really is: a reused username gets a new UUID and start date.
                'uuid' => isset($acct['uuid']) && $acct['uuid'] !== '' ? (string) $acct['uuid'] : null,
                'created_at' => isset($acct['unix_startdate']) && (int) $acct['unix_startdate'] > 0
                    ? (int) $acct['unix_startdate']
                    : null,
                'domain' => (string) ($acct['domain'] ?? ''),
                'email' => isset($acct['email']) ? (string) $acct['email'] : null,
                'partition' => ltrim((string) ($acct['partition'] ?? 'home'), '/'),
                'uid' => isset($acct['uid']) ? (int) $acct['uid'] : null,
                'gid' => isset($acct['gid']) ? (int) $acct['gid'] : null,
                'disk_used_mb' => $this->parseDiskSizeMb($acct['diskused'] ?? '0M'),
                'disk_limit_mb' => $this->parseDiskSizeMb($acct['disklimit'] ?? '0M'),
                'is_suspended' => ((int) ($acct['suspended'] ?? 0)) === 1,
            ];
        }, $accounts);
    }

    /**
     * Fetch add-on & subdomain mapping via UAPI DomainInfo::list_domains.
     */
    public function listAddonDomains(WhmServer $server, string $username): array
    {
        $data = $this->get($server, 'cpanel', [
            'api.version' => 1,
            'cpanel_jsonapi_user' => $username,
            'cpanel_jsonapi_apiversion' => 3,
            'cpanel_jsonapi_module' => 'DomainInfo',
            'cpanel_jsonapi_func' => 'domains_data',
            'format' => 'hash',
        ]);

        $result = $data['result']['data'] ?? ($data['data']['uapi']['data'] ?? []);
        $addons = $result['addon_domains'] ?? [];

        return array_values(array_map(fn (array $d): array => [
            'domain' => (string) ($d['domain'] ?? ''),
            'documentroot' => (string) ($d['documentroot'] ?? ''),
            'subdomain' => (string) ($d['subdomain'] ?? ''),
        ], is_array($addons) ? $addons : []));
    }

    /**
     * Fetch account MySQL databases via UAPI Mysql::list_databases.
     */
    public function listDatabases(WhmServer $server, string $username): array
    {
        $data = $this->get($server, 'cpanel', [
            'api.version' => 1,
            'cpanel_jsonapi_user' => $username,
            'cpanel_jsonapi_apiversion' => 3,
            'cpanel_jsonapi_module' => 'Mysql',
            'cpanel_jsonapi_func' => 'list_databases',
        ]);

        $dbs = $data['result']['data'] ?? ($data['data']['uapi']['data'] ?? []);

        return array_values(array_map(fn (array $db): array => [
            'database' => (string) ($db['database'] ?? ''),
            'disk_usage' => (int) ($db['disk_usage'] ?? 0),
        ], is_array($dbs) ? $dbs : []));
    }

    protected function get(WhmServer $server, string $endpoint, array $query): array
    {
        try {
            $response = $this->clientFor($server)->request('GET', $endpoint, [
                'query' => $query,
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException("WHM API request [{$endpoint}] failed for {$server->hostname}: {$e->getMessage()}", 0, $e);
        }

        $decoded = json_decode((string) $response->getBody(), true);
        if (! is_array($decoded)) {
            throw new RuntimeException("Invalid JSON response from WHM API [{$endpoint}] on {$server->hostname}.");
        }

        if (isset($decoded['metadata']['result']) && (int) $decoded['metadata']['result'] === 0) {
            $reason = $decoded['metadata']['reason'] ?? 'Unknown WHM API error';
            throw new RuntimeException("WHM API [{$endpoint}] error: {$reason}");
        }

        return $decoded;
    }

    public function parseDiskSizeMb(string|int $value): int
    {
        if (is_int($value) || is_numeric($value)) {
            return (int) $value;
        }

        $normalized = strtolower(trim((string) $value));
        if ($normalized === '' || $normalized === 'unlimited') {
            return 0;
        }

        if (preg_match('/^([0-9]+(?:\.[0-9]+)?)\s*(k|m|g|t)?b?$/', $normalized, $m)) {
            $num = (float) $m[1];
            $unit = $m[2] ?? 'm';

            return match ($unit) {
                'k' => (int) ceil($num / 1024),
                'm' => (int) round($num),
                'g' => (int) round($num * 1024),
                't' => (int) round($num * 1024 * 1024),
                default => (int) round($num),
            };
        }

        return 0;
    }
}
