<?php

namespace ServerArchives;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class RebuildCatalog extends Command
{
    protected $signature = 'server-archives:rebuild';

    protected $description = 'Authenticate and reindex completed local archives';

    public static function index(LocalArchiveStorage $store, string $id): void
    {
        $lock = fopen($store->path($id).'.use', 'c');
        try {
            LocalArchiveStorage::check(flock($lock, LOCK_SH | LOCK_NB));
            self::indexLocked($store, $id);
        } finally {
            fclose($lock);
        }
    }

    private static function indexLocked(LocalArchiveStorage $store, string $id): void
    {
        $manifest = $store->manifest($id);
        $m = $store->metadata($id);
        foreach (array_keys($manifest['artifacts']) as $type) {
            foreach ($store->chunks($id, $type) as $chunk) {
            }
        }
        LocalArchiveStorage::check($manifest['source'] === $m['source']);
        DB::transaction(function () use ($manifest, $m, $id) {
            $a = Archive::firstOrCreate(['uuid' => $id], [
                'source' => $m['source'], 'original' => $m['server']['name'], 'owner' => $m['server']['owner_id'],
                'name' => $m['label']['name'], 'description' => $m['label']['description'],
                'egg' => $m['egg']['name'] ?? 'Unknown', 'protected' => true, 'status' => 'pending',
                'created_at' => date('Y-m-d H:i:s', strtotime($manifest['created'])),
            ]);
            LocalArchiveStorage::check($a->source === $m['source'] && $a->status !== 'deleting');
            $a->indexManifest($manifest);
        });
    }

    public function handle(LocalArchiveStorage $store): int
    {
        $failed = 0;
        foreach (new \DirectoryIterator($store->root) as $entry) {
            if (! $entry->isDir() || $entry->isLink() || $entry->isDot()) {
                continue;
            }
            $id = $entry->getFilename();
            if (! preg_match('/^[a-f0-9-]{36}$/D', $id)) {
                continue;
            }
            try {
                self::index($store, $id);
                $this->info("Verified $id");
            } catch (\Throwable) {
                $this->error("Could not index $id");
                $failed++;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
