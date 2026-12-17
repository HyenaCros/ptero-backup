<?php

namespace ServerArchives;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use ServerArchives\LocalArchiveStorage as Storage;

final class PortableArchive
{
    private const FILES = ['manifest.json', 'metadata.enc', 'files.enc'];

    public function download(Request $request, string $id)
    {
        abort_unless($request->user()->root_admin, 403);
        abort_unless(Archive::findOrFail($id)->status === 'complete', 409);
        $store = new Storage;
        Log::info('Server Archives export', ['actor' => $request->user()->id, 'archive' => $id]);

        return response()->streamDownload(function () use ($id, $store) {
            $stream = fopen('php://output', 'wb');
            $this->write($store, $id, $stream);
        }, $id.'.sar', ['Cache-Control' => 'private, no-store', 'X-Accel-Buffering' => 'no']);
    }

    public function write(Storage $store, string $id, $out): void
    {
        $path = $store->path($id);
        $lock = fopen($path.'.use', 'c');
        try {
            Storage::check(flock($lock, LOCK_SH));
            $manifest = $store->manifest($id);
            Storage::check(fwrite($out, 'SAR1'.$id) === 40);
            foreach (['manifest.json', ...array_column($manifest['artifacts'], 'path')] as $file) {
                Storage::check((bool) preg_match('/^(manifest\\.json|(metadata|files|database-[0-9]{1,2})\\.enc)$/D', $file));
                $src = "$path/$file";
                Storage::check(is_file($src) && ! is_link($src));
                $n = filesize($src);
                $in = fopen($src, 'rb');
                Storage::check(fwrite($out, pack('J', $n)) === 8 && stream_copy_to_stream($in, $out) === $n);
                fclose($in);
            }
        } finally {
            fclose($lock);
        }
    }

    public function read(Storage $store, $in): string
    {
        Storage::check(fread($in, 4) === 'SAR1');
        $id = fread($in, 36);
        $path = $store->path($id);
        $lock = fopen($path.'.use', 'c');
        Storage::check(flock($lock, LOCK_EX | LOCK_NB) && ! file_exists($path) && ! file_exists($path.'.expired') && ! file_exists($path.'.part'));
        $tmp = $store->root.'/.import-'.bin2hex(random_bytes(16));
        Storage::check(mkdir($tmp, 0700));
        try {
            $staging = new Storage(realpath($tmp));
            $dir = $staging->path($id);
            Storage::check(mkdir($dir, 0700));
            $files = self::FILES;
            $remaining = ArchiveConfig::values()['max_import'];
            for ($i = 0; $i < count($files); $i++) {
                $file = $files[$i];
                $raw = fread($in, 8);
                Storage::check(strlen($raw) === 8);
                $n = unpack('J', $raw)[1];
                $max = [65535, 17000000][$i] ?? $remaining;
                $remaining -= $n;
                Storage::check($n > 0 && $n <= $max && disk_free_space($tmp) > $n + 67108864);
                $out = fopen("$dir/$file", 'xb');
                try {
                    Storage::check(stream_copy_to_stream($in, $out, $n) === $n && fflush($out) && fsync($out));
                } finally {
                    fclose($out);
                }
                if (! $i) {
                    $manifest = $staging->manifest($id);
                    for ($j = 0; $j < count($manifest['artifacts']) - 2; $j++) {
                        $files[] = "database-$j.enc";
                    }
                }
            }
            Storage::check(fread($in, 1) === '');
            $meta = $staging->metadata($id);
            Storage::check($meta['source'] === $manifest['source'] && is_array($meta['server']) && is_array($meta['environment']));
            $store->path($meta['source']);
            Storage::check(($meta['databaseDumps'] ?? 0) === count($files) - 3);
            for ($j = 0; $j < count($files) - 3; $j++) {
                foreach ((new DatabaseBackupService)->sql($staging->chunks($id, "database-$j")) as $chunk) {
                }
            }
            (new TarReader)->walk($staging->chunks($id, 'files'), ArchiveConfig::values()['max_expanded']);
            Storage::check(! file_exists($path) && rename($dir, $path));

            return $id;
        } finally {
            if (isset($dir) && is_dir($dir)) {
                foreach ($files ?? self::FILES as $file) {
                    if (is_file("$dir/$file")) {
                        unlink("$dir/$file");
                    }
                }
                rmdir($dir);
            }
            rmdir($tmp);
            fclose($lock);
        }
    }
}
