<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ServerArchives\CaptureChecks;
use ServerArchives\CheckCapture;
use ServerArchives\NativeBackupService;
use ServerArchives\OperationBlocked;
use Symfony\Component\Console\Tester\CommandTester;

Schema::create('nodes', function ($t) {
    $t->id();
    $t->string('scheme');
    $t->string('fqdn');
    $t->integer('daemonListen');
    $t->text('daemon_token');
});
Schema::create('backups', function ($t) {
    $t->integer('server_id');
    $t->boolean('is_successful');
    $t->timestamp('completed_at')->nullable();
    $t->softDeletes();
});
DB::table('nodes')->insert(['id' => 2, 'scheme' => 'https', 'fqdn' => $node->fqdn, 'daemonListen' => 8080, 'daemon_token' => $node->daemon_token]);
$uuid = (string) Str::uuid();
$serverId = DB::table('servers')->insertGetId(['uuid' => $uuid, 'node_id' => 2, 'backup_limit' => 0, 'status' => null]);
config(['backups.default' => 'wings']);
$check = new CheckCapture;
$check->setLaravel($app);
$tester = new CommandTester($check);
$run = function (int $code, string $expected) use ($tester, $uuid) {
    if ($tester->execute(['uuid' => $uuid]) !== $code || ! str_contains($tester->getDisplay(), $expected)) {
        throw new LogicException('Capture check failed: '.$tester->getDisplay());
    }
};
$run(1, 'disabled');
DB::table('servers')->where('uuid', $uuid)->update(['backup_limit' => 1]);
DB::table('backups')->insert(['server_id' => $serverId, 'is_successful' => false, 'completed_at' => null]);
$run(1, '1/1');
DB::table('backups')->where('server_id', $serverId)->update(['completed_at' => now()]);
$run(0, '0/1');
DB::table('nodes')->where('id', 2)->update(['scheme' => 'http']);
$run(1, 'Allow HTTP Wings nodes');
$http = clone $node;
$http->scheme = 'http';
$link = $http->getConnectionAddress().'/download/backup?token=fixture';
$blocked = function (callable $action) {
    try {
        $action();
    } catch (OperationBlocked $e) {
        if (str_contains($e->getMessage(), 'token=')) {
            throw new LogicException('Token disclosure');
        }

        return;
    }
    throw new LogicException('Expected a blocked operation');
};
$blocked(fn () => CaptureChecks::space(67108864));
$blocked(fn () => NativeBackupService::validateDownload($http, $link));
$settings->update($validate(['allow_http' => true])->validate());
$run(0, 'HTTP reports offline');
NativeBackupService::validateDownload($http, $link);
$blocked(fn () => NativeBackupService::validateDownload($node, $link));
$blocked(fn () => NativeBackupService::validateDownload($http, str_replace('fixture.invalid', 'other.invalid', $link)));
$blocked(fn () => CaptureChecks::transport($http, true));
$settings->update(['allow_http' => false]);
DB::table('nodes')->where('id', 2)->update(['scheme' => 'https']);
DB::table('servers')->where('uuid', $uuid)->delete();
echo "Capture diagnostics, quota, HTTP opt-in and download origin checks passed\n";
