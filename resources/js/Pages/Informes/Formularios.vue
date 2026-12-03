<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { FileStack, Plus, Save, ArrowUp, ArrowDown, Trash2, Eye } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import InformesNav from '@/Components/Informes/InformesNav.vue';
import FormRenderer from '@/Components/Informes/FormRenderer.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';

// Generador de formularios (cédula 138 y 139): el usuario arma vistas con texto, número, cálculo,
// vocabularios propios y mapas anatómicos anotables. Un formulario es cuestionario de paciente (103)
// o plantilla estructurada por examen (120), que se exporta a DICOM SR.
const props = defineProps({
  forms: { type: Array, default: () => [] },
  vocabularies: { type: Array, default: () => [] },
  studyTypes: { type: Array, default: () => [] },
  types: Object,
  maps: Object,
  purposes: Object,
});
const page = usePage();
const errors = computed(() => page.props.errors || {});

const blank = () => ({ id: null, name: '', purpose: 'estructurada', study_type_id: '', active: true, fields: [] });
const form = reactive(blank());
const preview = ref({});
const editing = ref(false);

function edit(f) {
  Object.assign(form, blank(), JSON.parse(JSON.stringify(f)), { study_type_id: f.study_type_id || '' });
  preview.value = {}; editing.value = true;
}
function create() { Object.assign(form, blank()); preview.value = {}; editing.value = true; }
const slug = (s) => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').replace(/^(\d)/, 'c_$1').slice(0, 40);
function addField(type) {
  const n = form.fields.length + 1;
  form.fields.push({ key: `campo_${n}`, label: '', type, required: false, unit: '', min: null, max: null, expression: '', vocabulary_id: '', options: [], map: 'cuerpo' });
}
function labelChanged(f) {
  if (/^campo_\d+$/.test(f.key) && f.label) f.key = slug(f.label) || f.key;
}
function move(i, d) {
  const j = i + d;
  if (j < 0 || j >= form.fields.length) return;
  const arr = form.fields; [arr[i], arr[j]] = [arr[j], arr[i]];
}
function optionsText(f) { return (f.options || []).map((o) => `${o.code}=${o.label}`).join('\n'); }
function setOptions(f, text) {
  f.options = text.split('\n').map((l) => l.trim()).filter(Boolean).map((l) => {
    const [code, ...rest] = l.split('=');
    return { code: code.trim(), label: (rest.join('=') || code).trim() };
  });
}
// Opciones resueltas para la vista previa.
const previewFields = computed(() => form.fields.map((f) => ({
  ...f,
  resolved_options: f.vocabulary_id ? (props.vocabularies.find((v) => v.id === Number(f.vocabulary_id))?.items || []) : f.options,
})));
function save() {
  const payload = { ...form, study_type_id: form.study_type_id || null };
  const opts = { preserveScroll: true, onSuccess: () => { editing.value = false; } };
  if (form.id) router.put(`/informes/formularios/${form.id}`, payload, opts);
  else router.post('/informes/formularios', payload, opts);
}

// Vocabularios propios.
const vocab = reactive({ id: null, name: '', coding_scheme: '99LOCAL', text: '' });
function editVocab(v) { Object.assign(vocab, { id: v.id, name: v.name, coding_scheme: v.coding_scheme, text: v.items.map((i) => `${i.code}=${i.label}`).join('\n') }); }
function saveVocab() {
  const items = vocab.text.split('\n').map((l) => l.trim()).filter(Boolean).map((l) => { const [c, ...r] = l.split('='); return { code: c.trim(), label: (r.join('=') || c).trim() }; });
  router.post('/informes/vocabularios', { id: vocab.id, name: vocab.name, coding_scheme: vocab.coding_scheme, items }, {
    preserveScroll: true, onSuccess: () => Object.assign(vocab, { id: null, name: '', coding_scheme: '99LOCAL', text: '' }),
  });
}
const inputCls = 'h-8 w-full rounded-md border border-input bg-card px-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring';
</script>

<template>
  <Head title="Generador de formularios" />
  <AppLayout>
    <div class="mx-auto max-w-[1280px] space-y-5">
      <div>
        <h1 class="flex items-center gap-2 text-lg font-semibold text-foreground"><FileStack class="h-5 w-5" /> Informes</h1>
        <p class="text-sm text-muted-foreground">Formularios propios: cuestionarios para el paciente y plantillas estructuradas por examen.</p>
      </div>
      <InformesNav />
      <p v-if="page.props.flash?.success || page.props.successMessage" class="text-sm text-[var(--success)]">{{ page.props.flash?.success || page.props.successMessage }}</p>

      <div class="grid gap-5 lg:grid-cols-[300px_1fr]">
        <Card>
          <CardContent class="space-y-3 pt-4">
            <Button size="sm" @click="create"><Plus class="h-3.5 w-3.5" /> Formulario nuevo</Button>
            <ul class="space-y-1 text-sm">
              <li v-for="f in forms" :key="f.id">
                <button type="button" class="flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-left hover:bg-muted" @click="edit(f)">
                  <span class="truncate">{{ f.name }}</span>
                  <Badge :tone="f.purpose === 'cuestionario' ? 'sky' : 'teal'" class="ml-auto shrink-0">{{ f.purpose === 'cuestionario' ? 'Cuestionario' : 'Estructurada' }}</Badge>
                  <Badge v-if="!f.active" tone="neutral">Inactivo</Badge>
                </button>
              </li>
              <li v-if="!forms.length" class="text-xs text-muted-foreground">Aún no hay formularios.</li>
            </ul>
          </CardContent>
        </Card>

        <Card v-if="editing">
          <CardContent class="space-y-4 pt-4">
            <div class="grid gap-3 sm:grid-cols-4">
              <div class="sm:col-span-2"><Label class="mb-1 block text-xs">Nombre</Label><Input v-model="form.name" maxlength="191" /></div>
              <div><Label class="mb-1 block text-xs">Uso</Label><Select v-model="form.purpose"><option v-for="(l, k) in purposes" :key="k" :value="k">{{ l }}</option></Select></div>
              <div><Label class="mb-1 block text-xs">Servicio</Label><Select v-model="form.study_type_id"><option value="">Cualquiera</option><option v-for="s in studyTypes" :key="s.id" :value="s.id">{{ s.name }}</option></Select></div>
              <label class="inline-flex items-center gap-2 text-sm"><input v-model="form.active" type="checkbox" /> Activo</label>
            </div>
            <p v-if="errors.fields" class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">{{ errors.fields }}</p>

            <div class="space-y-2">
              <div v-for="(f, i) in form.fields" :key="i" class="space-y-2 rounded-md border border-border p-3">
                <div class="flex flex-wrap items-center gap-2">
                  <Badge tone="neutral">{{ types[f.type] }}</Badge>
                  <input v-model="f.label" :class="[inputCls, 'max-w-xs']" placeholder="Nombre del campo" @blur="labelChanged(f)" />
                  <input v-model="f.key" :class="[inputCls, 'max-w-[160px] font-mono text-xs']" placeholder="clave" aria-label="Clave del campo" />
                  <label v-if="!['section', 'calc'].includes(f.type)" class="inline-flex items-center gap-1 text-xs"><input v-model="f.required" type="checkbox" /> Obligatorio</label>
                  <span class="ml-auto flex gap-1">
                    <Button size="icon" variant="ghost" :aria-label="`Subir ${f.label}`" @click="move(i, -1)"><ArrowUp class="h-4 w-4" /></Button>
                    <Button size="icon" variant="ghost" :aria-label="`Bajar ${f.label}`" @click="move(i, 1)"><ArrowDown class="h-4 w-4" /></Button>
                    <Button size="icon" variant="ghost" :aria-label="`Quitar ${f.label}`" @click="form.fields.splice(i, 1)"><Trash2 class="h-4 w-4" /></Button>
                  </span>
                </div>
                <div v-if="f.type === 'number'" class="flex flex-wrap gap-2">
                  <input v-model="f.unit" :class="[inputCls, 'max-w-[120px]']" placeholder="Unidad (mm)" />
                  <input v-model.number="f.min" type="number" :class="[inputCls, 'max-w-[110px]']" placeholder="Mínimo" />
                  <input v-model.number="f.max" type="number" :class="[inputCls, 'max-w-[110px]']" placeholder="Máximo" />
                </div>
                <div v-if="f.type === 'calc'" class="flex flex-wrap gap-2">
                  <input v-model="f.expression" :class="[inputCls, 'font-mono']" placeholder="peso / (talla * talla)" />
                  <input v-model="f.unit" :class="[inputCls, 'max-w-[120px]']" placeholder="Unidad" />
                  <p class="w-full text-[11px] text-muted-foreground">Usa claves de campos numéricos anteriores, números, + - * / y paréntesis.</p>
                </div>
                <div v-if="['select', 'multiselect'].includes(f.type)" class="grid gap-2 sm:grid-cols-2">
                  <select v-model="f.vocabulary_id" :class="inputCls" aria-label="Vocabulario">
                    <option value="">Opciones propias (abajo)</option>
                    <option v-for="v in vocabularies" :key="v.id" :value="v.id">Vocabulario: {{ v.name }}</option>
                  </select>
                  <textarea v-if="!f.vocabulary_id" rows="3" class="rounded-md border border-input bg-card px-2 py-1 font-mono text-xs" placeholder="CODIGO=Etiqueta, una por renglón"
                            :value="optionsText(f)" @change="setOptions(f, $event.target.value)" />
                </div>
                <select v-if="f.type === 'anatomy'" v-model="f.map" :class="[inputCls, 'max-w-xs']" aria-label="Mapa anatómico">
                  <option v-for="(l, k) in maps" :key="k" :value="k">{{ l }}</option>
                </select>
              </div>
            </div>
            <div class="flex flex-wrap gap-1.5">
              <Button v-for="(l, k) in types" :key="k" size="sm" variant="secondary" @click="addField(k)"><Plus class="h-3 w-3" /> {{ l }}</Button>
            </div>
            <div class="flex gap-2">
              <Button :disabled="!form.name.trim() || !form.fields.length" @click="save"><Save class="h-4 w-4" /> Guardar formulario</Button>
              <Button variant="ghost" @click="editing = false">Cancelar</Button>
            </div>
            <div class="rounded-md border border-dashed border-border p-4">
              <p class="mb-3 flex items-center gap-1.5 text-xs font-medium text-muted-foreground"><Eye class="h-3.5 w-3.5" /> Vista previa</p>
              <FormRenderer v-model="preview" :fields="previewFields" />
            </div>
          </CardContent>
        </Card>
        <Card v-else><CardContent class="pt-4 text-sm text-muted-foreground">Elige un formulario o crea uno nuevo.</CardContent></Card>
      </div>

      <Card>
        <CardContent class="space-y-3 pt-4">
          <h2 class="text-sm font-semibold text-foreground">Vocabularios propios</h2>
          <p class="text-xs text-muted-foreground">Listas codificadas que usan los campos de selección. El designador viaja en el SR como esquema de codificación.</p>
          <div class="flex flex-wrap gap-2">
            <button v-for="v in vocabularies" :key="v.id" type="button" class="rounded-md border border-border px-2 py-1 text-xs hover:bg-muted" @click="editVocab(v)">
              {{ v.name }} <span class="font-mono text-muted-foreground">{{ v.coding_scheme }}</span> · {{ v.items.length }}
            </button>
          </div>
          <div class="grid gap-2 sm:grid-cols-[1fr_160px]">
            <Input v-model="vocab.name" placeholder="Nombre del vocabulario" />
            <Input v-model="vocab.coding_scheme" placeholder="99LOCAL" class="font-mono" />
            <textarea v-model="vocab.text" rows="4" class="rounded-md border border-input bg-card px-2 py-1 font-mono text-xs sm:col-span-2" placeholder="CODIGO=Etiqueta, una por renglón" />
          </div>
          <p v-if="errors.items || errors.coding_scheme" class="text-xs text-rose-600">{{ errors.items || errors.coding_scheme }}</p>
          <Button size="sm" :disabled="!vocab.name.trim() || !vocab.text.trim()" @click="saveVocab"><Save class="h-3.5 w-3.5" /> {{ vocab.id ? 'Actualizar vocabulario' : 'Guardar vocabulario' }}</Button>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
