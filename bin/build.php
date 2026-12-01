<?php

declare(strict_types=1);

require __DIR__ . '/lib.php';

use function LapisRegistry\discoverManifests;
use function LapisRegistry\fetchPackagist;
use function LapisRegistry\validateManifest;

$root = dirname(__DIR__);
$offline = false;
$outDir = $root . '/dist';

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--offline') {
        $offline = true;
        continue;
    }

    if (str_starts_with($arg, '--out=')) {
        $val = substr($arg, 6);
        $outDir = str_starts_with($val, '/') ? $val : $root . '/' . $val;
    }
}

$files = discoverManifests($root);
if ($files === []) {
    fwrite(STDERR, "No plugin manifests found under plugins/.\n");
    exit(1);
}

$plugins = [];
$hasErrors = false;

foreach ($files as $file) {
    $result = validateManifest($file, $root);
    if ($result['errors'] !== [] || $result['data'] === null) {
        $hasErrors = true;
        fwrite(STDERR, "ERROR in {$file}:\n");
        foreach ($result['errors'] as $error) {
            fwrite(STDERR, "  - {$error}\n");
        }
        continue;
    }

    $manifest = $result['data'];
    /** @var string $package */
    $package = $manifest['package'];
    [$vendor, $name] = explode('/', $package, 2);
    $official = $vendor === 'lapis';

    $entry = [
        'package' => $package,
        'vendor' => $vendor,
        'name' => $name,
        'official' => $official,
        'title' => (string) $manifest['title'],
        'category' => (string) $manifest['category'],
        'summary' => (string) $manifest['summary'],
        'extends' => array_values(array_map(strval(...), is_array($manifest['extends'] ?? null) ? $manifest['extends'] : [])),
        'repository' => isset($manifest['repository']) && is_string($manifest['repository']) ? $manifest['repository'] : null,
        'docs' => isset($manifest['docs']) && is_string($manifest['docs']) ? $manifest['docs'] : null,
        'demo' => isset($manifest['demo']) && is_string($manifest['demo']) ? $manifest['demo'] : null,
        'packagist' => "https://packagist.org/packages/{$package}",
        'version' => null,
        'lapis' => null,
        'php' => null,
        'license' => null,
        'downloads' => null,
        'abandoned' => false,
        'updated_at' => null,
        'keywords' => normalizeKeywords(
            is_array($manifest['keywords'] ?? null) ? $manifest['keywords'] : [],
        ),
    ];

    if (! $offline) {
        $remote = fetchPackagist($package);
        if ($remote['error'] !== null || $remote['data'] === null) {
            fwrite(STDERR, "WARNING: {$remote['error']}\n");
        } else {
            $entry = enrichFromPackagist($entry, $remote['data']);
        }
    }

    $plugins[] = $entry;
}

if ($hasErrors) {
    exit(1);
}

usort($plugins, static function (array $a, array $b): int {
    if ($a['official'] !== $b['official']) {
        return $b['official'] <=> $a['official'];
    }

    if (! $a['official']) {
        $dl = ($b['downloads'] ?? 0) <=> ($a['downloads'] ?? 0);
        if ($dl !== 0) {
            return $dl;
        }
    }

    return strcasecmp($a['title'], $b['title']);
});

if (! is_dir($outDir) && ! mkdir($outDir, 0775, true) && ! is_dir($outDir)) {
    fwrite(STDERR, "Cannot create output directory: {$outDir}\n");
    exit(1);
}

$payload = [
    'version' => 1,
    'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
    'plugins' => $plugins,
];

$json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
file_put_contents($outDir . '/registry.json', $json . "\n");

$html = <<<'HTML'
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Lapis CMS Plugin Registry</title>
<meta http-equiv="refresh" content="0; url=https://lapis-cms.dev/plugins">
<link rel="canonical" href="https://lapis-cms.dev/plugins">
</head>
<body>
<p>The Lapis CMS plugin directory lives at <a href="https://lapis-cms.dev/plugins">lapis-cms.dev/plugins</a>. Machine-readable feed: <a href="registry.json">registry.json</a>.</p>
</body>
</html>
HTML;
file_put_contents($outDir . '/index.html', $html . "\n");

echo 'Built registry with ' . count($plugins) . " plugin(s) into {$outDir}.\n";

/**
 * @param array<int|string, mixed> $keywords
 * @return list<string>
 */
function normalizeKeywords(array $keywords): array
{
    $ignored = ['lapis', 'lapis-plugin', 'cms'];
    $out = [];

    foreach ($keywords as $kw) {
        if (! is_string($kw)) {
            continue;
        }
        $normalized = strtolower(trim($kw));
        if ($normalized === '' || in_array($normalized, $ignored, true) || in_array($normalized, $out, true)) {
            continue;
        }
        $out[] = $normalized;
    }

    return $out;
}

/**
 * @param array<string, mixed> $entry
 * @param array<string, mixed> $packagist
 * @return array<string, mixed>
 */
function enrichFromPackagist(array $entry, array $packagist): array
{
    $pkg = $packagist['package'] ?? null;
    if (! is_array($pkg)) {
        return $entry;
    }

    $versions = is_array($pkg['versions'] ?? null) ? $pkg['versions'] : [];
    $latest = pickLatestVersion($versions);

    if ($latest !== null) {
        $versionStr = is_string($latest['version'] ?? null) ? $latest['version'] : null;
        $entry['version'] = $versionStr;
        $require = is_array($latest['require'] ?? null) ? $latest['require'] : [];
        $entry['lapis'] = isset($require['lapis/cms']) && is_string($require['lapis/cms']) ? $require['lapis/cms'] : null;
        $entry['php'] = isset($require['php']) && is_string($require['php']) ? $require['php'] : null;
        $licenses = is_array($latest['license'] ?? null) ? $latest['license'] : [];
        $entry['license'] = isset($licenses[0]) && is_string($licenses[0]) ? $licenses[0] : null;
        $entry['updated_at'] = isset($latest['time']) && is_string($latest['time']) ? $latest['time'] : null;

        $extraKeywords = is_array($latest['keywords'] ?? null) ? $latest['keywords'] : [];
        $entry['keywords'] = normalizeKeywords(array_merge($entry['keywords'], $extraKeywords));
    }

    if ($entry['repository'] === null && is_string($pkg['repository'] ?? null) && str_starts_with($pkg['repository'], 'https://')) {
        $entry['repository'] = $pkg['repository'];
    }

    $downloads = $pkg['downloads'] ?? null;
    if (is_array($downloads) && isset($downloads['total']) && is_numeric($downloads['total'])) {
        $entry['downloads'] = (int) $downloads['total'];
    }

    $abandoned = $pkg['abandoned'] ?? false;
    if (is_string($abandoned) && $abandoned !== '') {
        $entry['abandoned'] = $abandoned;
    } else {
        $entry['abandoned'] = (bool) $abandoned;
    }

    return $entry;
}

/**
 * @param array<string, mixed> $versions
 * @return ?array<string, mixed>
 */
function pickLatestVersion(array $versions): ?array
{
    $stable = [];
    $prerelease = [];
    $dev = [];

    foreach ($versions as $key => $meta) {
        if (! is_array($meta)) {
            continue;
        }
        $ver = is_string($meta['version'] ?? null) ? $meta['version'] : (string) $key;
        $lower = strtolower($ver);
        if (str_starts_with($lower, 'dev-') || str_ends_with($lower, '-dev')) {
            $dev[$ver] = $meta;
        } elseif (preg_match('/(alpha|beta|rc|a\d+|b\d+)/i', $lower) === 1) {
            $prerelease[$ver] = $meta;
        } else {
            $stable[$ver] = $meta;
        }
    }

    $pool = $stable !== [] ? $stable : ($prerelease !== [] ? $prerelease : $dev);
    if ($pool === []) {
        return null;
    }

    if ($pool !== $dev) {
        uksort($pool, static fn (string $a, string $b): int => version_compare(ltrim($b, 'vV'), ltrim($a, 'vV')));

        return reset($pool) ?: null;
    }

    return $pool['dev-main'] ?? $pool['dev-master'] ?? reset($pool) ?: null;
}
