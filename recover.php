<?php

// Offline recovery. Never execute or unpack the recovered files automatically.
use ServerArchives\LocalArchiveStorage;

require __DIR__.'/server-archives/src/ArchiveConfig.php';
require __DIR__.'/server-archives/src/LocalArchiveStorage.php';

if (PHP_SAPI !== 'cli' || $argc !== 3) {
    exit("Usage: php recover.php ARCHIVE_UUID NEW_PRIVATE_DIRECTORY\n");
}
umask(0077);
$storage = new LocalArchiveStorage;
$id = $argv[1];
$destination = $argv[2];
$manifest = $storage->manifest($id);
if (file_exists($destination) || is_link($destination) || ! mkdir($destination, 0700)) {
    throw new RuntimeException('Choose a new directory');
}
foreach (array_keys($manifest['artifacts']) as $name) {
    $output = match ($name) {
        'metadata' => 'metadata.json',
        'files' => 'files.tar.gz',
        default => $name.'.sql.gz',
    };
    if (! preg_match('/^(metadata|files|database-[0-9]{1,2})$/D', $name)) {
        throw new RuntimeException('Invalid component');
    }
    $file = $destination.DIRECTORY_SEPARATOR.$output;
    $handle = fopen($file.'.part', 'xb');
    try {
        foreach ($storage->chunks($id, $name) as $chunk) {
            LocalArchiveStorage::check(fwrite($handle, $chunk) === strlen($chunk));
        }
        LocalArchiveStorage::check(fflush($handle) && fsync($handle));
    } finally {
        fclose($handle);
    }
    LocalArchiveStorage::check(rename($file.'.part', $file));
    echo "Authenticated $output\n";
}
