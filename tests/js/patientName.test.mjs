// Nombre «Apellidos, Nombre» (resources/js/lib/patientName.js). Correr: node --test tests/js/patientName.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { lastFirst } from '../../resources/js/lib/patientName.js';

test('sin apellido materno no deja espacio antes de la coma (BM-09)', () => {
  assert.equal(lastFirst({ first_name: 'PRUEBA', paternal_last_name: 'BETA', maternal_last_name: null }), 'BETA, PRUEBA');
  assert.equal(lastFirst({ first_name: 'PRUEBA', paternal_last_name: 'BETA', maternal_last_name: '' }), 'BETA, PRUEBA');
  assert.equal(lastFirst({ first_name: 'Ana', paternal_last_name: 'Ruiz', maternal_last_name: 'Peña' }), 'Ruiz Peña, Ana');
  assert.equal(lastFirst({ first_name: 'Ana', paternal_last_name: ' Ruiz ', maternal_last_name: '  ' }), 'Ruiz, Ana');
  assert.equal(lastFirst(null), '');
});

test('el sexo se muestra igual venga como letra o como palabra', async () => {
  const { genderLabel } = await import('../../resources/js/lib/patientName.js');
  assert.equal(genderLabel('M'), 'Masculino');
  assert.equal(genderLabel('Masculino'), 'Masculino');
  assert.equal(genderLabel('f'), 'Femenino');
  assert.equal(genderLabel('Femenino'), 'Femenino');
  assert.equal(genderLabel('O'), 'Otro');
  assert.equal(genderLabel(null), 'No especificado');
  assert.equal(genderLabel(' '), 'No especificado');
});
