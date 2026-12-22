/*
 * Собирает архив для загрузки на хостинг: dist/lotos2010.zip.
 * Внутри две папки: public_html (это site) и private.
 * Берётся последний коммит, поэтому пароли и незаконченные правки в архив не попадут.
 *
 * Запуск из корня проекта: node tools/archive.mjs
 */
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const out = path.join('dist', 'lotos2010.zip');
const git = (args, input = '') => execFileSync('git', args, { cwd: root, input, encoding: 'utf8' }).trim();

const tree = git(['mktree'], [
  `040000 tree ${git(['rev-parse', 'HEAD:private'])}\tprivate`,
  `040000 tree ${git(['rev-parse', 'HEAD:site'])}\tpublic_html`,
].join('\n') + '\n');

fs.mkdirSync(path.join(root, 'dist'), { recursive: true });
git(['-c', 'core.autocrlf=false', 'archive', '--format=zip', '-o', out, tree]);

const size = (fs.statSync(path.join(root, out)).size / 1024 / 1024).toFixed(1);
console.log(`${out}: ${size} МБ, коммит ${git(['log', '-1', '--format=%h %s'])}`);
if (git(['status', '--porcelain', 'site', 'private'])) {
  console.log('Внимание: в site или private есть правки без коммита, в архив они не вошли.');
}
