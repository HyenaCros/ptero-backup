<?php

$dir = realpath(__DIR__.'/out/server-archives');
if (! $dir || ! is_file("$dir/extension.json")) {
    throw new RuntimeException('Stage first');
}
$zip = new ZipArchive;
if ($zip->open(__DIR__.'/release/server-archives.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    throw new RuntimeException('Cannot open ZIP');
}
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
    $name = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
    if ($file->getExtension() === 'php') {
        token_get_all(file_get_contents($file->getPathname()), TOKEN_PARSE);
    }
    if (! $zip->addFile($file->getPathname(), $name)) {
        throw new RuntimeException($name);
    }
}
if (! $zip->close()) {
    throw new RuntimeException('Cannot finalize ZIP');
}
