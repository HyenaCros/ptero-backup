<?php

namespace ServerArchives;

use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

final class CheckStorage extends Command
{
    protected $signature = 'server-archives:check-storage';

    protected $description = 'Check archive storage using the current container and PHP user';

    public function handle(): int
    {
        $report = ArchiveConfig::diagnostics(true);
        $this->output->writeln(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);

        return $report['errors'] ? self::FAILURE : self::SUCCESS;
    }
}
