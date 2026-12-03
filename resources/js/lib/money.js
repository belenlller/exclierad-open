// Dinero en centavos enteros (BM-02). Las comparaciones de caja se hacen en centavos, nunca con floats:
// 3,198.28 × 1.16 = 3,710.0048, que en pantalla es $3,710.00; comparado en float contra 3,710.00 daba
// «Faltan $0.00» y no dejaba cobrar el importe exacto. Espejo de PaymentController (la autoridad es el servidor).

/** Pesos (número o texto) → centavos enteros, redondeando al centavo. Vacío o inválido = 0. */
export function toCents(value) {
  const n = typeof value === 'number' ? value : parseFloat(value);
  if (!Number.isFinite(n)) return 0;
  // toFixed(6) quita el ruido binario (0.1 + 0.2) antes de pasar a centavos.
  return Math.round(Number(n.toFixed(6)) * 100);
}

/** Centavos → pesos (número con 2 decimales exactos para mostrar o enviar). */
export function fromCents(cents) {
  return cents / 100;
}

/** Suma en centavos de los importes de las formas de pago (filtradas con `pick`, opcional). */
export function sumCents(tenders, pick = () => true) {
  return (tenders || []).filter(pick).reduce((s, t) => s + toCents(t.amount), 0);
}
