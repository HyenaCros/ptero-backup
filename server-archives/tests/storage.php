<?php

use ServerArchives\DatabaseBackupService;
use ServerArchives\LocalArchiveStorage;
use ServerArchives\PortableArchive;
use ServerArchives\TarReader;

require __DIR__.'/../src/ArchiveConfig.php';
require __DIR__.'/../src/LocalArchiveStorage.php';
require __DIR__.'/../src/TarReader.php';

function expect(bool $result): void
{
    if (! $result) {
        throw new LogicException('Unexpected result');
    }
}
function reject(callable $callback): void
{
    try {
        $callback();
    } catch (RuntimeException) {
        return;
    }
    throw new LogicException('Unsafe input accepted');
}
require __DIR__.'/tar.php';
function streamData(string $value): Generator
{
    foreach (str_split($value, 17) as $chunk) {
        yield $chunk;
    }
}
$tar = new TarReader;
expect($tar->walk(streamData(tarData('world/data')), 4096) === 3);
$tar->walk(streamData(tarData('world/data')), 4096, function ($name, $dir, $size, $mode, $pull) {
    expect($pull(2) === 'ab' && $pull(2) === 'c' && $pull(1) === false);
});
foreach (['/absolute', '../evil', 'a/../b', 'a\\b', 'C:/file', 'a//b'] as $bad) {
    reject(fn () => $tar->walk(streamData(tarData($bad)), 4096));
}
foreach (['1', '2', 'x', '3'] as $type) {
    reject(fn () => $tar->walk(streamData(tarData('a', $type)), 4096));
}
reject(fn () => $tar->walk(streamData(tarData('a')), 1024));
reject(fn () => $tar->walk(streamData(substr(tarData('a'), 0, -3)), 4096));

$root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'archive-test-'.bin2hex(random_bytes(8));
mkdir($root, 0700);
putenv('SERVER_ARCHIVES_ROOT='.realpath($root));
putenv('SERVER_ARCHIVES_KEY='.base64_encode(random_bytes(32)));
$store = new LocalArchiveStorage;
$id = 'a1000000-0000-4000-8000-000000000001';
reject(fn () => $store->path('../a'));
$meta = ['source' => $id, 'environment' => ['secret' => 'sensitive value']];
reject(fn () => $store->publish($id, $meta, fn () => '', PHP_INT_MAX, ''));
expect(! file_exists($store->path($id)));
$block = random_bytes(1048576);
$hash = hash_init('sha1');
for ($n = 0; $n < 64; $n++) {
    hash_update($hash, $block);
}
$store->publish($id, $meta, function () use (&$n, $block) {
    return $n-- ? $block : '';
}, 67108864, 'sha1:'.hash_final($hash));
expect($store->metadata($id) === $meta);
$len = 0;
foreach ($store->chunks($id, 'files') as $part) {
    expect($part === $block);
    $len += strlen($part);
}
expect($len === 67108864);
require __DIR__.'/../src/PortableArchive.php';
require __DIR__.'/../src/DatabaseBackupService.php';
$db = new DatabaseBackupService;
$sql = str_repeat('SELECT 1;', 1000);
expect(implode('', iterator_to_array($db->sql($db->compress(streamData($sql))), false)) === $sql);
reject(fn () => iterator_to_array($db->sql(streamData(substr(gzencode($sql), 0, -4)))));
$portable = new PortableArchive;
$second = 'b'.substr($id, 1);
$payload = tarData('world/save');
$dump = gzencode($sql);
$metadata = $meta + ['server' => [], 'databaseDumps' => 1, 'databaseDefinitions' => [['database' => 's1_sample']]];
$store->publish($second, $metadata, function () use (&$payload) {
    $bytes = $payload;
    $payload = '';

    return $bytes;
}, strlen($payload), 'sha1:'.sha1($payload), ['database-0' => function () use (&$dump) {
    $value = $dump;
    $dump = '';

    return $value;
}]);
$out = fopen('php://memory', 'w+b');
$portable->write($store, $second, $out);
rewind($out);
mkdir($root.DIRECTORY_SEPARATOR.'other', 0700);
$dest = new LocalArchiveStorage($root.DIRECTORY_SEPARATOR.'other');
expect($portable->read($dest, $out) === $second);
expect($dest->metadata($second) === $metadata);
$recovered = $root.DIRECTORY_SEPARATOR.'offline';
$process = proc_open([PHP_BINARY, dirname(__DIR__, 2).'/recover.php', $second, $recovered], [], $pipes);
expect(proc_close($process) === 0);
expect(json_decode(file_get_contents($recovered.'/metadata.json'), true) === $metadata);
expect(gzdecode(file_get_contents($recovered.'/database-0.sql.gz')) === $sql);
expect(gzdecode(file_get_contents($recovered.'/files.tar.gz')) === gzdecode(tarData('world/save')));
foreach (['metadata.json', 'files.tar.gz', 'database-0.sql.gz'] as $artifact) {
    unlink($recovered.'/'.$artifact);
}
rmdir($recovered);
expect(implode('', iterator_to_array($db->sql($dest->chunks($second, 'database-0')), false)) === $sql);
rewind($out);
reject(fn () => $portable->read($dest, $out));
foreach ([$store, $dest] as $local) {
    $d = $local->path($second);
    foreach (['database-0.enc', 'metadata.enc', 'files.enc', 'manifest.json'] as $file) {
        unlink($d.'/'.$file);
    }
    rmdir($d);
    unlink($d.'.use');
}
ftruncate($out, ftell($out) + 2);
rewind($out);
reject(fn () => $portable->read($dest, $out));
unlink($dest->path($second).'.use');
rmdir($dest->root);
putenv('SERVER_ARCHIVES_KEY='.base64_encode(random_bytes(32)));
reject(fn () => (new LocalArchiveStorage)->manifest($id));
$dir = $store->path($id);
expect(! str_contains(file_get_contents($dir.'/metadata.enc'), 'sensitive value'));
file_put_contents($dir.'/files.enc', 'x', FILE_APPEND);
clearstatcache();
reject(fn () => iterator_to_array($store->chunks($id, 'files')));
file_put_contents($dir.'/manifest.json', str_replace('complete', 'tampered', file_get_contents($dir.'/manifest.json')));
reject(fn () => $store->manifest($id));
foreach (['metadata.enc', 'files.enc', 'manifest.json'] as $file) {
    unlink($dir.'/'.$file);
}
rmdir($dir);
rmdir($root);
echo 'Storage and tar tests passed, peak '.memory_get_peak_usage(true)." bytes\n";
