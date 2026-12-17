<?php

namespace ServerArchives;

use Pterodactyl\Contracts\Eggs\ExportsEggs;
use Pterodactyl\Models\Server;

final class ServerMetadataService
{
    public function capture(Server $s): array
    {
        return [
            'source' => $s->uuid,
            'server' => $s->only(['name', 'description', 'owner_id', 'egg_id', 'node_id', 'image', 'startup',
                'memory', 'swap', 'cpu', 'disk', 'threads', 'io', 'oom_disabled', 'database_limit',
                'allocation_limit', 'backup_limit', 'allocation_id', 'skip_scripts', 'status']),
            'owner' => $s->user->uuid,
            'node' => $s->node->name,
            'egg' => json_decode(app(ExportsEggs::class)->export($s->egg), true, 512, JSON_THROW_ON_ERROR),
            'tags' => $s->tagSlugs(),
            'environment' => $s->resolvedVariables()->mapWithKeys(fn ($v) => [$v->env_variable => $v->server_value ?? $v->default_value])->all(),
            'allocations' => $s->allocations->map->only(['id', 'ip', 'port', 'ip_alias'])->all(),
            'mounts' => $s->mounts->map->only(['id', 'name', 'target', 'read_only'])->all(),
            'databaseDefinitions' => $s->databases->map->only(['database', 'database_host_id', 'remote', 'max_connections'])->all(),
            'subusers' => $s->subusers->map(fn ($u) => ['uuid' => $u->user->uuid, 'permissions' => $u->permissions])->all(),
            'schedules' => $s->schedules->map(fn ($schedule) => [
                'settings' => $schedule->only(['name', 'cron_minute', 'cron_hour', 'cron_day_of_month', 'cron_month', 'cron_day_of_week', 'is_active', 'only_when_online']),
                'tasks' => $schedule->tasks->map->only(['action', 'payload', 'sequence_id', 'time_offset', 'continue_on_failure'])->all(),
            ])->all(),
        ];
    }
}
