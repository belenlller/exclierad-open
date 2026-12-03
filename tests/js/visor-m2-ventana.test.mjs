// Apertura del visor en el monitor elegido (resources/js/lib/viewerWindow.js), segunda matriz renglón 19.
// Correr desde la raíz: node --test tests/js/visor-m2-ventana.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { screenFor, openViewer } from '../../resources/js/lib/viewerWindow.js';

const mg = { label: 'Monitor 5MP', left: 1920, top: 0, width: 2048, height: 2560 };
const any = { label: 'Principal', left: 0, top: 0, width: 1920, height: 1080 };

test('la pantalla de la modalidad gana a la general y la general a ninguna', () => {
  const prefs = { preferences: { MG: { screen: mg }, '*': { screen: any } } };
  assert.deepEqual(screenFor(prefs, 'MG'), mg);
  assert.deepEqual(screenFor(prefs, 'CT'), any);
  assert.deepEqual(screenFor({ preferences: { US: { screen: mg } } }, null), mg);
  assert.equal(screenFor({ preferences: {} }, 'MG'), null);
  assert.equal(screenFor(null, 'MG'), null);
});

test('sin preferencias cargadas abre en pestaña nueva', () => {
  const calls = [];
  globalThis.window = { open: (...a) => calls.push(a) };
  openViewer('/imagenes/estudios/1/ver');
  assert.deepEqual(calls[0], ['/imagenes/estudios/1/ver', '_blank']);
  delete globalThis.window;
});
