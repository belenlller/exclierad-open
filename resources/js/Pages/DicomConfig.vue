<script setup>
import { reactive, ref, computed, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { Network, Server, MonitorSmartphone, CheckCircle2, AlertCircle, Save, Radio, Trash2, Plus, X, Cable, DatabaseZap, Workflow } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useCaps } from '@/composables/useCaps';
import { useBrand } from '@/composables/useBrand';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Tabs, TabsList, TabsTrigger, TabsContent } from '@/Components/ui/tabs';

const page = usePage();
const brand = useBrand();
// AE Title sugerido para el servidor MWL: el producto de la marca en mayúsculas (máx. 16, regla DICOM).
const mwlAetPlaceholder = computed(() => {
  const base = String(brand.value.product || 'RIS').normalize('NFD').replace(/[^A-Za-z0-9]/g, '').toUpperCase();
  return `${base.slice(0, 12)}_MWL`;
});
const { can: vcan } = useCaps();
const props = defineProps({
  branches: { type: Array, default: () => [] },
  equipment: { type: Array, default: () => [] },
  modalities: { type: Array, default: () => [] },
  pacs: { type: Object, default: () => ({ config: {}, notes: '' }) },
  services: { type: Object, default: () => ({ mwl: { enabled: false }, mpps: {}, recent: [] }) },
});

// Estados de un procedimiento en la worklist DICOM (dicom_worklist_entries.status).
const mwlStatus = {
  scheduled: ['Programado', 'sky'],
  in_progress: ['En adquisición', 'amber'],
  completed: ['Adquirido', 'emerald'],
  discontinued: ['Suspendido', 'amber'],
  removed: ['Retirado', 'neutral'],
  error: ['Error', 'rose'],
};
const fmtTime = (iso) => (iso ? new Date(iso).toLocaleString('es-MX', { dateStyle: 'short', timeStyle: 'short' }) : '');

const activeTab = ref('mwl');

// Tab "Conexión PACS": config del agente Orthanc + notas/planes de integración (persisten en settings).
const pacsForm = reactive({
  orthanc_url: props.pacs.config?.orthanc_url ?? '',
  dicomweb_url: props.pacs.config?.dicomweb_url ?? '',
  ae_title: props.pacs.config?.ae_title ?? '',
  port: props.pacs.config?.port ?? 4242,
  notes: props.pacs.notes ?? '',
});
function savePacs() {
  router.post('/dicom/pacs', { ...pacsForm }, { preserveScroll: true });
}

// Estado editable por equipo y por unidad (servidor MWL).
// Se sincroniza con los props para sobrevivir recargas de Inertia (alta/baja de equipos).
const eqForms = reactive({});
function syncEqForms() {
  props.equipment.forEach((e) => {
    if (!eqForms[e.id]) {
      eqForms[e.id] = {
        manufacturer: e.manufacturer, model: e.model, ae_title: e.ae_title,
        station_name: e.station_name, serial_number: e.serial_number,
        ip_address: e.ip_address, dicom_port: e.dicom_port ?? 104,
        dicom_enabled: !!e.dicom_enabled, mwl_enabled: !!e.mwl_enabled, modality_id: e.modality_id,
      };
    }
  });
}
watch(() => props.equipment, syncEqForms, { immediate: true, deep: true });

const brForms = reactive({});
props.branches.forEach((b) => {
  brForms[b.id] = { dicom_aet: b.dicom_aet, dicom_host: b.dicom_host, dicom_port: b.dicom_port ?? 104, dicom_notes: b.dicom_notes };
});

// Formulario de alta de equipo por unidad.
const newEq = reactive({});
props.branches.forEach((b) => { newEq[b.id] = { name: '', modality_id: null, manufacturer: '', model: '' }; });

// Confirmación inline de borrado (sin diálogos nativos).
const confirmingDelete = ref(null);

// Todas las unidades (para poder agregar equipos incluso donde no hay ninguno).
const branchesAll = computed(() =>
  props.branches.map((b) => ({ ...b, equipos: props.equipment.filter((e) => e.branch_id === b.id) }))
);

const modCode = (id) => props.modalities.find((m) => m.id === id)?.code ?? '—';

// Un equipo está "listo" si tiene AE Title + IP + habla DICOM.
const isReady = (id) => {
  const f = eqForms[id];
  return !!(f && f.ae_title && f.ip_address && f.dicom_enabled);
};
const readyCount = (equipos) => equipos.filter((e) => isReady(e.id)).length;

function saveEquipment(id) {
  router.put(`/dicom/equipment/${id}`, { ...eqForms[id] }, { preserveScroll: true });
}
function saveBranch(id) {
  router.put(`/dicom/branch/${id}`, { ...brForms[id] }, { preserveScroll: true });
}
function addEquipment(branchId) {
  const f = newEq[branchId];
  if (!f.name || !f.modality_id) return;
  router.post('/dicom/equipment', { branch_id: branchId, ...f }, {
    preserveScroll: true,
    onSuccess: () => { newEq[branchId] = { name: '', modality_id: null, manufacturer: '', model: '' }; },
  });
}
function deleteEquipment(id) {
  router.delete(`/dicom/equipment/${id}`, {
    preserveScroll: true,
    onFinish: () => { confirmingDelete.value = null; },
  });
}
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-[1200px] space-y-6">
      <h2 class="flex items-center gap-2 text-lg font-semibold text-foreground">
        <Network class="h-[18px] w-[18px] text-primary" /> Configuración DICOM · Modality Worklist (MWL)
      </h2>
      <p class="-mt-3 text-sm text-muted-foreground">
        Cada equipo es un nodo DICOM que consulta su lista de pacientes (worklist) al servidor MWL del sitio.
        Las imágenes siguen yendo al PACS del sitio.
        <template v-if="services.mwl.enabled">{{ brand.product }} escribe la worklist al registrar la admisión y recibe el aviso de la modalidad (MPPS).</template>
        <template v-else>La worklist DICOM está apagada en esta instalación: se enciende en el servidor (DICOM_MWL_ENABLED).</template>
      </p>

      <div v-if="page.props.flash?.success" class="flex items-center gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
        <CheckCircle2 class="h-4 w-4" /> {{ page.props.flash.success }}
      </div>
      <div v-if="page.props.flash?.error" class="flex items-center gap-2 rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
        <AlertCircle class="h-4 w-4" /> {{ page.props.flash.error }}
      </div>

      <Tabs v-model="activeTab" class="cr-rise">
        <TabsList>
          <TabsTrigger value="mwl"><Server class="mr-1.5 h-4 w-4" /> Modality Worklist</TabsTrigger>
          <TabsTrigger value="pacs"><Cable class="mr-1.5 h-4 w-4" /> Conexión PACS</TabsTrigger>
        </TabsList>

        <!-- ============ Tab: Modality Worklist (servidores + equipos por sitio) ============ -->
        <TabsContent value="mwl" class="space-y-6">
      <!-- Servicio DICOM del RIS: worklist (wlmscpfs) y receptor MPPS -->
      <Card class="cr-rise">
        <CardHeader>
          <CardTitle class="flex items-center justify-between">
            <span class="flex items-center gap-2"><DatabaseZap class="h-[18px] w-[18px] text-primary" /> Worklist y MPPS de {{ brand.product }}</span>
            <Badge :tone="services.mwl.enabled ? 'emerald' : 'neutral'">{{ services.mwl.enabled ? 'Encendida' : 'Apagada' }}</Badge>
          </CardTitle>
        </CardHeader>
        <CardContent class="space-y-3 text-sm">
          <div class="grid grid-cols-1 gap-2 text-muted-foreground sm:grid-cols-2">
            <p>Worklist (C-FIND): AE <code>{{ services.mwl.aet }}</code> o el de cada unidad, puerto <span class="font-mono tabular-nums">{{ services.mwl.port }}</span>.
              Se publica {{ services.mwl.publish_scheduled ? 'al agendar y al registrar la admisión' : 'al registrar la admisión' }}.</p>
            <p>MPPS (N-CREATE / N-SET): AE <code>{{ services.mpps.aet }}</code>, puerto <span class="font-mono tabular-nums">{{ services.mpps.port }}</span>.
              Inicio, fin o suspensión de la adquisición quedan en la bitácora del estudio.</p>
          </div>
          <div v-if="services.recent.length" class="overflow-x-auto">
            <table class="w-full text-xs">
              <thead class="text-left text-muted-foreground">
                <tr><th class="py-1 pr-3 font-medium">Folio</th><th class="py-1 pr-3 font-medium">AccessionNumber</th><th class="py-1 pr-3 font-medium">Modalidad</th><th class="py-1 pr-3 font-medium">Estaciones</th><th class="py-1 pr-3 font-medium">Estado</th><th class="py-1 font-medium">Actualizado</th></tr>
              </thead>
              <tbody>
                <tr v-for="r in services.recent" :key="r.id" class="border-t border-border">
                  <td class="py-1 pr-3 font-mono tabular-nums">{{ r.study_id }}</td>
                  <td class="py-1 pr-3 font-mono">{{ r.accession_number }}</td>
                  <td class="py-1 pr-3">{{ r.modality }}</td>
                  <td class="py-1 pr-3 font-mono">{{ r.stations || 'Cualquiera de la modalidad' }}</td>
                  <td class="py-1 pr-3"><Badge :tone="(mwlStatus[r.status] || ['', 'neutral'])[1]" :title="r.status_reason || ''">{{ (mwlStatus[r.status] || [r.status])[0] }}</Badge></td>
                  <td class="py-1 font-mono tabular-nums">{{ fmtTime(r.updated_at) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <p v-else class="text-xs text-muted-foreground">Aún no hay procedimientos enviados a la worklist.</p>
        </CardContent>
      </Card>

      <div v-for="b in branchesAll" :key="b.id" class="space-y-3">
        <!-- Servidor MWL del sitio -->
        <Card class="cr-rise">
          <CardHeader>
            <CardTitle class="flex items-center justify-between">
              <span class="flex items-center gap-2"><Server class="h-[18px] w-[18px] text-primary" /> {{ b.name }} · Servidor Modality Worklist</span>
              <Badge :tone="readyCount(b.equipos) === b.equipos.length ? 'emerald' : 'amber'">
                {{ readyCount(b.equipos) }} / {{ b.equipos.length }} equipos listos
              </Badge>
            </CardTitle>
          </CardHeader>
          <CardContent class="space-y-3">
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">AE Title del servidor MWL</span>
                <input v-model="brForms[b.id].dicom_aet" maxlength="16" :placeholder="mwlAetPlaceholder" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
              </label>
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Host / IP del servidor MWL</span>
                <input v-model="brForms[b.id].dicom_host" placeholder="192.168.x.x" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
              </label>
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Puerto DICOM</span>
                <input v-model.number="brForms[b.id].dicom_port" type="number" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
              </label>
              <div class="flex items-end">
                <Button v-if="vcan('menu.dicom','editar')" variant="secondary" size="sm" @click="saveBranch(b.id)"><Save class="h-4 w-4" /> Guardar servidor</Button>
              </div>
            </div>
            <label class="block">
              <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Notas de conexión</span>
              <textarea v-model="brForms[b.id].dicom_notes" rows="2" class="w-full rounded-md border border-input bg-card px-3 py-2 text-sm"></textarea>
            </label>
          </CardContent>
        </Card>

        <!-- Equipos (nodos DICOM) -->
        <Card class="cr-rise">
          <CardHeader>
            <CardTitle class="flex items-center gap-2"><MonitorSmartphone class="h-[18px] w-[18px] text-primary" /> Equipos / Modalidades ({{ b.equipos.length }})</CardTitle>
          </CardHeader>
          <CardContent class="space-y-2">
            <div v-for="e in b.equipos" :key="e.id" class="rounded-lg border border-border p-3"
                 :class="isReady(e.id) ? 'border-emerald-200 bg-emerald-50/40' : 'bg-card'">
              <div class="mb-2 flex items-center justify-between">
                <div class="flex items-center gap-2">
                  <Radio class="h-4 w-4 text-primary" />
                  <span class="text-sm font-semibold text-foreground">{{ e.name }}</span>
                  <Badge tone="slate">{{ modCode(eqForms[e.id].modality_id) }}</Badge>
                  <span class="text-xs text-muted-foreground">{{ eqForms[e.id].manufacturer }} · {{ eqForms[e.id].model }}</span>
                </div>
                <div class="flex items-center gap-2">
                  <Badge :tone="isReady(e.id) ? 'emerald' : 'amber'">
                    <component :is="isReady(e.id) ? CheckCircle2 : AlertCircle" class="mr-1 inline h-3.5 w-3.5" />
                    {{ isReady(e.id) ? 'Listo para conexión' : 'Pendiente (AE/IP)' }}
                  </Badge>
                  <template v-if="confirmingDelete === e.id">
                    <span class="text-xs text-muted-foreground">¿Borrar?</span>
                    <Button variant="ghost" size="sm" class="text-red-600 hover:bg-red-50" @click="deleteEquipment(e.id)">Sí, borrar</Button>
                    <Button variant="ghost" size="sm" @click="confirmingDelete = null"><X class="h-4 w-4" /></Button>
                  </template>
                  <Button v-else variant="ghost" size="sm" class="text-muted-foreground hover:text-red-600" @click="confirmingDelete = e.id" title="Borrar equipo">
                    <Trash2 class="h-4 w-4" />
                  </Button>
                </div>
              </div>
              <div class="grid grid-cols-2 items-end gap-2 sm:grid-cols-6">
                <label class="block">
                  <span class="mb-0.5 block text-[11px] font-medium text-muted-foreground">AE Title</span>
                  <input v-model="eqForms[e.id].ae_title" maxlength="16" class="h-8 w-full rounded-md border border-input bg-card px-2 text-sm" />
                </label>
                <label class="block">
                  <span class="mb-0.5 block text-[11px] font-medium text-muted-foreground">IP del equipo</span>
                  <input v-model="eqForms[e.id].ip_address" placeholder="192.168.x.x" class="h-8 w-full rounded-md border border-input bg-card px-2 text-sm" />
                </label>
                <label class="block">
                  <span class="mb-0.5 block text-[11px] font-medium text-muted-foreground">Puerto</span>
                  <input v-model.number="eqForms[e.id].dicom_port" type="number" class="h-8 w-full rounded-md border border-input bg-card px-2 text-sm" />
                </label>
                <label class="flex items-center gap-1.5 pb-1.5 text-xs text-foreground">
                  <input type="checkbox" v-model="eqForms[e.id].dicom_enabled" /> DICOM
                </label>
                <label class="flex items-center gap-1.5 pb-1.5 text-xs text-foreground">
                  <input type="checkbox" v-model="eqForms[e.id].mwl_enabled" /> MWL
                </label>
                <div class="flex items-end">
                  <Button v-if="vcan('menu.dicom','editar')" variant="ghost" size="sm" @click="saveEquipment(e.id)"><Save class="h-4 w-4" /> Guardar</Button>
                </div>
              </div>
              <!-- Identidad del equipo para el ligado PACS sin código de sede: modalidad + fabricante + modelo + (AE o estación). -->
              <div class="mt-2 grid grid-cols-2 items-end gap-2 sm:grid-cols-4">
                <label class="block">
                  <span class="mb-0.5 block text-[11px] font-medium text-muted-foreground">Fabricante</span>
                  <input v-model="eqForms[e.id].manufacturer" maxlength="255" class="h-8 w-full rounded-md border border-input bg-card px-2 text-sm" />
                </label>
                <label class="block">
                  <span class="mb-0.5 block text-[11px] font-medium text-muted-foreground">Modelo</span>
                  <input v-model="eqForms[e.id].model" maxlength="255" class="h-8 w-full rounded-md border border-input bg-card px-2 text-sm" />
                </label>
                <label class="block">
                  <span class="mb-0.5 block text-[11px] font-medium text-muted-foreground">Estación (StationName)</span>
                  <input v-model="eqForms[e.id].station_name" maxlength="64" class="h-8 w-full rounded-md border border-input bg-card px-2 font-mono text-xs" />
                </label>
                <label class="block">
                  <span class="mb-0.5 block text-[11px] font-medium text-muted-foreground">Número de serie</span>
                  <input v-model="eqForms[e.id].serial_number" maxlength="64" class="h-8 w-full rounded-md border border-input bg-card px-2 font-mono text-xs" />
                </label>
              </div>
            </div>

            <div v-if="b.equipos.length === 0" class="rounded-md border border-dashed border-border bg-muted/20 px-3 py-3 text-center text-xs text-muted-foreground">
              Esta unidad aún no tiene equipos. Agrega uno abajo.
            </div>

            <!-- Alta de equipo -->
            <div class="mt-1 grid grid-cols-2 items-end gap-2 rounded-lg border border-dashed border-border bg-muted/20 p-3 sm:grid-cols-5">
              <label class="block">
                <span class="mb-0.5 block text-[11px] font-medium text-muted-foreground">Nombre (ej. RX-2)</span>
                <input v-model="newEq[b.id].name" maxlength="50" placeholder="RX-2" class="h-8 w-full rounded-md border border-input bg-card px-2 text-sm" />
              </label>
              <label class="block">
                <span class="mb-0.5 block text-[11px] font-medium text-muted-foreground">Modalidad</span>
                <select v-model="newEq[b.id].modality_id" class="h-8 w-full rounded-md border border-input bg-card px-2 text-sm">
                  <option :value="null" disabled>Selecciona…</option>
                  <option v-for="m in modalities" :key="m.id" :value="m.id">{{ m.code }} · {{ m.name }}</option>
                </select>
              </label>
              <label class="block">
                <span class="mb-0.5 block text-[11px] font-medium text-muted-foreground">Fabricante</span>
                <input v-model="newEq[b.id].manufacturer" placeholder="Opcional" class="h-8 w-full rounded-md border border-input bg-card px-2 text-sm" />
              </label>
              <label class="block">
                <span class="mb-0.5 block text-[11px] font-medium text-muted-foreground">Modelo</span>
                <input v-model="newEq[b.id].model" placeholder="Opcional" class="h-8 w-full rounded-md border border-input bg-card px-2 text-sm" />
              </label>
              <div class="flex items-end">
                <Button v-if="vcan('menu.dicom','crear')" variant="secondary" size="sm" :disabled="!newEq[b.id].name || !newEq[b.id].modality_id" @click="addEquipment(b.id)">
                  <Plus class="h-4 w-4" /> Agregar equipo
                </Button>
              </div>
            </div>
          </CardContent>
        </Card>
      </div>
        </TabsContent>

        <!-- ============ Tab: Conexión PACS (Orthanc) ============ -->
        <TabsContent value="pacs" class="space-y-6">
          <!-- Qué es esta ventana -->
          <Card class="cr-rise border-sky-200 bg-sky-50/40">
            <CardContent class="flex gap-3 text-sm text-muted-foreground">
              <DatabaseZap class="mt-0.5 h-5 w-5 shrink-0 text-primary" />
              <div class="space-y-1">
                <p class="font-medium text-foreground">Las imágenes viven en el PACS del sitio.</p>
                <p>
                  Esta ventana gestiona la conexión hacia el <strong>agente Orthanc</strong> del sitio, que es quien
                  alimenta y almacena los elementos DICOM. Aquí registramos los datos del agente y el
                  <strong>plan de integración paciente ↔ imagen</strong> para tenerlo listo cuando definamos los IDs en sitio.
                </p>
              </div>
            </CardContent>
          </Card>

          <!-- Datos del agente Orthanc -->
          <Card class="cr-rise">
            <CardHeader>
              <CardTitle class="flex items-center gap-2"><Cable class="h-[18px] w-[18px] text-primary" /> Agente Orthanc del sitio</CardTitle>
            </CardHeader>
            <CardContent class="space-y-3">
              <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <label class="block">
                  <span class="mb-0.5 block text-xs font-medium text-muted-foreground">URL REST de Orthanc</span>
                  <input v-model="pacsForm.orthanc_url" placeholder="http://192.168.x.x:8042" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
                </label>
                <label class="block">
                  <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Endpoint DICOMweb (QIDO/WADO-RS)</span>
                  <input v-model="pacsForm.dicomweb_url" placeholder="http://192.168.x.x:8042/dicom-web" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
                </label>
                <label class="block">
                  <span class="mb-0.5 block text-xs font-medium text-muted-foreground">AE Title de Orthanc</span>
                  <input v-model="pacsForm.ae_title" maxlength="16" placeholder="ORTHANC" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
                </label>
                <label class="block">
                  <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Puerto DICOM (C-STORE)</span>
                  <input v-model.number="pacsForm.port" type="number" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
                </label>
              </div>
            </CardContent>
          </Card>

          <!-- Plan de integración propuesto -->
          <Card class="cr-rise">
            <CardHeader>
              <CardTitle class="flex items-center gap-2"><Workflow class="h-[18px] w-[18px] text-primary" /> Plan de integración paciente ↔ imagen</CardTitle>
            </CardHeader>
            <CardContent class="space-y-3 text-sm text-muted-foreground">
              <p>Flujo para enlazar el estudio de {{ brand.product }} con sus imágenes en Orthanc (IHE Scheduled Workflow):</p>
              <ol class="list-decimal space-y-1.5 pl-5">
                <li>{{ brand.product }} publica la <strong>Modality Worklist</strong> (paciente, estudio, sala y <code>AccessionNumber</code> único) en el servidor MWL (<code>wlmscpfs</code> de DCMTK).</li>
                <li>El equipo (modalidad) consulta la worklist por <strong>C-FIND</strong> y adquiere; las imágenes llevan ese <code>AccessionNumber</code> y un <code>StudyInstanceUID</code>.</li>
                <li>El equipo envía por <strong>C-STORE</strong> las imágenes a <strong>Orthanc</strong> (no a {{ brand.product }}).</li>
                <li>{{ brand.product }} enlaza el estudio con las imágenes consultando Orthanc por <strong>DICOMweb (QIDO)</strong> usando el <code>AccessionNumber</code> / <code>StudyInstanceUID</code>; el visor lee vía <strong>WADO-RS</strong>.</li>
                <li>La modalidad avisa por <strong>MPPS</strong> cuándo empieza y termina; al terminar, el procedimiento sale de la worklist.</li>
                <li>Las imágenes llevan el número de expediente como <code>PatientID</code> y el folio en el <code>AccessionNumber</code>: con eso las liga el proceso de ligado PACS.</li>
              </ol>
              <p class="text-xs">Estado en esta instalación: la worklist y el MPPS están {{ services.mwl.enabled ? 'encendidos' : 'apagados' }} (pestaña Modality Worklist). El visor lee las imágenes del Orthanc del sitio por DICOMweb.</p>
            </CardContent>
          </Card>

          <!-- Notas / planes adicionales (editables, persisten) -->
          <Card class="cr-rise">
            <CardHeader>
              <CardTitle class="flex items-center gap-2"><Network class="h-[18px] w-[18px] text-primary" /> Notas y pendientes de conexión</CardTitle>
            </CardHeader>
            <CardContent class="space-y-3">
              <textarea v-model="pacsForm.notes" rows="5" placeholder="Apunta aquí planes de conexión, IDs a validar en sitio, decisiones con el equipo de Orthanc… (para no perderlos)" class="w-full rounded-md border border-input bg-card px-3 py-2 text-sm"></textarea>
              <div class="flex justify-end">
                <Button v-if="vcan('menu.dicom','editar')" variant="secondary" size="sm" @click="savePacs"><Save class="h-4 w-4" /> Guardar conexión PACS</Button>
              </div>
            </CardContent>
          </Card>
        </TabsContent>
      </Tabs>
    </div>
  </AppLayout>
</template>
