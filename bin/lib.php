<?php

declare(strict_types=1);

namespace LapisRegistry;

use JsonException;

use function array_diff;
use function array_filter;
use function array_is_list;
use function array_keys;
use function array_unique;
use function array_values;
use function count;
use function file_get_contents;
use function filter_var;
use function function_exists;
use function glob;
use function http_get_last_response_headers;
use function implode;
use function in_array;
use function is_array;
use function is_file;
use function is_string;
use function json_decode;
use function mb_strlen;
use function preg_match;
use function realpath;
use function rtrim;
use function sort;
use function str_starts_with;
use function stream_context_create;
use function strlen;
use function substr;

use const FILTER_VALIDATE_URL;
use const JSON_THROW_ON_ERROR;

const PACKAGE_PATTERN = '/^[a-z0-9]([_.-]?[a-z0-9]+)*\/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$/';
const CATEGORIES = ['content', 'seo', 'privacy', 'frontend', 'editor', 'integrations'];
const EXTENDS_POINTS = ['block', 'panel', 'settings', 'table', 'page', 'component', 'middleware', 'editor', 'events', 'command', 'page-type'];
const ALLOWED_KEYS = ['package', 'title', 'category', 'summary', 'extends', 'repository', 'docs', 'demo', 'keywords'];
const REQUIRED_KEYS = ['package', 'title', 'category', 'summary'];

/**
 * @return list<string>
 */
function discoverManifests(string $root): array
{
    $files = glob(rtrim($root, '/') . '/plugins/*/*.json');
    if ($files === false) {
        return [];
    }

    $files = array_values(array_filter($files, is_file(...)));
    sort($files);

    return $files;
}

/**
 * @return array{data: ?array<string, mixed>, errors: list<string>}
 */
function validateManifest(string $file, string $root): array
{
    $errors = [];

    if (! is_file($file)) {
        return ['data' => null, 'errors' => ["File does not exist: {$file}"]];
    }

    $raw = file_get_contents($file);
    if ($raw === false) {
        return ['data' => null, 'errors' => ["Cannot read file: {$file}"]];
    }

    try {
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return ['data' => null, 'errors' => ["Invalid JSON in {$file}: {$e->getMessage()}"]];
    }

    if (! is_array($data) || ($data !== [] && array_is_list($data))) {
        return ['data' => null, 'errors' => ["Manifest must be a JSON object: {$file}"]];
    }

    $unknown = array_diff(array_keys($data), ALLOWED_KEYS);
    if ($unknown !== []) {
        $errors[] = 'Unknown property/properties: ' . implode(', ', $unknown);
    }

    foreach (REQUIRED_KEYS as $key) {
        if (! isset($data[$key]) || ! is_string($data[$key])) {
            $errors[] = "Missing or non-string required property: {$key}";
        }
    }

    if (isset($data['package']) && is_string($data['package'])) {
        if (preg_match(PACKAGE_PATTERN, $data['package']) !== 1) {
            $errors[] = "Invalid package name '{$data['package']}' (expected vendor/name).";
        } else {
            $expectedSuffix = 'plugins/' . $data['package'] . '.json';
            $realRoot = realpath($root) ?: rtrim($root, '/');
            $realFile = realpath($file) ?: $file;
            $relative = str_starts_with($realFile, $realRoot . '/')
                ? substr($realFile, strlen($realRoot) + 1)
                : $file;

            if ($relative !== $expectedSuffix) {
                $errors[] = "File path '{$relative}' does not match package '{$data['package']}' (expected '{$expectedSuffix}').";
            }
        }
    }

    if (isset($data['title']) && is_string($data['title'])) {
        $len = mb_strlen($data['title']);
        if ($len < 2 || $len > 60) {
            $errors[] = 'title must be between 2 and 60 characters.';
        }
    }

    if (isset($data['category']) && is_string($data['category'])) {
        if (! in_array($data['category'], CATEGORIES, true)) {
            $errors[] = "Invalid category '{$data['category']}'. Allowed: " . implode(', ', CATEGORIES);
        }
    }

    if (isset($data['summary']) && is_string($data['summary'])) {
        $len = mb_strlen($data['summary']);
        if ($len < 10 || $len > 200) {
            $errors[] = 'summary must be between 10 and 200 characters.';
        }
    }

    if (isset($data['extends'])) {
        if (! is_array($data['extends']) || ! array_is_list($data['extends'])) {
            $errors[] = 'extends must be an array of strings.';
        } else {
            foreach ($data['extends'] as $item) {
                if (! is_string($item) || ! in_array($item, EXTENDS_POINTS, true)) {
                    $errors[] = 'Invalid extends entry: ' . (is_string($item) ? $item : '(non-string)');
                }
            }
            if (count($data['extends']) !== count(array_unique($data['extends']))) {
                $errors[] = 'extends entries must be unique.';
            }
        }
    }

    foreach (['repository', 'docs', 'demo'] as $urlKey) {
        if (isset($data[$urlKey])) {
            if (! is_string($data[$urlKey]) || ! str_starts_with($data[$urlKey], 'https://') || filter_var($data[$urlKey], FILTER_VALIDATE_URL) === false) {
                $errors[] = "{$urlKey} must be a valid https:// URL.";
            }
        }
    }

    if (isset($data['keywords'])) {
        if (! is_array($data['keywords']) || ! array_is_list($data['keywords'])) {
            $errors[] = 'keywords must be an array of strings.';
        } else {
            if (count($data['keywords']) > 8) {
                $errors[] = 'keywords may have at most 8 items.';
            }
            foreach ($data['keywords'] as $kw) {
                if (! is_string($kw)) {
                    $errors[] = 'keywords entries must be strings.';
                    continue;
                }
                $len = mb_strlen($kw);
                if ($len < 2 || $len > 32) {
                    $errors[] = "Keyword '{$kw}' must be between 2 and 32 characters.";
                }
            }
            if (count($data['keywords']) !== count(array_unique($data['keywords']))) {
                $errors[] = 'keywords entries must be unique.';
            }
        }
    }

    return ['data' => $data, 'errors' => $errors];
}

/**
 * @return array{status: int, data: ?array<string, mixed>, error: ?string}
 */
function fetchPackagist(string $package, bool $bustCache = false): array
{
    $url = "https://packagist.org/packages/{$package}.json" . ($bustCache ? '?_=' . time() : '');
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => "User-Agent: lapis-cms-plugins-registry\r\nAccept: application/json\r\n",
            'timeout' => 10,
            'ignore_errors' => true,
        ],
    ]);

    $body = @file_get_contents($url, false, $context);
    $headers = function_exists('http_get_last_response_headers')
        ? (http_get_last_response_headers() ?? [])
        : ($http_response_header ?? []);

    $status = 0;
    if (isset($headers[0]) && preg_match('/\s(\d{3})\b/', $headers[0], $m) === 1) {
        $status = (int) $m[1];
    }

    if ($body === false || $status === 0) {
        return ['status' => 0, 'data' => null, 'error' => "Network error fetching {$url}"];
    }

    if ($status !== 200) {
        return ['status' => $status, 'data' => null, 'error' => "Packagist returned HTTP {$status} for {$package}"];
    }

    try {
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return ['status' => $status, 'data' => null, 'error' => "Invalid JSON from Packagist for {$package}: {$e->getMessage()}"];
    }

    if (! is_array($decoded)) {
        return ['status' => $status, 'data' => null, 'error' => "Unexpected Packagist payload for {$package}"];
    }

    $versions = is_array($decoded['package']['versions'] ?? null) ? $decoded['package']['versions'] : [];
    if (! $bustCache && $versions === []) {
        return fetchPackagist($package, true);
    }

    return ['status' => $status, 'data' => $decoded, 'error' => null];
}

/**
 * @param array<string, mixed> $packagist
 * @return array{errors: list<string>, warnings: list<string>}
 */
function validatePackagistData(string $package, array $packagist): array
{
    $errors = [];
    $warnings = [];
    $pkg = $packagist['package'] ?? null;

    if (! is_array($pkg)) {
        return ['errors' => ["Unexpected Packagist response shape for {$package}."], 'warnings' => []];
    }

    $versions = $pkg['versions'] ?? null;
    if (! is_array($versions) || $versions === []) {
        $errors[] = "Package {$package} has no published versions on Packagist.";

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    $requiresLapis = false;
    foreach ($versions as $ver) {
        if (is_array($ver) && isset($ver['require']) && is_array($ver['require']) && isset($ver['require']['lapis/cms'])) {
            $requiresLapis = true;
            break;
        }
    }

    if (! $requiresLapis) {
        $errors[] = "Package {$package} does not require lapis/cms in any published version.";
    }

    $abandoned = $pkg['abandoned'] ?? false;
    if ($abandoned !== false && $abandoned !== null && $abandoned !== '') {
        $reason = is_string($abandoned) ? " (replacement: {$abandoned})" : '';
        $warnings[] = "Package {$package} is marked abandoned on Packagist{$reason}.";
    }

    return ['errors' => $errors, 'warnings' => $warnings];
}
