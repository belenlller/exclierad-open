// Columnas de la lista de trabajo por usuario (cédula 118, 135 y 137): cuáles se ven y en qué orden. Las
// preferencias viven en el servidor (ListPreferenceController); el servidor sigue decidiendo qué datos manda
// (sin dinero para quien no cobra, por ejemplo), así que una columna de dinero no aparece aunque se elija.
import { computed, ref } from 'vue';
import { requestJson } from '@/lib/http';

/** Registro de columnas. `money`: solo para quien ve dinero. `default`: visible si el usuario no eligió. */
export const WORKLIST_COLUMNS = [
  { key: 'id', label: 'ID', sort: true, default: true },
  { key: 'fecha', label: 'Fecha', sort: true, default: true },
  { key: 'paciente', label: 'Paciente / Información', sort: true, default: true },
  { key: 'prueba', label: 'Estado de la prueba', sort: true, default: true },
  { key: 'etapa', label: 'Etapa', sort: true, default: false },
  { key: 'imagenes', label: 'Imágenes', sort: true, default: true, align: 'center' },
  { key: 'unidad', label: 'Unidad', sort: true, default: true },
  { key: 'sala', label: 'Sala', sort: true, default: false },
  { key: 'tecnico', label: 'Técnico', sort: true, default: false },
  { key: 'radiologo', label: 'Radiólogo', sort: true, default: false },
  { key: 'convenio', label: 'Convenio', sort: true, default: true },
  { key: 'procedimiento', label: 'Procedimiento Solicitado', sort: true, default: true },
  { key: 'total', label: 'Total s/IVA', sort: true, default: true, money: true, align: 'right' },
  { key: 'estado', label: 'Estado', sort: true, default: true, align: 'center' },
  { key: 'pago', label: 'Pago', sort: true, default: true, money: true, align: 'center' },
];

/**
 * Bandeja del radiólogo (lista `interpretaciones`, cédula 114): datos que muestra cada tarjeta, en el orden
 * que elija el radiólogo. El nombre del paciente y el estado van siempre.
 */
export const INTERPRETATION_FIELDS = [
  { key: 'servicios', label: 'Servicios', default: true },
  { key: 'avance', label: 'Reportes aprobados (estudios con varios servicios)', default: true },
  { key: 'folio', label: 'Folio', default: true },
  { key: 'fecha', label: 'Fecha', default: true },
  { key: 'prioridad', label: 'Prioridad urgente', default: true },
  { key: 'unidad', label: 'Unidad', default: false },
  { key: 'referente', label: 'Médico que envía', default: false },
];

/** Fechas de un rango relativo guardado («hoy», «mañana», «semana», «mes»). */
export function rangeDates(range) {
  const iso = (d) => new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
  const today = new Date();
  const add = (days) => { const d = new Date(today); d.setDate(d.getDate() + days); return d; };
  switch (range) {
    case 'manana': return { start_date: iso(add(1)), end_date: iso(add(1)) };
    case 'semana': return { start_date: iso(today), end_date: iso(add(6)) };
    case 'mes': return { start_date: iso(today), end_date: iso(add(29)) };
    default: return { start_date: iso(today), end_date: iso(today) };
  }
}

export function useWorklistColumns(props, { list = 'worklist', columns = WORKLIST_COLUMNS } = {}) {
  const listPrefsState = ref({ columns: props.listPrefs?.columns ?? null, saved_filters: props.listPrefs?.saved_filters ?? [] });
  const savedFilterName = ref(null);
  const available = computed(() => columns.filter((c) => !c.money || props.showMoney));

  // Orden y visibilidad: primero lo que el usuario guardó (en su orden), luego las columnas nuevas o no
  // mencionadas con su valor por omisión.
  const ordered = (saved) => {
    const byKey = Object.fromEntries(available.value.map((c) => [c.key, c]));
    const out = [];
    for (const s of saved || []) {
      if (byKey[s.key] && !out.some((o) => o.key === s.key)) out.push({ ...byKey[s.key], visible: !!s.visible });
    }
    for (const c of available.value) {
      if (!out.some((o) => o.key === c.key)) out.push({ ...c, visible: c.default });
    }
    return out;
  };

  const visibleColumns = computed(() => ordered(listPrefsState.value.columns).filter((c) => c.visible));

  const columnsDialog = ref(false);
  const columnsDraft = ref([]);
  const openColumnsDialog = () => {
    columnsDraft.value = ordered(listPrefsState.value.columns).map((c) => ({ ...c }));
    columnsDialog.value = true;
  };
  const moveColumn = (i, delta) => {
    const j = i + delta;
    if (j < 0 || j >= columnsDraft.value.length) return;
    const arr = [...columnsDraft.value];
    [arr[i], arr[j]] = [arr[j], arr[i]];
    columnsDraft.value = arr;
  };
  const persist = async (columns) => {
    const res = await requestJson(`/listas/${list}/columnas`, { method: 'PUT', body: { columns } });
    if (res.ok) {
      listPrefsState.value = res.data;
      columnsDialog.value = false;
    }
    return res;
  };
  const saveColumns = () => persist(columnsDraft.value.map((c) => ({ key: c.key, visible: !!c.visible })));
  const resetColumns = () => persist(null);

  return {
    listPrefsState, visibleColumns, columnsDialog, columnsDraft, openColumnsDialog, moveColumn, saveColumns, resetColumns,
    savedFilterName, rangeDates,
  };
}
