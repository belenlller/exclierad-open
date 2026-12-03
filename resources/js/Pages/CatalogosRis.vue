<script setup>
// Protocolos por tipo de estudio y salas por tipo de estudio (cédula 89, 98 y 108). Los protocolos guían el
// flujo del técnico (consentimiento antes de iniciar, pasos antes de terminar) y deciden las copias de la
// etiqueta y el consentimiento que se imprime. No se borran: se desactivan.
import { computed, ref } from 'vue';
import { router, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
import { Dialog } from '@/Components/ui/dialog';
import { ArrowLeft, ListChecks, Plus, Pencil, DoorOpen, CheckCircle2, AlertTriangle, Trash2 } from 'lucide-vue-next';

const props = defineProps({
  protocols: { type: Array, default: () => [] },
  studyTypes: { type: Array, default: () => [] },
  rooms: { type: Array, default: () => [] },
  consentTypes: { type: Array, default: () => [] },
  canRooms: { type: Boolean, default: false },
});

const flash = ref('');
const errors = ref({});

// ── Protocolos ──
const dialog = ref(false);
const editing = ref(null);
const blank = () => ({ study_type_id: null, name: '', preparation: '', technique: '', requires_contrast: false, consent_type: null, consent_text: '', steps: [''], label_copies: 1, active: true });
const form = ref(blank());
function openNew() { editing.value = null; form.value = blank(); errors.value = {}; dialog.value = true; }
function openEdit(p) {
  editing.value = p;
  form.value = { ...blank(), ...p, steps: p.steps?.length ? [...p.steps] : [''] };
  errors.value = {};
  dialog.value = true;
}
function save() {
  const data = { ...form.value, steps: form.value.steps.filter((x) => x && x.trim()) };
  const opts = {
    preserveScroll: true,
    onSuccess: () => { dialog.value = false; flash.value = 'Protocolo guardado.'; },
    onError: (e) => { errors.value = e; },
  };
  editing.value ? router.put(`/catalogs/ris/protocolos/${editing.value.id}`, data, opts) : router.post('/catalogs/ris/protocolos', data, opts);
}
const typeName = (id) => props.studyTypes.find((t) => t.id === id)?.name ?? '';
const consentLabel = (v) => props.consentTypes.find((c) => c.value === v)?.label ?? '';
const freeTypes = computed(() => props.studyTypes.filter((t) => !props.protocols.some((p) => p.study_type_id === t.id && p.id !== editing.value?.id)));

// ── Salas ──
const roomDialog = ref(false);
const roomEditing = ref(null);
const roomTypes = ref([]);
function openRoom(r) { roomEditing.value = r; roomTypes.value = [...r.study_type_ids]; roomDialog.value = true; }
const typesForRoom = computed(() => props.studyTypes.filter((t) => !roomEditing.value?.modality_id || t.modality_id === roomEditing.value.modality_id));
function saveRoom() {
  router.put(`/catalogs/ris/salas/${roomEditing.value.id}`, { study_type_ids: roomTypes.value }, {
    preserveScroll: true,
    onSuccess: () => { roomDialog.value = false; flash.value = 'Sala actualizada.'; },
  });
}
const roomSummary = (r) => (r.study_type_ids.length
  ? r.study_type_ids.map(typeName).filter(Boolean).join(', ')
  : `Todos los de su modalidad${r.modality ? ' (' + r.modality + ')' : ''}`);
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-[1200px] space-y-6">
      <div v-if="flash" class="flex items-start gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700" role="status">
        <CheckCircle2 class="mt-0.5 h-4 w-4 shrink-0" /> <span>{{ flash }}</span>
      </div>

      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <Link href="/catalogs" class="mb-1 inline-flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground"><ArrowLeft class="h-3.5 w-3.5" /> Catálogos</Link>
          <h1 class="text-xl font-semibold text-foreground">Protocolos y salas</h1>
          <p class="mt-1 text-sm text-muted-foreground">Qué preparación, consentimiento y pasos lleva cada estudio, y qué estudios hace cada sala.</p>
        </div>
        <Button variant="primary" @click="openNew"><Plus class="h-4 w-4" /> Nuevo protocolo</Button>
      </div>

      <Card>
        <CardContent class="p-0">
          <div class="flex items-center gap-2 border-b border-border px-4 py-3">
            <ListChecks class="h-[18px] w-[18px] text-primary" />
            <h2 class="text-sm font-semibold text-foreground">Protocolos de estudio</h2>
          </div>
          <div class="overflow-x-auto">
            <table class="w-full border-collapse">
              <thead>
                <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                  <th class="px-3 py-2 font-medium">Estudio</th>
                  <th class="px-3 py-2 font-medium">Protocolo</th>
                  <th class="px-3 py-2 font-medium">Consentimiento</th>
                  <th class="px-3 py-2 text-right font-medium">Pasos</th>
                  <th class="px-3 py-2 text-right font-medium">Etiquetas</th>
                  <th class="px-3 py-2 font-medium">Estado</th>
                  <th class="px-3 py-2"></th>
                </tr>
              </thead>
              <tbody>
                <tr v-if="!protocols.length"><td colspan="7" class="px-3 py-8 text-center text-sm text-muted-foreground">Sin protocolos todavía.</td></tr>
                <tr v-for="p in protocols" :key="p.id" class="border-b border-border/60 text-sm">
                  <td class="px-3 py-2">{{ p.study_type?.name }}</td>
                  <td class="px-3 py-2 font-medium text-foreground">{{ p.name }} <Badge v-if="p.requires_contrast" tone="amber" class="ml-1">Contraste</Badge></td>
                  <td class="px-3 py-2 text-xs text-muted-foreground">{{ consentLabel(p.consent_type) || 'No pide' }}</td>
                  <td class="px-3 py-2 text-right font-mono tabular-nums">{{ p.steps?.length || 0 }}</td>
                  <td class="px-3 py-2 text-right font-mono tabular-nums">{{ p.label_copies }}</td>
                  <td class="px-3 py-2"><Badge :tone="p.active ? 'emerald' : 'neutral'">{{ p.active ? 'Activo' : 'Inactivo' }}</Badge></td>
                  <td class="px-3 py-2 text-right"><Button variant="ghost" size="sm" @click="openEdit(p)"><Pencil class="h-3.5 w-3.5" /> Editar</Button></td>
                </tr>
              </tbody>
            </table>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardContent class="p-0">
          <div class="flex items-center gap-2 border-b border-border px-4 py-3">
            <DoorOpen class="h-[18px] w-[18px] text-primary" />
            <h2 class="text-sm font-semibold text-foreground">Salas y tipos de estudio</h2>
          </div>
          <ul class="divide-y divide-border">
            <li v-for="r in rooms" :key="r.id" class="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 text-sm">
              <div>
                <span class="font-medium text-foreground">{{ r.title }}</span>
                <span class="ml-2 text-xs text-muted-foreground">{{ r.branch }} · {{ r.modality || 'sin modalidad' }}</span>
                <div class="text-xs text-muted-foreground">{{ roomSummary(r) }}</div>
              </div>
              <Button v-if="canRooms" variant="ghost" size="sm" @click="openRoom(r)"><Pencil class="h-3.5 w-3.5" /> Estudios</Button>
            </li>
            <li v-if="!rooms.length" class="px-4 py-6 text-center text-sm text-muted-foreground">Sin salas activas.</li>
          </ul>
        </CardContent>
      </Card>
    </div>

    <!-- Protocolo -->
    <Dialog v-model:open="dialog" variant="modal" :title="editing ? 'Editar protocolo' : 'Nuevo protocolo'" content-class="max-w-2xl">
      <form class="flex min-h-0 flex-col" @submit.prevent="save">
        <div class="shrink-0 border-b border-border px-5 py-4 pr-12">
          <h2 class="text-base font-semibold text-foreground">{{ editing ? 'Editar protocolo' : 'Nuevo protocolo' }}</h2>
        </div>
        <div class="min-h-0 flex-1 space-y-3 overflow-y-auto px-5 py-4">
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <div class="space-y-1">
              <Label>Tipo de estudio*</Label>
              <Select v-model="form.study_type_id">
                <option :value="null">Elegir…</option>
                <option v-for="t in freeTypes" :key="t.id" :value="t.id">{{ t.name }}</option>
              </Select>
              <p v-if="errors.study_type_id" class="text-xs text-rose-600">{{ errors.study_type_id }}</p>
            </div>
            <div class="space-y-1">
              <Label for="pr-name">Nombre del protocolo*</Label>
              <Input id="pr-name" v-model="form.name" required />
              <p v-if="errors.name" class="text-xs text-rose-600">{{ errors.name }}</p>
            </div>
          </div>
          <div class="space-y-1"><Label for="pr-prep">Preparación del paciente</Label><Textarea id="pr-prep" v-model="form.preparation" rows="2" /></div>
          <div class="space-y-1"><Label for="pr-tech">Técnica</Label><Textarea id="pr-tech" v-model="form.technique" rows="2" /></div>
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <label class="flex items-center gap-2 text-sm"><input v-model="form.requires_contrast" type="checkbox" class="h-4 w-4 accent-teal-600" /> Lleva medio de contraste</label>
            <div class="space-y-1">
              <Label>Consentimiento</Label>
              <Select v-model="form.consent_type">
                <option :value="null">No pide</option>
                <option v-for="c in consentTypes" :key="c.value" :value="c.value">{{ c.label }}</option>
              </Select>
            </div>
            <div class="space-y-1"><Label for="pr-copies">Copias de etiqueta</Label><Input id="pr-copies" v-model="form.label_copies" type="number" min="1" max="10" /></div>
          </div>
          <div v-if="form.consent_type" class="space-y-1"><Label for="pr-ctext">Texto del consentimiento</Label><Textarea id="pr-ctext" v-model="form.consent_text" rows="4" /></div>
          <div class="space-y-1">
            <Label>Pasos del técnico (se marcan antes de terminar)</Label>
            <div v-for="(st, i) in form.steps" :key="i" class="flex gap-2">
              <Input v-model="form.steps[i]" :aria-label="`Paso ${i + 1}`" />
              <Button variant="ghost" size="icon" type="button" :aria-label="`Quitar paso ${i + 1}`" @click="form.steps.splice(i, 1)"><Trash2 class="h-4 w-4" /></Button>
            </div>
            <Button variant="secondary" size="sm" type="button" @click="form.steps.push('')"><Plus class="h-4 w-4" /> Paso</Button>
          </div>
          <label class="flex items-center gap-2 text-sm"><input v-model="form.active" type="checkbox" class="h-4 w-4 accent-teal-600" /> Activo</label>
          <div v-if="Object.keys(errors).length" class="flex items-start gap-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700" role="alert">
            <AlertTriangle class="mt-0.5 h-3.5 w-3.5 shrink-0" /> <span>{{ Object.values(errors).join(' ') }}</span>
          </div>
        </div>
        <div class="flex shrink-0 justify-end gap-2 border-t border-border px-5 py-3">
          <Button variant="secondary" type="button" @click="dialog = false">Cancelar</Button>
          <Button variant="primary" type="submit">Guardar</Button>
        </div>
      </form>
    </Dialog>

    <!-- Sala -->
    <Dialog v-model:open="roomDialog" variant="modal" title="Estudios de la sala" content-class="max-w-lg">
      <div class="flex min-h-0 flex-col">
        <div class="shrink-0 border-b border-border px-5 py-4 pr-12">
          <h2 class="text-base font-semibold text-foreground">Estudios de la sala {{ roomEditing?.title }}</h2>
          <p class="text-xs text-muted-foreground">Sin ninguno marcado, la sala hace todos los de su modalidad.</p>
        </div>
        <ul class="min-h-0 flex-1 space-y-1 overflow-y-auto px-5 py-4">
          <li v-for="t in typesForRoom" :key="t.id">
            <label class="flex items-center gap-2 text-sm"><input v-model="roomTypes" type="checkbox" :value="t.id" class="h-4 w-4 accent-teal-600" /> {{ t.name }}</label>
          </li>
        </ul>
        <div class="flex shrink-0 justify-end gap-2 border-t border-border px-5 py-3">
          <Button variant="secondary" @click="roomDialog = false">Cancelar</Button>
          <Button variant="primary" @click="saveRoom">Guardar</Button>
        </div>
      </div>
    </Dialog>
  </AppLayout>
</template>
