<script setup>
// Expediente clínico del paciente (multimodal):
// Resumen (alergias/antecedentes) · Notas NOM-004 versionadas con autoguardado ·
// Laboratorio e Imagen con adjuntos · Historial de estudios.
import { ref, computed } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
import { Tabs, TabsList, TabsTrigger, TabsContent } from '@/Components/ui/tabs';
import {
  ArrowLeft, User, FileText, Paperclip, ClipboardList, Plus, Trash2,
  CheckCircle2, Lock, History, Upload, Download, AlertTriangle, Save,
  GitMerge, Undo2, ScanLine, ShieldCheck, ShieldAlert,
} from 'lucide-vue-next';
import { useAutosave } from '@/composables/useAutosave';
import { requestJson } from '@/lib/http';
import { alertDialog } from '@/composables/useDialogs';
import { useTerms } from '@/composables/useTerms';
import MergeDialog from '@/Components/Patients/MergeDialog.vue';
// Caja (feat/caja): estado de cuenta de cliente frecuente.
import LoyaltyStatement from '@/Components/Caja/LoyaltyStatement.vue';
import { CreditCard } from 'lucide-vue-next';
// Hemodiálisis (solo con la bandera de instancia): historial de sesiones.
import { Droplets, Printer } from 'lucide-vue-next';
// PACS: visor y expediente radiológico.
import { Image as ImageIcon, Images } from 'lucide-vue-next';

const props = defineProps({
  pacs: { type: Object, default: () => ({ can_view: false, count: 0 }) },
  patient: Object,
  noteTypes: Object,       // {clave: etiqueta}
  newNoteTypes: { type: Object, default: null }, // los que se ofrecen al crear (terminología, BM-06)
  antecedentTypes: Object,
  fileKinds: Object,
  canWriteNotes: Boolean,
  successMessage: String,
  // Unificación de expedientes duplicados.
  canMerge: Boolean,
  merges: { type: Array, default: () => [] },
  aliasNotice: { type: Number, default: null }, // número de alias por el que se llegó aquí
  // Sello de cada nota finalizada: { [id]: { status, intact, label, seal_hash, reassigned } }.
  noteSeals: { type: Object, default: () => ({}) },
  // Caja (feat/caja): estado de cuenta de cliente frecuente { card, movements, balance }.
  // null = la instancia no usa cliente frecuente (BM-07): sin pestaña.
  loyalty: { type: Object, default: null },
  // Etiqueta de cada estado del estudio { [valor]: etiqueta }.
  statusLabels: { type: Object, default: () => ({}) },
  // Hemodiálisis: { sessions, summary } o null si la instancia no la tiene.
  hemodialysis: { type: Object, default: null },
});

// Hemodiálisis: tono del badge por estado de la nota (nunca solo color: va con su texto).
const hdNoteTone = (state) => ({ cerrada: 'emerald', firmada_enfermeria: 'sky', borrador: 'amber', anterior: 'neutral' }[state] ?? 'neutral');

const activeTab = ref('resumen');
const successVisible = ref(!!props.successMessage);

const fmtDate = (d) => (d ? new Date(d).toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric' }) : '');
const fmtDateTime = (d) => (d ? new Date(d).toLocaleString('es-MX', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '');
const fmtSize = (b) => (b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.round(b / 1024) + ' KB');

// ── Alergias ─────────────────────────────────────────────────────────────────
const allergyForm = ref({ substance: '', severity: '', reaction: '' });
const saveAllergy = () => {
  if (!allergyForm.value.substance) return;
  router.post(`/patients/${props.patient.id}/allergies`, allergyForm.value, {
    preserveScroll: true,
    onSuccess: () => { allergyForm.value = { substance: '', severity: '', reaction: '' }; },
  });
};
const deleteAllergy = (id) => router.delete(`/allergies/${id}`, { preserveScroll: true });

// ── Antecedentes ─────────────────────────────────────────────────────────────
const antecedentForm = ref({ type: 'patologico', description: '' });
const saveAntecedent = () => {
  if (!antecedentForm.value.description) return;
  router.post(`/patients/${props.patient.id}/antecedents`, antecedentForm.value, {
    preserveScroll: true,
    onSuccess: () => { antecedentForm.value.description = ''; },
  });
};
const deleteAntecedent = (id) => router.delete(`/antecedents/${id}`, { preserveScroll: true });

const antecedentsByType = computed(() => {
  const groups = {};
  (props.patient.antecedents || []).forEach((a) => {
    (groups[a.type] ||= []).push(a);
  });
  return groups;
});

// ── Notas clínicas (autoguardado + versionado NOM-004) ───────────────────────
const term = useTerms();
// «Volver» solo a una pantalla que el usuario puede abrir: el médico de hemodiálisis no ve la lista de
// Pacientes (403), así que vuelve a Hemodiálisis; sin ninguna de las dos, no hay botón (BM-16).
const inertiaPage = usePage();
// Borrar alergias y antecedentes: solo Admin y Administrativo (gate `eliminar`); el capturista solo agrega.
const canDelete = computed(() => !!inertiaPage.props.auth?.can?.eliminar);
const views = computed(() => inertiaPage.props.auth?.views ?? {});
const backLink = computed(() => {
  if (views.value['menu.pacientes']) return { href: '/patients', label: 'Pacientes' };
  if (views.value['menu.hemodialisis']) return { href: '/hemodialisis', label: 'Hemodiálisis' };
  return null;
});
const noteForm = ref({ note_id: null, type: 'evolucion', content: '', patient_id: props.patient.id });
const noteSaving = ref(false);
const noteDraft = useAutosave(`expediente.nota.${props.patient.id}`, noteForm);

const startNote = async (type = 'evolucion') => {
  noteDraft.stop();
  noteForm.value = { note_id: null, type, content: '', patient_id: props.patient.id };
  await noteDraft.check((p) => p.patient_id === props.patient.id && (p.content || '').length > 0);
  noteDraft.start();
};
const editNote = (note) => {
  noteDraft.stop();
  noteForm.value = { note_id: note.id, type: note.type, content: note.content, patient_id: props.patient.id };
  noteDraft.start();
};
const saveNote = () => {
  if (!noteForm.value.content) return;
  noteSaving.value = true;
  router.post(`/patients/${props.patient.id}/notes`, noteForm.value, {
    preserveScroll: true,
    onSuccess: () => {
      noteDraft.clear();
      noteForm.value = { note_id: null, type: noteForm.value.type, content: '', patient_id: props.patient.id };
    },
    onFinish: () => { noteSaving.value = false; },
  });
};
const finalizeNote = (note) => router.post(`/clinical-notes/${note.id}/finalize`, {}, { preserveScroll: true });

// Iniciar autosave al montar (por si llega con borrador pendiente).
startNote();

// ── Adjuntos (laboratorio e imagen) ──────────────────────────────────────────
const fileInput = ref(null);
const fileForm = ref({ kind: 'laboratorio', title: '' });
const uploading = ref(false);

const submitFile = () => {
  const file = fileInput.value?.files?.[0];
  if (!file || !fileForm.value.title) return;
  uploading.value = true;
  router.post(`/patients/${props.patient.id}/files`, {
    kind: fileForm.value.kind,
    title: fileForm.value.title,
    file,
  }, {
    forceFormData: true,
    preserveScroll: true,
    onSuccess: () => {
      fileForm.value = { kind: 'laboratorio', title: '' };
      if (fileInput.value) fileInput.value.value = '';
    },
    onFinish: () => { uploading.value = false; },
  });
};
const openFile = (id) => window.open(`/clinical-files/${id}`, '_blank');
// Cédula 5: el adjunto (PDF o imagen) se lleva al PACS como objeto DICOM ligado al paciente y al estudio.
const PACS_MIMES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/gif'];
const canSendToPacs = (f) => !!usePage().props.auth?.can?.ver_imagenes && PACS_MIMES.includes(f.mime);
async function sendToPacs(f) {
  const res = await requestJson(`/medios/adjuntos/${f.id}/pacs`, { method: 'POST' });
  alertDialog(res.ok ? `«${f.title}» quedó en el PACS como objeto DICOM.` : res.message);
}

const filesByKind = (kind) => (props.patient.clinical_files || []).filter((f) => f.kind === kind);

// ── Unificación de expedientes (alias, reversible) ───────────────────────────
const mergeOpen = ref(false);
const activeAliases = computed(() => props.merges.filter((m) => m.role === 'target' && m.is_active));
const revertingId = ref(null);
const revertReason = ref('');
const revertErrors = ref({});
const startRevert = (m) => { revertingId.value = m.id; revertReason.value = ''; revertErrors.value = {}; };
const submitRevert = (m) => {
  router.post(`/patient-merges/${m.id}/revert`, { reason: revertReason.value.trim() }, {
    preserveScroll: true,
    onSuccess: () => { revertingId.value = null; },
    onError: (e) => { revertErrors.value = e || {}; },
  });
};
const pacsTone = (status) => ({ pendiente: 'amber', hecha: 'emerald', cancelada: 'neutral' }[status] ?? 'rose');
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-[1200px] space-y-6">
      <!-- Volver + título -->
      <div class="flex items-center justify-between">
        <Button v-if="backLink" variant="secondary" size="sm" @click="router.get(backLink.href)">
          <ArrowLeft class="h-4 w-4" /> {{ backLink.label }}
        </Button>
        <span v-else />
        <div class="flex items-center gap-3">
          <span class="text-xs text-muted-foreground">Expediente clínico · acceso registrado en bitácora</span>
          <Button v-if="canMerge" variant="secondary" size="sm" @click="mergeOpen = true">
            <GitMerge class="h-4 w-4" /> Unificar
          </Button>
        </div>
      </div>

      <div v-if="successVisible && successMessage" class="flex items-center justify-between gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
        <span class="flex items-center gap-2"><CheckCircle2 class="h-4 w-4" /> {{ successMessage }}</span>
        <button type="button" class="text-emerald-600" @click="successVisible = false">✕</button>
      </div>

      <div v-if="aliasNotice" class="flex items-center gap-2 rounded-md border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-800">
        <GitMerge class="h-4 w-4 shrink-0" />
        El expediente <span class="font-mono tabular-nums">#{{ aliasNotice }}</span> fue unificado; se muestra el expediente vigente
        <span class="font-mono tabular-nums">#{{ patient.id }}</span>.
      </div>

      <!-- Ficha del paciente -->
      <Card class="cr-rise">
        <CardContent class="flex flex-wrap items-center justify-between gap-4">
          <div class="flex items-center gap-4">
            <div class="flex h-14 w-14 items-center justify-center rounded-full bg-primary/10 text-lg font-semibold text-primary">
              {{ (patient.first_name?.[0] ?? '') + (patient.paternal_last_name?.[0] ?? '') }}
            </div>
            <div>
              <h1 class="text-xl font-semibold text-foreground">{{ patient.full_name }}</h1>
              <p class="text-sm text-muted-foreground">
                Expediente <span class="font-mono tabular-nums">#{{ patient.id }}</span>
                · {{ patient.age != null ? patient.age + ' años' : '' }}
                · {{ patient.gender }}
                · <span class="font-mono tabular-nums">{{ fmtDate(patient.birth_date) }}</span>
              </p>
            </div>
          </div>
          <div class="text-right text-sm">
            <p class="font-mono tabular-nums text-foreground">{{ patient.phone_primary }}</p>
            <p class="text-muted-foreground">{{ patient.email || 'Sin correo' }}</p>
          </div>
          <!-- Expedientes unificados en este (sus números viejos llevan aquí) -->
          <div v-if="activeAliases.length" class="w-full rounded-md border border-sky-200 bg-sky-50 px-3 py-2 text-sm text-sky-800">
            <GitMerge class="mr-1 inline h-4 w-4" />
            Concentra los expedientes unificados
            <span v-for="(m, i) in activeAliases" :key="m.id" class="font-mono tabular-nums">{{ i ? ', ' : ' ' }}#{{ m.source.id }}</span>.
          </div>
          <!-- Alergias SIEMPRE visibles (seguridad del paciente) -->
          <div v-if="patient.allergies?.length" class="w-full rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700">
            <AlertTriangle class="mr-1 inline h-4 w-4" />
            <strong>Alergias:</strong> {{ patient.allergies.map(a => a.substance).join(', ') }}
          </div>
        </CardContent>
      </Card>

      <Tabs v-model="activeTab">
        <TabsList>
          <TabsTrigger value="resumen"><User class="h-4 w-4" /> Resumen clínico</TabsTrigger>
          <TabsTrigger value="notas"><FileText class="h-4 w-4" /> Notas</TabsTrigger>
          <TabsTrigger value="adjuntos"><Paperclip class="h-4 w-4" /> {{ term('expediente.tab_adjuntos', 'Laboratorio e Imagen') }}</TabsTrigger>
          <TabsTrigger value="estudios"><ClipboardList class="h-4 w-4" /> {{ term('expediente.tab_estudios', 'Estudios') }}</TabsTrigger>
          <TabsTrigger v-if="hemodialysis" value="hemodialisis"><Droplets class="h-4 w-4" /> Hemodiálisis</TabsTrigger>
          <TabsTrigger v-if="merges.length" value="unificaciones"><GitMerge class="h-4 w-4" /> Unificaciones</TabsTrigger>
          <!-- Caja (feat/caja) -->
          <TabsTrigger v-if="loyalty" value="puntos"><CreditCard class="h-4 w-4" /> Cliente frecuente</TabsTrigger>
        </TabsList>

        <!-- ════ RESUMEN: alergias + antecedentes ════ -->
        <TabsContent value="resumen">
          <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <Card>
              <CardContent class="space-y-3">
                <h3 class="text-sm font-semibold text-foreground">Alergias</h3>
                <div v-for="a in patient.allergies" :key="a.id" class="flex items-center justify-between rounded-md border border-rose-100 bg-rose-50/60 px-3 py-1.5 text-sm">
                  <span class="text-rose-800">
                    <strong>{{ a.substance }}</strong>
                    <span v-if="a.severity" class="text-xs"> · {{ a.severity }}</span>
                    <span v-if="a.reaction" class="text-xs text-rose-600"> · {{ a.reaction }}</span>
                  </span>
                  <button v-if="canDelete" type="button" class="rounded p-0.5 text-rose-400 hover:text-rose-700" @click="deleteAllergy(a.id)">
                    <Trash2 class="h-3.5 w-3.5" />
                  </button>
                </div>
                <p v-if="!patient.allergies?.length" class="text-xs text-muted-foreground">Sin alergias registradas.</p>
                <div class="grid grid-cols-1 gap-2 border-t border-border pt-3 sm:grid-cols-3">
                  <Input v-model="allergyForm.substance" placeholder="Sustancia *" />
                  <Select v-model="allergyForm.severity">
                    <option value="">Severidad…</option>
                    <option value="leve">Leve</option>
                    <option value="moderada">Moderada</option>
                    <option value="grave">Grave</option>
                  </Select>
                  <Input v-model="allergyForm.reaction" placeholder="Reacción" />
                </div>
                <Button variant="secondary" size="sm" :disabled="!allergyForm.substance" @click="saveAllergy">
                  <Plus class="h-3.5 w-3.5" /> Agregar alergia
                </Button>
              </CardContent>
            </Card>

            <Card>
              <CardContent class="space-y-3">
                <h3 class="text-sm font-semibold text-foreground">Antecedentes</h3>
                <div v-for="(label, type) in antecedentTypes" :key="type">
                  <template v-if="antecedentsByType[type]?.length">
                    <p class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">{{ label }}</p>
                    <div v-for="ant in antecedentsByType[type]" :key="ant.id" class="mb-1 flex items-start justify-between gap-2 rounded-md border border-border bg-muted/40 px-3 py-1.5 text-sm">
                      <span class="text-foreground">{{ ant.description }}</span>
                      <button v-if="canDelete" type="button" class="rounded p-0.5 text-muted-foreground hover:text-rose-600" @click="deleteAntecedent(ant.id)">
                        <Trash2 class="h-3.5 w-3.5" />
                      </button>
                    </div>
                  </template>
                </div>
                <p v-if="!patient.antecedents?.length" class="text-xs text-muted-foreground">Sin antecedentes registrados.</p>
                <div class="space-y-2 border-t border-border pt-3">
                  <Select v-model="antecedentForm.type">
                    <option v-for="(label, type) in antecedentTypes" :key="type" :value="type">{{ label }}</option>
                  </Select>
                  <Textarea v-model="antecedentForm.description" rows="2" placeholder="Descripción del antecedente…" />
                  <Button variant="secondary" size="sm" :disabled="!antecedentForm.description" @click="saveAntecedent">
                    <Plus class="h-3.5 w-3.5" /> Agregar antecedente
                  </Button>
                </div>
              </CardContent>
            </Card>
          </div>
        </TabsContent>

        <!-- ════ NOTAS NOM-004 ════ -->
        <TabsContent value="notas">
          <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <!-- Editor (solo médicos/admin) -->
            <Card v-if="canWriteNotes">
              <CardContent class="space-y-3">
                <div class="flex items-center justify-between">
                  <h3 class="text-sm font-semibold text-foreground">
                    {{ noteForm.note_id ? 'Editar nota' : 'Nueva nota' }}
                  </h3>
                  <span v-if="noteDraft.lastSavedAt.value" class="text-[11px] text-muted-foreground">
                    Autoguardado {{ noteDraft.lastSavedAt.value.toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' }) }}
                  </span>
                </div>

                <div
                  v-if="noteDraft.restoreAvailable.value"
                  class="flex items-center justify-between gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-700"
                >
                  <span class="flex items-center gap-1.5"><History class="h-3.5 w-3.5" /> Hay una nota sin guardar.</span>
                  <span class="flex gap-2">
                    <button type="button" class="font-medium underline" @click="noteDraft.restore()">Recuperar</button>
                    <button type="button" class="text-amber-600/80" @click="noteDraft.discard()">Descartar</button>
                  </span>
                </div>

                <Select v-model="noteForm.type" :disabled="!!noteForm.note_id">
                  <option v-for="(label, type) in (noteForm.note_id ? noteTypes : (newNoteTypes ?? noteTypes))" :key="type" :value="type">{{ label }}</option>
                </Select>
                <Textarea
                  v-model="noteForm.content"
                  rows="14"
                  class="min-h-[280px] font-mono text-sm leading-relaxed"
                  placeholder="Contenido de la nota clínica…"
                />
                <div class="flex gap-2">
                  <Button variant="primary" :disabled="!noteForm.content || noteSaving" @click="saveNote">
                    <Save class="h-4 w-4" /> {{ noteSaving ? 'Guardando…' : 'Guardar nota' }}
                  </Button>
                  <Button v-if="noteForm.note_id" variant="secondary" @click="startNote(noteForm.type)">Cancelar edición</Button>
                </div>
              </CardContent>
            </Card>
            <Card v-else>
              <CardContent class="py-10 text-center text-sm text-muted-foreground">
                Las notas clínicas solo pueden ser escritas por el personal médico.
              </CardContent>
            </Card>

            <!-- Lista de notas vigentes -->
            <Card>
              <CardContent class="space-y-2">
                <h3 class="text-sm font-semibold text-foreground">Notas del expediente</h3>
                <div
                  v-for="note in patient.clinical_notes"
                  :key="note.id"
                  class="rounded-md border border-border bg-card p-3"
                >
                  <div class="mb-1 flex items-center justify-between gap-2">
                    <Badge tone="teal">{{ noteTypes[note.type] ?? note.type }}</Badge>
                    <span class="flex items-center gap-2 text-xs text-muted-foreground">
                      <span class="font-mono tabular-nums">v{{ note.version }}</span>
                      <Badge v-if="note.finalized_at" tone="neutral" class="gap-1"><Lock class="h-3 w-3" /> Finalizada</Badge>
                      <Badge v-else tone="amber">Borrador</Badge>
                    </span>
                  </div>
                  <!-- Sello NOM-004: íntegro (también si se reasignó por unificación) o alterado. -->
                  <p
                    v-if="noteSeals[note.id] && noteSeals[note.id].intact !== null"
                    class="mb-1 flex items-center gap-1 text-[11px]"
                    :class="noteSeals[note.id].intact ? 'text-emerald-700' : 'font-medium text-rose-700'"
                  >
                    <ShieldCheck v-if="noteSeals[note.id].intact" class="h-3.5 w-3.5 shrink-0" />
                    <ShieldAlert v-else class="h-3.5 w-3.5 shrink-0" />
                    Sello: {{ noteSeals[note.id].label }}
                    <span class="font-mono text-muted-foreground">· {{ noteSeals[note.id].seal_hash?.slice(0, 12).toUpperCase() }}</span>
                  </p>
                  <p class="whitespace-pre-line text-sm text-foreground" style="max-height: 7.5rem; overflow: hidden;">{{ note.content }}</p>
                  <div class="mt-2 flex items-center justify-between border-t border-border/60 pt-2 text-xs text-muted-foreground">
                    <span>{{ note.author?.name ?? '—' }} · <span class="font-mono tabular-nums">{{ fmtDateTime(note.created_at) }}</span></span>
                    <span v-if="canWriteNotes" class="flex gap-2">
                      <button type="button" class="font-medium text-primary hover:underline" @click="editNote(note)">
                        {{ note.finalized_at ? 'Nueva versión' : 'Editar' }}
                      </button>
                      <button v-if="!note.finalized_at" type="button" class="font-medium text-emerald-700 hover:underline" @click="finalizeNote(note)">
                        Finalizar
                      </button>
                    </span>
                  </div>
                </div>
                <p v-if="!patient.clinical_notes?.length" class="py-6 text-center text-xs text-muted-foreground">
                  Aún no hay notas en este expediente.
                </p>
              </CardContent>
            </Card>
          </div>
        </TabsContent>

        <!-- ════ ADJUNTOS: laboratorio e imagen ════ -->
        <TabsContent value="adjuntos">
          <div class="space-y-6">
            <Card>
              <CardContent class="space-y-3">
                <h3 class="text-sm font-semibold text-foreground">Subir resultado / documento</h3>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-12">
                  <div class="sm:col-span-3">
                    <Label class="mb-1 block text-xs">Tipo</Label>
                    <Select v-model="fileForm.kind">
                      <option v-for="(label, kind) in fileKinds" :key="kind" :value="kind">{{ label }}</option>
                    </Select>
                  </div>
                  <div class="sm:col-span-4">
                    <Label class="mb-1 block text-xs">Título *</Label>
                    <Input v-model="fileForm.title" placeholder="ej. Biometría hemática 10/06/2026" />
                  </div>
                  <div class="sm:col-span-3">
                    <Label class="mb-1 block text-xs">Archivo * (PDF/JPG/PNG/DICOM, máx 25 MB)</Label>
                    <input ref="fileInput" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.dcm" class="block w-full text-sm text-muted-foreground file:mr-2 file:rounded-md file:border file:border-border file:bg-card file:px-3 file:py-1.5 file:text-sm file:text-foreground hover:file:bg-muted" />
                  </div>
                  <div class="flex items-end sm:col-span-2">
                    <Button variant="primary" class="w-full" :disabled="uploading || !fileForm.title" @click="submitFile">
                      <Upload class="h-4 w-4" /> {{ uploading ? 'Subiendo…' : 'Subir' }}
                    </Button>
                  </div>
                </div>
              </CardContent>
            </Card>

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
              <Card v-for="(label, kind) in fileKinds" :key="kind">
                <CardContent class="space-y-2">
                  <h3 class="text-sm font-semibold text-foreground">{{ label }}</h3>
                  <div
                    v-for="f in filesByKind(kind)"
                    :key="f.id"
                    class="flex items-center justify-between gap-2 rounded-md border border-border bg-card px-3 py-2 text-sm"
                  >
                    <span class="min-w-0">
                      <span class="block truncate font-medium text-foreground">{{ f.title }}</span>
                      <span class="text-xs text-muted-foreground">
                        {{ fmtSize(f.size) }} · {{ f.uploader?.name ?? '—' }} · <span class="font-mono tabular-nums">{{ fmtDateTime(f.created_at) }}</span>
                      </span>
                    </span>
                    <span class="flex shrink-0 gap-1">
                      <Button v-if="canSendToPacs(f)" variant="ghost" size="sm" title="Enviar al PACS como objeto DICOM" @click="sendToPacs(f)">Al PACS</Button>
                      <Button variant="secondary" size="sm" @click="openFile(f.id)">
                        <Download class="h-3.5 w-3.5" /> Ver
                      </Button>
                    </span>
                  </div>
                  <p v-if="!filesByKind(kind).length" class="text-xs text-muted-foreground">Sin documentos.</p>
                </CardContent>
              </Card>
            </div>
          </div>
        </TabsContent>

        <!-- ════ ESTUDIOS (historial) ════ -->
        <TabsContent value="estudios">
          <Card>
            <CardContent class="space-y-2">
              <div v-if="pacs.can_view && pacs.count" class="flex items-center justify-between gap-3 rounded-md border border-teal-200 bg-teal-50/60 px-3 py-2 text-sm">
                <span class="text-teal-800">
                  <span class="font-mono tabular-nums">{{ pacs.count }}</span> estudio(s) con imágenes en el PACS
                </span>
                <Button as="a" :href="`/imagenes/expediente/${patient.id}`" target="_blank" rel="noopener" size="sm" variant="secondary">
                  <Images class="h-4 w-4" /> Expediente radiológico
                </Button>
              </div>
              <div
                v-for="st in patient.studies"
                :key="st.id"
                class="flex items-center justify-between gap-3 rounded-md border border-border bg-card px-3 py-2 text-sm"
              >
                <span class="min-w-0">
                  <span class="block truncate font-medium text-foreground">
                    {{ st.study_types?.map(t => t.name).join(', ') || 'Estudio' }}
                  </span>
                  <span class="text-xs text-muted-foreground">
                    Folio <span class="font-mono tabular-nums">#{{ st.id }}</span>
                    · {{ st.branch?.name }} · <span class="font-mono tabular-nums">{{ fmtDateTime(st.study_date) }}</span>
                  </span>
                </span>
                <span class="flex shrink-0 items-center gap-2">
                  <Button
                    v-if="pacs.can_view && st.pacs_study_uid" as="a" :href="`/imagenes/estudios/${st.id}/ver`"
                    target="_blank" rel="noopener" size="sm" variant="ghost"
                  >
                    <ImageIcon class="h-3.5 w-3.5" /> Ver imágenes
                  </Button>
                  <Badge tone="sky">{{ statusLabels[st.status] ?? st.status }}</Badge>
                </span>
              </div>
              <p v-if="!patient.studies?.length" class="py-6 text-center text-xs text-muted-foreground">Sin estudios registrados.</p>
            </CardContent>
          </Card>
        </TabsContent>

        <!-- ════ HEMODIÁLISIS: sesiones del módulo y las registradas fuera de él ════ -->
        <TabsContent v-if="hemodialysis" value="hemodialisis">
          <div class="space-y-4">
            <Card>
              <CardContent class="grid gap-4 py-4 sm:grid-cols-4">
                <div>
                  <p class="text-xs text-muted-foreground">Sesiones realizadas</p>
                  <p class="font-mono text-2xl font-semibold tabular-nums text-foreground">{{ hemodialysis.summary.total }}</p>
                  <p v-if="hemodialysis.summary.next_date" class="text-xs text-muted-foreground">Próxima: <span class="font-mono tabular-nums">{{ fmtDateTime(hemodialysis.summary.next_date) }}</span></p>
                </div>
                <div>
                  <p class="text-xs text-muted-foreground">Peso seco</p>
                  <p class="font-mono text-2xl font-semibold tabular-nums text-foreground">
                    {{ hemodialysis.summary.dry_weight_kg ?? '—' }}<span v-if="hemodialysis.summary.dry_weight_kg" class="text-sm font-normal text-muted-foreground"> kg</span>
                  </p>
                </div>
                <div>
                  <p class="text-xs text-muted-foreground">Acceso vascular</p>
                  <p class="text-sm font-medium text-foreground">{{ hemodialysis.summary.access ?? 'Sin registrar' }}</p>
                  <p v-if="hemodialysis.summary.access_site" class="text-xs text-muted-foreground">{{ hemodialysis.summary.access_site }}</p>
                </div>
                <div>
                  <p class="text-xs text-muted-foreground">Esquema vigente</p>
                  <p v-for="sc in hemodialysis.summary.schedules" :key="sc.id" class="text-sm text-foreground">
                    {{ sc.label }}<span v-if="sc.station"> · {{ sc.station }}</span>
                    <span class="text-xs text-muted-foreground"> hasta {{ fmtDate(sc.until) }}</span>
                  </p>
                  <p v-if="!hemodialysis.summary.schedules.length" class="text-sm text-muted-foreground">Sin esquema vigente</p>
                </div>
              </CardContent>
            </Card>

            <Card>
              <CardContent class="space-y-2">
                <div
                  v-for="s in hemodialysis.sessions"
                  :key="s.study_id"
                  :class="['rounded-md border border-border bg-card px-3 py-2 text-sm', s.cancelled ? 'opacity-60' : '']"
                >
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="min-w-0">
                      <span class="font-mono font-medium tabular-nums text-foreground">{{ fmtDateTime(s.date) }}</span>
                      <span class="text-xs text-muted-foreground">
                        <template v-if="s.shift"> · {{ s.shift }}</template>
                        <template v-if="s.station"> · {{ s.station }}</template>
                        · {{ s.types }}<template v-if="s.payer"> · {{ s.payer }}</template>
                      </span>
                    </span>
                    <span class="flex items-center gap-2">
                      <Badge :tone="s.cancelled ? 'rose' : 'neutral'">{{ s.status_label }}</Badge>
                      <Badge v-if="s.note_state" :tone="hdNoteTone(s.note_state)">{{ s.note_label }}</Badge>
                      <Button variant="ghost" size="sm" as="a" :href="`/hemodialisis/sesion/${s.study_id}`">Abrir</Button>
                      <Button v-if="s.note_state" variant="ghost" size="sm" as="a" :href="`/hemodialisis/sesion/${s.study_id}/nota.pdf`" target="_blank" aria-label="Imprimir nota">
                        <Printer class="h-4 w-4" />
                      </Button>
                    </span>
                  </div>
                  <p v-if="s.summary" class="mt-1 font-mono text-xs tabular-nums text-muted-foreground">{{ s.summary }}</p>
                  <p v-if="s.legacy_excerpt" class="mt-1 whitespace-pre-line text-xs text-muted-foreground">{{ s.legacy_excerpt }}</p>
                </div>
                <p v-if="!hemodialysis.sessions.length" class="py-6 text-center text-xs text-muted-foreground">Sin sesiones de hemodiálisis.</p>
              </CardContent>
            </Card>
          </div>
        </TabsContent>

        <!-- ════ UNIFICACIONES: alias, lo movido, cola PACS y reversión ════ -->
        <TabsContent v-if="merges.length" value="unificaciones">
          <div class="space-y-3">
            <Card v-for="m in merges" :key="m.id">
              <CardContent class="space-y-3">
                <div class="flex flex-wrap items-start justify-between gap-2">
                  <div>
                    <p class="text-sm font-semibold text-foreground">
                      <span class="font-mono tabular-nums">#{{ m.source.id }}</span>
                      {{ m.source_snapshot?.full_name ?? m.source.full_name }}
                      <span class="font-normal text-muted-foreground">→</span>
                      <span class="font-mono tabular-nums">#{{ m.target.id }}</span>
                      {{ m.target.full_name }}
                    </p>
                    <p class="text-xs text-muted-foreground">
                      {{ m.role === 'target' ? 'Alias absorbido por este expediente' : 'Este expediente fue alias de otro' }}
                      · {{ m.merged_by ?? '—' }} · <span class="font-mono tabular-nums">{{ fmtDateTime(m.created_at) }}</span>
                      <template v-if="m.score != null"> · coincidencia <span class="font-mono tabular-nums">{{ m.score }}</span></template>
                    </p>
                  </div>
                  <Badge :tone="m.is_active ? 'teal' : 'neutral'">{{ m.is_active ? 'Activa' : 'Revertida' }}</Badge>
                </div>

                <p class="text-sm text-foreground"><span class="text-muted-foreground">Motivo:</span> {{ m.reason }}</p>

                <div class="flex flex-wrap gap-1">
                  <Badge v-for="(row, table) in m.summary" :key="table" :tone="row.derived ? 'neutral' : 'sky'">
                    {{ row.label }} <span class="ml-1 font-mono tabular-nums">{{ row.moved }}</span>
                    <span v-if="row.skipped" class="ml-1">(+{{ row.skipped }} se quedaron)</span>
                  </Badge>
                  <span v-if="!Object.keys(m.summary || {}).length" class="text-xs text-muted-foreground">No había registros que mover.</span>
                </div>

                <div v-if="m.pacs.length" class="rounded-md border border-border bg-muted/40 px-3 py-2">
                  <p class="mb-1 flex items-center gap-1.5 text-xs font-medium text-muted-foreground"><ScanLine class="h-3.5 w-3.5" /> Cola de reubicación PACS</p>
                  <div v-for="r in m.pacs" :key="`${r.study_id}-${r.direction}`" class="flex flex-wrap items-center justify-between gap-2 py-0.5 text-xs">
                    <span>
                      Estudio <span class="font-mono tabular-nums">#{{ r.study_id }}</span>
                      <span v-if="r.uid" class="font-mono text-muted-foreground"> · {{ r.uid }}</span>
                      <span v-if="r.direction === 'revert'" class="text-muted-foreground"> · regreso</span>
                    </span>
                    <Badge :tone="pacsTone(r.status)">{{ r.status }}</Badge>
                  </div>
                </div>

                <p v-if="!m.is_active" class="text-xs text-muted-foreground">
                  Revertida por {{ m.reverted_by ?? '—' }} · <span class="font-mono tabular-nums">{{ fmtDateTime(m.reverted_at) }}</span> · {{ m.revert_reason }}
                </p>

                <!-- Revertir (solo la unificación activa, desde el expediente que se conservó) -->
                <div v-if="canMerge && m.is_active && m.role === 'target'" class="border-t border-border pt-3">
                  <Button v-if="revertingId !== m.id" variant="secondary" size="sm" @click="startRevert(m)">
                    <Undo2 class="h-4 w-4" /> Revertir unificación
                  </Button>
                  <div v-else class="space-y-2">
                    <Label :for="`revert-${m.id}`" class="text-xs">Motivo de la reversión (obligatorio)</Label>
                    <Textarea :id="`revert-${m.id}`" v-model="revertReason" rows="2" placeholder="Ej. Eran dos personas distintas con el mismo nombre." />
                    <p v-if="revertErrors.reason" class="text-xs text-rose-600">{{ revertErrors.reason }}</p>
                    <p class="text-xs text-muted-foreground">
                      Cada registro movido regresa al #{{ m.source.id }} y ese expediente vuelve a estar vigente.
                    </p>
                    <div class="flex gap-2">
                      <Button variant="primary" size="sm" :disabled="revertReason.trim().length < 10" @click="submitRevert(m)">
                        <Undo2 class="h-4 w-4" /> Confirmar reversión
                      </Button>
                      <Button variant="ghost" size="sm" @click="revertingId = null">Cancelar</Button>
                    </div>
                  </div>
                </div>
              </CardContent>
            </Card>
          </div>
        </TabsContent>

        <!-- ════ CLIENTE FRECUENTE (Caja, feat/caja): estado de cuenta de puntos ════ -->
        <TabsContent v-if="loyalty" value="puntos">
          <Card>
            <CardContent>
              <LoyaltyStatement :statement="loyalty" />
            </CardContent>
          </Card>
        </TabsContent>
      </Tabs>

      <MergeDialog v-if="canMerge" v-model:open="mergeOpen" :patient="patient" />
    </div>
  </AppLayout>
</template>
