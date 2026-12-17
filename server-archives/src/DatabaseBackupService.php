<?php

namespace ServerArchives;

use Generator;
use Illuminate\Support\Facades\Crypt;
use Pterodactyl\Contracts\Databases\CreatesDatabases;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\Server;
use Pterodactyl\Support\DatabaseName;
use ServerArchives\LocalArchiveStorage as Storage;
use Symfony\Component\Process\Process;

final class DatabaseBackupService
{
    /** Only the individual, database-scoped account is used. */
    private function client(Database $database, bool $dump, ?Generator $input = null): Generator
    {
        $binary = $dump ? '/usr/bin/mariadb-dump' : '/usr/bin/mariadb';
        Storage::check(is_executable($binary) && is_writable('/dev/shm'));
        Storage::check((bool) preg_match('/^s[0-9]+_[a-zA-Z0-9_-]+$/D', $database->database));
        $values = ['user' => $database->username, 'password' => Crypt::decrypt($database->password),
            'host' => $database->host->host, 'port' => (string) $database->host->port];
        $config = "[client]\nprotocol=tcp\n";
        foreach ($values as $key => $value) {
            Storage::check(is_string($value) && ! preg_match('/[\x00-\x1f]/', $value));
            $config .= $key.'="'.addcslashes($value, '\\"')."\"\n";
        }
        $tmp = tempnam('/dev/shm', 'sar-');
        Storage::check($tmp && dirname($tmp) === '/dev/shm');
        try {
            Storage::check(chmod($tmp, 0600) && file_put_contents($tmp, $config) === strlen($config));
            $args = $dump
                ? ['--single-transaction', '--quick', '--hex-blob', '--skip-lock-tables', '--triggers', '--routines', '--events']
                : ['--binary-mode', '--batch', '--local-infile=0', '--skip-reconnect'];
            $p = new Process([$binary, '--defaults-file='.$tmp, '--ssl-verify-server-cert', ...$args, $database->database],
                null, ['MYSQL_PWD' => false, 'SERVER_ARCHIVES_KEY' => false, 'APP_KEY' => false, 'DB_PASSWORD' => false], $input, 1800);
            $p->start();
            foreach ($p->getIterator() as $type => $chunk) {
                $p->checkTimeout();
                if ($type === Process::OUT && $dump && $chunk !== '') {
                    yield $chunk;
                }
            }
            Storage::check($p->isSuccessful());
        } finally {
            if (isset($p) && $p->isRunning()) {
                $p->stop(1);
            }
            unlink($tmp);
        }
    }

    public function dumps(Server $server, array $definitions): array
    {
        $result = [];
        Storage::check(count($definitions) <= 100);
        foreach ($definitions as $i => $definition) {
            $db = $server->databases()->where('database', $definition['database'])->where('database_host_id', $definition['database_host_id'])->firstOrFail();
            $generator = $this->compress($this->client($db, true));
            $result["database-$i"] = static function () use ($generator) {
                if (! $generator->valid()) {
                    return '';
                }
                $chunk = $generator->current();
                $generator->next();

                return $chunk;
            };
        }

        return $result;
    }

    public function compress(Generator $input): Generator
    {
        $z = deflate_init(ZLIB_ENCODING_GZIP);
        $size = 0;
        foreach ($input as $chunk) {
            $size += strlen($chunk);
            $compressed = deflate_add($z, $chunk, ZLIB_NO_FLUSH);
            Storage::check($compressed !== false);
            if ($compressed !== '') {
                yield from str_split($compressed, 1048576);
            }
        }
        Storage::check($size > 0);
        $tail = deflate_add($z, '', ZLIB_FINISH);
        Storage::check(is_string($tail) && $tail !== '');
        yield from str_split($tail, 1048576);
    }

    public function sql(Generator $chunks): Generator
    {
        $z = inflate_init(ZLIB_ENCODING_GZIP);
        $size = $bytes = 0;
        $max = ArchiveConfig::values()['max_expanded'];
        foreach ($chunks as $chunk) {
            foreach (str_split($chunk, 8192) as $piece) {
                Storage::check(inflate_get_status($z) !== ZLIB_STREAM_END);
                $bytes += strlen($piece);
                $out = @inflate_add($z, $piece);
                Storage::check(is_string($out) && ($size += strlen($out)) <= $max);
                if ($out !== '') {
                    yield $out;
                }
            }
        }
        Storage::check($size > 0 && inflate_get_status($z) === ZLIB_STREAM_END && inflate_get_read_len($z) === $bytes);
    }

    public function restore(Operation $op, Storage $store, Server $server, array $metadata): void
    {
        $options = $op->options;
        foreach ($metadata['databaseDefinitions'] as $i => $definition) {
            $name = DatabaseName::generateUnique('restored_'.$i, $server->id);
            $database = app(CreatesDatabases::class)->create($server, [
                'database' => $name, 'database_host_id' => $options['database_host_id'],
                'remote' => $options['database_remote'], 'max_connections' => $definition['max_connections'],
            ]);
            $options['created_databases'][] = $database->id;
            $op->stage('importing database '.($i + 1), ['options' => $options]);
            $sql = $this->sql($store->chunks($op->archive, "database-$i"));
            foreach ($this->client($database, false, $sql) as $chunk) {
            }
            Storage::check(! $sql->valid());
        }
    }
}
