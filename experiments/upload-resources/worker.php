<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Fedoseev\Hindsight\Exceptions\ConnectionException;
use Fedoseev\Hindsight\Hindsight;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\RejectedPromise;

require $argv[4];

// Keep the error path available when no descriptor remains to autoload a class.
class_exists(ConnectException::class);
class_exists(RejectedPromise::class);
class_exists(ConnectionException::class);

$path = $argv[3];
$history = [];
$stack = HandlerStack::create();
$stack->push(Middleware::history($history));
$client = new Hindsight($argv[1], httpClient: new Client(['handler' => $stack, 'timeout' => 10, 'proxy' => '']));
$sourceHash = hash_file('sha256', (new ReflectionClass(Hindsight::class))->getFileName());
$expectedHash = hash_file('sha256', $path);
$bytes = filesize($path);
$total = $argv[2] === 'large' ? 1 : 100;
$discardHistory = $argv[2] === 'loop-without-history';
$completed = 0;
$error = null;

try {
    for ($attempt = 0; $attempt < $total; ++$attempt) {
        $result = $client->ingestKnowledgeFiles('manuals', [['path' => $path]]);
        $response = $history[array_key_last($history)]['response'];

        if ($result['document_ids'] !== ['manual']
            || $response->getHeaderLine('X-Upload-Sha256') !== $expectedHash
            || $response->getHeaderLine('X-Upload-Size') !== (string) $bytes) {
            throw new RuntimeException('The receiver did not get the expected file bytes.');
        }

        ++$completed;

        if ($discardHistory) {
            $history = [];
        }
    }
} catch (Throwable $exception) {
    $error = ['type' => $exception::class, 'message' => $exception->getMessage()];
}

$openFiles = 0;

foreach (get_resources('stream') as $stream) {
    if ((stream_get_meta_data($stream)['uri'] ?? null) === $path) {
        ++$openFiles;
    }
}

echo json_encode([
    'expected' => $total,
    'completed' => $completed,
    'retained_requests' => count($history),
    'open_upload_files' => $openFiles,
    'file_bytes' => $bytes,
    'sha256' => $expectedHash,
    'bytes_verified_on_every_success' => true,
    'peak_php_memory' => memory_get_peak_usage(true),
    'php_version' => PHP_VERSION,
    'guzzle_version' => InstalledVersions::getPrettyVersion('guzzlehttp/guzzle'),
    'sdk_package_version' => InstalledVersions::getPrettyVersion('fedoseev/hindsight-php'),
    'sdk_package_reference' => InstalledVersions::getReference('fedoseev/hindsight-php'),
    'sdk_hindsight_file_sha256' => $sourceHash,
    'error' => $error,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;

exit($completed === $total ? 0 : 2);
