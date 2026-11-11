<?php

/**
 * Generates src/Resources, src/Schemas.php, src/Operations.php and src/ClientResources.php
 * from the vendored OpenAPI document. Needs only PHP >= 8.1 (no Composer dependencies).
 *
 *     php generator/generate.php           write the generated files
 *     php generator/generate.php --check   exit 1 if they are out of date
 *     php generator/generate.php --spec=path/to/openapi.json --out=dir --namespace=Vendor\\Ns
 *
 * Update spec/freeastro.json with `python3 scripts/spec_sync.py fetch`, then run this script.
 */

declare(strict_types=1);

require_once __DIR__ . '/Generator.php';

use FreeAstroApi\Sdk\Generator\Generator;

$root = dirname(__DIR__);
$options = getopt('', ['check', 'spec:', 'out:', 'namespace:']);
$specPath = is_string($options['spec'] ?? null) ? $options['spec'] : $root . '/spec/freeastro.json';
$outDir = is_string($options['out'] ?? null) ? rtrim($options['out'], '/') : $root . '/src';
$namespace = is_string($options['namespace'] ?? null) ? $options['namespace'] : Generator::RUNTIME_NAMESPACE;
$check = array_key_exists('check', $options);

$raw = file_get_contents($specPath);
if ($raw === false) {
    fwrite(STDERR, "cannot read $specPath\n");
    exit(2);
}
try {
    $spec = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($spec)) {
        throw new RuntimeException('spec is not a JSON object');
    }
    $generator = new Generator($spec, $namespace);
    $files = $generator->files();
} catch (Throwable $e) {
    fwrite(STDERR, 'generation failed: ' . $e->getMessage() . "\n");
    exit(2);
}

// Every file under src/Resources is generated; anything not produced this run is stale.
$existing = [];
if (is_dir("$outDir/Resources")) {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator("$outDir/Resources", FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && $file->isFile()) {
            $existing[] = substr($file->getPathname(), strlen($outDir) + 1);
        }
    }
}
$stale = array_values(array_diff($existing, array_keys($files)));

if ($check) {
    $outdated = $stale;
    foreach ($files as $relative => $contents) {
        $path = "$outDir/$relative";
        if (!is_file($path) || file_get_contents($path) !== $contents) {
            $outdated[] = $relative;
        }
    }
    if ($outdated !== []) {
        sort($outdated);
        fwrite(STDERR, "out of date: " . implode(', ', $outdated) . "\nrun: php generator/generate.php\n");
        exit(1);
    }
    printf("checked %d operations, %d schemas\n", $generator->operationCount(), $generator->schemaCount());
    exit(0);
}

foreach ($stale as $relative) {
    unlink("$outDir/$relative");
}
foreach ($files as $relative => $contents) {
    $path = "$outDir/$relative";
    if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0777, true) && !is_dir(dirname($path))) {
        fwrite(STDERR, 'cannot create ' . dirname($path) . "\n");
        exit(2);
    }
    if (!is_file($path) || file_get_contents($path) !== $contents) {
        file_put_contents($path, $contents);
    }
}
// Remove directories left empty by stale files.
if (is_dir("$outDir/Resources")) {
    foreach (glob("$outDir/Resources/*", GLOB_ONLYDIR) ?: [] as $dir) {
        if ((glob("$dir/*") ?: []) === []) {
            rmdir($dir);
        }
    }
}
printf(
    "generated %d operations, %d schemas, %d files\n",
    $generator->operationCount(),
    $generator->schemaCount(),
    count($files),
);
