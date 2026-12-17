# Server Archives for Pterodactyl 2.0.0

**Development preview. Use disposable infrastructure only.** The extension has passed local source, package and fixture checks. Live Wings collection, actual provisioning, server startup, MySQL/MariaDB interoperability, deletion and TrueNAS operation are unverified. Keep a separate known-good backup. Archive & Delete is off by default.

- [Installation and operator guide](server-archives/README.md)
- [Source pins and design](ARCHITECTURE.md)
- [Acceptance gates and remaining work](IMPLEMENTATION_PLAN.md)
- [Format and independent recovery](FORMAT.md)
- [Change history](CHANGELOG.md)

## Rebuild the packages

Use Node 22.24, npm 10, PHP 8.4 with Panel extensions plus pdo_sqlite, OpenSSL and zlib, Composer 2 and Git. Start in a clean project checkout. The .dev directories are disposable build inputs. Never point the Panel tests at an installed Panel.

```sh
git clone --depth 1 -b v2.0.0 https://github.com/pterodactyl/panel.git .dev/panel
git clone https://github.com/pterodactyl/extensions.git .dev/examples
git -C .dev/examples checkout 2a1232df2f0a374e5f9efe492822d3e2b0999e12
git -C .dev/panel rev-parse HEAD
composer --working-dir=.dev/panel install --no-dev --no-plugins --no-scripts
(cd server-archives && npm ci --install-links)
node build.mjs
```

Panel HEAD must match ARCHITECTURE.md. Windows fixture tests used portable PHP 8.4.28 and Composer with --ignore-platform-req=ext-posix on the isolated checkout. Deploy on Linux. Set PHP_BINARY to the PHP executable path if needed. The build runs tsc, Vite, official checks and staging, storage tests, ZIP creation and the Panel harness. The build replaces out/server-archives and produces release/server-archives.pteroext and release/server-archives.zip.

For independent inspection clone https://github.com/pterodactyl/wings.git at tag v1.13.6. No Wings changes are required. See the [official extension repository](https://github.com/pterodactyl/extensions) and [SDK guide](https://github.com/pterodactyl/panel/blob/v2.0.0/packages/sdk/README.md).

## Test scope

Run php -d memory_limit=32M server-archives/tests/storage.php for streaming, encryption, checksums, portable archives with synthetic SQL, gzip corruption and unsafe tar cases. Run php server-archives/tests/panel.php with the absolute ZIP path to check the official package reader, provider, migrations, scoped route resolution, model mapping, catalog, retention and mocked restore. The harness boots Panel with SQLite, explicitly registers the provider, invokes the registered guard decorator and fakes HTTP and server creation. It does not start Docker, invoke the real deletion action, test authentication middleware end to end, execute SQL clients or prove a restore boots.
