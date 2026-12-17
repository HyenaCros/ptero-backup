<?php

namespace ServerArchives;

use Cron\CronExpression;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Server;

final class Controller
{
    public function history(Request $r, Server $server): array
    {
        abort_unless($r->user()->can('ext.server-archives.view', $server), 403);

        return $this->listing($r, $server);
    }

    public function index(Request $r): array
    {
        return $this->listing($r, null);
    }

    private function listing(Request $r, ?Server $server): array
    {
        $q = Archive::query();
        if ($server) {
            $q->whereSource($server->uuid)->whereOwner($server->owner_id);
        }
        if ($r->filled('search')) {
            $term = '%'.$r->string('search')->limit(150).'%';
            $q->where(fn ($b) => $b->where('original', 'like', $term)->orWhere('name', 'like', $term)->orWhere('source', 'like', $term));
        }
        if ($r->boolean('deleted')) {
            $q->whereNotIn('source', Server::select('uuid'));
        }
        $bytes = (clone $q)->sum('bytes');
        $page = $q->orderByDesc($r->input('sort') === 'bytes' ? 'bytes' : 'created_at')->orderBy('uuid')->paginate(20);
        $ids = $page->getCollection()->pluck('uuid');
        $active = Server::whereIn('uuid', $page->getCollection()->pluck('source'))->pluck('uuid');
        $ops = Operation::whereIn('archive', $ids)->latest()->get()->groupBy('archive');
        $artifacts = DB::table('ext_server_archives_artifacts')->whereIn('archive', $ids)->get()->groupBy('archive');

        return ['allowDelete' => ! $server && ArchiveConfig::values()['allow_delete'], 'count' => $page->total(), 'bytes' => (int) $bytes, 'pages' => $page->lastPage(),
            'items' => $page->getCollection()->map(function ($a) use ($active, $ops, $server, $artifacts) {
                $history = $ops->get($a->uuid, collect());
                if ($server) {
                    $history = $history->where('type', 'capture');
                }

                return $a->toArray() + ['deleted' => ! $active->contains($a->source), 'operation' => $history->first(),
                    'components' => $artifacts->get($a->uuid, collect())->pluck('type')->values()];
            })];
    }

    public function archiveDelete(Request $r): Operation
    {
        abort_unless(ArchiveConfig::values()['allow_delete'] && $r->user()->root_admin, 403);
        $data = $r->validate(['source' => 'required|uuid', 'confirm' => 'required|string']);
        abort_unless($data['confirm'] === 'DELETE '.$data['source'], 422);
        $s = Server::whereUuid($data['source'])->firstOrFail();
        abort_if($s->databases()->exists() || $s->mounts()->exists() || $s->schedules()->where('is_active', true)->exists(), 409);

        return app(ArchiveService::class)->request($s, $r->user()->id, [
            'name' => 'Archive & Delete '.now()->toDateTimeString(), 'delete' => true, 'stop' => true, 'protected' => true,
        ]);
    }

    public function create(Request $r): Operation
    {
        return $this->capture($r, Server::whereUuid($r->validate(['source' => 'required|uuid'])['source'])->firstOrFail());
    }

    public function capture(Request $r, Server $server): Operation
    {
        abort_unless($r->user()->can('ext.server-archives.create', $server), 403);
        $data = $r->validate(['name' => 'required|string|max:191', 'description' => 'nullable|string|max:2000',
            'databases' => 'boolean', 'stop' => 'boolean', 'restart' => 'boolean', 'protected' => 'boolean', 'days' => 'integer|min:0|max:3650',
            'ignore' => 'array|max:100', 'ignore.*' => 'string|max:255']);
        abort_if(! empty($data['databases']) && ! $r->user()->root_admin, 403);
        abort_if(! empty($data['stop']) && (! $r->user()->can('control.stop', $server) ||
            (! empty($data['restart']) && ! $r->user()->can('control.start', $server))), 403);

        return app(ArchiveService::class)->request($server, $r->user()->id, $data);
    }

    public function edit(Request $r, string $id): Archive
    {
        $data = $r->validate(['name' => 'sometimes|required|string|max:191', 'protected' => 'boolean']);

        return DB::transaction(function () use ($id, $data) {
            $a = Archive::lockForUpdate()->findOrFail($id);
            abort_unless(in_array($a->status, ['complete', 'failed'], true), 409);
            abort_if(Operation::whereArchive($id)->whereIn('status', ['queued', 'running'])->exists(), 409);
            $a->update($data);

            return $a;
        });
    }

    public function restore(Request $r, string $id): Operation
    {
        $input = $r->validate([
            'database_host_id' => 'sometimes|integer|exists:database_hosts,id', 'database_remote' => 'required_with:database_host_id|string|max:191',
            'schedules' => 'boolean', 'confirm' => 'required|string', 'target' => 'nullable|uuid', 'owner_id' => 'required_without:target|integer|exists:users,id',
            'egg_id' => 'required_without:target|integer|exists:eggs,id', 'node_id' => 'required_without:target|integer|exists:nodes,id',
            'allocation_id' => 'required_without:target|integer|exists:allocations,id', 'allocation_additional' => 'array',
            'allocation_additional.*' => 'integer|distinct', 'name' => 'sometimes|required|string|max:191', 'image' => 'string|max:191',
            'memory' => 'integer|min:0', 'cpu' => 'integer|min:0', 'disk' => 'integer|min:0', 'environment' => 'array',
            'environment.*' => 'nullable|string|max:8192',
        ]);
        $target = $input['target'] ?? null;
        abort_unless($input['confirm'] === ($target ?: $id), 422);
        if (! $target) {
            $ids = [$input['allocation_id'], ...($input['allocation_additional'] ?? [])];
            abort_unless(Allocation::whereIn('id', $ids)->whereNull('server_id')
                ->where('node_id', $input['node_id'])->count() === count($ids), 409, 'Select distinct free allocations on the destination node.');
        }

        return DB::transaction(function () use ($id, $input, $target, $r) {
            $a = Archive::lockForUpdate()->findOrFail($id);
            abort_unless($a->status === 'complete', 409);
            abort_if(Operation::whereArchive($id)->whereIn('status', ['queued', 'running'])->exists(), 409);
            if ($target) {
                $s = Server::whereUuid($target)->lockForUpdate()->firstOrFail();
                abort_if($s->schedules()->where('is_active', true)->exists() || Operation::whereTarget($target)->whereIn('status', ['queued', 'running'])->exists(), 409);
            }

            return app(ArchiveService::class)->queue($a, $r->user()->id, $target, 'restore', $input);
        });
    }

    public function retry(string $id): Operation
    {
        return DB::transaction(function () use ($id) {
            $archive = Archive::lockForUpdate()->findOrFail($id);
            abort_unless(in_array($archive->status, ['failed', 'pending', 'complete'], true), 409);
            $op = Operation::whereArchive($id)->whereType('capture')->lockForUpdate()->firstOrFail();
            abort_unless(empty($op->options['delete']) && $op->status === 'failed' && ($op->backup || $op->stage !== 'requesting native backup'), 409);
            $op->update(['status' => 'queued', 'error' => null]);
            RunOperation::dispatch($op->uuid)->afterCommit();

            return $op;
        });
    }

    public function policy(Request $r): array
    {
        $data = $r->validate(['source' => 'required|uuid|exists:servers,uuid', 'enabled' => 'required|boolean',
            'cron' => 'required|string|max:100', 'days' => 'required|integer|min:0|max:3650', 'keep' => 'required|integer|min:0|max:10000']);
        abort_unless(CronExpression::isValidExpression($data['cron']), 422);
        DB::table('ext_server_archives_policies')->updateOrInsert(['source' => $data['source']],
            $data + ['actor' => $r->user()->id, 'next_run' => (new CronExpression($data['cron']))->getNextRunDate()]);

        return ['saved' => true];
    }

    public function upload(Request $request): array
    {
        $request->validate(['archive' => 'required|file|max:131072']);
        $in = fopen($request->file('archive')->getRealPath(), 'rb');
        try {
            $storage = new LocalArchiveStorage;
            $id = app(PortableArchive::class)->read($storage, $in);
            RebuildCatalog::index($storage, $id);
            Log::info('Server Archives import', ['archive' => $id, 'actor' => $request->user()->id]);

            return ['archive' => $id];
        } catch (\Throwable) {
            abort(422, 'Import failed. Check key, disk, size, file structure and UUID conflicts.');
        } finally {
            fclose($in);
        }
    }

    public function destroy(Request $request, string $id): array
    {
        abort_unless($request->user()?->root_admin, 403);
        abort_unless($request->input('confirm') === $id, 422, 'Enter the full archive UUID to confirm deletion.');
        app(DeleteArchive::class)->delete($id, $request->user()->id);

        return ['deleted' => true];
    }

    public function retire(Request $request, string $id): array
    {
        abort_unless($request->input('confirm') === $id, 422);
        app(ArchivePolicyService::class)->retire($id);
        abort_unless(Archive::findOrFail($id)->status === 'expired', 409);
        Log::info('Server Archives quarantine', ['archive' => $id, 'actor' => $request->user()->id]);

        return ['expired' => true];
    }

    public function storage(Request $request): array
    {
        return ArchiveConfig::diagnostics($request->isMethod('post'));
    }
}
