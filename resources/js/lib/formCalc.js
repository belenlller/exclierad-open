// Evaluador de los campos de cálculo del generador de formularios, para la vista previa en el
// navegador. Mismo lenguaje que App\Domain\Informes\FormCalculator (números, claves de campo,
// + - * / y paréntesis); el valor que se guarda lo recalcula el servidor.
export function evaluateCalc(expr, vars) {
  const tokens = String(expr || '').match(/\d+(?:\.\d+)?|[A-Za-z_][A-Za-z0-9_]*|[-+*/()]/g) || [];
  let pos = 0;
  const peek = () => tokens[pos];
  const factor = () => {
    const t = tokens[pos++];
    if (t === undefined) throw new Error('incompleta');
    if (t === '-') { const v = factor(); return v === null ? null : -v; }
    if (t === '(') { const v = expression(); if (tokens[pos++] !== ')') throw new Error('paréntesis'); return v; }
    if (/^\d/.test(t)) return parseFloat(t);
    const raw = vars[t];
    return raw === null || raw === undefined || raw === '' || Number.isNaN(Number(raw)) ? null : Number(raw);
  };
  const term = () => {
    let v = factor();
    while (peek() === '*' || peek() === '/') {
      const op = tokens[pos++]; const r = factor();
      v = v === null || r === null || (op === '/' && r === 0) ? null : (op === '*' ? v * r : v / r);
    }
    return v;
  };
  function expression() {
    let v = term();
    while (peek() === '+' || peek() === '-') {
      const op = tokens[pos++]; const r = term();
      v = v === null || r === null ? null : (op === '+' ? v + r : v - r);
    }
    return v;
  }
  try {
    const v = expression();
    if (pos < tokens.length || v === null || !Number.isFinite(v)) return null;
    return Math.round(v * 10000) / 10000;
  } catch {
    return null;
  }
}

/** Valores numéricos de un formulario con sus cálculos resueltos en orden. */
export function withCalcs(fields, data) {
  const out = { ...data };
  for (const f of fields || []) {
    if (f.type === 'calc') out[f.key] = evaluateCalc(f.expression, out);
  }
  return out;
}
