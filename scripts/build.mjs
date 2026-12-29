// Сборка по приложениям (`npm run build`): у каждого свои стили, скрипты и куски, общего графа нет — правка CRM не меняет ни
// одного файла сайта, а грузить приложению три файла, а не два десятка. Манифесты складываются в один; ключи кусков — с именем
// приложения (`crm:_vendor-….js`), потому что одинаковый кусок у каждого свой.
//   node scripts/build.mjs [папка]
import { build } from 'vite';
import { mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { APPS } from '../vite.config.js';

const out = process.argv[2] ?? 'public/build';
rmSync(out, { recursive: true, force: true });
mkdirSync(out, { recursive: true });

const all = {};
for (const app of APPS) {
    process.env.XCAR_APP = app;
    await build({ logLevel: 'warn', build: { outDir: out, emptyOutDir: false } });
    const manifest = JSON.parse(readFileSync(`${out}/manifest.json`, 'utf8'));
    const key = (k) => (manifest[k].isEntry ? k : `${app}:${k}`);
    for (const [k, chunk] of Object.entries(manifest)) {
        all[key(k)] = { ...chunk, ...(chunk.imports && { imports: chunk.imports.map(key) }), ...(chunk.dynamicImports && { dynamicImports: chunk.dynamicImports.map(key) }) };
    }
}
writeFileSync(`${out}/manifest.json`, JSON.stringify(all, null, 1));
console.log(`сборка: ${APPS.join(', ')} — ${new Set(Object.values(all).map((c) => c.file)).size} файлов`);
