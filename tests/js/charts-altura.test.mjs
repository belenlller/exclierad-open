// Gráficas con alto visible (H-003 / M-003). Correr desde la raíz: node --test tests/js/charts-altura.test.mjs
// vue-echarts inyecta `x-vue-echarts{height:100%}` fuera de capa; una clase de Tailwind (en @layer) como `h-72`
// pierde contra ese estilo y el lienzo queda en 0 px. Cada <VChart> debe fijar su alto con estilo directo.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';

const dir = join(import.meta.dirname, '../../resources/js/charts');
const vues = readdirSync(dir).filter((f) => f.endsWith('.vue'));

test('hay componentes de gráficas que revisar', () => {
  assert.ok(vues.length > 0);
});

for (const file of vues) {
  test(`${file}: <VChart> fija la altura por estilo y no por clase`, () => {
    const src = readFileSync(join(dir, file), 'utf8');
    const tags = src.match(/<VChart\b[^>]*>/g) || [];
    for (const tag of tags) {
      assert.match(tag, /style="[^"]*height:\s*\d/, `${file}: falta style="height: …"`);
      assert.doesNotMatch(tag, /class="[^"]*\bh-/, `${file}: la clase h-* pierde contra vue-echarts`);
    }
  });
}
