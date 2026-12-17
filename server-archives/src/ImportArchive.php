<?php

namespace ServerArchives;

use Illuminate\Console\Command;

final class ImportArchive extends Command
{
    protected $signature = 'server-archives:import {file}';

    protected $description = 'Import a local SAR1 file signed with the configured archive key';

    public function handle(LocalArchiveStorage $storage, PortableArchive $portable): int
    {
        $path = realpath($this->argument('file'));
        if (! $path || ! is_file($path)) {
            return self::FAILURE;
        }
        $in = fopen($path, 'rb');
        try {
            $id = $portable->read($storage, $in);
            $this->info("Imported $id");
        } finally {
            fclose($in);
        }
        RebuildCatalog::index($storage, $id);

        return self::SUCCESS;
    }
}
