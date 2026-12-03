<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Cable, Plus, Pencil, RotateCcw, Search, Trash2, X } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Dialog } from '@/Components/ui/dialog';

// Interfaz HL7 v2.x (docs/HL7.md): sistemas conectados (orígenes que nos mandan ADT y órdenes, destinos
// a los que mandamos ORU y ORM), equivalencias de códigos de servicio y bitácora de mensajes con reenvío.
const props = defineProps({
  config: Object,
  endpoints: { type: Array, default: () => [] },
  codes: { type: Array, default: () => [] },
  messages: { type: Array, default: () => [] },
  pagination: Object,
  filters: Object,
  options: Object,
});

const DIRECTION = { inbound: 'Origen', outbound: 'Destino' };
const STATUS = {
  processed: ['Procesado', 'emerald'],
  duplicate: ['Reenvío', 'neutral'],
  error: ['Error', 'rose'],
  rejected: ['Rechazado', 'rose'],
  pending: ['En cola', 'amber'],
  acked: ['Acusado', 'emerald'],
  failed: ['Fallido', 'rose'],
};
const status = (s) => STATUS[s] ?? [s, 'neutral'];

// ── Sistemas ─────────────────────────────────────────────────────────────
const editing = ref(null); // null = cerrado; 0 = nuevo; id = edición
const blank = () => ({
  name: '', direction: 'inbound', enabled: true, host: '', port: null, remote_application: '', remote_facility: '',
  allowed_ips: '', events: ['ORU'], hl7_version: '2.5.1', assigning_authority: '', default_branch_id: '',
  default_payer_id: '', system_user_id: '', max_attempts: 10, timeout_seconds: 10,
  allow_merge: false, allow_internal_ids: false,
});
const form = useForm(blank());

function openEndpoint(e = null) {
  form.clearErrors();
  const data = e ? { ...blank(), ...e, default_branch_id: e.default_branch_id ?? '', default_payer_id: e.default_payer_id ?? '', system_user_id: e.system_user_id ?? '' } : blank();
  Object.keys(blank()).forEach((k) => { form[k] = data[k]; });
  editing.value = e ? e.id : 0;
}
function saveEndpoint() {
  const opts = { preserveScroll: true, onSuccess: () => { editing.value = null; } };
  form.transform((d) => ({
    ...d,
    default_branch_id: d.default_branch_id || null,
    default_payer_id: d.default_payer_id || null,
    system_user_id: d.system_user_id || null,
  }));
  if (editing.value) form.put(`/integraciones/hl7/sistemas/${editing.value}`, opts);
  else form.post('/integraciones/hl7/sistemas', opts);
}
function toggleEvent(ev) {
  form.events = form.events.includes(ev) ? form.events.filter((x) => x !== ev) : [...form.events, ev];
}
const isOutbound = computed(() => form.direction === 'outbound');

// ── Equivalencias ────────────────────────────────────────────────────────
const codeForm = useForm({ endpoint_id: '', code: '', coding_system: '', study_type_id: '' });
function addCode() {
  codeForm.transform((d) => ({ ...d, endpoint_id: d.endpoint_id || null })).post('/integraciones/hl7/codigos', {
    preserveScroll: true, onSuccess: () => codeForm.reset(),
  });
}
const confirmingCode = ref(null);
function removeCode(id) {
  router.delete(`/integraciones/hl7/codigos/${id}`, { preserveScroll: true, onFinish: () => { confirmingCode.value = null; } });
}

// ── Bitácora ─────────────────────────────────────────────────────────────
const f = reactive({ ...props.filters });
const open = ref(null);
function go(params = {}) {
  const query = Object.fromEntries(Object.entries({ ...f, ...params }).filter(([, v]) => v !== '' && v !== null && v !== undefined));
  router.get('/integraciones/hl7', query, { preserveScroll: true });
}
function resend(m) {
  router.post(`/integraciones/hl7/mensajes/${m.id}/reenviar`, {}, { preserveScroll: true });
}
</script>

<template>
  <Head title="Integración HL7" />
  <AppLayout>
    <div class="mx-auto max-w-[1280px] space-y-5">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 class="flex items-center gap-2 text-lg font-semibold text-foreground"><Cable class="h-5 w-5" /> Integración HL7</h1>
          <p class="text-sm text-muted-foreground">
            Mensajería HL7 v2.x por MLLP: altas y cambios de pacientes (ADT), órdenes de estudio (ORM, OMI) y envío de resultados (ORU).
          </p>
        </div>
        <div class="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
          <Badge :tone="config.enabled ? 'emerald' : 'amber'">{{ config.enabled ? 'Interfaz encendida' : 'Interfaz apagada (HL7_ENABLED)' }}</Badge>
          <span>Escucha en <span class="font-mono">{{ config.listen }}</span></span>
          <span>Se presenta como <span class="font-mono">{{ config.application }} / {{ config.facility }}</span></span>
          <span>Expediente propio: <span class="font-mono">{{ config.authority }}</span></span>
        </div>
      </div>

      <Card>
        <CardHeader class="flex flex-row items-center justify-between space-y-0">
          <CardTitle class="text-base">Sistemas conectados</CardTitle>
          <Button size="sm" @click="openEndpoint()"><Plus class="h-4 w-4" /> Agregar sistema</Button>
        </CardHeader>
        <CardContent class="p-0">
          <div class="overflow-x-auto">
            <table class="w-full border-collapse text-sm">
              <thead>
                <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                  <th class="px-3 py-2 font-medium">Nombre</th>
                  <th class="px-3 py-2 font-medium">Tipo</th>
                  <th class="px-3 py-2 font-medium">Identificación</th>
                  <th class="px-3 py-2 font-medium">Eventos</th>
                  <th class="px-3 py-2 font-medium">Estado</th>
                  <th class="px-3 py-2 font-medium text-right">En cola / con error</th>
                  <th class="px-3 py-2"></th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="e in endpoints" :key="e.id" class="border-b border-border/60">
                  <td class="px-3 py-2 text-foreground">{{ e.name }}</td>
                  <td class="px-3 py-2"><Badge :tone="e.direction === 'inbound' ? 'sky' : 'teal'">{{ DIRECTION[e.direction] }}</Badge></td>
                  <td class="px-3 py-2 font-mono text-xs text-muted-foreground">
                    <template v-if="e.direction === 'inbound'">{{ e.remote_application }}<span v-if="e.remote_facility"> / {{ e.remote_facility }}</span></template>
                    <template v-else>{{ e.host }}:{{ e.port }}</template>
                  </td>
                  <td class="px-3 py-2 text-xs text-muted-foreground">{{ e.direction === 'outbound' ? (e.events || []).join(', ') || 'Ninguno' : 'ADT, ORM, OMI' }}</td>
                  <td class="px-3 py-2"><Badge :tone="e.enabled ? 'emerald' : 'neutral'">{{ e.enabled ? 'Activo' : 'Apagado' }}</Badge></td>
                  <td class="px-3 py-2 text-right font-mono text-xs tabular-nums text-muted-foreground">{{ e.pending }} / {{ e.failed }}</td>
                  <td class="px-3 py-2 text-right">
                    <Button variant="ghost" size="sm" title="Editar" @click="openEndpoint(e)"><Pencil class="h-4 w-4" /></Button>
                  </td>
                </tr>
                <tr v-if="!endpoints.length">
                  <td colspan="7" class="px-3 py-8 text-center text-muted-foreground">Aún no hay sistemas. Agrega el origen (HIS) y el destino de resultados.</td>
                </tr>
              </tbody>
            </table>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader><CardTitle class="text-base">Equivalencias de servicios (OBR-4)</CardTitle></CardHeader>
        <CardContent class="space-y-3">
          <p class="text-sm text-muted-foreground">
            El código de estudio que manda cada sistema y el servicio del catálogo al que corresponde. Sin equivalencia se busca por nombre exacto.
          </p>
          <form class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5" @submit.prevent="addCode">
            <div>
              <Label class="mb-1 block text-xs">Origen</Label>
              <Select v-model="codeForm.endpoint_id">
                <option value="">Todos</option>
                <option v-for="e in endpoints" :key="e.id" :value="e.id">{{ e.name }}</option>
              </Select>
            </div>
            <div>
              <Label class="mb-1 block text-xs">Código</Label>
              <Input v-model="codeForm.code" class="font-mono" required />
              <p v-if="codeForm.errors.code" class="mt-1 text-xs text-rose-600">{{ codeForm.errors.code }}</p>
            </div>
            <div>
              <Label class="mb-1 block text-xs">Sistema de códigos</Label>
              <Input v-model="codeForm.coding_system" class="font-mono" placeholder="opcional" />
            </div>
            <div>
              <Label class="mb-1 block text-xs">Servicio</Label>
              <Select v-model="codeForm.study_type_id" required>
                <option value="">Elige un servicio</option>
                <option v-for="t in options.studyTypes" :key="t.id" :value="t.id">{{ t.name }}</option>
              </Select>
            </div>
            <div class="flex items-end">
              <Button type="submit" class="w-full" :disabled="codeForm.processing"><Plus class="h-4 w-4" /> Agregar</Button>
            </div>
          </form>
          <table v-if="codes.length" class="w-full border-collapse text-sm">
            <tbody>
              <tr v-for="c in codes" :key="c.id" class="border-b border-border/60">
                <td class="px-3 py-2 font-mono text-xs">{{ c.code }}<span v-if="c.coding_system" class="text-muted-foreground"> ({{ c.coding_system }})</span></td>
                <td class="px-3 py-2 text-foreground">{{ c.study_type }}</td>
                <td class="px-3 py-2 text-xs text-muted-foreground">{{ c.endpoint || 'Todos los orígenes' }}</td>
                <td class="px-3 py-2 text-right">
                  <template v-if="confirmingCode === c.id">
                    <Button variant="destructive" size="sm" @click="removeCode(c.id)">Quitar</Button>
                    <Button variant="ghost" size="sm" @click="confirmingCode = null"><X class="h-4 w-4" /></Button>
                  </template>
                  <Button v-else variant="ghost" size="sm" title="Quitar equivalencia" @click="confirmingCode = c.id"><Trash2 class="h-4 w-4" /></Button>
                </td>
              </tr>
            </tbody>
          </table>
        </CardContent>
      </Card>

      <Card>
        <CardHeader><CardTitle class="text-base">Bitácora de mensajes</CardTitle></CardHeader>
        <CardContent class="space-y-3">
          <form class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5" @submit.prevent="go({ page: 1 })">
            <div>
              <Label class="mb-1 block text-xs">Dirección</Label>
              <Select v-model="f.direccion">
                <option value="">Ambas</option>
                <option value="in">Entrada</option>
                <option value="out">Salida</option>
              </Select>
            </div>
            <div>
              <Label class="mb-1 block text-xs">Estado</Label>
              <Select v-model="f.estado">
                <option value="">Todos</option>
                <option v-for="(v, k) in STATUS" :key="k" :value="k">{{ v[0] }}</option>
              </Select>
            </div>
            <div>
              <Label class="mb-1 block text-xs">Sistema</Label>
              <Select v-model="f.sistema">
                <option value="">Todos</option>
                <option v-for="e in endpoints" :key="e.id" :value="e.id">{{ e.name }}</option>
              </Select>
            </div>
            <div>
              <Label class="mb-1 block text-xs">Buscar</Label>
              <Input v-model="f.buscar" placeholder="MSH-10, tipo, estudio o paciente" class="font-mono" />
            </div>
            <div class="flex items-end">
              <Button type="submit" class="w-full"><Search class="h-4 w-4" /> Filtrar</Button>
            </div>
          </form>

          <div class="overflow-x-auto">
            <table class="w-full border-collapse text-sm">
              <thead>
                <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                  <th class="px-3 py-2 font-medium">Fecha</th>
                  <th class="px-3 py-2 font-medium">Dirección</th>
                  <th class="px-3 py-2 font-medium">Sistema</th>
                  <th class="px-3 py-2 font-medium">Tipo</th>
                  <th class="px-3 py-2 font-medium">MSH-10</th>
                  <th class="px-3 py-2 font-medium">Estado</th>
                  <th class="px-3 py-2 font-medium">Detalle</th>
                </tr>
              </thead>
              <tbody>
                <template v-for="m in messages" :key="m.id">
                  <tr class="cursor-pointer border-b border-border/60 align-top hover:bg-muted/40" @click="open = open === m.id ? null : m.id">
                    <td class="whitespace-nowrap px-3 py-2 font-mono text-xs tabular-nums text-muted-foreground">{{ m.at }}</td>
                    <td class="px-3 py-2 text-xs">{{ m.direction === 'in' ? 'Entrada' : 'Salida' }}</td>
                    <td class="px-3 py-2 text-foreground">{{ m.endpoint || 'Sin identificar' }}</td>
                    <td class="px-3 py-2 font-mono text-xs">{{ m.type || '?' }}</td>
                    <td class="px-3 py-2 font-mono text-xs text-muted-foreground">{{ m.control_id }}</td>
                    <td class="px-3 py-2">
                      <Badge :tone="status(m.status)[1]">{{ status(m.status)[0] }}</Badge>
                      <span v-if="m.ack_code" class="ml-1 font-mono text-xs text-muted-foreground">{{ m.ack_code }}</span>
                    </td>
                    <td class="px-3 py-2 text-xs text-muted-foreground">
                      <span v-if="m.error" class="text-rose-700">{{ m.error }}</span>
                      <span v-else>{{ m.note }}</span>
                      <span v-if="m.status === 'pending' && m.next_attempt_at"> Próximo intento {{ m.next_attempt_at }} (intento {{ m.attempts }}).</span>
                    </td>
                  </tr>
                  <tr v-if="open === m.id" class="border-b border-border bg-muted/30">
                    <td colspan="7" class="px-3 py-3 text-xs text-muted-foreground">
                      <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                        <div>
                          <p class="mb-1 font-semibold text-foreground">Mensaje</p>
                          <pre class="max-h-80 overflow-auto whitespace-pre rounded-md border border-border bg-card p-2 font-mono">{{ m.payload }}</pre>
                        </div>
                        <div>
                          <p class="mb-1 font-semibold text-foreground">ACK</p>
                          <pre class="max-h-80 overflow-auto whitespace-pre rounded-md border border-border bg-card p-2 font-mono">{{ m.ack || 'Sin ACK todavía.' }}</pre>
                        </div>
                      </div>
                      <div class="mt-2 flex flex-wrap items-center gap-3">
                        <span>Registro <span class="font-mono">#{{ m.id }}</span></span>
                        <span v-if="m.patient_id">Paciente <span class="font-mono">#{{ m.patient_id }}</span></span>
                        <span v-if="m.study_id">Estudio <span class="font-mono">#{{ m.study_id }}</span></span>
                        <span v-if="m.peer">IP <span class="font-mono">{{ m.peer }}</span></span>
                        <span>Intentos <span class="font-mono">{{ m.attempts }}</span></span>
                        <Button v-if="m.can_resend" size="sm" variant="secondary" @click.stop="resend(m)">
                          <RotateCcw class="h-4 w-4" /> {{ m.direction === 'out' ? 'Reenviar' : 'Procesar otra vez' }}
                        </Button>
                      </div>
                    </td>
                  </tr>
                </template>
                <tr v-if="!messages.length">
                  <td colspan="7" class="px-3 py-8 text-center text-muted-foreground">Sin mensajes con estos filtros.</td>
                </tr>
              </tbody>
            </table>
          </div>

          <div v-if="pagination && pagination.last > 1" class="flex items-center justify-between text-sm text-muted-foreground">
            <span><span class="font-mono tabular-nums">{{ pagination.total }}</span> mensajes</span>
            <div class="flex items-center gap-2">
              <Button size="sm" variant="secondary" :disabled="pagination.current <= 1" @click="go({ page: pagination.current - 1 })">Anterior</Button>
              <span class="font-mono tabular-nums">{{ pagination.current }} / {{ pagination.last }}</span>
              <Button size="sm" variant="secondary" :disabled="pagination.current >= pagination.last" @click="go({ page: pagination.current + 1 })">Siguiente</Button>
            </div>
          </div>
        </CardContent>
      </Card>
    </div>

    <Dialog :open="editing !== null" variant="drawer" :title="editing ? 'Editar sistema HL7' : 'Agregar sistema HL7'"
      description="Un origen nos manda pacientes y órdenes; un destino recibe resultados y estados." @update:open="(v) => { if (!v) editing = null; }">
      <div class="flex h-16 shrink-0 items-center gap-2 bg-nav px-5 text-white">
        <Cable class="h-[18px] w-[18px] text-teal-400" />
        <h2 class="text-sm font-semibold">{{ editing ? 'Editar sistema HL7' : 'Agregar sistema HL7' }}</h2>
      </div>
      <form class="flex-1 space-y-4 overflow-y-auto p-5" @submit.prevent="saveEndpoint">
        <div>
          <Label class="mb-1 block text-xs">Nombre</Label>
          <Input v-model="form.name" required />
          <p v-if="form.errors.name" class="mt-1 text-xs text-rose-600">{{ form.errors.name }}</p>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div>
            <Label class="mb-1 block text-xs">Tipo</Label>
            <Select v-model="form.direction">
              <option value="inbound">Origen (recibimos)</option>
              <option value="outbound">Destino (enviamos)</option>
            </Select>
          </div>
          <div>
            <Label class="mb-1 block text-xs">Versión HL7</Label>
            <Select v-model="form.hl7_version">
              <option v-for="v in ['2.3', '2.3.1', '2.4', '2.5', '2.5.1', '2.6', '2.7', '2.7.1', '2.8']" :key="v" :value="v">{{ v }}</option>
            </Select>
          </div>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div>
            <Label class="mb-1 block text-xs">Aplicación ({{ isOutbound ? 'MSH-5' : 'MSH-3' }})</Label>
            <Input v-model="form.remote_application" class="font-mono" :required="!isOutbound" />
            <p v-if="form.errors.remote_application" class="mt-1 text-xs text-rose-600">{{ form.errors.remote_application }}</p>
          </div>
          <div>
            <Label class="mb-1 block text-xs">Institución ({{ isOutbound ? 'MSH-6' : 'MSH-4' }})</Label>
            <Input v-model="form.remote_facility" class="font-mono" placeholder="opcional" />
          </div>
        </div>
        <template v-if="isOutbound">
          <div class="grid grid-cols-3 gap-3">
            <div class="col-span-2">
              <Label class="mb-1 block text-xs">Servidor</Label>
              <Input v-model="form.host" class="font-mono" required />
              <p v-if="form.errors.host" class="mt-1 text-xs text-rose-600">{{ form.errors.host }}</p>
            </div>
            <div>
              <Label class="mb-1 block text-xs">Puerto</Label>
              <Input v-model="form.port" type="number" class="font-mono" required />
              <p v-if="form.errors.port" class="mt-1 text-xs text-rose-600">{{ form.errors.port }}</p>
            </div>
          </div>
          <div>
            <Label class="mb-1 block text-xs">Eventos que recibe</Label>
            <div class="flex gap-4 text-sm">
              <label v-for="ev in options.events" :key="ev" class="flex items-center gap-2">
                <input type="checkbox" :checked="form.events.includes(ev)" @change="toggleEvent(ev)" />
                {{ ev === 'ORU' ? 'ORU^R01 (informe aprobado)' : 'ORM^O01 (estado de la orden)' }}
              </label>
            </div>
          </div>
          <div class="grid grid-cols-2 gap-3">
            <div>
              <Label class="mb-1 block text-xs">Intentos máximos</Label>
              <Input v-model="form.max_attempts" type="number" min="1" />
            </div>
            <div>
              <Label class="mb-1 block text-xs">Espera del ACK (segundos)</Label>
              <Input v-model="form.timeout_seconds" type="number" min="1" />
            </div>
          </div>
        </template>
        <template v-else>
          <div>
            <Label class="mb-1 block text-xs">IP permitidas (separadas por coma, admite /24)</Label>
            <Input v-model="form.allowed_ips" class="font-mono" placeholder="obligatorias; ej. 10.0.0.5" :required="!isOutbound" />
            <p class="mt-1 text-xs text-muted-foreground">Sin IP el origen no recibe nada: MSH-3 y MSH-4 los escribe quien manda.</p>
            <p v-if="form.errors.allowed_ips" class="mt-1 text-xs text-rose-600">{{ form.errors.allowed_ips }}</p>
          </div>
          <div>
            <Label class="mb-1 block text-xs">Autoridad de sus expedientes si PID-3.4 llega vacío</Label>
            <Input v-model="form.assigning_authority" class="font-mono" placeholder="por omisión, el nombre" />
          </div>
          <div class="grid grid-cols-2 gap-3">
            <div>
              <Label class="mb-1 block text-xs">Unidad que recibe las órdenes</Label>
              <Select v-model="form.default_branch_id">
                <option value="">Sin unidad (no acepta órdenes)</option>
                <option v-for="b in options.branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </Select>
            </div>
            <div>
              <Label class="mb-1 block text-xs">Dependencia de las órdenes</Label>
              <Select v-model="form.default_payer_id">
                <option value="">Público en general</option>
                <option v-for="p in options.payers" :key="p.id" :value="p.id">{{ p.name }}</option>
              </Select>
            </div>
          </div>
          <div>
            <Label class="mb-1 block text-xs">Usuario de integración (bitácora y unificaciones A40)</Label>
            <Select v-model="form.system_user_id">
              <option value="">Sin usuario (A40 se rechaza)</option>
              <option v-for="u in options.users" :key="u.id" :value="u.id">{{ u.name }}</option>
            </Select>
          </div>
          <label class="flex items-start gap-2 text-sm">
            <input v-model="form.allow_merge" type="checkbox" class="mt-1" />
            <span>Puede unificar expedientes (ADT^A40)<span class="block text-xs text-muted-foreground">Mueve los estudios de un expediente a otro.</span></span>
          </label>
          <label class="flex items-start gap-2 text-sm">
            <input v-model="form.allow_internal_ids" type="checkbox" class="mt-1" />
            <span>Puede ubicar expedientes por nuestro folio ({{ config.authority }})<span class="block text-xs text-muted-foreground">Los folios son consecutivos; sin este permiso el origen usa su propio identificador.</span></span>
          </label>
        </template>
        <label class="flex items-center gap-2 text-sm">
          <input v-model="form.enabled" type="checkbox" /> Activo
        </label>
        <div class="flex justify-end gap-2 pt-2">
          <Button type="button" variant="secondary" @click="editing = null">Cancelar</Button>
          <Button type="submit" :disabled="form.processing">Guardar</Button>
        </div>
      </form>
    </Dialog>
  </AppLayout>
</template>
