<?php

namespace ServerArchives;

use Cron\CronExpression;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Server;

final class ArchivePolicyService
{
    public function tick(): void
    {
        Operation::whereStatus('running')->where('updated_at', '<', now()->subMinutes(125))
            ->update(['status' => 'failed', 'error' => 'Worker interrupted. Inspect resources before retry.']);
        foreach (Operation::whereStatus('queued')->where('updated_at', '<', now()->subMinutes(2))->limit(100)->get() as $op) {
            $op->touch();
            RunOperation::dispatch($op->uuid);
        }
        $table = 'ext_server_archives_policies';
        foreach (DB::table($table)->where('enabled', true)->get() as $policy) {
            if ($policy->next_run <= now()->toDateTimeString()) {
                DB::transaction(function () use ($table, $policy) {
                    $changed = DB::table($table)->where('source', $policy->source)->where('next_run', $policy->next_run)
                        ->where('enabled', true)->update(['last_run' => now(), 'next_run' => (new CronExpression($policy->cron))->getNextRunDate()]);
                    $s = Server::whereUuid($policy->source)->lockForUpdate()->first();
                    if ($changed && $s && ! Operation::whereTarget($s->uuid)->whereIn('status', ['queued', 'running'])->exists()) {
                        app(ArchiveService::class)->request($s, $policy->actor, [
                            'scheduled' => true, 'name' => 'Scheduled '.now()->toDateTimeString(), 'protected' => false, 'days' => $policy->days,
                        ]);
                    }
                });
            }
            if ($policy->keep > 0) {
                $scheduled = Archive::whereSource($policy->source)->whereStatus('complete')->where('protected', false)
                    ->where('scheduled', true)->latest()->skip($policy->keep)->take(50)->get();
                foreach ($scheduled as $a) {
                    $this->retire($a->uuid);
                }
            }
        }
        foreach (Archive::whereStatus('complete')->where('protected', false)->where('expires_at', '<=', now())->limit(50)->get() as $a) {
            $this->retire($a->uuid);
        }
    }

    /** Keep expired data in quarantine until an operator purges it. */
    public function retire(string $id): void
    {
        $store = new LocalArchiveStorage;
        $path = $store->path($id);
        $lock = fopen($path.'.use', 'c');
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                return;
            }
            DB::transaction(function () use ($id, $path, $store) {
                $a = Archive::lockForUpdate()->findOrFail($id);
                if ($a->protected || $a->status !== 'complete' ||
                    Operation::whereArchive($id)->whereIn('status', ['queued', 'running'])->exists()) {
                    return;
                }
                $store->manifest($id);
                LocalArchiveStorage::check(! file_exists($path.'.expired') && rename($path, $path.'.expired'));
                $a->update(['status' => 'expired']);
            });
        } finally {
            fclose($lock);
        }
    }
}
