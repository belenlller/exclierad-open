// Permite importar archivos .vue en `node --test`, sin Vite ni dependencias nuevas.
//
// Compila el SFC con @vue/compiler-sfc igual que @vitejs/plugin-vue en el build de producción (plantilla en línea,
// isProd) y resuelve el alias '@/…' de vite.config.js hacia resources/js. Un .vue que viva fuera del repo (por
// ejemplo el Select.vue de otro sistema copiado para compararlo) resuelve sus dependencias desde este repo.
import { registerHooks, createRequire } from 'node:module';
import { readFileSync, existsSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';
import path from 'node:path';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');
const jsRoot = path.join(repoRoot, 'resources/js');
const repoParentURL = pathToFileURL(path.join(repoRoot, 'package.json')).href;
const { parse, compileScript } = createRequire(path.join(repoRoot, 'package.json'))('@vue/compiler-sfc');

function resolveAlias(specifier) {
  const base = path.join(jsRoot, specifier.slice(2));
  for (const candidate of [base, `${base}.js`, `${base}.vue`, path.join(base, 'index.js')]) {
    if (path.extname(candidate) && existsSync(candidate)) return pathToFileURL(candidate).href;
  }
  throw new Error(`vue-sfc: no se encontró ${specifier}`);
}

const isBare = (s) => !s.startsWith('.') && !s.startsWith('/') && !s.includes(':');

registerHooks({
  resolve(specifier, context, nextResolve) {
    if (specifier.startsWith('@/')) return { url: resolveAlias(specifier), shortCircuit: true };
    try {
      return nextResolve(specifier, context);
    } catch (error) {
      if (isBare(specifier)) return nextResolve(specifier, { ...context, parentURL: repoParentURL });
      throw error;
    }
  },
  load(url, context, nextLoad) {
    if (!url.startsWith('file:') || !url.endsWith('.vue')) return nextLoad(url, context);
    const filename = fileURLToPath(url);
    const { descriptor, errors } = parse(readFileSync(filename, 'utf8'), { filename });
    if (errors.length) throw errors[0];
    const { content } = compileScript(descriptor, { id: 'test-sfc', inlineTemplate: true, isProd: true });
    return { format: 'module', source: content, shortCircuit: true };
  },
});
