<?php

declare(strict_types=1);

const CONNECTION_TIMEOUT = 10;
const REQUEST_TIMEOUT = 20;

function exitWithError(string $message, int $exitCode = 1): never
{
    fwrite(STDERR, "Error: {$message}" . PHP_EOL);
    exit($exitCode);
}

function stripResponseText(string $text): string
{
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = strip_tags($text);
    $text = preg_replace('/\s+/', ' ', $text) ?? $text;

    return trim($text);
}

function getErrorDescription(int $httpCode, string $responseBody): string
{
    $responseData = json_decode($responseBody, true);

    if (is_array($responseData) && isset($responseData['message'])) {
        return stripResponseText((string) $responseData['message']);
    }

    return match ($httpCode) {
        400 => 'Invalid request. Check the provided data.',
        401 => 'Authentication failed. Check the username and password.',
        403 => 'The user does not have permission to create posts.',
        404 => 'WordPress REST API endpoint was not found. Check the site URL.',
        500, 502, 503, 504 => 'The WordPress site returned a server error.',
        default => $responseBody !== ''
            ? stripResponseText($responseBody)
            : 'WordPress returned an unknown error.',
    };
}

if (PHP_SAPI !== 'cli') {
    exitWithError('This script must be run from the command line.');
}

if (!extension_loaded('curl')) {
    exitWithError('The PHP cURL extension is not installed.');
}

if ($argc !== 4) {
    exitWithError(
        'Usage: php create-draft.php <site_url> <username> <password>'
    );
}

$siteUrl = trim($argv[1]);
$username = trim($argv[2]);
$password = $argv[3];

if ($siteUrl === '' || $username === '' || $password === '') {
    exitWithError('Site URL, username, and password cannot be empty.');
}

if (filter_var($siteUrl, FILTER_VALIDATE_URL) === false) {
    exitWithError('Invalid site URL.');
}

$scheme = strtolower((string) parse_url($siteUrl, PHP_URL_SCHEME));

if (!in_array($scheme, ['http', 'https'], true)) {
    exitWithError('The site URL must start with http:// or https://.');
}

$endpoint = rtrim($siteUrl, '/') . '/wp-json/wp/v2/posts';

$requestData = [
    'title' => 'Test Draft Post',
    'content' => 'This draft post was created through the WordPress REST API.',
    'status' => 'draft',
];

$jsonData = json_encode(
    $requestData,
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
);

$curl = curl_init();

if ($curl === false) {
    exitWithError('Failed to initialize cURL.');
}

curl_setopt_array($curl, [
    CURLOPT_URL => $endpoint,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $jsonData,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS => 5,
    CURLOPT_CONNECTTIMEOUT => CONNECTION_TIMEOUT,
    CURLOPT_TIMEOUT => REQUEST_TIMEOUT,
    CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
    CURLOPT_USERPWD => $username . ':' . $password,
    CURLOPT_HTTPHEADER => [
        'Accept: application/json',
        'Content-Type: application/json; charset=utf-8',
        'User-Agent: WordPress-Draft-Creator/1.0',
    ],
]);

$responseBody = curl_exec($curl);
$curlErrorNumber = curl_errno($curl);
$curlErrorMessage = curl_error($curl);
$httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);

curl_close($curl);

if ($responseBody === false) {
    $errorMessage = match ($curlErrorNumber) {
        CURLE_OPERATION_TIMEDOUT =>
            "Request timed out: {$curlErrorMessage}",

        CURLE_COULDNT_CONNECT =>
            "Could not connect to the site: {$curlErrorMessage}",

        CURLE_COULDNT_RESOLVE_HOST =>
            "Could not resolve the site hostname: {$curlErrorMessage}",

        CURLE_SSL_CONNECT_ERROR,
        CURLE_PEER_FAILED_VERIFICATION =>
            "SSL connection error: {$curlErrorMessage}",

        default =>
            "The site is unavailable. cURL error {$curlErrorNumber}: {$curlErrorMessage}",
    };

    exitWithError($errorMessage);
}

if ($httpCode < 200 || $httpCode >= 300) {
    exitWithError(
        "HTTP {$httpCode}: " . getErrorDescription($httpCode, $responseBody)
    );
}

$responseData = json_decode($responseBody, true);

if (!is_array($responseData)) {
    exitWithError("HTTP {$httpCode}: The server returned invalid JSON.");
}

if (!isset($responseData['id']) || !is_numeric($responseData['id'])) {
    exitWithError(
        "HTTP {$httpCode}: WordPress did not return the created post ID."
    );
}

echo 'Post created successfully. ID: ' . (int) $responseData['id'] . PHP_EOL;