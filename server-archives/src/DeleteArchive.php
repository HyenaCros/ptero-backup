<?php

namespace ServerArchives;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class DeleteArchive
{
    public function __construct(private readonly LocalArchiveStorage $storage) {}

    public function delete(string $id, int $actor): void
    {
        $path = $this->storage->path($id);
        abort_if(is_link($path.'.use'), 409, 'Unsafe archive lock.');
        $lock = fopen($path.'.use', 'c');
        try {
            abort_unless(flock($lock, LOCK_EX | LOCK_NB), 409, 'Archive is in use. Try again later.');
            $context = ['archive' => $id, 'actor' => $actor];
            // Commit the non-restorable state before unlinking anything. A failed
            // removal stays visible and can be resumed with a fresh confirmation.
            [$dir, $files] = DB::transaction(function () use ($id, $path) {
                $archive = Archive::lockForUpdate()->findOrFail($id);
                abort_if($archive->protected, 409, 'Unprotect the archive before deleting it.');
                abort_if(Operation::whereArchive($id)->whereIn('status', ['queued', 'running'])->exists(),
                    409, 'Wait for the active archive operation to finish.');
                $plan = $this->plan($archive, $path);
                $archive->update(['status' => 'deleting']);

                return $plan;
            });
            Log::info('Server Archives permanent deletion started', $context);
            if ($dir !== null) {
                foreach ($files as $file) {
                    abort_unless(@unlink($dir.'/'.$file), 500, 'Could not remove an archive file. Check permissions and retry deletion.');
                }
                abort_unless(@rmdir($dir), 500, 'Could not remove the archive directory. Check its contents and retry deletion.');
            }
            DB::transaction(function () use ($id) {
                $archive = Archive::lockForUpdate()->findOrFail($id);
                abort_unless($archive->status === 'deleting', 409);
                DB::table('ext_server_archives_artifacts')->where('archive', $id)->delete();
                Operation::whereArchive($id)->delete();
                $archive->delete();
            });
            Log::info('Server Archives permanently deleted', $context);
        } finally {
            fclose($lock);
        }
    }

    private function plan(Archive $archive, string $base): array
    {
        $status = $archive->status;
        abort_unless(in_array($status, ['complete', 'expired', 'failed', 'deleting'], true), 409, 'This archive cannot be deleted yet.');
        $locations = [];
        foreach (['complete' => '', 'expired' => '.expired', 'failed' => '.part'] as $kind => $suffix) {
            $dir = $base.$suffix;
            abort_if(is_link($dir), 409, 'Refusing a linked archive directory.');
            if (file_exists($dir)) {
                $locations[$kind] = $dir;
            }
        }
        if (! $locations && in_array($status, ['failed', 'deleting'], true)) {
            return [null, []];
        }
        $kind = array_key_first($locations);
        abort_unless(count($locations) === 1 && ($status === 'deleting' || $status === $kind),
            409, 'Archive location does not match the catalog. Check the mount and rebuild the catalog.');
        $dir = $locations[$kind];
        abort_unless(is_dir($dir), 409, 'Invalid archive directory.');
        $files = [];
        foreach (new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS) as $entry) {
            $name = $entry->getFilename();
            abort_unless(! $entry->isLink() && $entry->isFile() &&
                preg_match('/^(manifest\.json|(?:metadata|files|database-[0-9]{1,2})\.enc)$/D', $name),
                409, 'Unexpected file or link in the archive directory. Inspect it before deleting.');
            $files[] = $name;
        }
        if ($kind !== 'failed' && ($status !== 'deleting' || $files)) {
            try {
                $manifest = $this->storage->manifest($archive->uuid, $kind === 'expired');
            } catch (\Throwable) {
                abort(409, 'Cannot authenticate the archive manifest. Check the directory and encryption key.');
            }
            abort_unless($manifest['source'] === $archive->source, 409, 'Archive source mismatch.');
            $allowed = ['manifest.json', ...array_map(fn ($name) => $name.'.enc', array_keys($manifest['artifacts']))];
            abort_if(array_diff($files, $allowed) !== [], 409, 'Directory contains unexpected artifacts.');
        }
        // Preserve the authenticated manifest until all payloads are gone.
        sort($files);
        if (in_array('manifest.json', $files, true)) {
            $files = [...array_diff($files, ['manifest.json']), 'manifest.json'];
        }

        return [$dir, $files];
    }
}
