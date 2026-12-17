<?php

namespace ServerArchives;

use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Exceptions\DisplayException;
use Pterodactyl\Models\Server;

final class DeleteGuard implements DeletesServers
{
    private static ?Server $verified = null;

    public static function afterVerification(Server $server): void
    {
        $action = app(DeletesServers::class);
        if (! $action instanceof self) {
            throw new DisplayException('Server Archives guard is unavailable.');
        }
        self::$verified = $server;
        try {
            $action->delete($server);
        } finally {
            self::$verified = null;
        }
    }

    public function __construct(private DeletesServers $inner) {}

    public function withForce(bool $bool = true): self
    {
        $this->inner = $this->inner->withForce($bool);

        return $this;
    }

    public function delete(Server $server): void
    {
        if (self::$verified === $server) {
            self::$verified = null;
            $this->inner->delete($server);

            return;
        }
        if (ArchiveConfig::values()['require_archive'] && $server->status !== Server::STATUS_INSTALLING) {
            throw new DisplayException('Use Archive & Delete to remove this server.');
        }
        if (Operation::whereTarget($server->uuid)->whereIn('status', ['queued', 'running'])->exists()) {
            throw new DisplayException('A Server Archives operation is pending on this server.');
        }
        $this->inner->delete($server);
    }
}
