<?php
/**
 * Try the SimpHub Partner API from the command line, the way a partner would.
 *
 *   php try-partner-api.php <credentials.json> <path> [name=value ...] [--key-id=ID --key-file=private.pem]
 *
 * Examples:
 *   php try-partner-api.php creds.json /api/v1/clients
 *   php try-partner-api.php creds.json /api/v1/clients/{client_id}/transactions month=2026-11
 *   php try-partner-api.php creds.json /api/v1/clients/{client_id}/transactions from=2026-11-01 to=2026-11-15 channel=terminal
 *
 * credentials.json is the file from "Download credentials file" on the API Partners page.
 * Use --key-id / --key-file to sign with a key that is not in the file (a production key).
 * Prints the token answer, the signed text, the answer status, headers and body, and whether
 * SimpHub's signature on the answer checks out. Never prints the secret or the private key.
 */

if ($argc < 3) {
    fwrite(STDERR, "Usage: php try-partner-api.php <credentials.json> <path> [name=value ...] [--key-id=ID --key-file=private.pem]\n");
    exit(2);
}

$creds = json_decode((string) file_get_contents($argv[1]), true);
if (! is_array($creds)) {
    fwrite(STDERR, "Cannot read {$argv[1]} as JSON.\n");
    exit(2);
}

$path  = $argv[2];
if (! str_starts_with($path, '/api/')) {
    // Git Bash on Windows turns /api/... into C:/Program Files/Git/api/...; use PowerShell or cmd.
    fwrite(STDERR, "The path must start with /api/ (got {$path}). In Git Bash, run with MSYS_NO_PATHCONV=1 or use PowerShell.\n");
    exit(2);
}
$query = [];
$keyId = $creds['signing_key_id'] ?? null;
$pem   = $creds['signing_private_key'] ?? null;
foreach (array_slice($argv, 3) as $arg) {
    if (str_starts_with($arg, '--key-id=')) {
        $keyId = substr($arg, 9);
    } elseif (str_starts_with($arg, '--key-file=')) {
        $pem = (string) file_get_contents(substr($arg, 11));
    } elseif (str_contains($arg, '=')) {
        [$k, $v] = explode('=', $arg, 2);
        $query[$k] = $v;
    }
}
if (! $keyId || ! $pem) {
    fwrite(STDERR, "No signing key: the credentials file has none, so pass --key-id and --key-file.\n");
    exit(2);
}

$base     = rtrim((string) $creds['base_url'], '/');
$clientId = (string) $creds['client_id'];

function call(string $method, string $url, array $headers, ?string $body = null): array
{
    $responseHeaders = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$responseHeaders) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $responseHeaders[strtolower(trim($name))] = trim($value);
            }

            return strlen($line);
        },
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = curl_exec($ch);
    if ($raw === false) {
        fwrite(STDERR, 'Network error: '.curl_error($ch)."\n");
        exit(1);
    }
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

    return [$status, $responseHeaders, $raw];
}

// 1. Token.
[$status, , $raw] = call('POST', $base.'/api/oauth/token', [
    'Authorization: Basic '.base64_encode($clientId.':'.$creds['client_secret']),
    'Content-Type: application/x-www-form-urlencoded',
], 'grant_type=client_credentials');
$token = json_decode($raw, true);
echo "== POST /api/oauth/token -> {$status}\n";
echo json_encode(array_merge($token ?? [], isset($token['access_token']) ? ['access_token' => substr($token['access_token'], 0, 8).'...'] : []), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n\n";
if ($status !== 200) {
    exit(1);
}

// 2. Signed call.
ksort($query, SORT_STRING);
$qs    = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
$ts    = (string) time();
$nonce = bin2hex(random_bytes(16));
$text  = implode("\n", ['SIMPHUB-PARTNER-V1', 'GET', $path, $qs, $clientId, $ts, $nonce, '', hash('sha256', '')]);
if (! openssl_sign($text, $sig, $pem, OPENSSL_ALGO_SHA256)) {
    fwrite(STDERR, "Could not sign with the private key.\n");
    exit(1);
}

[$status, $headers, $raw] = call('GET', $base.$path.($qs !== '' ? '?'.$qs : ''), [
    'Authorization: Bearer '.$token['access_token'],
    'X-SH-Key-Id: '.$keyId,
    'X-SH-Timestamp: '.$ts,
    'X-SH-Nonce: '.$nonce,
    'X-SH-Signature: '.base64_encode($sig),
]);

echo "== Signed text\n{$text}\n\n";
echo "== GET {$path}".($qs !== '' ? '?'.$qs : '')." -> {$status}\n";
foreach (['x-request-id', 'x-sh-key-id', 'x-sh-timestamp', 'retry-after'] as $h) {
    if (isset($headers[$h])) {
        echo "{$h}: {$headers[$h]}\n";
    }
}
$decoded = json_decode($raw, true);
echo ($decoded !== null ? json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : $raw), "\n\n";

// 3. Check SimpHub's signature on the answer.
$check = implode("\n", ['SIMPHUB-RESPONSE-V1', $status, 'GET', $path, $nonce, $clientId, $headers['x-sh-timestamp'] ?? '', hash('sha256', $raw)]);
$keys  = (array) ($creds['simphub_public_keys'] ?? []);
$pub   = $keys[$headers['x-sh-key-id'] ?? ''] ?? null;
$ok    = $pub && isset($headers['x-sh-signature'])
    && openssl_verify($check, (string) base64_decode($headers['x-sh-signature']), $pub, OPENSSL_ALGO_SHA256) === 1;
echo '== SimpHub answer signature: '.($ok ? 'VALID' : 'NOT VALID (do not trust this answer)')."\n";
exit($ok ? 0 : 1);
