<?php

/**
 * Zips one folder with ZipArchive (no zip binary needed). Usage: php make-zip.php <base dir> <folder> <out.zip>
 */

declare(strict_types=1);

[, $base, $folder, $out] = $argv + [null, null, null, null];
if (!is_dir($base . '/' . $folder) || $out === null) {
    fwrite(STDERR, "usage: make-zip.php <base dir> <folder> <out.zip>\n");
    exit(2);
}
$zip = new ZipArchive();
if ($zip->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "cannot write $out\n");
    exit(1);
}
$root = realpath($base);
$files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root . '/' . $folder, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::SELF_FIRST
);
$paths = [];
foreach ($files as $file) {
    $paths[] = $file->getPathname();
}
sort($paths);
foreach ($paths as $path) {
    $name = substr($path, strlen($root) + 1);
    if (is_dir($path)) {
        $zip->addEmptyDir($name);
    } else {
        $zip->addFile($path, $name);
    }
}
$zip->close();
