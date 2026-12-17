<?php

declare(strict_types=1);

namespace ServerArchives;

use RuntimeException;

final class LocalArchiveStorage
{
    private string $key;

    public readonly string $root;

    public function __construct(?string $directory = null)
    {
        $config = ArchiveConfig::values();
        $root = $directory ?? $config['root'];
        $key = base64_decode((string) $config['key'], true);
        $report = self::inspectDirectory($root);
        if ($report['errors']) {
            throw new RuntimeException(implode(' ', $report['errors']));
        }
        self::check(strlen((string) $key) === 32);
        $this->root = $root;
        $this->key = $key;
    }

    /** Only return filesystem facts suitable for the administrator. */
    public static function inspectDirectory(string $path, bool $probe = false): array
    {
        $unix = PHP_OS_FAMILY !== 'Windows';
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : null;
        $gid = function_exists('posix_getegid') ? posix_getegid() : null;
        $report = [
            'root' => $path, 'resolved' => null, 'mode' => null,
            'owner_uid' => null, 'owner_gid' => null, 'process_uid' => $uid, 'process_gid' => $gid,
            'readable' => null, 'writable' => null, 'traversable' => null, 'free' => null,
            'probe' => null, 'errors' => [],
        ];
        $errors = &$report['errors'];
        if (preg_match('/[\x00-\x1f\x7f]/', $path) || ! ($unix ? str_starts_with($path, '/') : preg_match('~^[A-Za-z]:[\\\\/]~', $path))) {
            $errors[] = 'Enter an absolute local path inside the container, such as /archives.';

            return $report;
        }
        clearstatcache(true, $path);
        $resolved = @realpath($path);
        if ($resolved === false) {
            $errors[] = "PHP cannot resolve $path. Check that the directory is mounted in this container and that PHP can traverse each parent directory.";

            return $report;
        }
        $report['resolved'] = $resolved;
        if (dirname($resolved) === $resolved) {
            $errors[] = 'Choose a dedicated directory below the filesystem root.';

            return $report;
        }
        if ($path !== $resolved) {
            $errors[] = "Use the canonical path $resolved without symlinks or a trailing slash.";
        }
        if (! @is_dir($path)) {
            $errors[] = "$path is not an accessible directory. Check the mount type.";

            return $report;
        }
        $stat = @stat($path);
        if ($unix && $stat) {
            $report['mode'] = sprintf('%04o', $stat['mode'] & 07777);
            $report['owner_uid'] = $stat['uid'];
            $report['owner_gid'] = $stat['gid'];
            if ($stat['mode'] & 0077) {
                $errors[] = "Directory mode {$report['mode']} grants group or other access. Use mode 0700 on the dedicated archive directory.";
            }
        } elseif ($unix) {
            $errors[] = 'PHP cannot determine directory ownership or permissions.';
        }
        $report['readable'] = @is_readable($path);
        $report['writable'] = @is_writable($path);
        $report['traversable'] = $unix ? @is_executable($path) : null;
        $free = @disk_free_space($path);
        $report['free'] = $free === false ? null : $free;
        $missing = [];
        foreach (['readable' => 'read', 'writable' => 'write', 'traversable' => 'traverse'] as $field => $access) {
            if ($report[$field] === false) {
                $missing[] = $access;
            }
        }
        if ($missing) {
            $errors[] = 'PHP lacks '.implode(', ', $missing).' access. Check ownership, dataset ACLs and read-only mounts.';
        }
        if ($errors && $report['mode'] !== null) {
            $errors[] = sprintf('Directory UID/GID %d/%d. PHP UID/GID %s/%s.', $stat['uid'], $stat['gid'], $uid ?? 'unknown', $gid ?? 'unknown');
        }
        if ($probe && ! $errors) {
            $file = $path.'/.archive-check-'.bin2hex(random_bytes(16));
            $handle = @fopen($file, 'xb');
            $report['probe'] = false;
            if (! $handle) {
                $errors[] = 'Could not create a temporary file. Check the mount, ACLs and dataset quota.';
            } else {
                try {
                    if (@fwrite($handle, 'test') !== 4 || ! @fflush($handle) || ! @fsync($handle)) {
                        $errors[] = 'Temporary file creation succeeded but writing or syncing failed. Check available space and quota.';
                    }
                } finally {
                    fclose($handle);
                    if (! @unlink($file)) {
                        $errors[] = 'Could not remove the temporary file '.$file.'. Check delete permissions.';
                    }
                }
                $report['probe'] = ! $errors;
            }
        }

        return $report;
    }

    public static function check(bool $ok): void
    {
        if (! $ok) {
            throw new RuntimeException('Archive validation failed');
        }
    }

    public function path(string $id): string
    {
        self::check((bool) preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D', $id));
        $path = $this->root.'/'.$id;
        self::check(! is_link($path) && ! is_link($path.'.part'));

        return $path;
    }

    private function mac(array $data): string
    {
        return hash_hmac('sha256', json_encode($data, JSON_THROW_ON_ERROR), hash_hkdf('sha256', $this->key, 32, 'manifest'));
    }

    public function publish(string $id, array $metadata, callable $read, int $bytes, string $checksum, array $dumps = []): void
    {
        $path = $this->path($id);
        $dir = $path.'.part';
        self::check(! file_exists($path) && $bytes > 0 && disk_free_space($this->root) > $bytes * 1.01 + 67108864);
        self::check(is_dir($dir) || mkdir($dir, 0700));
        $json = json_encode($metadata, JSON_THROW_ON_ERROR);
        self::check(strlen($json) <= 16777216);
        $artifacts = [];
        self::check(count($dumps) <= 100);
        foreach (['metadata', 'files', ...array_keys($dumps)] as $name) {
            self::check((bool) preg_match('/^(metadata|files|database-[0-9]{1,2})$/D', $name));
            $reader = $dumps[$name] ?? $read;
            $file = "$dir/$name.enc";
            self::check(! is_link($file));
            $out = fopen($file, 'wb');
            self::check($out !== false && chmod($file, 0600));
            $hash = hash_init('sha1');
            $digest = hash_init('sha256');
            $size = $i = 0;
            $salt = random_bytes(32);
            $key = hash_hkdf('sha256', $this->key, 32, "$id/$name", $salt);
            try {
                do {
                    $chunk = $name === 'metadata' ? substr($json, $size, 1048576) : $reader();
                    self::check(is_string($chunk) && strlen($chunk) <= 1048576);
                    $size += strlen($chunk);
                    self::check($name !== 'files' || $size <= $bytes);
                    hash_update($hash, $chunk);
                    $cipher = openssl_encrypt($chunk, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, pack('N3', 0, 0, $i++), $tag);
                    self::check($cipher !== false);
                    $frame = pack('N', strlen($chunk)).$tag.$cipher;
                    hash_update($digest, $frame);
                    self::check(fwrite($out, $frame) === strlen($frame));
                } while ($chunk !== '');
                self::check(fflush($out) && fsync($out));
            } finally {
                fclose($out);
            }
            if ($name === 'files') {
                self::check($size === $bytes && hash_equals($checksum, 'sha1:'.hash_final($hash)));
            }
            clearstatcache();
            $artifacts[$name] = ['path' => "$name.enc", 'size' => filesize($file), 'salt' => bin2hex($salt), 'sha256' => hash_final($digest)];
            self::check(hash_file('sha256', $file) === $artifacts[$name]['sha256']);
        }
        $manifest = ['format' => 1, 'uuid' => $id, 'created' => gmdate('c'), 'extension' => '0.1.4', 'panel' => '2.0.0',
            'source' => $metadata['source'], 'components' => array_keys($metadata), 'encryption' => 'AES-256-GCM',
            'artifacts' => $artifacts, 'status' => 'complete'];
        $manifest['mac'] = $this->mac($manifest);
        $raw = json_encode($manifest, JSON_THROW_ON_ERROR);
        self::check(! is_link("$dir/manifest.json"));
        $out = fopen("$dir/manifest.json", 'wb');
        self::check($out && fwrite($out, $raw) === strlen($raw) && fflush($out) && fsync($out));
        fclose($out);
        self::check(rename($dir, $path));
    }

    public function manifest(string $id, bool $expired = false): array
    {
        $dir = $this->path($id).($expired ? '.expired' : '');
        self::check(! is_link($dir));
        $file = $dir.'/manifest.json';
        self::check(! is_link($file) && is_file($file) && filesize($file) < 65536);
        $data = json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
        $mac = $data['mac'];
        unset($data['mac']);
        self::check(hash_equals($this->mac($data), $mac) && $data['uuid'] === $id && $data['format'] === 1 && $data['status'] === 'complete');
        $names = ['metadata', 'files'];
        for ($i = 0; $i < count($data['artifacts']) - 2; $i++) {
            $names[] = "database-$i";
        }
        self::check(count($names) <= 102 && array_keys($data['artifacts']) === $names);

        return $data;
    }

    public function chunks(string $id, string $name): \Generator
    {
        self::check((bool) preg_match('/^(metadata|files|database-[0-9]{1,2})$/D', $name));
        $item = $this->manifest($id)['artifacts'][$name];
        $file = $this->path($id)."/$name.enc";
        self::check(! is_link($file) && is_file($file) && filesize($file) === $item['size'] && hash_file('sha256', $file) === $item['sha256']);
        $key = hash_hkdf('sha256', $this->key, 32, "$id/$name", hex2bin($item['salt']));
        $in = fopen($file, 'rb');
        try {
            for ($i = 0; ; $i++) {
                $header = fread($in, 20);
                self::check(strlen($header) === 20);
                $len = unpack('N', $header)[1];
                self::check($len <= 1048576);
                $plain = openssl_decrypt($len ? fread($in, $len) : '', 'aes-256-gcm', $key, OPENSSL_RAW_DATA, pack('N3', 0, 0, $i), substr($header, 4));
                self::check(is_string($plain) && strlen($plain) === $len);
                if (! $len) {
                    self::check(fread($in, 1) === '');
                    break;
                }
                yield $plain;
            }
        } finally {
            fclose($in);
        }
    }

    public function metadata(string $id): array
    {
        return json_decode(implode('', iterator_to_array($this->chunks($id, 'metadata'))), true, 512, JSON_THROW_ON_ERROR);
    }
}
