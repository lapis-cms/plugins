<?php

declare(strict_types=1);

require __DIR__ . '/lib.php';

use function LapisRegistry\discoverManifests;
use function LapisRegistry\fetchPackagist;
use function LapisRegistry\validateManifest;
use function LapisRegistry\validatePackagistData;

$root = dirname(__DIR__);
$checkPackagist = false;
$files = [];

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--packagist') {
        $checkPackagist = true;
        continue;
    }

    $files[] = str_starts_with($arg, '/') ? $arg : $root . '/' . $arg;
}

if ($files === []) {
    $files = discoverManifests($root);
}

if ($files === []) {
    fwrite(STDERR, "No plugin manifests found under plugins/.\n");
    exit(1);
}

$seenPackages = [];
$hasErrors = false;

foreach ($files as $file) {
    $result = validateManifest($file, $root);
    $errors = $result['errors'];
    $data = $result['data'];

    if ($data !== null && isset($data['package']) && is_string($data['package'])) {
        $pkg = $data['package'];
        if (isset($seenPackages[$pkg])) {
            $errors[] = "Duplicate package '{$pkg}' (already defined in {$seenPackages[$pkg]}).";
        } else {
            $seenPackages[$pkg] = $file;
        }

        if ($checkPackagist && $errors === []) {
            $remote = fetchPackagist($pkg);
            if ($remote['error'] !== null || $remote['data'] === null) {
                $errors[] = $remote['error'] ?? "Failed to fetch {$pkg} from Packagist.";
            } else {
                $pkgCheck = validatePackagistData($pkg, $remote['data']);
                foreach ($pkgCheck['warnings'] as $warning) {
                    fwrite(STDERR, "WARNING [{$pkg}]: {$warning}\n");
                }
                foreach ($pkgCheck['errors'] as $err) {
                    $errors[] = $err;
                }
            }
        }
    }

    if ($errors !== []) {
        $hasErrors = true;
        fwrite(STDERR, "ERROR in {$file}:\n");
        foreach ($errors as $error) {
            fwrite(STDERR, "  - {$error}\n");
        }
    }
}

if ($hasErrors) {
    exit(1);
}

echo 'Validated ' . count($files) . " plugin(s).\n";
