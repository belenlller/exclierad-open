// Centavos de caja (resources/js/lib/money.js). Correr desde la raíz: node --test tests/js/money.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { toCents, fromCents, sumCents } from '../../resources/js/lib/money.js';

test('el total con IVA se redondea al centavo antes de comparar (BM-02)', () => {
  const total = 3198.28 * 1.16; // 3710.0048
  assert.equal(toCents(total), 371000);
  assert.equal(toCents('3710'), 371000);
  assert.equal(toCents('3710.00'), 371000);
  assert.equal(toCents(total) - sumCents([{ amount: 3710 }]), 0);
  assert.equal(toCents(total) - sumCents([{ amount: '3709.99' }]), 1);
});

test('sumas de varias formas sin error de float', () => {
  assert.equal(sumCents([{ amount: 0.1 }, { amount: 0.2 }]), 30);
  assert.equal(sumCents([{ amount: '1855.00' }, { amount: 1855 }]), 371000);
  assert.equal(sumCents([{ amount: null }, { amount: '' }, { amount: 'x' }]), 0);
  assert.equal(sumCents([{ method: 'efectivo', amount: 10 }, { method: 'tarjeta', amount: 5 }], (t) => t.method !== 'efectivo'), 500);
  assert.equal(fromCents(371000), 3710);
});
