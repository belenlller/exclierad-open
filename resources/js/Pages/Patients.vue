<template>
  <AppLayout>
    <div class="space-y-6">
      <!-- Barra superior: buscador + alta -->
      <Card class="cr-rise">
        <CardContent class="p-4">
          <form @submit.prevent="searchPatients" class="flex flex-col gap-3 sm:flex-row sm:items-center">
            <div class="relative flex-1">
              <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input
                v-model="searchForm.search"
                class="pl-9"
                placeholder="Buscar paciente por nombre, correo, teléfono o número de expediente..."
              />
            </div>
            <div class="flex gap-2">
              <Button type="submit" variant="primary">
                <Search class="h-4 w-4" />
                Buscar
              </Button>
              <Button v-if="canCreate" type="button" variant="secondary" @click="openWizardModal()">
                <UserPlus class="h-4 w-4" />
                Nuevo Paciente
              </Button>
            </div>
          </form>
        </CardContent>
      </Card>

      <!-- Búsqueda por número: si es de un expediente unificado (alias), se indica el vigente -->
      <div
        v-if="numberMatch"
        class="flex flex-wrap items-center justify-between gap-2 rounded-md border px-4 py-3 text-sm"
        :class="numberMatch.via_alias ? 'border-sky-200 bg-sky-50 text-sky-800' : 'border-border bg-card text-foreground'"
      >
        <span v-if="numberMatch.via_alias">
          El expediente <span class="font-mono tabular-nums">#{{ numberMatch.searched_id }}</span> fue unificado.
          El vigente es <span class="font-mono tabular-nums">#{{ numberMatch.patient.id }}</span> · {{ numberMatch.patient.full_name }}.
        </span>
        <span v-else>
          Expediente <span class="font-mono tabular-nums">#{{ numberMatch.patient.id }}</span> · {{ numberMatch.patient.full_name }}
        </span>
        <Button variant="secondary" size="sm" @click="openExpediente(numberMatch.patient.id)">
          <FolderOpen class="h-4 w-4" /> Abrir expediente
        </Button>
      </div>

      <!-- Tabla de pacientes -->
      <Card class="cr-rise overflow-hidden">
        <Table>
          <TableHeader>
            <TableRow class="hover:bg-transparent">
              <TableHead>Nombre Completo</TableHead>
              <TableHead>Género</TableHead>
              <TableHead>Fecha de Nacimiento</TableHead>
              <TableHead class="text-center">Edad</TableHead>
              <TableHead>Celular / Teléfono</TableHead>
              <TableHead>Email</TableHead>
              <TableHead class="text-center">{{ t('patients.col_estudios', 'Estudios') }}</TableHead>
              <TableHead class="text-right">Acciones</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            <TableRow v-for="patient in patients.data" :key="patient.id">
              <TableCell class="font-medium text-foreground">
                {{ lastFirst(patient) }}
              </TableCell>
              <TableCell>
                <!-- patient.gender llega como «M»/«F»/«O» o «Masculino»/«Femenino»: se muestra igual -->
                <Badge :tone="genderTone(patient.gender)">{{ genderLabel(patient.gender) }}</Badge>
              </TableCell>
              <TableCell class="text-muted-foreground">
                {{ formatDate(patient.birth_date) }}
              </TableCell>
              <TableCell class="text-center tabular-nums text-muted-foreground">
                {{ patient.age != null ? patient.age + ' años' : '—' }}
              </TableCell>
              <TableCell class="tabular-nums text-muted-foreground">{{ patient.phone_primary }}</TableCell>
              <TableCell class="text-muted-foreground">{{ patient.email || 'No registrado' }}</TableCell>
              <TableCell class="text-center">
                <Badge tone="teal">{{ patient.studies_count }} {{ t('patients.n_estudios', 'estudios') }}</Badge>
              </TableCell>
              <TableCell class="text-right">
                <div class="flex items-center justify-end gap-1">
                  <Button variant="ghost" size="icon" @click="openExpediente(patient.id)" title="Expediente Clínico">
                    <FolderOpen class="h-4 w-4" />
                  </Button>
                  <Button variant="ghost" size="icon" @click="viewHistory(patient.id)" title="Ver Historial Clínico">
                    <History class="h-4 w-4" />
                  </Button>
                  <Button v-if="canEdit" variant="ghost" size="icon" @click="openWizardModal(patient)" title="Editar Datos">
                    <Pencil class="h-4 w-4" />
                  </Button>
                </div>
              </TableCell>
            </TableRow>
            <TableRow v-if="patients.data.length === 0" class="hover:bg-transparent">
              <TableCell colspan="7" class="py-10 text-center text-muted-foreground">
                No hay pacientes registrados que coincidan con la búsqueda.
              </TableCell>
            </TableRow>
          </TableBody>
        </Table>

        <!-- Paginación -->
        <div class="flex items-center justify-between border-t border-border px-4 py-3">
          <span class="text-xs text-muted-foreground">
            Mostrando registros {{ patients.from || 0 }} - {{ patients.to || 0 }} de {{ patients.total }}
          </span>
          <div class="flex flex-wrap items-center gap-1">
            <button
              v-for="(link, idx) in patients.links"
              :key="idx"
              type="button"
              :disabled="!link.url"
              @click="navigatePage(link.url)"
              :class="[
                'inline-flex h-8 min-w-8 items-center justify-center rounded-md px-2 text-sm font-medium transition-colors duration-150 ease-out focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-40',
                link.active
                  ? 'bg-primary text-primary-foreground'
                  : 'text-muted-foreground hover:bg-muted hover:text-foreground',
              ]"
              v-html="link.label"
            ></button>
          </div>
        </div>
      </Card>
    </div>

    <!-- WIZARD: alta/edición en 2 pasos -->
    <Dialog
      v-model:open="wizardModal"
      variant="modal"
      :title="patientForm.id ? 'Editar Paciente' : 'Registro de Paciente (Expediente)'"
      content-class="max-w-2xl"
    >
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <!-- Cabecera -->
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ patientForm.id ? 'Editar Paciente' : 'Registro de Paciente (Expediente)' }}
            </h2>
            <p class="mt-1 text-sm text-muted-foreground">
              {{ step === 1 ? 'Paso 1 de 2: datos generales del expediente.' : 'Paso 2 de 2: antecedentes clínicos.' }}
            </p>
          </div>

          <!-- Indicador de pasos -->
          <div class="flex shrink-0 items-center gap-6 border-b border-border bg-muted/50 px-6 py-3">
            <div class="flex items-center gap-2 text-xs font-medium" :class="step === 1 ? 'text-primary' : 'text-muted-foreground'">
              <span
                class="flex h-5 w-5 items-center justify-center rounded-full text-[11px]"
                :class="step === 1 ? 'bg-primary text-primary-foreground' : 'bg-slate-200 text-slate-500'"
              >1</span>
              DATOS GENERALES
            </div>
            <div class="h-px flex-1 bg-border"></div>
            <div class="flex items-center gap-2 text-xs font-medium" :class="step === 2 ? 'text-primary' : 'text-muted-foreground'">
              <span
                class="flex h-5 w-5 items-center justify-center rounded-full text-[11px]"
                :class="step === 2 ? 'bg-primary text-primary-foreground' : 'bg-slate-200 text-slate-500'"
              >2</span>
              ANTECEDENTES CLÍNICOS
            </div>
          </div>

          <!-- Cuerpo -->
          <div class="flex-1 overflow-y-auto px-6 py-5">
            <!-- Aviso de posibles duplicados (alta nueva; el servidor vuelve a exigirlo al guardar) -->
            <PossibleDuplicates
              v-if="dup.visible"
              :candidates="dup.candidates"
              :high="dup.high"
              :busy="dup.saving"
              @choose="(c) => openExpediente(c.id)"
              @continue="(high) => confirmDuplicateAndSave(high, close)"
              @back="dup.visible = false"
            />
            <template v-else>
            <!-- Errores de validación del servidor (antes se perdían en silencio) -->
            <div v-if="formErrorList.length" class="mb-4 rounded-md border border-rose-300 bg-rose-50 px-4 py-3 dark:border-rose-900 dark:bg-rose-950/30">
              <p class="text-sm font-semibold text-rose-800 dark:text-rose-200">
                No se pudo guardar: revisa {{ formErrorList.length }} campo(s).
              </p>
              <ul class="mt-1 list-disc pl-5 text-xs text-rose-700 dark:text-rose-300">
                <li v-for="(msg, i) in formErrorList" :key="i">{{ msg }}</li>
              </ul>
            </div>

            <!-- PASO 1: GENERALES -->
            <div v-if="step === 1" class="grid grid-cols-1 gap-4 sm:grid-cols-3">
              <!-- Captura por foto de identificación (IA) -->
              <div class="sm:col-span-3 flex flex-wrap items-center gap-3 rounded-md border border-dashed border-border bg-muted/40 p-3">
                <input ref="idFileInput" type="file" accept="image/*" capture="environment" class="hidden" @change="onIdFileSelected" />
                <Button type="button" variant="secondary" :disabled="scan.loading" @click="triggerIdScan">
                  <Loader2 v-if="scan.loading" class="h-4 w-4 animate-spin" />
                  <Camera v-else class="h-4 w-4" />
                  {{ scan.loading ? 'Leyendo identificación…' : 'Escanear identificación (IA)' }}
                </Button>
                <span class="text-xs text-muted-foreground">Toma o sube una foto del INE/IFE/credencial y la IA rellena los datos.</span>
                <p v-if="scan.error" class="w-full text-xs text-rose-600">{{ scan.error }}</p>
                <p v-else-if="scan.result" class="w-full text-xs text-emerald-600">
                  Datos prellenados desde {{ scan.result.document_type }}. Revisa y corrige antes de guardar.
                </p>
              </div>
              <div class="space-y-1.5">
                <Label>Nombre(s) *</Label>
                <Input v-model="patientForm.first_name" />
                <p v-if="formErrors.first_name" class="text-xs text-rose-600">{{ formErrors.first_name }}</p>
              </div>
              <div class="space-y-1.5">
                <Label>Apellido Paterno *</Label>
                <Input v-model="patientForm.paternal_last_name" />
                <p v-if="formErrors.paternal_last_name" class="text-xs text-rose-600">{{ formErrors.paternal_last_name }}</p>
              </div>
              <div class="space-y-1.5">
                <Label>Apellido Materno</Label>
                <Input v-model="patientForm.maternal_last_name" />
              </div>

              <div class="space-y-1.5">
                <Label>Género</Label>
                <Select v-model="patientForm.gender">
                  <option value="M">Masculino</option>
                  <option value="F">Femenino</option>
                  <option value="O">Otro</option>
                </Select>
              </div>
              <div class="space-y-1.5">
                <Label>Fecha de Nacimiento *</Label>
                <Input v-model="patientForm.birth_date" type="date" />
                <p v-if="formErrors.birth_date" class="text-xs text-rose-600">{{ formErrors.birth_date }}</p>
              </div>

              <!-- CURP + validación RENAPO (Verificamex) -->
              <div class="space-y-1.5 sm:col-span-3">
                <Label>CURP</Label>
                <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                  <Input
                    :model-value="patientForm.curp"
                    maxlength="18"
                    placeholder="Tal como aparece en el INE"
                    class="font-mono uppercase sm:flex-1"
                    @input="onCurpInput"
                  />
                  <Button
                    type="button"
                    :variant="curpVerified ? 'secondary' : 'default'"
                    class="shrink-0"
                    :disabled="patientForm.curp.length !== 18 || curpValidating"
                    @click="validateCurpRenapo"
                  >
                    <Loader2 v-if="curpValidating" class="mr-1.5 h-4 w-4 animate-spin" />
                    <ShieldCheck v-else class="mr-1.5 h-4 w-4" />
                    {{ curpVerified ? 'Verificada' : 'Validar RENAPO' }}
                  </Button>
                </div>
                <p class="text-xs" :class="curpHintClass">{{ curpHint }}</p>
                <p v-if="$page.props.demoRed?.curp_simulada" class="text-xs text-amber-700">
                  Validación de CURP con RENAPO simulada en esta demostración.
                </p>
                <p v-if="curpVerified && curpStatus?.citizen" class="text-xs text-emerald-600">
                  {{ curpStatus.citizen.first_name }} {{ curpStatus.citizen.paternal_last_name }} {{ curpStatus.citizen.maternal_last_name }}
                  · {{ curpStatus.citizen.birth_date }} · {{ curpStatus.citizen.birth_state }}
                </p>
              </div>

              <div class="space-y-1.5">
                <Label>Estado Civil</Label>
                <Select v-model="patientForm.civil_status">
                  <option value="Soltero(a)">Soltero(a)</option>
                  <option value="Casado(a)">Casado(a)</option>
                  <option value="Divorciado(a)">Divorciado(a)</option>
                  <option value="Viudo(a)">Viudo(a)</option>
                  <option value="Unión Libre">Unión Libre</option>
                </Select>
              </div>

              <div class="space-y-1.5 sm:col-span-1">
                <Label>Celular / Teléfono Primario *</Label>
                <Input v-model="patientForm.phone_primary" />
                <p v-if="formErrors.phone_primary" class="text-xs text-rose-600">{{ formErrors.phone_primary }}</p>
              </div>
              <div class="space-y-1.5 sm:col-span-2">
                <Label>Teléfono Secundario</Label>
                <Input v-model="patientForm.phone_secondary" />
              </div>

              <div class="space-y-1.5 sm:col-span-2">
                <Label>Correo Electrónico</Label>
                <Input v-model="patientForm.email" type="email" />
              </div>
              <div class="space-y-1.5">
                <Label>Ocupación</Label>
                <Input v-model="patientForm.occupation" />
              </div>

              <div class="space-y-1.5">
                <Label>Estado *</Label>
                <Input v-model="patientForm.state" />
                <p v-if="formErrors.state" class="text-xs text-rose-600">{{ formErrors.state }}</p>
              </div>
              <div class="space-y-1.5 sm:col-span-2">
                <Label>Municipio *</Label>
                <Input v-model="patientForm.municipality" />
                <p v-if="formErrors.municipality" class="text-xs text-rose-600">{{ formErrors.municipality }}</p>
              </div>

              <div class="space-y-1.5 sm:col-span-3">
                <Label>Dirección Completa (Calle, Número, Colonia)</Label>
                <Input v-model="patientForm.address" />
              </div>
            </div>
            <!-- Matriz 2, renglones 57 y 58: seguro, credencial y titular (al editar un expediente existente). -->
            <PatientCoverages v-if="step === 1 && patientForm.id" :patient-id="patientForm.id" class="mt-4" />

            <!-- PASO 2: ANTECEDENTES -->
            <div v-if="step === 2" class="space-y-5">
              <div class="space-y-1.5">
                <Label>Referido por / Médico Tratante</Label>
                <Input v-model="patientForm.referred_by" />
              </div>

              <div>
                <h3 class="mb-3 text-sm font-semibold text-foreground">
                  Historial Médico de Relevancia (Alergias, Prótesis, etc.)
                </h3>
                <div class="space-y-2.5">
                  <label class="flex items-center gap-2.5 text-sm text-foreground">
                    <input v-model="patientForm.medical_history.prosthesis" type="checkbox" class="cr-check" />
                    ¿Cuenta con prótesis metálicas?
                  </label>
                  <label class="flex items-center gap-2.5 text-sm text-foreground">
                    <input v-model="patientForm.medical_history.pacemaker" type="checkbox" class="cr-check" />
                    ¿Tiene marcapasos cardíaco?
                  </label>
                  <label class="flex items-center gap-2.5 text-sm text-foreground">
                    <input v-model="patientForm.medical_history.allergies" type="checkbox" class="cr-check" />
                    ¿Es alérgico a medicamentos/contraste de yodo?
                  </label>
                  <label class="flex items-center gap-2.5 text-sm text-foreground">
                    <input v-model="patientForm.medical_history.pregnancy" type="checkbox" class="cr-check" />
                    ¿Hay posibilidad de embarazo? (Mujeres)
                  </label>
                </div>
              </div>

              <div class="space-y-1.5">
                <Label>Notas Clínicas / Observaciones Adicionales</Label>
                <Textarea v-model="patientForm.medical_history.notes" rows="4" />
              </div>
            </div>
            </template>
          </div>

          <!-- Pie -->
          <div v-if="!dup.visible" class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button v-if="step === 2" variant="secondary" @click="step = 1">
              <ChevronLeft class="h-4 w-4" />
              Anterior
            </Button>
            <Button v-if="step === 1" variant="primary" @click="step = 2">
              Siguiente
              <ChevronRight class="h-4 w-4" />
            </Button>
            <Button v-if="step === 2" variant="primary" :disabled="dup.checking" @click="savePatient(close)">
              <Loader2 v-if="dup.checking" class="h-4 w-4 animate-spin" />
              <Save v-else class="h-4 w-4" />
              Guardar Paciente
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- HISTORIAL CLÍNICO -->
    <Dialog
      v-model:open="historyModal"
      variant="modal"
      :title="t('patients.historial', 'Historial de Estudios')"
      content-class="max-w-3xl"
    >
      <template #default="{ close }">
        <div v-if="selectedHistory" class="flex max-h-[92vh] flex-col">
          <!-- Cabecera -->
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">{{ t('patients.historial', 'Historial de Estudios') }}</h2>
            <p class="mt-1 text-sm text-muted-foreground">
              Expediente: {{ selectedHistory.patient.first_name }} {{ selectedHistory.patient.paternal_last_name }}
            </p>
          </div>

          <!-- Cuerpo -->
          <div class="flex-1 overflow-y-auto px-6 py-5">
            <div v-if="selectedHistory.studies.length === 0" class="py-10 text-center text-muted-foreground">
              Este paciente no cuenta con estudios previos en el sistema.
            </div>

            <!-- Timeline de estudios -->
            <ol v-else class="relative space-y-4 border-l border-border pl-6">
              <li
                v-for="study in selectedHistory.studies"
                :key="study.id"
                class="relative"
              >
                <span class="absolute -left-[27px] top-3 h-2.5 w-2.5 rounded-full border-2 border-card bg-primary"></span>
                <div class="rounded-lg border border-border bg-muted/40 p-4">
                  <div class="mb-2 flex items-center justify-between">
                    <span class="text-sm font-semibold text-foreground">Estudio #{{ study.id }}</span>
                    <Badge tone="teal">{{ study.branch?.name }}</Badge>
                  </div>
                  <div class="mb-2 text-xs font-medium text-muted-foreground">
                    Fecha: {{ study.study_date.substring(0, 10) }}
                  </div>

                  <div class="mb-2 flex flex-wrap items-center gap-1 text-sm text-foreground">
                    <span class="mr-1 font-medium">Servicio(s):</span>
                    <Badge v-for="type in study.study_types" :key="type.id" tone="neutral">{{ type.name }}</Badge>
                  </div>

                  <!-- Sin importes: el historial no lleva dinero (lo ven perfiles que no cobran). -->
                  <div class="mt-2 flex items-center justify-end border-t border-border pt-2">
                    <Badge :tone="statusTone(study.status)">Estatus: {{ study.status }}</Badge>
                  </div>
                </div>
              </li>
            </ol>
          </div>

          <!-- Pie -->
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cerrar Historial</Button>
          </div>
        </div>
      </template>
    </Dialog>
  </AppLayout>
</template>

<script>
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Search, UserPlus, History, FolderOpen, Pencil, ChevronLeft, ChevronRight, Save, Camera, Loader2, ShieldCheck } from 'lucide-vue-next';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Textarea } from '@/Components/ui/textarea';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Table, TableHeader, TableBody, TableRow, TableHead, TableCell } from '@/Components/ui/table';
import { Dialog } from '@/Components/ui/dialog';
import PossibleDuplicates from '@/Components/Patients/PossibleDuplicates.vue';
import PatientCoverages from '@/Components/Matriz2/PatientCoverages.vue';
import { requestJson } from '@/lib/http';
import { lastFirst, genderLabel } from '@/lib/patientName';

export default {
  components: {
    AppLayout,
    Search, UserPlus, History, FolderOpen, Pencil, ChevronLeft, ChevronRight, Save, Camera, Loader2, ShieldCheck,
    Card, CardContent, Button, Badge, Input, Textarea, Label, Select,
    Table, TableHeader, TableBody, TableRow, TableHead, TableCell,
    Dialog, PossibleDuplicates, PatientCoverages,
  },
  props: {
    patients: Object,
    filters: Object,
    // Búsqueda por número de expediente: { searched_id, via_alias, patient: { id, full_name } }.
    numberMatch: { type: Object, default: null },
  },
  data() {
    return {
      searchForm: {
        search: this.filters.search || '',
      },
      step: 1,
      wizardModal: false,
      historyModal: false,
      selectedHistory: null,
      scan: { loading: false, error: null, result: null },
      curpValidating: false,
      curpStatus: null, // { status: 'valid'|'invalid'|'error', message, citizen }
      // Errores de validación del servidor por campo. Antes se descartaban en silencio:
      // el guardado fallaba sin avisar y los datos capturados se perdían.
      formErrors: {},
      // Aviso de posibles duplicados al dar de alta (candidatos con puntaje del servidor).
      dup: { visible: false, checking: false, saving: false, reviewed: false, candidates: [], high: 75 },

      patientForm: {
        id: null,
        first_name: '',
        paternal_last_name: '',
        maternal_last_name: '',
        gender: 'M',
        curp: '',
        birth_date: '',
        civil_status: 'Soltero(a)',
        phone_primary: '',
        phone_secondary: '',
        email: '',
        occupation: '',
        state: this.$page.props.brand?.default_state ?? '',
        municipality: this.$page.props.brand?.default_municipality ?? '',
        address: '',
        referred_by: '',
        medical_history: {
          prosthesis: false,
          pacemaker: false,
          allergies: false,
          pregnancy: false,
          notes: ''
        }
      }
    };
  },
  computed: {
    /** Campos que se capturan en el paso 1 (para regresar ahí cuando el error es de alguno). */
    step1Fields() {
      return ['first_name', 'paternal_last_name', 'maternal_last_name', 'gender', 'birth_date',
        'curp', 'civil_status', 'phone_primary', 'phone_secondary', 'email', 'occupation',
        'state', 'municipality', 'address'];
    },
    /** Lista de mensajes de error para el aviso de arriba del formulario. */
    formErrorList() {
      return Object.values(this.formErrors || {}).flat();
    },
    // Capacidades por vista (Configuración → Usuarios y permisos). El backend bloquea con cap:.
    caps() {
      return this.$page.props.auth?.caps?.['menu.pacientes'] ?? {};
    },
    canCreate() {
      return this.caps.crear !== false;
    },
    canEdit() {
      return this.caps.editar !== false;
    },
    // Validación LOCAL de la CURP (formato + dígito verificador). No consulta RENAPO.
    curpLocalValid() {
      const c = (this.patientForm.curp || '').toUpperCase().trim();
      if (!/^[A-Z]{4}\d{6}[HM][A-Z]{5}[A-Z0-9]\d$/.test(c)) return false;
      const dict = '0123456789ABCDEFGHIJKLMNÑOPQRSTUVWXYZ';
      let sum = 0;
      for (let i = 0; i < 17; i++) sum += dict.indexOf(c[i]) * (18 - i);
      return ((10 - (sum % 10)) % 10) === parseInt(c[17], 10);
    },
    curpVerified() {
      return this.curpStatus?.status === 'valid';
    },
    curpHint() {
      const len = (this.patientForm.curp || '').length;
      if (this.curpVerified) return 'CURP verificada ante RENAPO.';
      if (this.curpStatus?.status === 'invalid') return this.curpStatus.message || 'CURP no encontrada en RENAPO.';
      if (this.curpStatus?.status === 'error') return (this.curpStatus.message || 'No se pudo validar') + '. Puedes continuar.';
      if (len === 0) return 'Captúrala tal como aparece en el INE y valídala ante RENAPO.';
      if (len !== 18) return `Faltan ${18 - len} caracteres (la CURP tiene 18).`;
      return this.curpLocalValid ? 'Estructura válida (dígito verificador correcto). Falta validar ante RENAPO.' : 'El dígito verificador no coincide: revisa que esté bien escrita.';
    },
    curpHintClass() {
      if (this.curpVerified) return 'text-emerald-600';
      if (this.curpStatus?.status === 'invalid') return 'text-rose-600';
      const len = (this.patientForm.curp || '').length;
      if (len === 18 && !this.curpLocalValid) return 'text-rose-600';
      if (len === 18 && this.curpLocalValid) return 'text-amber-600';
      return 'text-muted-foreground';
    },
  },
  methods: {
    lastFirst,
    genderLabel,
    // Terminología de la instancia (config/terminologia.php); sin perfil, el texto de omisión.
    t(key, fallback) {
      const terms = this.$page.props.terms;
      return terms && typeof terms === 'object' && !Array.isArray(terms) && Object.hasOwn(terms, key) ? terms[key] : fallback;
    },
    onCurpInput(e) {
      this.patientForm.curp = (e?.target?.value || '').toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 18);
      // Editar tras validar resetea el estado de verificación.
      if (this.curpStatus) this.curpStatus = null;
    },
    async validateCurpRenapo() {
      const curp = (this.patientForm.curp || '').toUpperCase().trim();
      if (curp.length !== 18) return;
      this.curpValidating = true;
      try {
        const res = await requestJson('/identity/validate-curp', {
          method: 'POST',
          body: { curp, patient_id: this.patientForm.id || null },
        });
        if (!res.ok) {
          this.curpStatus = { status: 'error', message: res.errors.curp || res.message, citizen: null };
          return;
        }
        const data = res.data;
        this.curpStatus = { status: data.status, message: data.message, citizen: data.citizen };
        // Al validar OK, alinear el formulario con los datos oficiales de RENAPO.
        if (data.status === 'valid' && data.citizen) this.applyCitizen(data.citizen);
      } finally {
        this.curpValidating = false;
      }
    },
    // RENAPO puede devolver «dd/mm/aaaa»; el campo de fecha solo acepta «aaaa-mm-dd». Si no se reconoce, se deja
    // lo capturado (nunca se vacía la fecha).
    isoDate(value) {
      const v = String(value).trim();
      const dmy = v.match(/^(\d{2})\/(\d{2})\/(\d{4})$/);
      if (dmy) return `${dmy[3]}-${dmy[2]}-${dmy[1]}`;
      if (/^\d{4}-\d{2}-\d{2}/.test(v)) return v.substring(0, 10);
      return this.patientForm.birth_date;
    },
    applyCitizen(citizen) {
      const map = { first_name: 'first_name', paternal_last_name: 'paternal_last_name', maternal_last_name: 'maternal_last_name', birth_date: 'birth_date' };
      for (const [src, dst] of Object.entries(map)) {
        if (citizen[src]) this.patientForm[dst] = src === 'birth_date' ? this.isoDate(citizen[src]) : citizen[src];
      }
      if (citizen.sex === 'M' || citizen.sex === 'F') this.patientForm.gender = citizen.sex;
    },
    formatDate(dateStr) {
      if (!dateStr) return '';
      const d = new Date(dateStr);
      return d.toLocaleDateString('es-MX', {
        year: 'numeric',
        month: 'short',
        day: 'numeric'
      });
    },
    // Solo presentación: tono del badge según el valor real de gender (texto o código heredado).
    genderTone(gender) {
      const g = (gender || '').toLowerCase();
      if (g === 'femenino' || g === 'f') return 'rose';
      if (g === 'masculino' || g === 'm') return 'sky';
      return 'neutral';
    },
    // Solo presentación: tono del badge de estatus del estudio.
    statusTone(status) {
      const s = (status || '').toLowerCase();
      if (s.includes('pag') || s.includes('entrega') || s.includes('finaliz')) return 'emerald';
      if (s.includes('cancel')) return 'rose';
      if (s.includes('pend')) return 'amber';
      return 'sky';
    },
    logout() {
      router.post('/logout');
    },
    searchPatients() {
      router.get('/patients', { search: this.searchForm.search }, { preserveState: true });
    },
    navigatePage(url) {
      if (url) {
        router.get(url, {}, { preserveState: true });
      }
    },
    openWizardModal(patient = null) {
      this.step = 1;
      if (patient) {
        this.patientForm.id = patient.id;
        this.patientForm.first_name = patient.first_name;
        this.patientForm.paternal_last_name = patient.paternal_last_name;
        this.patientForm.maternal_last_name = patient.maternal_last_name || '';
        this.patientForm.gender = patient.gender;
        this.patientForm.curp = patient.curp || '';
        this.patientForm.birth_date = patient.birth_date ? patient.birth_date.substring(0, 10) : '';
        this.curpStatus = patient.curp_verified_at ? { status: 'valid', message: 'CURP verificada ante RENAPO', citizen: null } : null;
        this.patientForm.civil_status = patient.civil_status || 'Soltero(a)';
        this.patientForm.phone_primary = patient.phone_primary;
        this.patientForm.phone_secondary = patient.phone_secondary || '';
        this.patientForm.email = patient.email || '';
        this.patientForm.occupation = patient.occupation || '';
        this.patientForm.state = patient.state || this.$page.props.brand?.default_state || '';
        this.patientForm.municipality = patient.municipality || this.$page.props.brand?.default_municipality || '';
        this.patientForm.address = patient.address || '';
        this.patientForm.referred_by = patient.referred_by || '';
        this.patientForm.medical_history = patient.medical_history || {
          prosthesis: false,
          pacemaker: false,
          allergies: false,
          pregnancy: false,
          notes: ''
        };
      } else {
        this.patientForm.id = null;
        this.patientForm.first_name = '';
        this.patientForm.paternal_last_name = '';
        this.patientForm.maternal_last_name = '';
        this.patientForm.gender = 'M';
        this.patientForm.curp = '';
        this.patientForm.birth_date = '';
        this.curpStatus = null;
        this.patientForm.civil_status = 'Soltero(a)';
        this.patientForm.phone_primary = '';
        this.patientForm.phone_secondary = '';
        this.patientForm.email = '';
        this.patientForm.occupation = '';
        this.patientForm.state = this.$page.props.brand?.default_state ?? '';
        this.patientForm.municipality = this.$page.props.brand?.default_municipality ?? '';
        this.patientForm.address = '';
        this.patientForm.referred_by = '';
        this.patientForm.medical_history = {
          prosthesis: false,
          pacemaker: false,
          allergies: false,
          pregnancy: false,
          notes: ''
        };
      }
      this.formErrors = {};
      this.dup = { visible: false, checking: false, saving: false, reviewed: false, candidates: [], high: 75 };
      this.wizardModal = true;
    },
    /** Pide al servidor candidatos a duplicado con los datos capturados (misma lógica que al guardar). */
    async checkDuplicates() {
      this.dup.checking = true;
      try {
        const f = this.patientForm;
        const res = await requestJson('/patients/duplicates', {
          method: 'POST',
          body: {
            first_name: f.first_name, paternal_last_name: f.paternal_last_name, maternal_last_name: f.maternal_last_name,
            birth_date: f.birth_date || null, phone_primary: f.phone_primary, phone_secondary: f.phone_secondary, curp: f.curp,
          },
        });
        // Si la consulta falla, el alta sigue: el servidor vuelve a buscar duplicados al guardar.
        if (!res.ok) return [];
        this.dup.high = res.data?.high ?? 75;
        return res.data?.candidates || [];
      } finally {
        this.dup.checking = false;
      }
    },
    async savePatient(close, duplicateConfirmed = false) {
      // Alta nueva: antes de guardar, mostrar posibles duplicados (una vez por captura).
      if (!this.patientForm.id && !this.dup.reviewed) {
        const candidates = await this.checkDuplicates();
        if (candidates.length) {
          this.dup.candidates = candidates;
          this.dup.visible = true;
          return;
        }
      }
      this.formErrors = {};
      this.dup.saving = true;
      router.post('/patients', { ...this.patientForm, duplicate_confirmed: duplicateConfirmed }, {
        onFinish: () => { this.dup.saving = false; },
        onSuccess: () => {
          this.formErrors = {};
          if (typeof close === 'function') close();
          else this.wizardModal = false;
        },
        // Sin esto el guardado fallaba en SILENCIO: el modal se quedaba abierto, sin
        // mensaje, y la captura se perdía. Mostramos el error y llevamos al usuario al
        // paso que lo contiene (los campos obligatorios viven en el paso 1).
        onError: (errors) => {
          this.formErrors = errors || {};
          // El servidor encontró un duplicado de puntaje alto sin confirmar: volver a mostrar el aviso.
          if (this.formErrors.duplicate_confirmed) {
            this.dup.reviewed = false;
            this.checkDuplicates().then((candidates) => {
              if (candidates.length) { this.dup.candidates = candidates; this.dup.visible = true; }
            });
            return;
          }
          if (Object.keys(this.formErrors).some((f) => this.step1Fields.includes(f))) {
            this.step = 1;
          }
        },
      });
    },
    /** "Registrar de todos modos" desde el aviso de duplicados. */
    confirmDuplicateAndSave(high, close) {
      this.dup.reviewed = true;
      this.dup.visible = false;
      this.savePatient(close, !!high);
    },
    triggerIdScan() {
      this.scan.error = null;
      this.$refs.idFileInput?.click();
    },
    async onIdFileSelected(e) {
      const file = e.target.files?.[0];
      if (!file) return;
      this.scan = { loading: true, error: null, result: null };
      try {
        const fd = new FormData();
        fd.append('image', file);
        const res = await requestJson('/patients/scan-id', { method: 'POST', body: fd });
        if (!res.ok) {
          this.scan.error = res.errors.image || res.message;
          return;
        }
        const data = res.data;
        // Prellenar solo los campos detectados; el usuario revisa y corrige antes de guardar.
        const f = data.fields || {};
        ['first_name', 'paternal_last_name', 'maternal_last_name', 'gender', 'birth_date', 'state', 'municipality', 'address']
          .forEach((k) => { if (f[k]) this.patientForm[k] = f[k]; });
        // La CURP viene aparte en data.curp: se conserva (antes se descartaba).
        const scannedCurp = (data.curp || f.curp || '').toUpperCase().replace(/[^A-Z0-9]/g, '');
        if (scannedCurp.length === 18) { this.patientForm.curp = scannedCurp; this.curpStatus = null; }
        this.scan.result = data;
      } finally {
        this.scan.loading = false;
        e.target.value = '';
      }
    },
    openExpediente(id) {
      router.get(`/patients/${id}/expediente`);
    },
    async viewHistory(patientId) {
      const res = await requestJson(`/patients/history?id=${patientId}`);
      if (!res.ok) return;
      this.selectedHistory = res.data;
      this.historyModal = true;
    }
  }
};
</script>

<style scoped>
/* Checkbox sobrio con acento teal (DESIGN-SYSTEM §3). */
.cr-check {
  height: 1rem;
  width: 1rem;
  border-radius: 4px;
  accent-color: var(--primary);
  cursor: pointer;
}
</style>
