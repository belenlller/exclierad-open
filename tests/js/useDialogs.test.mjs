// Diálogos propios (resources/js/composables/useDialogs.js), BX-14/BX-20. Correr: node --test tests/js/useDialogs.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { dialogState, confirmDialog, promptDialog, alertDialog } from '../../resources/js/composables/useDialogs.js';

test('confirmar: true al aceptar y false al cancelar', async () => {
  const yes = confirmDialog({ title: 'Cerrar corte', message: '¿Cerrar?' });
  assert.equal(dialogState.open, true);
  assert.equal(dialogState.kind, 'confirm');
  dialogState.resolve(true);
  assert.equal(await yes, true);
  assert.equal(dialogState.open, false);

  const no = confirmDialog('¿Seguro?');
  assert.equal(dialogState.message, '¿Seguro?');
  dialogState.resolve(undefined); // Escape, la X o «Cancelar»
  assert.equal(await no, false);
});

test('pedir un dato: devuelve el texto o null al cancelar', async () => {
  const p = promptDialog({ label: 'Motivo', value: 'inicial', required: true });
  assert.equal(dialogState.kind, 'prompt');
  assert.equal(dialogState.value, 'inicial');
  assert.equal(dialogState.required, true);
  dialogState.resolve('error de captura');
  assert.equal(await p, 'error de captura');

  const c = promptDialog({ label: 'Motivo' });
  dialogState.resolve(undefined);
  assert.equal(await c, null);
});

test('un diálogo nuevo cancela el que estaba abierto', async () => {
  const first = promptDialog({ label: 'Uno' });
  const second = confirmDialog({ message: 'Dos' });
  assert.equal(await first, null);
  dialogState.resolve(true);
  assert.equal(await second, true);
});

test('avisar: se resuelve al cerrar', async () => {
  const a = alertDialog('No se pudo generar el enlace.');
  assert.equal(dialogState.kind, 'alert');
  assert.equal(dialogState.title, 'Aviso');
  dialogState.resolve(undefined);
  assert.equal(await a, undefined);
});
