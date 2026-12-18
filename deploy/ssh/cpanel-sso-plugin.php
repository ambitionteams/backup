<?php
/**
 * Lightweight cPanel/WHM Plugin SSO Launcher (FR-5.1)
 * Called inside an authenticated cPanel session to request a single-use 60s JWT launch URL.
 */

$dashboardUrl = 'https://backups.example.com/api/v1/sso/token';
$hmacSecret = getenv('SSO_HMAC_SECRET');
$whmServerId = getenv('WHM_SERVER_ID');
$username = getenv('REMOTE_USER'); // Authenticated cPanel user
$clientIp = $_SERVER['REMOTE_ADDR'] ?? '';

$payload = json_encode([
    'whm_server_id' => $whmServerId,
    'username' => $username,
    'client_ip' => $clientIp,
    'timestamp' => time(),
], JSON_THROW_ON_ERROR);

$signature = hash_hmac('sha256', $payload, $hmacSecret);

$ch = curl_init($dashboardUrl);
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $payload,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'X-Backup-Signature: '.$signature,
    ],
]);

$response = curl_exec($ch);
$data = json_decode((string) $response, true);

if (! empty($data['launch_url'])) {
    header('Location: '.$data['launch_url'], true, 302);
    exit;
}

http_response_code(502);
echo 'Unable to launch Zero-Trust Backup Restore Portal.';
