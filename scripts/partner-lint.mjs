// Сторож Partner XCAR (07.11.2026, владелец: «не палить, что у нас есть парсер документов и Мигторг»): в том, что получает
// браузер поставщика — стили, скрипты и куски сборки `partner`, — нет слов, выдающих внутреннее. Внутреннее CRM живёт в своих
// папках (`controllers/crm`, `staff`), в сборку поставщика они не входят. Сборка — свежая: `npm run build` перед проверкой.
//   node scripts/partner-lint.mjs [--no-build]
import { execSync } from 'node:child_process';
import { readFileSync } from 'node:fs';

const root = new URL('..', import.meta.url).pathname;
if (!process.argv.includes('--no-build')) execSync('npm run build --silent', { cwd: root, stdio: ['ignore', 'ignore', 'inherit'] });

const manifest = JSON.parse(readFileSync(`${root}public/build/manifest.json`, 'utf8'));
const FORBIDDEN = /migtorg|мигторг|распозна|парсер|парсинг/i;
// Сборка поставщика — отдельная (`scripts/build.mjs`): всё, что в манифесте под его именем, его браузер и может скачать.
const files = new Set(Object.entries(manifest)
    .filter(([key]) => key.startsWith('partner:') || /\/entries\/partner\.(js|css)$/.test(key))
    .flatMap(([, chunk]) => [chunk.file, ...(chunk.css ?? [])]));
if (files.size < 5) {
    console.error('Partner XCAR: сборки поставщика в манифесте нет — проверять нечего');
    process.exit(1);
}

const found = [];
for (const file of files) {
    const text = readFileSync(`${root}public/build/${file}`, 'utf8');
    const m = text.match(new RegExp(`.{0,40}(${FORBIDDEN.source}).{0,40}`, 'i'));
    if (m) found.push(`${file}: …${m[0]}…`);
}
if (found.length) {
    console.error('Partner XCAR: в сборке поставщика внутреннее —\n' + found.join('\n'));
    process.exit(1);
}
console.log(`Partner XCAR: сборка поставщика чистая (${files.size} файлов)`);
