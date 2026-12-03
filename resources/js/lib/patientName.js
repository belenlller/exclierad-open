// Nombre del paciente «Apellidos, Nombre» sin huecos (BM-09): sin apellido materno no queda
// «BETA , PRUEBA». Igual que la nota de venta (payment-receipt.blade.php).
export function lastFirst(p) {
  if (!p) return '';
  const last = [p.paternal_last_name, p.maternal_last_name].map((s) => String(s ?? '').trim()).filter(Boolean).join(' ');
  const first = String(p.first_name ?? '').trim();
  return [last, first].filter(Boolean).join(', ');
}

// Sexo legible. En la base conviven «M»/«F»/«O» (formularios) y «Masculino»/«Femenino» (pacientes sembrados);
// la lista los muestra igual (inventario del demo, 2026-11-23).
export function genderLabel(g) {
  const v = String(g ?? '').trim().toLowerCase();
  if (v === '') return 'No especificado';
  if (['m', 'h', 'masculino', 'hombre'].includes(v)) return 'Masculino';
  if (['f', 'femenino', 'mujer'].includes(v)) return 'Femenino';
  if (['o', 'otro'].includes(v)) return 'Otro';
  return String(g).trim();
}
