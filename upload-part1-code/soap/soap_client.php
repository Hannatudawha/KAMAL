<?php
/**
 * Small SOAP consumer for GetPickupStatus(requestId).
 *
 *   php soap/soap_client.php [baseUrl] [email] [password] [requestId]
 *   php soap/soap_client.php http://127.0.0.1:8000 chidi@ecocollect.test 'Passw0rd!' 1
 *
 * 1. obtains a session + CSRF token from the REST API and signs in,
 * 2. calls the SOAP operation with PHP's SoapClient using that session cookie,
 * 3. prints the parsed result and the raw XML request/response.
 */
declare(strict_types=1);

[$self, $base, $email, $password, $id] = $argv + [null, 'http://127.0.0.1:8000', 'chidi@ecocollect.test', 'Passw0rd!', '1'];
$base = rtrim($base, '/');

function http(string $method, string $url, ?array $json, string &$cookie, ?string $csrf = null): array
{
    $headers = ["Accept: application/json"];
    if ($cookie) { $headers[] = "Cookie: $cookie"; }
    if ($csrf)   { $headers[] = "X-CSRF-Token: $csrf"; }
    if ($json !== null) { $headers[] = 'Content-Type: application/json'; }
    $ctx = stream_context_create(['http' => [
        'method' => $method, 'header' => implode("\r\n", $headers),
        'content' => $json !== null ? json_encode($json) : '', 'ignore_errors' => true,
    ]]);
    $body = file_get_contents($url, false, $ctx);
    foreach ($http_response_header as $h) {
        if (preg_match('/^Set-Cookie:\s*(ECOSESSID=[^;]+)/i', $h, $m)) { $cookie = $m[1]; }
    }
    return [(int)explode(' ', $http_response_header[0])[1], json_decode((string)$body, true)];
}

$cookie = '';
[, $me] = http('GET', "$base/api/auth/me", null, $cookie);
[$status, $login] = http('POST', "$base/api/auth/login", ['email' => $email, 'password' => $password], $cookie, $me['csrf_token']);
if ($status !== 200) {
    fwrite(STDERR, "Sign-in failed ($status): " . ($login['error']['message'] ?? '') . "\n");
    exit(1);
}
echo "Signed in as {$login['user']['full_name']} ({$login['user']['role']})\n\n";

$client = new SoapClient("$base/soap/server.php?wsdl", ['trace' => true, 'cache_wsdl' => WSDL_CACHE_NONE, 'exceptions' => true]);
$client->__setCookie('ECOSESSID', explode('=', $cookie, 2)[1]);

try {
    $r = $client->GetPickupStatus(['requestId' => (int)$id]);
    printf("Request %s (#%d)\n  status:        %s\n  material:      %s (%s)\n  estimated:     %s %s\n  collected:     %s\n  scheduled:     %s at %s\n  last updated:  %s\n",
        $r->reference, $r->requestId, $r->status, $r->material, $r->category, $r->estimatedQty, $r->unit,
        $r->collectedQty ?? 'not yet confirmed', $r->scheduledDate ?? '-', $r->collectionPoint ?? '-', $r->lastUpdated);
} catch (SoapFault $f) {
    echo "SOAP Fault {$f->faultcode}: {$f->getMessage()}\n";
}
echo "\n--- raw request ---\n" . $client->__getLastRequest() . "\n--- raw response ---\n" . $client->__getLastResponse() . "\n";
