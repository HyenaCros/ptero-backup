<?php

// Runs inside a disposable Panel checkout. No real DB or Wings credentials.
use GuzzleHttp\Psr7\PumpStream;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Exceptions\DisplayException;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\EggVariable;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\Objects\DeploymentObject;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Daemon\DaemonConnection;
use Pterodactyl\Services\Extensions\ExtensionActionDecorators;
use Pterodactyl\Services\Extensions\ExtensionManifestValidator;
use Pterodactyl\Services\Extensions\ExtensionPackageLocator;
use Pterodactyl\Services\Extensions\ExtensionSettings;
use Pterodactyl\Services\Extensions\ExtensionSettingsRegistry;
use ServerArchives\Archive;
use ServerArchives\ArchiveConfig;
use ServerArchives\ArchivePolicyService;
use ServerArchives\CheckStorage;
use ServerArchives\Controller;
use ServerArchives\DeleteGuard;
use ServerArchives\LocalArchiveStorage;
use ServerArchives\Operation;
use ServerArchives\Provider;
use ServerArchives\RebuildCatalog;
use ServerArchives\RestoreService;
use ServerArchives\ServerMetadataService;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\Exception\HttpException;

$panel = realpath(__DIR__.'/../../.dev/panel');
putenv('APP_ENV=testing');
putenv('APP_KEY=base64:'.base64_encode(random_bytes(32)));
putenv('CACHE_STORE=array');
putenv('SESSION_DRIVER=array');
putenv('APP_ENVIRONMENT_ONLY=true');
putenv('PTERODACTYL_EXTENSIONS_ENABLED=false');
putenv('DB_CONNECTION=fixture');
chdir($panel);
$loader = require $panel.'/vendor/autoload.php';

$app = require $panel.'/bootstrap/app.php';
$app->afterBootstrapping(LoadConfiguration::class, function () {
    config(['database.default' => 'fixture', 'database.connections.fixture' => ['driver' => 'sqlite', 'database' => ':memory:']]);
});
$app->make(Kernel::class)->bootstrap();
config(['database.default' => 'fixture', 'database.connections.fixture' => ['driver' => 'sqlite', 'database' => ':memory:']]);
if (isset($argv[1])) {
    app(ExtensionPackageLocator::class)->using($argv[1], function ($dir) {
        app(ExtensionManifestValidator::class)->fromDirectory($dir);
        if (! is_file($dir.'/dist/client.js') || ! is_file($dir.'/src/Provider.php')) {
            throw new LogicException('Invalid package');
        }
        echo "Panel ZIP check passed\n";
    });
}
$manifest = app(ExtensionManifestValidator::class)->fromDirectory(dirname(__DIR__));
$loader->addPsr4('ServerArchives\\', dirname(__DIR__).'/src');
(new Provider($app, $manifest))->boot();
foreach (glob(dirname(__DIR__).'/database/migrations/*.php') as $path) {
    (require $path)->up();
}
foreach (['/api/admin/extensions/server-archives/archives', '/api/client/servers/test/extensions/server-archives/archives'] as $path) {
    $route = app('router')->getRoutes()->match(Request::create($path));
    if (! str_contains($route->getActionName(), 'ServerArchives')) {
        throw new LogicException($path);
    }
}
$node = new Node;
$node->forceFill(['fqdn' => 'fixture.invalid', 'scheme' => 'https', 'daemonListen' => 8080,
    'daemon_token' => Crypt::encrypt('test-only')]);
$received = '';
Http::preventStrayRequests();
Http::fake(['http*://fixture.invalid:8080/*' => function ($request) use (&$received) {
    if ($request->method() === 'GET') {
        return Http::response(str_contains($request->url(), 'list-directory') ? [] : ['state' => 'offline']);
    }
    if (str_contains($request->url(), 'files/write')) {
        $received = $request->body();
    }

    return Http::response('', 204);
}]);
$chunks = ['abc', 'def', false];
$body = new PumpStream(function ($n) use (&$chunks) {
    return array_shift($chunks);
}, ['size' => 6]);
DaemonConnection::forNode($node)->request('POST', '/api/servers/test/files/write',
    ['query' => ['file' => '/test'], 'body' => $body, 'allow_redirects' => false]);
if ($received !== 'abcdef') {
    throw new LogicException('Mock upload failed');
}
$id = (string) Str::uuid();
$source = (string) Str::uuid();
$fixtureServer = (new Server)->forceFill(['uuid' => $source, 'name' => 'fixture', 'image' => 'test', 'startup' => 'run']);
$egg = (new Egg)->forceFill(['name' => 'fixture egg', 'script_container' => 'alpine', 'script_entry' => 'sh']);
$variable = (new EggVariable)->forceFill(['id' => 1, 'env_variable' => 'WORLD', 'default_value' => 'default']);
$egg->setRelation('variables', new Collection([$variable]))
    ->setRelation('scriptFrom', null)->setRelation('configFrom', null)->setRelation('tags', new Collection);
$fixtureServer->setRelation('node', $node)->setRelation('egg', $egg)->setRelation('user', (new User)->forceFill(['uuid' => (string) Str::uuid()]));
foreach (['allocations', 'mounts', 'databases', 'schedules', 'subusers'] as $name) {
    $fixtureServer->setRelation($name, new Collection);
}
$fixtureServer->setRelation('serverVariables', collect([['variable_id' => 1, 'variable_value' => 'custom']]));
$snapshot = app(ServerMetadataService::class)->capture($fixtureServer);
if ($snapshot['environment']['WORLD'] !== 'custom' || $snapshot['egg']['name'] !== 'fixture egg' ||
    str_contains(json_encode($snapshot), 'daemon_token')) {
    throw new LogicException('Metadata mapping failed');
}
echo "Panel metadata mapping and egg export passed\n";
Schema::create('servers', function ($t) {
    $t->id();
    $t->uuid('uuid')->unique();
    $t->integer('node_id')->nullable();
    $t->integer('backup_limit')->nullable();
    $t->string('status')->nullable();
});
DB::table('servers')->insert(['uuid' => $source]);
$a = Archive::create(['uuid' => $id, 'source' => $source, 'owner' => 1, 'original' => 'old', 'name' => 'old', 'egg' => 'egg', 'status' => 'complete', 'protected' => true]);
DB::table('servers')->delete();
$fixtureServer->owner_id = 1;
$request = Request::create('/archives');
$request->setUserResolver(fn () => (new User)->forceFill(['id' => 2]));
$controller = app(Controller::class);
try {
    $controller->history($request, $fixtureServer);
    throw new LogicException('Unauthorized history');
} catch (HttpException $e) {
    if ($e->getStatusCode() !== 403) {
        throw $e;
    }
}
$request->setUserResolver(fn () => (new User)->forceFill(['id' => 1]));
if ($controller->history($request, $fixtureServer)['count'] !== 1) {
    throw new LogicException('Owner history');
}
$other = clone $fixtureServer;
$other->uuid = (string) Str::uuid();
if ($controller->history($request, $other)['count'] !== 0) {
    throw new LogicException('History leak');
}
echo "Server authorization and cross-server filtering passed\n";
if (! $a->fresh()) {
    throw new LogicException('Cascade');
}
$root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'archive-panel-'.bin2hex(random_bytes(8));
mkdir($root, 0700);
Schema::create('extension_settings', function ($t) {
    $t->id();
    foreach (['extension', 'scope', 'key'] as $column) {
        $t->string($column);
    }
    foreach (ExtensionSettings::SCOPES as $scope => $model) {
        $t->integer($scope.'_id')->nullable();
    }
    $t->boolean('is_secret');
    $t->text('value');
    $t->timestamps();
    $t->unique(['extension', 'scope', 'key']);
});
$key = base64_encode(random_bytes(32));
putenv('SERVER_ARCHIVES_ROOT='.realpath($root));
putenv('SERVER_ARCHIVES_KEY='.$key);
$legacy = new LocalArchiveStorage;
$settings = app(ExtensionSettingsRegistry::class)->get('server-archives');
$validate = fn ($data) => Validator::make($settings->withoutBlankSecrets($data), $settings->validationRules());
$testFile = realpath($root).DIRECTORY_SEPARATOR.'fixture';
touch($testFile);
foreach ([
    '../unsafe' => 'absolute local path',
    $testFile => 'not an accessible directory',
    $testFile.'-missing' => 'cannot resolve',
    realpath($root).DIRECTORY_SEPARATOR => 'canonical path',
] as $path => $expected) {
    $message = $validate(['root' => $path])->errors()->first('root');
    if (! str_contains($message, $expected)) {
        throw new LogicException('Unexpected path diagnostic '.$message);
    }
}
unlink($testFile);
if (PHP_OS_FAMILY !== 'Windows') {
    chmod($root, 0755);
    $badMode = LocalArchiveStorage::inspectDirectory(realpath($root), true);
    chmod($root, 0700);
    if ($badMode['mode'] !== '0755' || ! $badMode['errors'] || $badMode['probe'] !== null) {
        throw new LogicException('Unsafe mode');
    }
}
putenv('SERVER_ARCHIVES_KEY');
$missingKey = $controller->storage(Request::create('/storage', 'GET'));
if ($missingKey['probe'] !== null || $missingKey['key_valid'] || ! $missingKey['writable'] || ! $missingKey['errors']) {
    throw new LogicException('Missing key diagnostics');
}
putenv('SERVER_ARCHIVES_KEY='.$key);
foreach ([['key' => 'bad'], ['key' => base64_encode(random_bytes(32))], ['root' => '../unsafe'], ['max_import' => 0], ['max_expanded' => -1], ['allow_delete' => 'yes']] as $invalid) {
    if (! $validate($invalid)->fails()) {
        throw new LogicException('Unsafe configuration accepted');
    }
}
$values = ['root' => realpath($root), 'key' => $key, 'max_import' => 123456, 'max_expanded' => 654321, 'allow_delete' => true, 'require_archive' => false];
$settings->update($validate($values)->validate());
putenv('SERVER_ARCHIVES_ROOT');
putenv('SERVER_ARCHIVES_KEY');
$row = DB::table('extension_settings')->where('key', 'key')->first();
if (! $row->is_secret || str_contains($row->value, $key) || str_contains(json_encode($settings->schema()), $key)
    || $settings->frontendConfig() !== [] || $settings->publicSettings()['key'] !== '********') {
    throw new LogicException('Key disclosure');
}
foreach ($values as $name => $value) {
    if (ArchiveConfig::values()[$name] !== $value) {
        throw new LogicException('Settings mismatch');
    }
}
$settings->update($validate(['allow_delete' => false, 'key' => ''])->validate());
$settings->update(['key' => '********']);
if (ArchiveConfig::values()['allow_delete'] || ArchiveConfig::values()['key'] !== $key) {
    throw new LogicException('Stale configuration');
}
echo "Native settings, encrypted key, legacy fallback and validation passed\n";
$report = $controller->storage(Request::create('/storage', 'POST'));
if ($report['errors'] || ! $report['probe'] || ! $report['key_valid'] || $report['resolved'] !== realpath($root)
    || str_contains(json_encode($report), $key) || count(scandir($root)) !== 2) {
    throw new LogicException('Directory test failed');
}
$command = new CheckStorage;
$command->setLaravel($app);
$tester = new CommandTester($command);
if ($tester->execute([]) !== 0 || ! json_decode($tester->getDisplay(), true)['probe'] || str_contains($tester->getDisplay(), $key)
    || count(scandir($root)) !== 2) {
    throw new LogicException('Worker directory test failed');
}
echo "Directory validation, administrator and CLI probes, cleanup and key privacy passed\n";
require __DIR__.'/capture.php';
$store = new LocalArchiveStorage;
require __DIR__.'/tar.php';
$fixture = tarData('world/save');
$n = 0;
$legacy->publish($id, ['source' => $source, 'environment' => ['TEST' => 'archived'], 'server' => ['name' => 'old', 'owner_id' => 1, 'disk' => 10], 'label' => ['name' => 'old', 'description' => null]],
    function () use (&$n, $fixture) {
        return $n++ ? '' : $fixture;
    }, strlen($fixture), 'sha1:'.sha1($fixture));
$a->delete();
RebuildCatalog::index($store, $id);
$a = Archive::findOrFail($id);
if (! $a->protected || $a->bytes < 3) {
    throw new LogicException('Rebuild');
}
$service = app(ArchivePolicyService::class);
$service->retire($id);
if (! is_dir($store->path($id))) {
    throw new LogicException('Protection');
}
$a->update(['protected' => false]);
$op = Operation::create(['uuid' => (string) Str::uuid(), 'archive' => $id, 'actor' => 1, 'type' => 'restore', 'status' => 'running', 'stage' => 'test', 'options' => ['test' => 'private']]);
if (str_contains($op->toJson(), 'private') || $op->fresh()->options['test'] !== 'private') {
    throw new LogicException('Options');
}
$service->retire($id);
if (! is_dir($store->path($id))) {
    throw new LogicException('Active restore');
}
Schema::create('allocations', function ($t) {
    $t->integer('id');
    $t->integer('node_id');
    $t->integer('server_id')->nullable();
});
Schema::create('schedules', function ($t) {
    $t->integer('server_id');
    $t->boolean('is_active');
});
DB::table('allocations')->insert(['id' => 9, 'node_id' => 2]);
$app->instance(CreatesServers::class, new class($node) implements CreatesServers
{
    public function __construct(private Node $node) {}

    public function create(array $input, ?DeploymentObject $deployment = null): Server
    {
        if (! $input['skip_scripts'] || $input['start_on_completion'] || $input['environment']['TEST'] !== 'archived') {
            throw new LogicException('Unsafe provisioning');
        }

        return (new Server)->forceFill(['id' => 7, 'uuid' => (string) Str::uuid(), 'status' => null, 'disk' => 10])->setRelation('node', $this->node);
    }
});
$op->update(['options' => ['node_id' => 2, 'allocation_id' => 9, 'owner_id' => 8, 'egg_id' => 5]]);
app(RestoreService::class)->run($op, $store);
if ($received !== 'abc' || ! $op->target || $op->target === $source) {
    throw new LogicException('Mocked restore failed');
}
echo "Mock provisioning and Wings restore after source deletion passed\n";
$op->update(['target' => $source]);
$server = new Server;
$server->uuid = $source;
// This isolated checkout disables extension discovery. Exercise the registered decorator directly.
$contract = DeletesServers::class;
$decorators = app(ExtensionActionDecorators::class)->snapshot();
$guard = $decorators[$contract][0]['decorator'](app($contract));
if (! $guard instanceof DeleteGuard) {
    throw new LogicException('Guard missing');
}
try {
    $guard->withForce()->delete($server);
    throw new LogicException('Delete guard failed');
} catch (DisplayException $e) {
    if (! str_contains($e->getMessage(), 'pending')) {
        throw $e;
    }
}
$op->update(['status' => 'complete']);
$service->retire($id);
if (! is_dir($store->path($id).'.expired')) {
    throw new LogicException('Expiry');
}
require __DIR__.'/delete.php';
unlink($store->path($id).'.use');
rmdir($root);
echo "Panel manifest, provider, routes, migrations, source deletion, operation options and retention passed\n";
