import { execFileSync } from 'node:child_process';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { copyFileSync, mkdirSync } from 'node:fs';

const root = fileURLToPath(new URL('.', import.meta.url));
const run = (command, args, cwd = root) => execFileSync(command, args, {cwd, stdio:'inherit'});
const php = process.env.PHP_BINARY || 'php';
const extension = resolve(root,'server-archives');
const node = process.execPath;
for (const [cmd,...args] of [['typescript/bin/tsc'],['vite/bin/vite.js','build']]) {
    run(node, ['node_modules/'+cmd,...args],extension);
}
run(node,['.dev/examples/scripts/check.mjs','server-archives']);
run(php,['-d','memory_limit=32M','server-archives/tests/storage.php']);
run(node,['.dev/examples/scripts/stage.mjs','server-archives','out']);
mkdirSync(resolve(root,'release'),{recursive:true});
run(php,['package.php']);
const packagePath = resolve(root,'release/server-archives.pteroext');
copyFileSync(resolve(root,'release/server-archives.zip'), packagePath);
run(php,['server-archives/tests/panel.php',packagePath]);
