<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pterodactyl\Models\User;
use ServerArchives\Archive;
use ServerArchives\Operation;
use ServerArchives\RebuildCatalog;
use Symfony\Component\HttpKernel\Exception\HttpException;

$remove = function (string $uuid, bool $admin = true, ?string $confirmation = null) use ($controller) {
    $request = Request::create('/api/admin/extensions/server-archives/archives/'.$uuid, 'DELETE', ['confirm' => $confirmation ?? $uuid]);
    $request->setUserResolver(fn () => (new User)->forceFill(['id' => 1, 'root_admin' => $admin]));

    return $controller->destroy($request, $uuid);
};
$deny = function (int $status, callable $action) {
    try {
        $action();
    } catch (HttpException $e) {
        if ($e->getStatusCode() === $status) {
            return;
        }
        throw $e;
    }
    throw new LogicException('Unexpected deletion');
};
$otherId = (string) Str::uuid();
$data = 'fixture';
$store->publish($otherId, ['source' => $source, 'server' => ['name' => 'other', 'owner_id' => 1], 'label' => ['name' => 'Other', 'description' => null]],
    function () use (&$data) {
        $chunk = $data;
        $data = '';

        return $chunk;
    }, 7, 'sha1:'.sha1('fixture'));
RebuildCatalog::index($store, $otherId);
$deny(409, fn () => $remove($otherId));
$deny(403, fn () => $remove($id, false));
$deny(422, fn () => $remove($id, true, $otherId));
foreach (['queued', 'running'] as $status) {
    $op->update(['status' => $status]);
    $deny(409, fn () => $remove($id));
}
$op->update(['status' => 'complete']);
$path = $store->path($id);
$read = fopen($path.'.use', 'c');
if (! flock($read, LOCK_SH)) {
    throw new LogicException('Reader lock failed');
}
$deny(409, fn () => $remove($id));
fclose($read);
touch($path.'.expired/unexpected');
$deny(409, fn () => $remove($id));
unlink($path.'.expired/unexpected');
if (! is_file($path.'.expired/files.enc')) {
    throw new LogicException('Premature file removal');
}
$remove($id);
if (file_exists($path.'.expired') || Archive::find($id) || Operation::whereArchive($id)->exists() ||
    DB::table('ext_server_archives_artifacts')->where('archive', $id)->exists() || $store->metadata($otherId)['source'] !== $source) {
    throw new LogicException('Quarantine deletion was incomplete or affected a sibling');
}
Archive::findOrFail($otherId)->update(['protected' => false]);
$remove($otherId);
if (file_exists($store->path($otherId)) || Archive::find($otherId)) {
    throw new LogicException('Completed archive remains');
}
unlink($store->path($otherId).'.use');
foreach (['failed', 'deleting'] as $status) {
    $failed = Archive::create(['uuid' => (string) Str::uuid(), 'source' => $source, 'owner' => 1, 'original' => 'old', 'name' => 'old', 'egg' => 'egg', 'status' => $status, 'protected' => false]);
    $dir = $store->path($failed->uuid);
    mkdir($dir.'.part', 0700);
    touch($dir.'.part/database-0.enc');
    $remove($failed->uuid);
    if (file_exists($dir.'.part') || $failed->fresh()) {
        throw new LogicException('Partial files remain');
    }
    unlink($dir.'.use');
}
echo "Permanent deletion, confirmation, authorization, busy locks, partial files and sibling isolation passed\n";
