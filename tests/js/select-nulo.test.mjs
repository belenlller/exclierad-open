// Selector compartido (resources/js/Components/ui/select/Select.vue), meta M-002 / hallazgo H-002: con el valor nulo
// el selector mostraba la opción en blanco en vez de «Todos».
// Correr desde la raíz: node --test tests/js/select-nulo.test.mjs
// Para probar otra copia del componente (la de dec7017 o la de otro sistema de la familia):
//   SELECT_VUE=/ruta/al/Select.vue node --test tests/js/select-nulo.test.mjs
//
// Monta el componente real, compilado como en producción, sobre un DOM mínimo que sigue el estándar HTML en
// <select>/<option> (tests/js/support/mini-dom.mjs). Cada caso sale de un uso real de las páginas.
import test from 'node:test';
import assert from 'node:assert/strict';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { document, chooseOption, findTag } from './support/mini-dom.mjs';
import './support/vue-sfc.mjs';

process.env.NODE_ENV = 'production'; // el mismo build de Vue que corre en el navegador
const { createApp, reactive, nextTick } = await import('vue');
const here = path.dirname(fileURLToPath(import.meta.url));
const selectPath = process.env.SELECT_VUE
  ? path.resolve(process.env.SELECT_VUE)
  : path.join(here, '../../resources/js/Components/ui/select/Select.vue');
const { default: Select } = await import(pathToFileURL(selectPath).href);

async function mount(template, data) {
  const root = document.createElement('div');
  document.body.appendChild(root);
  const state = reactive({ ...data, emitted: [] });
  const app = createApp({ components: { Select }, setup: () => state, template });
  app.mount(root);
  await nextTick();
  const select = findTag(root, 'select');
  const shown = () => select.selectedOptions[0]?.text ?? '(en blanco)';
  const choose = async (text) => {
    const index = select.options.findIndex((o) => o.text === text);
    assert.notEqual(index, -1, `no existe la opción «${text}»`);
    chooseOption(select, index);
    await nextTick();
  };
  return { state, select, shown, choose, unmount: () => app.unmount() };
}

const conRegistro = '@update:model-value="(v) => emitted.push(v)"';
const medicos = [{ id: 2, name: 'Dra. Beta' }, { id: 3, name: 'Dr. Gama' }];

// Interpretations.vue:106, «Médico que interpreta».
const filtroMedico = `
  <Select v-model="sel" ${conRegistro}>
    <option :value="null">Todos</option>
    <option value="sin-asignar">Sin asignar</option>
    <option v-for="r in medicos" :key="r.id" :value="r.id">{{ r.name }}</option>
  </Select>`;

test('con modelValue nulo se ve la opción que representa al nulo, no un selector en blanco', async () => {
  const s = await mount(filtroMedico, { sel: null, medicos });
  assert.equal(s.shown(), 'Todos');
  assert.equal(s.select.selectedIndex, 0);
  assert.deepEqual(s.state.emitted, [], 'mostrar la opción no debe emitir nada');
  s.unmount();
});

test('elegir «Todos» emite null, no el texto de la opción, y la opción queda a la vista', async () => {
  const s = await mount(filtroMedico, { sel: 2, medicos });
  assert.equal(s.shown(), 'Dra. Beta');
  await s.choose('Todos');
  assert.equal(s.state.emitted.at(-1), null);
  assert.equal(s.state.sel, null);
  assert.equal(s.shown(), 'Todos');
  s.unmount();
});

test('volver a nulo desde el código (limpiar filtros) vuelve a mostrar «Todos»', async () => {
  const s = await mount(filtroMedico, { sel: 3, medicos });
  assert.equal(s.shown(), 'Dr. Gama');
  s.state.sel = null;
  await nextTick();
  assert.equal(s.shown(), 'Todos');
  s.unmount();
});

test('los ids numéricos se emiten como número y los textos como texto (BT-045)', async () => {
  const s = await mount(filtroMedico, { sel: null, medicos });
  await s.choose('Dr. Gama');
  assert.equal(s.state.emitted.at(-1), 3);
  assert.equal(s.shown(), 'Dr. Gama');
  await s.choose('Sin asignar');
  assert.equal(s.state.emitted.at(-1), 'sin-asignar');
  assert.equal(s.shown(), 'Sin asignar');
  s.state.sel = 2;
  await nextTick();
  assert.equal(s.shown(), 'Dra. Beta');
  s.unmount();
});

test('la cadena vacía y el nulo no se confunden cuando la lista trae las dos opciones', async () => {
  const s = await mount(`
    <Select v-model="sel" ${conRegistro}>
      <option :value="null">Sin dato</option>
      <option value="">Vacío</option>
      <option value="a">A</option>
    </Select>`, { sel: null });
  assert.equal(s.shown(), 'Sin dato');
  s.state.sel = '';
  await nextTick();
  assert.equal(s.shown(), 'Vacío');
  await s.choose('Sin dato');
  assert.equal(s.state.emitted.at(-1), null);
  await s.choose('Vacío');
  assert.equal(s.state.emitted.at(-1), '');
  assert.equal(s.shown(), 'Vacío');
  s.unmount();
});

test('opción value="" con modelo nulo sigue como hoy: se ve y emite cadena vacía (Hemodialisis, Hl7Admin)', async () => {
  const s = await mount(`
    <Select v-model="sel" ${conRegistro}>
      <option value="">Selecciona…</option>
      <option v-for="r in medicos" :key="r.id" :value="r.id">{{ r.name }}</option>
    </Select>`, { sel: null, medicos });
  assert.equal(s.shown(), 'Selecciona…');
  await s.choose('Dra. Beta');
  assert.equal(s.state.emitted.at(-1), 2);
  await s.choose('Selecciona…');
  assert.equal(s.state.emitted.at(-1), '');
  assert.equal(s.shown(), 'Selecciona…');
  s.unmount();
});

test('v-model.number con cero no se toma por nulo (escala de Aldrete, Interpretations.vue:1198)', async () => {
  const s = await mount(`
    <Select v-model.number="sel" ${conRegistro}>
      <option :value="null">—</option>
      <option :value="0">0</option>
      <option :value="1">1</option>
      <option :value="2">2</option>
    </Select>`, { sel: null });
  assert.equal(s.shown(), '—');
  await s.choose('0');
  assert.equal(s.state.sel, 0);
  assert.equal(s.shown(), '0');
  await s.choose('—');
  assert.equal(s.state.sel, null);
  assert.equal(s.shown(), '—');
  s.state.sel = 2;
  await nextTick();
  assert.equal(s.shown(), '2');
  s.unmount();
});

test('los booleanos conservan su tipo', async () => {
  const s = await mount(`
    <Select v-model="sel" ${conRegistro}>
      <option :value="true">Sí</option>
      <option :value="false">No</option>
    </Select>`, { sel: false });
  assert.equal(s.shown(), 'No');
  await s.choose('Sí');
  assert.equal(s.state.emitted.at(-1), true);
  assert.equal(s.shown(), 'Sí');
  s.unmount();
});

test('la opción nula que aparece con v-if se muestra al volver a nulo (convenio en Agenda.vue:1063)', async () => {
  const s = await mount(`
    <Select v-model="sel" ${conRegistro}>
      <option v-if="sel === null" :value="null">Particular (sin convenio)</option>
      <option v-for="p in convenios" :key="p.id" :value="p.id">{{ p.name }}</option>
    </Select>`, { sel: 5, convenios: [{ id: 5, name: 'Convenio Uno' }, { id: 6, name: 'Convenio Dos' }] });
  assert.equal(s.shown(), 'Convenio Uno');
  s.state.sel = null;
  await nextTick();
  assert.equal(s.shown(), 'Particular (sin convenio)');
  s.unmount();
});

test('con la opción nula a la vista, las opciones que llegan después no la mueven', async () => {
  const s = await mount(`
    <Select v-model="sel" ${conRegistro}>
      <option :value="null">Todas</option>
      <option v-for="b in unidades" :key="b.id" :value="b.id">{{ b.name }}</option>
    </Select>`, { sel: null, unidades: [] });
  assert.equal(s.shown(), 'Todas');
  s.state.unidades = [{ id: 1, name: 'Unidad Norte' }, { id: 2, name: 'Unidad Sur' }];
  await nextTick();
  assert.equal(s.shown(), 'Todas');
  assert.deepEqual(s.state.emitted, []);
  s.unmount();
});

test('sin opción que represente al nulo, el componente no inventa una elección (AgendaBatchDialog.vue:193)', async () => {
  const s = await mount(`
    <Select :model-value="sel" ${conRegistro}>
      <option value="auto">Automática (primera libre)</option>
      <option v-for="r in salas" :key="r.id" :value="r.id">{{ r.name }}</option>
    </Select>`, { sel: null, salas: [{ id: 7, name: 'Sala 1' }] });
  assert.equal(s.select.selectedIndex, -1, 'igual que el enlace nativo de Vue');
  s.state.sel = 99; // un valor que no está en la lista tampoco cambia
  await nextTick();
  assert.equal(s.select.selectedIndex, -1);
  s.state.sel = 7;
  await nextTick();
  assert.equal(s.shown(), 'Sala 1');
  assert.deepEqual(s.state.emitted, []);
  s.unmount();
});

test(':model-value con textos fijos sigue igual (firmas por estudio, Plantillas.vue:173)', async () => {
  const s = await mount(`
    <Select :model-value="String(niveles || 1)" ${conRegistro}>
      <option value="1">1 firma</option>
      <option value="2">2 firmas</option>
      <option value="3">3 firmas</option>
    </Select>`, { niveles: 2 });
  assert.equal(s.shown(), '2 firmas');
  await s.choose('3 firmas');
  assert.equal(s.state.emitted.at(-1), '3');
  s.unmount();
});
