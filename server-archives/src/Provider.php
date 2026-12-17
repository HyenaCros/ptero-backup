<?php

namespace ServerArchives;

use Illuminate\Console\Scheduling\Schedule;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Extensions\ExtensionProvider;

final class Provider extends ExtensionProvider
{
    public function boot(): void
    {
        $this->loadExtensionMigrations();
        $this->registerSettings(ArchiveConfig::definition($this->settings()));
        $this->registerApiRoutes();
        $this->registerAuthenticatedWebRoutes($this->extensionPath('routes', 'download.php'));
        $this->registerPermissions('Server Archives', [
            'view' => 'View archive history',
            'create' => 'Create local archives using a native backup slot',
        ]);
        $this->registerCommands([RebuildCatalog::class, ImportArchive::class, CheckStorage::class, CheckCapture::class]);
        $this->registerSchedule(function (Schedule $schedule) {
            $schedule->call(fn () => app(ArchivePolicyService::class)->tick())
                ->name('server-archives:tick')->everyMinute()->withoutOverlapping(10);
        });
        $this->wrapAction(DeletesServers::class, fn (DeletesServers $inner) => new DeleteGuard($inner));
    }
}
