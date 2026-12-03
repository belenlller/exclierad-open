<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { FileStack, Plus, Save, Trash2 } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import InformesNav from '@/Components/Informes/InformesNav.vue';
import TemplateTree from '@/Components/Informes/TemplateTree.vue';
import CodePicker from '@/Components/Informes/CodePicker.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';
import { Select } from '@/Components/ui/select';
import { requestJson } from '@/lib/http';
import { confirmDialog } from '@/composables/useDialogs';

// Plantillas y frases (cédula 117, 124 y 125): cada médico administra las suyas sin administrador,
// las ordena en carpetas, decide si son públicas y les liga códigos. Las institucionales, el Admin.
// Abajo, quien gestiona catálogos decide qué servicios llevan doble lectura (127).
const props = defineProps({
  canWrite: Boolean,
  isAdmin: Boolean,
  canConfigure: Boolean,
  studyTypes: { type: Array, default: () => [] },
  forms: { type: Array, default: () => [] },
});

const templates = ref([]);
const selected = ref(null);
const errors = ref({});
const message = ref('');
const blank = () => ({ id: null, name: '', folder: '', kind: 'plantilla', scope: 'personal', is_public: false, is_normal: false, study_type_id: '', tecnica: '', body: '', impresion: '', codes: [], form_definition_id: '' });
const form = reactive(blank());

async function load() {
  const res = await requestJson('/report-templates');
  templates.value = res.ok ? res.data.templates : [];
}
onMounted(load);

const editable = computed(() => props.canWrite && (!form.id || (selected.value && (selected.value.mine || (props.isAdmin && selected.value.scope === 'global')))));
function pick(t) {
  selected.value = t;
  Object.assign(form, blank(), { ...t, folder: t.folder || '', study_type_id: t.study_type_id || '', form_definition_id: t.form_definition_id || '', codes: t.codes || [] });
  errors.value = {}; message.value = '';
}
function create(kind) {
  selected.value = null;
  Object.assign(form, blank(), { kind });
  errors.value = {}; message.value = '';
}
async function save() {
  const body = { ...form, study_type_id: form.study_type_id || null, form_definition_id: form.form_definition_id || null, folder: form.folder || null };
  const res = await requestJson(form.id ? `/report-templates/${form.id}` : '/report-templates', { method: form.id ? 'PUT' : 'POST', body });
  errors.value = res.errors || {};
  message.value = res.ok ? 'Guardado.' : (res.message || 'No se pudo guardar.');
  if (res.ok) {
    await load();
    const id = res.data?.template?.id;
    const t = templates.value.find((x) => x.id === id);
    if (t) pick(t);
    message.value = 'Guardado.';
  }
}
async function remove() {
  if (!form.id || !(await confirmDialog({ title: 'Eliminar', message: `¿Eliminar «${form.name}»?`, confirmText: 'Eliminar' }))) return;
  const res = await requestJson(`/report-templates/${form.id}`, { method: 'DELETE' });
  if (res.ok) { await load(); create('plantilla'); }
  else message.value = res.message;
}
// Matriz 2, renglón 60: cuántas firmas pide el informe de cada servicio.
function setLevels(t, levels) {
  router.post('/informes/firmas-por-servicio', { study_type_id: t.id, levels: Number(levels) }, { preserveScroll: true });
}
function toggleDouble(t) {
  router.post('/informes/doble-lectura', { study_type_id: t.id, enabled: !t.double_reading }, { preserveScroll: true });
}
</script>

<template>
  <Head title="Plantillas y frases" />
  <AppLayout>
    <div class="mx-auto max-w-[1280px] space-y-5">
      <div>
        <h1 class="flex items-center gap-2 text-lg font-semibold text-foreground"><FileStack class="h-5 w-5" /> Informes</h1>
        <p class="text-sm text-muted-foreground">Cada médico administra sus plantillas y frases, las ordena en carpetas y decide si las comparte.</p>
      </div>
      <InformesNav />

      <div class="grid gap-5 lg:grid-cols-[320px_1fr]">
        <Card>
          <CardContent class="space-y-3 pt-4">
            <div v-if="canWrite" class="flex gap-2">
              <Button size="sm" @click="create('plantilla')"><Plus class="h-3.5 w-3.5" /> Plantilla</Button>
              <Button size="sm" variant="secondary" @click="create('frase')"><Plus class="h-3.5 w-3.5" /> Frase</Button>
            </div>
            <TemplateTree :templates="templates" :selected-id="selected?.id ?? null" @select="pick" />
          </CardContent>
        </Card>

        <Card>
          <CardContent class="space-y-4 pt-4">
            <p v-if="!canWrite" class="text-sm text-muted-foreground">Tu perfil consulta las plantillas; las redacta el médico.</p>
            <p v-if="selected && !editable" class="rounded-md border border-border bg-muted/30 px-3 py-2 text-xs text-muted-foreground">
              {{ selected.scope === 'global' ? 'Plantilla institucional: la edita el Administrador.' : `Plantilla pública de ${selected.owner}: solo su autor la edita.` }}
            </p>
            <div class="grid gap-3 sm:grid-cols-2">
              <div><Label class="mb-1 block text-xs">Nombre</Label><Input v-model="form.name" :disabled="!editable" maxlength="255" /><p v-if="errors.name" class="text-xs text-rose-600">{{ errors.name }}</p></div>
              <div><Label class="mb-1 block text-xs">Carpeta</Label><Input v-model="form.folder" :disabled="!editable" placeholder="Mama/Tamizaje" /><p v-if="errors.folder" class="text-xs text-rose-600">{{ errors.folder }}</p></div>
              <div>
                <Label class="mb-1 block text-xs">Tipo</Label>
                <Select v-model="form.kind" :disabled="!editable"><option value="plantilla">Plantilla de reporte</option><option value="frase">Frase</option></Select>
              </div>
              <div>
                <Label class="mb-1 block text-xs">Servicio</Label>
                <Select v-model="form.study_type_id" :disabled="!editable"><option value="">Cualquiera</option><option v-for="s in studyTypes" :key="s.id" :value="s.id">{{ s.name }}</option></Select>
              </div>
              <div class="flex items-center gap-4 sm:col-span-2">
                <label v-if="isAdmin" class="inline-flex items-center gap-2 text-sm"><input v-model="form.scope" type="radio" value="global" :disabled="!editable || !!form.id" /> Institucional</label>
                <label class="inline-flex items-center gap-2 text-sm"><input v-model="form.scope" type="radio" value="personal" :disabled="!editable || !!form.id" /> Mía</label>
                <label v-if="form.scope === 'personal'" class="inline-flex items-center gap-2 text-sm"><input v-model="form.is_public" type="checkbox" :disabled="!editable" /> Pública (la pueden usar mis colegas)</label>
                <!-- Matriz 2, renglón 63 -->
                <label v-if="form.kind === 'plantilla'" class="inline-flex items-center gap-2 text-sm"><input v-model="form.is_normal" type="checkbox" :disabled="!editable" /> Informe normal (botón de un clic en el editor de su servicio)</label>
              </div>
            </div>
            <template v-if="form.kind === 'plantilla'">
              <div><Label class="mb-1 block text-xs">Técnica</Label><Textarea v-model="form.tecnica" rows="2" :disabled="!editable" /></div>
              <div><Label class="mb-1 block text-xs">Hallazgos</Label><Textarea v-model="form.body" rows="8" :disabled="!editable" class="font-mono text-sm" /></div>
              <div><Label class="mb-1 block text-xs">Impresión diagnóstica</Label><Textarea v-model="form.impresion" rows="3" :disabled="!editable" /></div>
              <div>
                <Label class="mb-1 block text-xs">Plantilla estructurada (DICOM SR)</Label>
                <Select v-model="form.form_definition_id" :disabled="!editable"><option value="">Ninguna</option><option v-for="f in forms" :key="f.id" :value="f.id">{{ f.name }}</option></Select>
              </div>
            </template>
            <div v-else><Label class="mb-1 block text-xs">Texto de la frase</Label><Textarea v-model="form.body" rows="4" :disabled="!editable" /></div>
            <div><Label class="mb-1 block text-xs">Clasificación ligada (BI-RADS, CIE-10, ACR)</Label><CodePicker v-model="form.codes" :disabled="!editable" /></div>
            <div v-if="editable" class="flex items-center gap-2">
              <Button :disabled="!form.name.trim()" @click="save"><Save class="h-4 w-4" /> Guardar</Button>
              <Button v-if="form.id" variant="ghost" class="text-rose-600 hover:bg-rose-50" @click="remove"><Trash2 class="h-4 w-4" /> Eliminar</Button>
              <span class="text-xs text-muted-foreground" role="status">{{ message }}</span>
            </div>
          </CardContent>
        </Card>
      </div>

      <Card v-if="canConfigure">
        <CardContent class="space-y-3 pt-4">
          <div>
            <h2 class="text-sm font-semibold text-foreground">Doble lectura</h2>
            <p class="text-xs text-muted-foreground">El reporte de estos servicios no se firma hasta tener dos lecturas BI-RADS concordantes o la validación de un tercer médico.</p>
          </div>
          <div class="grid gap-1 sm:grid-cols-2 lg:grid-cols-3">
            <label v-for="t in studyTypes.filter((x) => x.is_interpretable !== false)" :key="t.id" class="inline-flex items-center gap-2 text-sm">
              <input type="checkbox" :checked="t.double_reading" @change="toggleDouble(t)" /> {{ t.name }}
            </label>
          </div>
        </CardContent>
      </Card>

      <Card v-if="canConfigure">
        <CardContent class="space-y-3 pt-4">
          <div>
            <h2 class="text-sm font-semibold text-foreground">Firmas del informe por servicio</h2>
            <p class="text-xs text-muted-foreground">
              Una firma: aprueba el médico. Dos: firma quien elabora y aprueba otro médico. Tres: elabora, revisa un médico con
              perfil de firma y aprueba un radiólogo maestro. Corregir un informe pide las firmas de nuevo.
            </p>
          </div>
          <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
            <label v-for="t in studyTypes.filter((x) => x.is_interpretable !== false)" :key="t.id" class="flex items-center justify-between gap-2 text-sm">
              <span class="truncate">{{ t.name }}</span>
              <Select :model-value="String(t.report_signature_levels || 1)" class="h-8 w-28 text-xs" :aria-label="`Firmas de ${t.name}`" @update:model-value="(v) => setLevels(t, v)">
                <option value="1">1 firma</option>
                <option value="2">2 firmas</option>
                <option value="3">3 firmas</option>
              </Select>
            </label>
          </div>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
