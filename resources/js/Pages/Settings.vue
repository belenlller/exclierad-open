<script setup>
import { ref } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import {
  Settings as SettingsIcon, UserCog, Globe, SlidersHorizontal,
  Mail, KeyRound, ShieldCheck, CheckCircle2, AlertCircle, Network,
  ClipboardList, Stethoscope, Building2, Scissors, FileSignature, Boxes, Bot,
  Users, ShieldHalf, Search, Pencil, Plus, DatabaseZap,
} from 'lucide-vue-next';
import { useTerms } from '@/composables/useTerms';
import { confirmDialog } from '@/composables/useDialogs';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import AccessPolicyCard from '@/Components/Access/AccessPolicyCard.vue';
import CopyPermissions from '@/Components/Access/CopyPermissions.vue';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Tabs, TabsList, TabsTrigger, TabsContent } from '@/Components/ui/tabs';
import { Dialog } from '@/Components/ui/dialog';
import { router } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import { cn } from '@/lib/utils';
// Biopsias: ícono del interruptor del módulo (import aparte para no tocar la lista compartida).
import { Microscope } from 'lucide-vue-next';
// Imágenes para médicos referentes (numerales 14 y 66): tarjeta propia.
import ReferrerImagingSettings from '@/Components/Referente/ReferrerImagingSettings.vue';
// Segunda matriz, renglón 28: interruptor del visor «sin compresión con pérdida» (solo admin).
import ViewerSettingsCard from '@/Components/Settings/ViewerSettingsCard.vue';
// Ilustración para paciente (mastografía): ícono de su interruptor.
import { ScanSearch } from 'lucide-vue-next';

const page = usePage();
const props = defineProps({
  accessPolicy: { type: Object, default: () => ({ single_session: true, password_max_age_days: 0 }) },
  passwordDaysLeft: { type: Number, default: null },
  profile: { type: Object, default: () => ({}) },
  region: { type: Object, default: () => ({}) },
  system: { type: Object, default: () => ({}) },
  procedures: { type: Object, default: () => ({}) },
  demo: { type: Object, default: () => ({ clinic_live: false, quick_access_enabled: true, has_real_admin: false }) },
  company: { type: Object, default: () => ({}) },
  // Datos sanitarios COFEPRIS por sede activa (mismas columnas que Catálogos › Unidades).
  sanitary: { type: Array, default: () => [] },
  canEditSanitary: { type: Boolean, default: false },
  isAdmin: { type: Boolean, default: false },
  users: { type: Array, default: () => [] },
  branches: { type: Array, default: () => [] },
  payers: { type: Array, default: () => [] },
  referringDoctors: { type: Array, default: () => [] },
  referrerImaging: { type: Object, default: null },
  roles: { type: Array, default: () => [] },
  viewGroups: { type: Array, default: () => [] },
  roleViewSettings: { type: Object, default: () => ({}) },
  userViewOverrides: { type: Object, default: () => ({}) },
  roleBaselines: { type: Object, default: () => ({}) },
});

// Pestaña inicial por ?tab= (p. ej. /u redirige a Usuarios y permisos, MF-01).
const TABS = ['empresa', 'cuenta', 'region', 'sistema', 'usuarios'];
const tabFromUrl = typeof window !== 'undefined' ? new URLSearchParams(window.location.search).get('tab') : null;
const activeTab = ref(TABS.includes(tabFromUrl) && (tabFromUrl !== 'usuarios' || props.isAdmin) ? tabFromUrl : 'empresa');
// Avisos COFEPRIS: mayúscula solo al inicio, no por palabra (BM-21).
const sentenceCase = (text) => (text ? text.charAt(0).toUpperCase() + text.slice(1) : '');

// ---- Tarjeta Usuario ----
// El correo se cambia con la contraseña actual, como la contraseña (revisión de seguridad del 23-nov).
const profileForm = useForm({ email: props.profile.email, current_password: '' });
const passwordForm = useForm({ current_password: '', password: '', password_confirmation: '' });

const saveProfile = () => profileForm.put('/configuracion/perfil', {
  preserveScroll: true,
  onFinish: () => profileForm.reset('current_password'),
});
// Firma digitalizada propia (MF-01): solo quien firma reportes.
const signatureForm = useForm({ signature: null });
const signatureInput = ref(null);
const saveSignature = () => signatureForm.post('/configuracion/firma', {
  preserveScroll: true,
  forceFormData: true,
  onSuccess: () => { signatureForm.reset(); if (signatureInput.value) signatureInput.value.value = ''; },
});
const removeSignature = async () => {
  if (!(await confirmDialog({ title: 'Quitar firma', message: '¿Quitar tu firma digitalizada? Los PDF nuevos saldrán con el espacio de la firma en blanco.', confirmText: 'Quitar firma', tone: 'destructive' }))) return;
  router.delete('/configuracion/firma', { preserveScroll: true });
};
// Cambia la URL de la vista previa en cada recarga de props para no mostrar la imagen anterior.
const previewUrl = (url) => (url ? `${url}?v=${Date.now()}` : null);
const mySignatureUrl = computed(() => previewUrl(props.profile.signature_url));

const savePassword = () =>
  passwordForm.put('/configuracion/contrasena', {
    preserveScroll: true,
    onSuccess: () => passwordForm.reset(),
  });

// ---- Tarjeta Región ----
const regionForm = useForm({
  country: props.region.country ?? 'MX',
  language: props.region.language ?? 'es',
});
const COUNTRIES = [
  { code: 'MX', name: 'México' },
  { code: 'US', name: 'Estados Unidos' },
  { code: 'CO', name: 'Colombia' },
  { code: 'AR', name: 'Argentina' },
  { code: 'ES', name: 'España' },
];
const LANGUAGES = [
  { code: 'es', name: 'Español' },
  { code: 'en', name: 'English' },
];
const saveRegion = () => regionForm.put('/configuracion/region', { preserveScroll: true });

// ---- Tarjeta Configuración del Sistema ----
// DICOM / Worklist no existe en un centro sin imagen (hemodiálisis): se muestra apagado y sin interruptor.
const term = useTerms();
const worklistApplies = props.system.worklist_applies ?? true;
const worklistEnabled = ref(worklistApplies && (props.system.worklist_enabled ?? true));
const quirofanoEnabled = ref(props.system.quirofano_enabled ?? false);
const expedienteQxEnabled = ref(props.system.expediente_qx_enabled ?? false);
const inventarioAvanzadoEnabled = ref(props.system.inventario_avanzado_enabled ?? false);
const residenteIaEnabled = ref(props.system.residente_ia_enabled ?? false);
const systemForm = useForm({
  worklist_enabled: worklistEnabled.value,
  quirofano_enabled: quirofanoEnabled.value,
  expediente_qx_enabled: expedienteQxEnabled.value,
  inventario_avanzado_enabled: inventarioAvanzadoEnabled.value,
  residente_ia_enabled: residenteIaEnabled.value,
});

function submitSystem(onError) {
  systemForm.worklist_enabled = worklistEnabled.value;
  systemForm.quirofano_enabled = quirofanoEnabled.value;
  systemForm.expediente_qx_enabled = expedienteQxEnabled.value;
  systemForm.inventario_avanzado_enabled = inventarioAvanzadoEnabled.value;
  systemForm.residente_ia_enabled = residenteIaEnabled.value;
  systemForm.put('/configuracion/sistema', { preserveScroll: true, onError });
}
function toggleResidenteIa() {
  residenteIaEnabled.value = !residenteIaEnabled.value;
  submitSystem(() => { residenteIaEnabled.value = !residenteIaEnabled.value; });
}
function toggleWorklist() {
  worklistEnabled.value = !worklistEnabled.value;
  submitSystem(() => { worklistEnabled.value = !worklistEnabled.value; });
}
function toggleQuirofano() {
  quirofanoEnabled.value = !quirofanoEnabled.value;
  submitSystem(() => { quirofanoEnabled.value = !quirofanoEnabled.value; });
}
function toggleExpedienteQx() {
  expedienteQxEnabled.value = !expedienteQxEnabled.value;
  submitSystem(() => { expedienteQxEnabled.value = !expedienteQxEnabled.value; });
}
function toggleInventarioAvanzado() {
  inventarioAvanzadoEnabled.value = !inventarioAvanzadoEnabled.value;
  submitSystem(() => { inventarioAvanzadoEnabled.value = !inventarioAvanzadoEnabled.value; });
}

// ---- Biopsias: interruptor propio (PUT /configuracion/biopsias), encendido por defecto ----
const biopsiasEnabled = ref(props.system.biopsias_enabled ?? true);
const biopsiasSaving = ref(false);
function toggleBiopsias() {
  biopsiasEnabled.value = !biopsiasEnabled.value;
  biopsiasSaving.value = true;
  router.put('/configuracion/biopsias', { biopsias_enabled: biopsiasEnabled.value }, {
    preserveScroll: true,
    onError: () => { biopsiasEnabled.value = !biopsiasEnabled.value; },
    onFinish: () => { biopsiasSaving.value = false; },
  });
}

// ---- Ilustración para paciente: interruptor propio (PUT /configuracion/ilustracion-mastografia),
// encendido por omisión. Apagado, la pestaña desaparece y sus rutas dan 404. ----
const ilustracionEnabled = ref(props.system.ilustracion_enabled ?? true);
const ilustracionSaving = ref(false);
function toggleIlustracion() {
  ilustracionEnabled.value = !ilustracionEnabled.value;
  ilustracionSaving.value = true;
  router.put('/configuracion/ilustracion-mastografia', { ilustracion_enabled: ilustracionEnabled.value }, {
    preserveScroll: true,
    onError: () => { ilustracionEnabled.value = !ilustracionEnabled.value; },
    onFinish: () => { ilustracionSaving.value = false; },
  });
}

// ---- Tarjeta Demostración / base en vivo (DemoAccess) ----
const quickAccessOn = ref(props.demo.quick_access_enabled ?? true);
const liveDialog = ref(false);
const demoForm = useForm({ clinic_live: !!props.demo.clinic_live, quick_access_enabled: quickAccessOn.value, confirmation: '' });

function toggleQuickAccess() {
  quickAccessOn.value = !quickAccessOn.value;
  demoForm.clinic_live = !!props.demo.clinic_live;
  demoForm.quick_access_enabled = quickAccessOn.value;
  demoForm.confirmation = '';
  demoForm.put('/configuracion/demo', { preserveScroll: true, onError: () => { quickAccessOn.value = !quickAccessOn.value; } });
}
function openLiveDialog() {
  demoForm.clearErrors();
  demoForm.confirmation = '';
  liveDialog.value = true;
}
function confirmLiveChange() {
  demoForm.clinic_live = !props.demo.clinic_live;
  demoForm.quick_access_enabled = quickAccessOn.value;
  demoForm.put('/configuracion/demo', {
    preserveScroll: true,
    onSuccess: () => { liveDialog.value = false; demoForm.confirmation = ''; },
  });
}

// ---- Tarjeta App Procedimientos (perfil de tabs: Radiología / Hospitalario) ----
const procRadiologia = ref(props.procedures.proc_radiologia ?? true);
const procHospitalario = ref(props.procedures.proc_hospitalario ?? false);
const procForm = useForm({ proc_radiologia: procRadiologia.value, proc_hospitalario: procHospitalario.value });

function saveProcedures(revert) {
  procForm.proc_radiologia = procRadiologia.value;
  procForm.proc_hospitalario = procHospitalario.value;
  procForm.put('/configuracion/procedimientos', { preserveScroll: true, onError: revert });
}
function toggleProcRadiologia() {
  procRadiologia.value = !procRadiologia.value;
  saveProcedures(() => { procRadiologia.value = !procRadiologia.value; });
}
function toggleProcHospitalario() {
  procHospitalario.value = !procHospitalario.value;
  saveProcedures(() => { procHospitalario.value = !procHospitalario.value; });
}

// ---- Empresa ----
const companyForm = useForm({
  name: props.company.name ?? '', rfc: props.company.rfc ?? '',
  address: props.company.address ?? '', phone: props.company.phone ?? '', logo: null,
});
const saveCompany = () => companyForm.post('/configuracion/empresa', { preserveScroll: true, forceFormData: true });

// ---- Datos sanitarios (COFEPRIS), uno por sede activa ----
const sanitaryForms = Object.fromEntries(props.sanitary.map((b) => [b.id, useForm({ ...b.data })]));
const saveSanitary = (branchId) => sanitaryForms[branchId].put(`/configuracion/datos-sanitarios/${branchId}`, { preserveScroll: true });

// ---- Usuarios y permisos ----
const userSearch = ref('');
const filteredUsers = computed(() => {
  const q = userSearch.value.toLowerCase();
  if (!q) return props.users;
  return props.users.filter((u) => u.name.toLowerCase().includes(q)
    || (u.username ?? '').toLowerCase().includes(q) || (u.email ?? '').toLowerCase().includes(q));
});
const roleLabel = (val) => props.roles.find((r) => r.value === val)?.label ?? val;

// -- Modal de usuario (alta/edición) --
const userModal = ref(false);
const userForm = useForm({
  id: null, name: '', username: '', email: '', password: '', role: 8, branch_id: null,
  show_kpis: false, active: true, professional_id: '', specialty: '', specialty_professional_id: '',
  signature: null, remove_signature: false, payer_id: null, doctor_id: null,
});
// Firma de la cuenta que se edita (vista previa autenticada) y el input de archivo para limpiarlo.
const editingSignatureUrl = ref(null);
const userSignatureInput = ref(null);
function openUserModal(u = null) {
  if (u) {
    userForm.id = u.id; userForm.name = u.name; userForm.username = u.username ?? ''; userForm.email = u.email ?? ''; userForm.password = '';
    userForm.role = u.role; userForm.branch_id = u.branch_id; userForm.show_kpis = u.show_kpis;
    userForm.payer_id = u.payer_id ?? null; userForm.doctor_id = u.doctor_id ?? null;
    userForm.active = u.active; userForm.professional_id = u.professional_id ?? '';
    userForm.specialty = u.specialty ?? ''; userForm.specialty_professional_id = u.specialty_professional_id ?? '';
    editingSignatureUrl.value = previewUrl(u.signature_url);
  } else {
    userForm.reset(); userForm.role = 8; userForm.active = true;
    editingSignatureUrl.value = null;
  }
  userForm.signature = null; userForm.remove_signature = false;
  if (userSignatureInput.value) userSignatureInput.value.value = '';
  userForm.clearErrors();
  userModal.value = true;
}
const onUserSignature = (e) => { userForm.signature = e.target.files?.[0] ?? null; if (userForm.signature) userForm.remove_signature = false; };
const saveUser = () => userForm.post('/configuracion/usuarios', { preserveScroll: true, forceFormData: true, onSuccess: () => { userModal.value = false; } });

const CAP_LABEL = { ver: 'Ver', crear: 'Crear', editar: 'Editar', eliminar: 'Eliminar' };
const capShort = (c) => ({ ver: 'Ver', crear: 'Crear', editar: 'Editar', eliminar: 'Elim.' }[c] ?? c);
const ck = (view, cap) => `${view}|${cap}`;

// Sub-pestaña de la zona Usuarios y permisos (Usuarios / Roles).
const permTab = ref('lista');

// -- Editor de permisos por usuario (modal; 3 estados por capacidad) --
const permUser = ref(null);
const permModal = ref(false);
const permState = reactive({});
const permSearch = ref('');
function openPermissions(u) {
  permUser.value = u;
  permSearch.value = '';
  const ov = props.userViewOverrides[u.id] ?? {};
  props.viewGroups.forEach((g) => g.views.forEach((v) => v.caps.forEach((cap) => {
    const k = ck(v.key, cap);
    permState[k] = Object.prototype.hasOwnProperty.call(ov, k) ? (ov[k] ? 'on' : 'off') : 'inherit';
  })));
  permModal.value = true;
}
function savePermissions() {
  router.put(`/configuracion/usuarios/${permUser.value.id}/permisos`, { overrides: { ...permState } }, {
    preserveScroll: true, onSuccess: () => { permModal.value = false; },
  });
}
// Lo que HEREDA el usuario por su rol (plantilla del rol ?? línea base del rol), por capacidad.
function inheritedFor(roleVal, view, cap) {
  const k = ck(view, cap);
  const tpl = props.roleViewSettings[roleVal] ?? {};
  if (Object.prototype.hasOwnProperty.call(tpl, k)) return !!tpl[k];
  return !!(props.roleBaselines[roleVal]?.[k]);
}
// Valor efectivo (✓/✕) de una capacidad de la vista para el usuario seleccionado.
function effectiveCap(v, cap) {
  const st = permState[ck(v.key, cap)];
  let on = st === 'on' ? true : st === 'off' ? false : inheritedFor(permUser.value.role, v.key, cap);
  if (v.sensitive && !props.roleBaselines[permUser.value.role]?.[ck(v.key, 'ver')]) on = false; // no escala
  if (cap !== 'ver') {
    const verOn = (permState[ck(v.key, 'ver')] === 'on') || (permState[ck(v.key, 'ver')] !== 'off' && inheritedFor(permUser.value.role, v.key, 'ver'));
    on = on && verOn; // no puede crear/editar/eliminar lo que no ve
  }
  return on;
}
function bulkPerm(state, onlyGroup = null) {
  props.viewGroups.forEach((g) => {
    if (onlyGroup && g.group !== onlyGroup) return;
    g.views.forEach((v) => v.caps.forEach((cap) => { permState[ck(v.key, cap)] = state; }));
  });
}
function copyFromRole(roleVal) {
  props.viewGroups.forEach((g) => g.views.forEach((v) => v.caps.forEach((cap) => {
    permState[ck(v.key, cap)] = inheritedFor(roleVal, v.key, cap) ? 'on' : 'off';
  })));
}
const copyRole = ref(props.roles[0]?.value ?? 1);
const filteredGroups = computed(() => {
  const q = permSearch.value.toLowerCase();
  if (!q) return props.viewGroups;
  return props.viewGroups
    .map((g) => ({ ...g, views: g.views.filter((v) => v.label.toLowerCase().includes(q)) }))
    .filter((g) => g.views.length);
});

// Presets de App Procedimientos para plantillas por rol (afectan la capacidad 'ver').
// Sin pestañas de Procedimientos en el editor (hemodiálisis: no existen), no hay preset que ofrecer.
const hasProcViews = computed(() => props.viewGroups.some((g) => g.group === 'Procedimientos' && g.views.length));
const PROC_RADIOLOGIA = ['proc.interpretacion', 'proc.residente', 'proc.imagenes', 'proc.materiales', 'proc.solicitud', 'proc.anestesia'];
function applyProcPreset(preset) {
  props.viewGroups.forEach((g) => {
    if (g.group !== 'Procedimientos') return;
    g.views.forEach((v) => {
      tplState[ck(v.key, 'ver')] = preset === 'hospitalario' ? 'on' : (PROC_RADIOLOGIA.includes(v.key) ? 'on' : 'off');
    });
  });
}
function bulkTpl(state, onlyGroup = null) {
  props.viewGroups.forEach((g) => {
    if (onlyGroup && g.group !== onlyGroup) return;
    g.views.forEach((v) => v.caps.forEach((cap) => { tplState[ck(v.key, cap)] = state; }));
  });
}

// -- Editor de plantilla por rol (3 estados por capacidad: default/on/off) --
const tplRole = ref(props.roles[0]?.value ?? 1);
const tplState = reactive({});
function loadRoleTemplate() {
  const rs = props.roleViewSettings[tplRole.value] ?? {};
  props.viewGroups.forEach((g) => g.views.forEach((v) => v.caps.forEach((cap) => {
    const k = ck(v.key, cap);
    tplState[k] = Object.prototype.hasOwnProperty.call(rs, k) ? (rs[k] ? 'on' : 'off') : 'default';
  })));
}
function saveRoleTemplate() {
  router.put('/configuracion/roles/permisos', { role: tplRole.value, settings: { ...tplState } }, { preserveScroll: true });
}
if (props.isAdmin) loadRoleTemplate();
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-[1100px] space-y-6">
      <h2 class="flex items-center gap-2 text-lg font-semibold text-foreground">
        <SettingsIcon class="h-[18px] w-[18px] text-primary" /> Configuración
      </h2>

      <!-- Flash de éxito -->
      <div
        v-if="page.props.flash?.success"
        class="flex items-center gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700"
      >
        <CheckCircle2 class="h-4 w-4" /> {{ page.props.flash.success }}
      </div>

      <Tabs v-model="activeTab">
        <div class="overflow-x-auto [&::-webkit-scrollbar]:hidden" style="scrollbar-width:none">
          <TabsList class="w-max flex-nowrap">
            <TabsTrigger value="empresa"><Building2 class="h-4 w-4" /> Empresa</TabsTrigger>
            <TabsTrigger value="cuenta"><UserCog class="h-4 w-4" /> Mi cuenta</TabsTrigger>
            <TabsTrigger value="region"><Globe class="h-4 w-4" /> Región</TabsTrigger>
            <TabsTrigger value="sistema"><SlidersHorizontal class="h-4 w-4" /> Módulos del sistema</TabsTrigger>
            <TabsTrigger v-if="isAdmin" value="usuarios"><Users class="h-4 w-4" /> Usuarios y permisos</TabsTrigger>
          </TabsList>
        </div>

        <!-- ===== Empresa ===== -->
        <TabsContent value="empresa">
          <Card class="cr-rise">
            <CardHeader><CardTitle class="flex items-center gap-2"><Building2 class="h-[18px] w-[18px] text-primary" /> Datos de la empresa</CardTitle></CardHeader>
            <CardContent class="space-y-4">
              <p v-if="!isAdmin" class="text-xs text-muted-foreground">Solo un administrador puede editar estos datos.</p>
              <div class="flex items-center gap-4">
                <div class="flex h-16 w-16 items-center justify-center overflow-hidden rounded-md border border-border bg-muted/40">
                  <img v-if="company.logo_url" :src="company.logo_url" alt="logo" class="h-full w-full object-contain" />
                  <Building2 v-else class="h-6 w-6 text-muted-foreground" />
                </div>
                <div class="space-y-1">
                  <Label>Logo</Label>
                  <label v-if="isAdmin" class="inline-flex cursor-pointer items-center gap-2 rounded-md border border-border bg-card px-3 py-1.5 text-xs font-medium text-foreground transition-colors hover:bg-muted">
                    <FileSignature class="h-3.5 w-3.5" /> Elegir imagen…
                    <input type="file" accept="image/*" class="hidden" @change="companyForm.logo = $event.target.files[0]" />
                  </label>
                  <p class="text-[11px] text-muted-foreground">{{ companyForm.logo ? companyForm.logo.name : 'PNG/JPG, máx 2 MB' }}</p>
                </div>
              </div>
              <div class="grid gap-3 sm:grid-cols-2">
                <div class="space-y-1.5"><Label>Nombre de la empresa</Label><Input v-model="companyForm.name" :disabled="!isAdmin" /></div>
                <div class="space-y-1.5"><Label>RFC</Label><Input v-model="companyForm.rfc" :disabled="!isAdmin" /></div>
                <div class="space-y-1.5"><Label>Teléfono</Label><Input v-model="companyForm.phone" :disabled="!isAdmin" /></div>
                <div class="space-y-1.5"><Label>Dirección</Label><Input v-model="companyForm.address" :disabled="!isAdmin" /></div>
              </div>
              <Button v-if="isAdmin" :disabled="companyForm.processing" @click="saveCompany"><Building2 class="h-4 w-4" /> Guardar empresa</Button>
            </CardContent>
          </Card>

          <!-- Datos sanitarios (COFEPRIS) por sede: los imprime el pie del PDF de interpretación -->
          <Card v-if="sanitary.length" class="cr-rise mt-4">
            <CardHeader><CardTitle class="flex items-center gap-2"><ShieldCheck class="h-[18px] w-[18px] text-primary" /> Datos sanitarios (COFEPRIS)</CardTitle></CardHeader>
            <CardContent class="space-y-5">
              <p class="text-xs text-muted-foreground">
                Licencia o aviso de funcionamiento y responsable sanitario de cada sede. El PDF imprime lo capturado aunque esté
                vencido; el aviso solo recuerda capturar los datos nuevos.
                <template v-if="!canEditSanitary"> Solo el Administrador o el Administrativo pueden editarlos.</template>
              </p>
              <div v-for="b in sanitary" :key="b.id" class="space-y-3 rounded-md border border-border p-4">
                <div class="flex items-center gap-2 text-sm font-semibold text-foreground">
                  {{ b.name }} <Badge v-if="b.is_main" tone="teal">Principal</Badge>
                  <Badge v-if="b.missing?.length" tone="amber" :title="'Faltan: ' + b.missing.join(', ')">Faltan datos sanitarios</Badge>
                </div>
                <div v-for="a in b.alerts" :key="a.field"
                     :class="['flex items-center gap-2 rounded-md border px-3 py-2 text-xs',
                              a.expired ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-amber-200 bg-amber-50 text-amber-800']">
                  <AlertCircle class="h-4 w-4 shrink-0" />
                  <span><span class="font-medium">{{ sentenceCase(a.label) }}</span> ({{ a.date }}): {{ a.message.charAt(0).toLowerCase() + a.message.slice(1) }}</span>
                </div>
                <div class="grid gap-3 sm:grid-cols-2">
                  <div class="space-y-1.5">
                    <Label>Tipo de documento</Label>
                    <Select v-model="sanitaryForms[b.id].sanitary_license_kind" :disabled="!canEditSanitary">
                      <option :value="null">Sin capturar</option>
                      <option value="licencia">Licencia sanitaria</option>
                      <option value="aviso">Aviso de funcionamiento</option>
                    </Select>
                  </div>
                  <div class="space-y-1.5"><Label>Número de la licencia o aviso</Label><Input v-model="sanitaryForms[b.id].sanitary_license" :disabled="!canEditSanitary" /></div>
                  <div class="space-y-1.5"><Label>Fecha de emisión</Label><Input v-model="sanitaryForms[b.id].sanitary_license_issued_at" type="date" :disabled="!canEditSanitary" /></div>
                  <div class="space-y-1.5"><Label>Fecha de vencimiento</Label><Input v-model="sanitaryForms[b.id].sanitary_license_expires_at" type="date" :disabled="!canEditSanitary" /></div>
                  <div class="space-y-1.5"><Label>Responsable sanitario</Label><Input v-model="sanitaryForms[b.id].sanitary_responsible" :disabled="!canEditSanitary" /></div>
                  <div class="space-y-1.5"><Label>Cédula profesional</Label><Input v-model="sanitaryForms[b.id].sanitary_responsible_license" :disabled="!canEditSanitary" /></div>
                  <div class="space-y-1.5"><Label>Título o especialidad</Label><Input v-model="sanitaryForms[b.id].sanitary_responsible_specialty" :disabled="!canEditSanitary" /></div>
                  <div class="space-y-1.5"><Label>Cédula de especialidad</Label><Input v-model="sanitaryForms[b.id].sanitary_responsible_specialty_license" :disabled="!canEditSanitary" /></div>
                  <div class="space-y-1.5"><Label>Fecha del aviso de responsable sanitario</Label><Input v-model="sanitaryForms[b.id].sanitary_responsible_notice_at" type="date" :disabled="!canEditSanitary" /></div>
                  <div class="space-y-1.5"><Label>Vigencia del aviso (si aplica)</Label><Input v-model="sanitaryForms[b.id].sanitary_responsible_notice_expires_at" type="date" :disabled="!canEditSanitary" /></div>
                </div>
                <p v-for="(msg, field) in sanitaryForms[b.id].errors" :key="field" class="text-xs text-rose-600">{{ msg }}</p>
                <Button v-if="canEditSanitary" :disabled="sanitaryForms[b.id].processing" @click="saveSanitary(b.id)">
                  <ShieldCheck class="h-4 w-4" /> Guardar datos sanitarios
                </Button>
              </div>
            </CardContent>
          </Card>
        </TabsContent>

        <!-- ===== Mi cuenta ===== -->
        <TabsContent value="cuenta">
        <!-- ===== Tarjeta Usuario ===== -->
        <Card class="cr-rise">
          <CardHeader>
            <CardTitle class="flex items-center gap-2">
              <UserCog class="h-[18px] w-[18px] text-primary" /> Usuario
            </CardTitle>
          </CardHeader>
          <CardContent class="space-y-5">
            <!-- Datos de cuenta -->
            <div class="space-y-1">
              <span class="block text-xs font-medium text-muted-foreground">Nombre</span>
              <div class="text-sm font-medium text-foreground">{{ profile.name }}</div>
            </div>

            <div class="flex items-center justify-between gap-3">
              <div>
                <span class="block text-xs font-medium text-muted-foreground">Rol de usuario</span>
                <Badge tone="teal" class="mt-1 inline-flex items-center gap-1">
                  <ShieldCheck class="h-3 w-3" /> {{ profile.role_label }}
                </Badge>
              </div>
            </div>

            <!-- Correo -->
            <form @submit.prevent="saveProfile" class="space-y-2 border-t border-border pt-4">
              <label class="block">
                <span class="mb-0.5 flex items-center gap-1.5 text-xs font-medium text-muted-foreground">
                  <Mail class="h-3.5 w-3.5" /> Cuenta de correo
                </span>
                <input
                  v-model="profileForm.email"
                  type="email"
                  class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                />
              </label>
              <p v-if="profileForm.errors.email" class="flex items-center gap-1 text-xs text-rose-600">
                <AlertCircle class="h-3.5 w-3.5" /> {{ profileForm.errors.email }}
              </p>
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Contraseña actual</span>
                <input
                  v-model="profileForm.current_password"
                  type="password"
                  autocomplete="current-password"
                  class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                />
              </label>
              <p v-if="profileForm.errors.current_password" class="flex items-center gap-1 text-xs text-rose-600">
                <AlertCircle class="h-3.5 w-3.5" /> {{ profileForm.errors.current_password }}
              </p>
              <div class="flex justify-end">
                <Button type="submit" size="sm" :disabled="profileForm.processing">Guardar correo</Button>
              </div>
            </form>

            <!-- Firma digitalizada (MF-01): se estampa en el PDF de interpretación -->
            <div v-if="profile.can_sign" class="space-y-2 border-t border-border pt-4">
              <span class="flex items-center gap-1.5 text-xs font-semibold text-foreground">
                <FileSignature class="h-3.5 w-3.5" /> Firma digitalizada
              </span>
              <p class="text-xs text-muted-foreground">
                Se imprime sobre tu nombre y cédula en el PDF de los reportes que apruebas. PNG o JPG de hasta 1 MB,
                de preferencia con fondo blanco o transparente.
              </p>
              <div v-if="profile.has_signature" class="flex items-center gap-3">
                <img :src="mySignatureUrl" alt="Tu firma digitalizada" class="h-16 max-w-[240px] rounded border border-border bg-white object-contain p-1" />
                <Button type="button" size="sm" variant="secondary" @click="removeSignature">Quitar firma</Button>
              </div>
              <p v-else class="flex items-center gap-1 text-xs text-amber-700">
                <AlertCircle class="h-3.5 w-3.5" /> Aún no tienes firma: el PDF saldrá con el espacio de la firma en blanco.
              </p>
              <form @submit.prevent="saveSignature" class="flex flex-wrap items-center gap-2">
                <input
                  ref="signatureInput"
                  type="file"
                  accept="image/png,image/jpeg"
                  class="block min-w-0 flex-1 text-sm text-muted-foreground file:mr-3 file:rounded-md file:border file:border-border file:bg-muted file:px-3 file:py-1.5 file:text-sm file:font-medium file:text-foreground hover:file:bg-muted/70"
                  @change="(e) => { signatureForm.signature = e.target.files?.[0] ?? null; }"
                />
                <Button type="submit" size="sm" :disabled="!signatureForm.signature || signatureForm.processing">
                  {{ profile.has_signature ? 'Reemplazar firma' : 'Subir firma' }}
                </Button>
              </form>
              <p v-if="signatureForm.errors.signature" class="flex items-center gap-1 text-xs text-rose-600">
                <AlertCircle class="h-3.5 w-3.5" /> {{ signatureForm.errors.signature }}
              </p>
            </div>

            <!-- Cambio de contraseña -->
            <form @submit.prevent="savePassword" class="space-y-2 border-t border-border pt-4">
              <span class="flex items-center gap-1.5 text-xs font-semibold text-foreground">
                <KeyRound class="h-3.5 w-3.5" /> Cambiar contraseña
              </span>
              <p v-if="passwordDaysLeft !== null" :class="['text-xs', passwordDaysLeft <= 7 ? 'text-amber-700' : 'text-muted-foreground']">
                {{ passwordDaysLeft === 0 ? 'Tu contraseña venció: cámbiala para seguir.' : `Tu contraseña vence en ${passwordDaysLeft} días.` }}
              </p>
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Contraseña actual</span>
                <input
                  v-model="passwordForm.current_password"
                  type="password"
                  autocomplete="current-password"
                  class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                />
              </label>
              <p v-if="passwordForm.errors.current_password" class="flex items-center gap-1 text-xs text-rose-600">
                <AlertCircle class="h-3.5 w-3.5" /> {{ passwordForm.errors.current_password }}
              </p>
              <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                <label class="block">
                  <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Nueva contraseña</span>
                  <input
                    v-model="passwordForm.password"
                    type="password"
                    autocomplete="new-password"
                    class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                  />
                </label>
                <label class="block">
                  <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Confirmar</span>
                  <input
                    v-model="passwordForm.password_confirmation"
                    type="password"
                    autocomplete="new-password"
                    class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                  />
                </label>
              </div>
              <p v-if="passwordForm.errors.password" class="flex items-center gap-1 text-xs text-rose-600">
                <AlertCircle class="h-3.5 w-3.5" /> {{ passwordForm.errors.password }}
              </p>
              <div class="flex justify-end">
                <Button type="submit" size="sm" variant="secondary" :disabled="passwordForm.processing">
                  Actualizar contraseña
                </Button>
              </div>
            </form>
          </CardContent>
        </Card>
        </TabsContent>

        <!-- ===== Región ===== -->
        <TabsContent value="region">
        <!-- ===== Tarjeta Región ===== -->
        <Card class="cr-rise">
          <CardHeader>
            <CardTitle class="flex items-center gap-2">
              <Globe class="h-[18px] w-[18px] text-primary" /> Región
            </CardTitle>
          </CardHeader>
          <CardContent class="space-y-4">
            <p class="text-xs text-muted-foreground">
              País e idioma de la instalación.
              <span v-if="!isAdmin">Solo un administrador puede modificarlos.</span>
            </p>
            <form @submit.prevent="saveRegion" class="space-y-3">
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">País</span>
                <select
                  v-model="regionForm.country"
                  :disabled="!isAdmin"
                  class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                >
                  <option v-for="c in COUNTRIES" :key="c.code" :value="c.code">{{ c.name }}</option>
                </select>
              </label>
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Idioma</span>
                <select
                  v-model="regionForm.language"
                  :disabled="!isAdmin"
                  class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                >
                  <option v-for="l in LANGUAGES" :key="l.code" :value="l.code">{{ l.name }}</option>
                </select>
              </label>
              <div v-if="isAdmin" class="flex justify-end">
                <Button type="submit" size="sm" :disabled="regionForm.processing">Guardar región</Button>
              </div>
            </form>
          </CardContent>
        </Card>
        </TabsContent>

        <!-- ===== Módulos del sistema ===== -->
        <TabsContent value="sistema">
        <AccessPolicyCard :policy="accessPolicy" :is-admin="isAdmin" class="mb-4" />
        <!-- ===== Tarjeta Configuración del Sistema ===== -->
        <Card class="cr-rise lg:col-span-2">
          <CardHeader>
            <CardTitle class="flex items-center gap-2">
              <SlidersHorizontal class="h-[18px] w-[18px] text-primary" /> Configuración del Sistema
            </CardTitle>
          </CardHeader>
          <CardContent class="space-y-4">
            <p class="text-xs text-muted-foreground">
              Controla qué módulos ve el usuario en el sistema.
              <span v-if="!isAdmin">Solo un administrador puede modificarlos.</span>
            </p>

            <!-- Toggle Worklist -->
            <div class="flex items-center justify-between gap-4 rounded-lg border border-border bg-muted/30 px-4 py-3">
              <div class="flex items-start gap-3">
                <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md bg-primary/10 text-primary">
                  <Network class="h-[18px] w-[18px]" />
                </div>
                <div>
                  <div class="text-sm font-medium text-foreground">DICOM / Worklist</div>
                  <p class="text-xs text-muted-foreground">
                    Módulo de radiología (Modality Worklist). Si lo desactivas, se oculta del menú lateral.
                  </p>
                  <span
                    class="mt-1 inline-block text-xs font-medium"
                    :class="worklistEnabled ? 'text-emerald-600' : 'text-muted-foreground'"
                  >
                    {{ !worklistApplies ? term('sistema.dicom_no_aplica', 'Desactivado · no aplica a este centro') : (worklistEnabled ? 'Activado · visible' : 'Desactivado · oculto') }}
                  </span>
                </div>
              </div>

              <!-- Switch -->
              <button
                type="button"
                role="switch"
                :aria-checked="worklistEnabled"
                :disabled="!isAdmin || !worklistApplies || systemForm.processing"
                @click="toggleWorklist"
                :class="cn(
                  'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors duration-150',
                  'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
                  worklistEnabled ? 'bg-primary' : 'bg-input',
                  (!isAdmin || !worklistApplies || systemForm.processing) && 'cursor-not-allowed opacity-60',
                )"
              >
                <span
                  :class="cn(
                    'inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform duration-150',
                    worklistEnabled ? 'translate-x-5' : 'translate-x-0.5',
                  )"
                />
              </button>
            </div>

            <!-- Toggle Biopsias (procedimientos intervencionistas guiados por imagen) -->
            <div class="flex items-center justify-between gap-4 rounded-lg border border-border bg-muted/30 px-4 py-3">
              <div class="flex items-start gap-3">
                <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md bg-primary/10 text-primary">
                  <Microscope class="h-[18px] w-[18px]" />
                </div>
                <div>
                  <div class="text-sm font-medium text-foreground">Biopsias</div>
                  <p class="text-xs text-muted-foreground">
                    Procedimientos intervencionistas guiados por imagen: pausa de seguridad, muestras, envío a patología y correlación. Si lo desactivas, se oculta del menú.
                  </p>
                  <span
                    class="mt-1 inline-block text-xs font-medium"
                    :class="biopsiasEnabled ? 'text-emerald-600' : 'text-muted-foreground'"
                  >
                    {{ biopsiasEnabled ? 'Activado · visible' : 'Desactivado · oculto' }}
                  </span>
                </div>
              </div>

              <button
                type="button"
                role="switch"
                :aria-checked="biopsiasEnabled"
                :disabled="!isAdmin || biopsiasSaving"
                @click="toggleBiopsias"
                :class="cn(
                  'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors duration-150',
                  'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
                  biopsiasEnabled ? 'bg-primary' : 'bg-input',
                  (!isAdmin || biopsiasSaving) && 'cursor-not-allowed opacity-60',
                )"
              >
                <span
                  :class="cn(
                    'inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform duration-150',
                    biopsiasEnabled ? 'translate-x-5' : 'translate-x-0.5',
                  )"
                />
              </button>
            </div>

            <!-- Toggle Ilustración para paciente (mastografía) -->
            <div class="flex items-center justify-between gap-4 rounded-lg border border-border bg-muted/30 px-4 py-3">
              <div class="flex items-start gap-3">
                <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md bg-primary/10 text-primary">
                  <ScanSearch class="h-[18px] w-[18px]" />
                </div>
                <div>
                  <div class="text-sm font-medium text-foreground">Ilustración para paciente (mastografía)</div>
                  <p class="text-xs text-muted-foreground">
                    El radiólogo marca una zona de la mastografía y genera una ilustración de cómo suele verse un hallazgo de ese tipo en etapas más avanzadas, para explicárselo a la paciente. Pide consentimiento firmado; no entra al estudio, al informe ni al portal.
                  </p>
                  <span
                    class="mt-1 inline-block text-xs font-medium"
                    :class="ilustracionEnabled ? 'text-emerald-600' : 'text-muted-foreground'"
                  >
                    {{ ilustracionEnabled ? 'Activado · visible' : 'Desactivado · oculto' }}
                  </span>
                </div>
              </div>

              <button
                type="button"
                role="switch"
                :aria-checked="ilustracionEnabled"
                aria-label="Ilustración para paciente"
                :disabled="!isAdmin || ilustracionSaving"
                @click="toggleIlustracion"
                :class="cn(
                  'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors duration-150',
                  'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
                  ilustracionEnabled ? 'bg-primary' : 'bg-input',
                  (!isAdmin || ilustracionSaving) && 'cursor-not-allowed opacity-60',
                )"
              >
                <span
                  :class="cn(
                    'inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform duration-150',
                    ilustracionEnabled ? 'translate-x-5' : 'translate-x-0.5',
                  )"
                />
              </button>
            </div>

            <!-- Módulos quirúrgicos/hospitalarios: ocultos en el demo RIS-PACS (config/modules.php).
                 Solo aparecen si la instalación los habilita o si alguno ya está encendido. -->
            <template v-if="system.surgical_visible">
            <!-- Toggle Quirófanos (catálogo de quirófanos + AgendaQX) -->
            <div class="flex items-center justify-between gap-4 rounded-lg border border-border bg-muted/30 px-4 py-3">
              <div class="flex items-start gap-3">
                <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md bg-primary/10 text-primary">
                  <Scissors class="h-[18px] w-[18px]" />
                </div>
                <div>
                  <div class="text-sm font-medium text-foreground">Quirófanos / AgendaQX</div>
                  <p class="text-xs text-muted-foreground">
                    Módulo quirúrgico: catálogo de quirófanos y agenda exclusiva de cirugías. Si lo desactivas, se oculta del menú.
                  </p>
                  <span
                    class="mt-1 inline-block text-xs font-medium"
                    :class="quirofanoEnabled ? 'text-emerald-600' : 'text-muted-foreground'"
                  >
                    {{ quirofanoEnabled ? 'Activado · visible' : 'Desactivado · oculto' }}
                  </span>
                </div>
              </div>

              <button
                type="button"
                role="switch"
                :aria-checked="quirofanoEnabled"
                :disabled="!isAdmin || systemForm.processing"
                @click="toggleQuirofano"
                :class="cn(
                  'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors duration-150',
                  'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
                  quirofanoEnabled ? 'bg-primary' : 'bg-input',
                  (!isAdmin || systemForm.processing) && 'cursor-not-allowed opacity-60',
                )"
              >
                <span
                  :class="cn(
                    'inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform duration-150',
                    quirofanoEnabled ? 'translate-x-5' : 'translate-x-0.5',
                  )"
                />
              </button>
            </div>

            <!-- Toggle Expediente Quirúrgico (notas Qx + recetas en Procedimientos) -->
            <div class="flex items-center justify-between gap-4 rounded-lg border border-border bg-muted/30 px-4 py-3">
              <div class="flex items-start gap-3">
                <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md bg-primary/10 text-primary">
                  <FileSignature class="h-[18px] w-[18px]" />
                </div>
                <div>
                  <div class="text-sm font-medium text-foreground">Expediente Quirúrgico</div>
                  <p class="text-xs text-muted-foreground">
                    Notas de ingreso/preop/postop, evoluciones y recetas (NOM-004) dentro de Procedimientos. Si lo desactivas, se ocultan sus pestañas.
                  </p>
                  <span class="mt-1 inline-block text-xs font-medium" :class="expedienteQxEnabled ? 'text-emerald-600' : 'text-muted-foreground'">
                    {{ expedienteQxEnabled ? 'Activado · visible' : 'Desactivado · oculto' }}
                  </span>
                </div>
              </div>
              <button
                type="button" role="switch" :aria-checked="expedienteQxEnabled"
                :disabled="!isAdmin || systemForm.processing" @click="toggleExpedienteQx"
                :class="cn(
                  'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors duration-150',
                  'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
                  expedienteQxEnabled ? 'bg-primary' : 'bg-input',
                  (!isAdmin || systemForm.processing) && 'cursor-not-allowed opacity-60',
                )"
              >
                <span :class="cn('inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform duration-150', expedienteQxEnabled ? 'translate-x-5' : 'translate-x-0.5')" />
              </button>
            </div>

            <!-- Toggle Inventario avanzado (almacenes, lotes, caducidades, OC, proveedores) -->
            <div class="flex items-center justify-between gap-4 rounded-lg border border-border bg-muted/30 px-4 py-3">
              <div class="flex items-start gap-3">
                <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md bg-primary/10 text-primary">
                  <Boxes class="h-[18px] w-[18px]" />
                </div>
                <div>
                  <div class="text-sm font-medium text-foreground">Inventario avanzado</div>
                  <p class="text-xs text-muted-foreground">
                    Almacenes, lotes y caducidades, órdenes de compra y proveedores en Inventario. Si lo desactivas, se ocultan esas pestañas.
                  </p>
                  <span class="mt-1 inline-block text-xs font-medium" :class="inventarioAvanzadoEnabled ? 'text-emerald-600' : 'text-muted-foreground'">
                    {{ inventarioAvanzadoEnabled ? 'Activado · visible' : 'Desactivado · oculto' }}
                  </span>
                </div>
              </div>
              <button
                type="button" role="switch" :aria-checked="inventarioAvanzadoEnabled"
                :disabled="!isAdmin || systemForm.processing" @click="toggleInventarioAvanzado"
                :class="cn(
                  'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors duration-150',
                  'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
                  inventarioAvanzadoEnabled ? 'bg-primary' : 'bg-input',
                  (!isAdmin || systemForm.processing) && 'cursor-not-allowed opacity-60',
                )"
              >
                <span :class="cn('inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform duration-150', inventarioAvanzadoEnabled ? 'translate-x-5' : 'translate-x-0.5')" />
              </button>
            </div>

            </template>

            <!-- Toggle Residente IA (asistente clínico que revisa el histórico del paciente) -->
            <div class="flex items-center justify-between gap-4 rounded-lg border border-border bg-muted/30 px-4 py-3">
              <div class="flex items-start gap-3">
                <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md bg-primary/10 text-primary">
                  <Bot class="h-[18px] w-[18px]" />
                </div>
                <div>
                  <div class="text-sm font-medium text-foreground">Residente IA</div>
                  <p class="text-xs text-muted-foreground">
                    Pestaña de asistente clínico (IA) que revisa el histórico del paciente en Procedimientos. Si lo desactivas, se oculta la pestaña.
                  </p>
                  <span class="mt-1 inline-block text-xs font-medium" :class="residenteIaEnabled ? 'text-emerald-600' : 'text-muted-foreground'">
                    {{ residenteIaEnabled ? 'Activado · visible' : 'Desactivado · oculto' }}
                  </span>
                </div>
              </div>
              <button
                type="button" role="switch" :aria-checked="residenteIaEnabled"
                :disabled="!isAdmin || systemForm.processing" @click="toggleResidenteIa"
                :class="cn(
                  'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors duration-150',
                  'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
                  residenteIaEnabled ? 'bg-primary' : 'bg-input',
                  (!isAdmin || systemForm.processing) && 'cursor-not-allowed opacity-60',
                )"
              >
                <span :class="cn('inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform duration-150', residenteIaEnabled ? 'translate-x-5' : 'translate-x-0.5')" />
              </button>
            </div>
          </CardContent>
        </Card>

        <!-- ===== Modo demostración / base en vivo (solo admin) ===== -->
        <Card v-if="isAdmin" class="cr-rise mt-6">
          <CardHeader>
            <CardTitle class="flex items-center gap-2">
              <DatabaseZap class="h-[18px] w-[18px] text-primary" /> Demostración y base en vivo
            </CardTitle>
          </CardHeader>
          <CardContent class="space-y-4">
            <p class="text-xs text-muted-foreground">
              Mientras la base sea de demostración, el login ofrece accesos rápidos por puesto (cuentas demo resueltas en el servidor).
              Cuando la base tenga datos reales, declárala en vivo: las cuentas demo quedan bloqueadas (no se borran) y los datos de demostración dejan de sembrarse.
            </p>

            <!-- Base en vivo -->
            <div class="flex items-center justify-between gap-4 rounded-lg border border-border bg-muted/30 px-4 py-3">
              <div class="flex items-start gap-3">
                <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md bg-primary/10 text-primary">
                  <ShieldCheck class="h-[18px] w-[18px]" />
                </div>
                <div>
                  <div class="text-sm font-medium text-foreground">Base en vivo (datos reales)</div>
                  <p class="text-xs text-muted-foreground">
                    Encendida: sin accesos rápidos, las cuentas demo no entran ni con contraseña y los seeders de demostración no siembran nada.
                  </p>
                  <Badge :tone="demo.clinic_live ? 'emerald' : 'amber'" class="mt-1">
                    {{ demo.clinic_live ? 'En vivo · cuentas demo bloqueadas' : 'Demostración' }}
                  </Badge>
                  <p v-if="demo.clinic_live" class="mt-1 text-xs text-muted-foreground">
                    Una base en vivo no vuelve a demostración desde aquí; si hiciera falta, lo hace sistemas por consola.
                  </p>
                </div>
              </div>
              <Button v-if="!demo.clinic_live" variant="primary" size="sm" class="shrink-0" @click="openLiveDialog">
                Declarar en vivo
              </Button>
            </div>
            <p v-if="demoForm.errors.clinic_live" class="flex items-center gap-1 text-xs text-rose-600">
              <AlertCircle class="h-3.5 w-3.5" /> {{ demoForm.errors.clinic_live }}
            </p>

            <!-- Accesos rápidos -->
            <div class="flex items-center justify-between gap-4 rounded-lg border border-border bg-muted/30 px-4 py-3">
              <div class="flex items-start gap-3">
                <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md bg-primary/10 text-primary">
                  <Users class="h-[18px] w-[18px]" />
                </div>
                <div>
                  <div class="text-sm font-medium text-foreground">Accesos rápidos de demostración</div>
                  <p class="text-xs text-muted-foreground">
                    Botones por puesto en el login. Nunca se ofrecen con la base en vivo.
                  </p>
                  <span class="mt-1 inline-block text-xs font-medium" :class="quickAccessOn && !demo.clinic_live ? 'text-emerald-600' : 'text-muted-foreground'">
                    {{ demo.clinic_live ? 'No disponible · base en vivo' : (quickAccessOn ? 'Activado · visible' : 'Desactivado · oculto') }}
                  </span>
                </div>
              </div>
              <button
                type="button" role="switch" :aria-checked="quickAccessOn && !demo.clinic_live"
                :disabled="demo.clinic_live || demoForm.processing" @click="toggleQuickAccess"
                :class="cn(
                  'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors duration-150',
                  'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
                  quickAccessOn && !demo.clinic_live ? 'bg-primary' : 'bg-input',
                  (demo.clinic_live || demoForm.processing) && 'cursor-not-allowed opacity-60',
                )"
              >
                <span :class="cn('inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform duration-150', quickAccessOn && !demo.clinic_live ? 'translate-x-5' : 'translate-x-0.5')" />
              </button>
            </div>
          </CardContent>
        </Card>

        <!-- ===== Imágenes para médicos referentes (solo admin) ===== -->
        <ReferrerImagingSettings v-if="isAdmin && referrerImaging" :data="referrerImaging" class="mt-6" />
        <ViewerSettingsCard v-if="isAdmin" class="mt-6" />
        </TabsContent>

        <!-- Confirmación: cambiar el estado de la base (en vivo ⇄ demostración) -->
        <Dialog v-model:open="liveDialog" variant="modal" title="Estado de la base">
          <template #default="{ close }">
            <div class="flex flex-col">
              <div class="border-b border-border px-6 py-4">
                <h2 class="text-base font-semibold text-foreground">
                  {{ demo.clinic_live ? 'Volver a modo demostración' : 'Declarar la base en vivo' }}
                </h2>
              </div>
              <div class="space-y-3 px-6 py-5 text-sm">
                <template v-if="!demo.clinic_live">
                  <p>Confirma que esta base ya tiene <strong>datos reales</strong>. Al aceptar:</p>
                  <ul class="list-disc space-y-1 pl-5 text-muted-foreground">
                    <li>el login deja de ofrecer accesos rápidos y <code>/demo-login</code> deja de existir;</li>
                    <li>las cuentas de demostración no podrán entrar ni con contraseña (no se borran);</li>
                    <li>los seeders de demostración ya no siembran nada.</li>
                  </ul>
                  <p v-if="!demo.has_real_admin" class="flex items-start gap-1.5 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-700">
                    <AlertCircle class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    Antes crea un administrador propio (no demo) en Usuarios y permisos: con la base en vivo, las cuentas demo ya no entran.
                  </p>
                </template>
                <template v-else>
                  <p>Volver a demostración <strong>vuelve a habilitar las cuentas demo</strong> y los seeders de demostración. Hazlo solo si esta base no tiene datos reales.</p>
                </template>
                <div class="space-y-1.5 pt-1">
                  <Label>Escribe <strong>CONFIRMO</strong> para continuar</Label>
                  <Input v-model="demoForm.confirmation" autocomplete="off" placeholder="CONFIRMO" />
                  <p v-if="demoForm.errors.confirmation" class="flex items-center gap-1 text-xs text-rose-600">
                    <AlertCircle class="h-3.5 w-3.5" /> {{ demoForm.errors.confirmation }}
                  </p>
                </div>
              </div>
              <div class="flex justify-end gap-2 border-t border-border px-6 py-4">
                <Button variant="secondary" @click="close">Cancelar</Button>
                <Button :variant="demo.clinic_live ? 'destructive' : 'primary'"
                  :disabled="demoForm.processing || demoForm.confirmation.trim().toUpperCase() !== 'CONFIRMO'"
                  @click="confirmLiveChange">
                  {{ demo.clinic_live ? 'Volver a demostración' : 'Declarar en vivo' }}
                </Button>
              </div>
            </div>
          </template>
        </Dialog>

        <!-- ===== Usuarios y permisos ===== -->
        <TabsContent v-if="isAdmin" value="usuarios">
          <Tabs v-model="permTab">
            <TabsList class="mb-4">
              <TabsTrigger value="lista"><Users class="h-4 w-4" /> Usuarios</TabsTrigger>
              <TabsTrigger value="roles"><ShieldCheck class="h-4 w-4" /> Roles y plantillas</TabsTrigger>
            </TabsList>

            <!-- Sub-pestaña: Usuarios -->
            <TabsContent value="lista">
            <!-- Lista de usuarios -->
            <Card class="cr-rise">
              <CardHeader>
                <CardTitle class="flex flex-wrap items-center justify-between gap-2">
                  <span class="flex items-center gap-2"><Users class="h-[18px] w-[18px] text-primary" /> Usuarios</span>
                  <span class="flex items-center gap-2">
                    <!-- Directorio LDAP o AD (docs/LDAP.md): mapeo de grupos, prueba y sincronización. -->
                    <Button variant="secondary" size="sm" @click="router.visit('/configuracion/directorio')"><Network class="h-4 w-4" /> Directorio LDAP</Button>
                    <Button size="sm" @click="openUserModal()"><Plus class="h-4 w-4" /> Nuevo usuario</Button>
                  </span>
                </CardTitle>
              </CardHeader>
              <CardContent class="space-y-3">
                <div class="relative max-w-sm">
                  <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                  <Input v-model="userSearch" class="pl-9" placeholder="Buscar usuario…" />
                </div>
                <div class="overflow-x-auto rounded-md border border-border">
                  <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-xs text-muted-foreground">
                      <tr>
                        <th class="px-3 py-2 text-left font-medium">Nombre</th>
                        <th class="px-3 py-2 text-left font-medium">Usuario</th>
                        <th class="px-3 py-2 text-left font-medium">Correo</th>
                        <th class="px-3 py-2 text-left font-medium">Rol</th>
                        <th class="px-3 py-2 text-left font-medium">Unidad</th>
                        <th class="px-3 py-2 text-left font-medium">PIN</th>
                        <th class="px-3 py-2 text-left font-medium">Estado</th>
                        <th class="px-3 py-2"></th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="u in filteredUsers" :key="u.id" class="border-t border-border">
                        <td class="px-3 py-2 font-medium">{{ u.name }}</td>
                        <td class="px-3 py-2 font-mono text-xs">{{ u.username ?? '—' }}</td>
                        <td class="px-3 py-2 text-muted-foreground">{{ u.email ?? '—' }}</td>
                        <td class="px-3 py-2"><Badge tone="teal">{{ u.role_label }}</Badge></td>
                        <td class="px-3 py-2">{{ u.branch ?? '—' }}</td>
                        <td class="px-3 py-2 font-mono tabular-nums">{{ u.pin ?? '—' }}</td>
                        <td class="px-3 py-2"><Badge :tone="u.active ? 'emerald' : 'neutral'">{{ u.active ? 'Activo' : 'Inactivo' }}</Badge></td>
                        <td class="px-3 py-2">
                          <div class="flex items-center justify-end gap-1">
                            <Button variant="ghost" size="sm" title="Editar" @click="openUserModal(u)"><Pencil class="h-3.5 w-3.5" /></Button>
                            <Button variant="secondary" size="sm" @click="openPermissions(u)"><ShieldHalf class="h-3.5 w-3.5" /> Permisos</Button>
                          </div>
                        </td>
                      </tr>
                      <tr v-if="!filteredUsers.length"><td colspan="7" class="px-3 py-4 text-center text-xs text-muted-foreground">Sin usuarios.</td></tr>
                    </tbody>
                  </table>
                </div>
              </CardContent>
            </Card>

            </TabsContent>

            <!-- Sub-pestaña: Roles y plantillas -->
            <TabsContent value="roles">
            <!-- Plantillas por rol -->
            <Card class="cr-rise">
              <CardHeader>
                <CardTitle class="flex flex-wrap items-center justify-between gap-2">
                  <span class="flex items-center gap-2"><ShieldCheck class="h-[18px] w-[18px] text-primary" /> Plantillas por rol</span>
                  <span class="flex items-center gap-2">
                    <Select v-model="tplRole" class="w-48" @change="loadRoleTemplate">
                      <option v-for="r in roles" :key="r.value" :value="r.value">{{ r.label }}</option>
                    </Select>
                    <Button size="sm" @click="saveRoleTemplate"><CheckCircle2 class="h-4 w-4" /> Guardar</Button>
                  </span>
                </CardTitle>
              </CardHeader>
              <CardContent class="space-y-4">
                <p class="text-xs text-muted-foreground">Default que heredan los usuarios de ese rol. <strong>Default</strong> = comportamiento actual por rol; o fuerza visible/oculta para todo el rol.</p>
                <div class="flex flex-wrap items-center gap-2 rounded-md border border-border bg-muted/20 p-2">
                  <template v-if="hasProcViews">
                    <span class="text-[11px] text-muted-foreground">Preset Procedimientos:</span>
                    <Button variant="secondary" size="sm" @click="applyProcPreset('radiologia')">Radiología</Button>
                    <Button v-if="system.surgical_visible" variant="secondary" size="sm" @click="applyProcPreset('hospitalario')">Hospitalario</Button>
                  </template>
                  <span class="ml-auto flex items-center gap-1.5">
                    <span class="text-[11px] text-muted-foreground">Todo:</span>
                    <Button variant="ghost" size="sm" @click="bulkTpl('default')">Default</Button>
                    <Button variant="ghost" size="sm" @click="bulkTpl('on')">Visible</Button>
                    <Button variant="ghost" size="sm" @click="bulkTpl('off')">Oculta</Button>
                  </span>
                </div>
                <div v-for="g in viewGroups" :key="g.group" class="space-y-1.5">
                  <h4 class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">{{ g.group }}</h4>
                  <div class="space-y-1.5">
                    <div v-for="v in g.views" :key="v.key" class="rounded-md border border-border px-2 py-1.5">
                      <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                        <span class="min-w-[8rem] flex-1 truncate text-sm">{{ v.label }}
                          <span v-if="v.sensitive" title="Sensible: el rol manda">🔒</span>
                          <span v-if="v.feature" class="ml-0.5 text-[10px] text-amber-600" title="Depende de un módulo global">⚑</span>
                        </span>
                        <div v-for="cap in v.caps" :key="cap" class="flex items-center gap-1">
                          <span class="text-[10px] font-medium text-muted-foreground">{{ capShort(cap) }}</span>
                          <Select v-model="tplState[ck(v.key, cap)]" class="h-7 w-[4.5rem] text-xs">
                            <option value="default">Default</option>
                            <option value="on">Sí</option>
                            <option value="off">No</option>
                          </Select>
                        </div>
                      </div>
                    </div>
                  </div>
                </div>
              </CardContent>
            </Card>
            </TabsContent>
          </Tabs>

          <!-- Modal (lightbox): permisos por usuario -->
          <Dialog v-model:open="permModal" variant="modal" title="Permisos de usuario" content-class="max-w-4xl">
            <template #default="{ close }">
              <div v-if="permUser" class="flex max-h-[90vh] flex-col">
                <div class="shrink-0 border-b border-border px-6 py-4">
                  <h2 class="flex items-center gap-2 text-base font-semibold text-foreground">
                    <ShieldHalf class="h-[18px] w-[18px] text-primary" /> Vistas de {{ permUser.name }}
                    <Badge tone="teal">{{ permUser.role_label }}</Badge>
                  </h2>
                </div>
                <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
                  <!-- Matriz 2, renglón 67: copiar permisos de otro usuario a esta cuenta o a un grupo. -->
                  <CopyPermissions :target="permUser" :users="users" @done="permModal = false" />
                  <p class="text-xs text-muted-foreground">Por vista defines <strong>Ver / Crear / Editar / Eliminar</strong>: cada uno <strong>Hereda</strong> del rol o lo fuerzas <strong>Sí/No</strong>. El ✓/✕ es el resultado efectivo. Lo global manda por encima; las vistas 🔒 (sensibles) solo se pueden restringir.</p>
                  <div class="flex flex-wrap items-center gap-2 rounded-md border border-border bg-muted/20 p-2">
                    <div class="relative w-44">
                      <Search class="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-muted-foreground" />
                      <Input v-model="permSearch" class="h-8 pl-8 text-xs" placeholder="Buscar vista…" />
                    </div>
                    <span class="text-[11px] text-muted-foreground">Todo:</span>
                    <Button variant="ghost" size="sm" @click="bulkPerm('inherit')">Hereda</Button>
                    <Button variant="ghost" size="sm" @click="bulkPerm('on')">Sí</Button>
                    <Button variant="ghost" size="sm" @click="bulkPerm('off')">No</Button>
                    <span class="ml-auto flex items-center gap-1.5">
                      <span class="text-[11px] text-muted-foreground">Copiar de rol:</span>
                      <Select v-model="copyRole" class="h-8 w-40 text-xs"><option v-for="r in roles" :key="r.value" :value="r.value">{{ r.label }}</option></Select>
                      <Button variant="secondary" size="sm" @click="copyFromRole(copyRole)">Aplicar</Button>
                    </span>
                  </div>
                  <div v-for="g in filteredGroups" :key="g.group" class="space-y-1.5">
                    <div class="flex items-center gap-2">
                      <h4 class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">{{ g.group }}</h4>
                      <span class="text-[10px] text-muted-foreground/70">
                        <button type="button" class="hover:text-foreground" @click="bulkPerm('inherit', g.group)">hereda</button> ·
                        <button type="button" class="hover:text-foreground" @click="bulkPerm('on', g.group)">sí</button> ·
                        <button type="button" class="hover:text-foreground" @click="bulkPerm('off', g.group)">no</button>
                      </span>
                    </div>
                    <div class="space-y-1.5">
                      <div v-for="v in g.views" :key="v.key" class="rounded-md border border-border px-2 py-1.5">
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                          <span class="min-w-[8rem] flex-1 truncate text-sm">{{ v.label }}
                            <span v-if="v.sensitive" title="Sensible: no se puede dar de más">🔒</span>
                            <span v-if="v.feature" class="ml-0.5 text-[10px] text-amber-600" title="Depende de un módulo global">⚑</span>
                          </span>
                          <div v-for="cap in v.caps" :key="cap" class="flex items-center gap-1">
                            <span class="text-[10px] font-medium text-muted-foreground">{{ capShort(cap) }}</span>
                            <Select v-model="permState[ck(v.key, cap)]" class="h-7 w-[4.5rem] text-xs">
                              <option value="inherit">Hereda</option>
                              <option value="on">Sí</option>
                              <option value="off">No</option>
                            </Select>
                            <span class="w-3 text-[11px]" :class="effectiveCap(v, cap) ? 'text-emerald-600' : 'text-muted-foreground/40'">{{ effectiveCap(v, cap) ? '✓' : '✕' }}</span>
                          </div>
                        </div>
                      </div>
                    </div>
                  </div>
                </div>
                <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
                  <Button variant="secondary" @click="close">Cerrar</Button>
                  <Button @click="savePermissions"><CheckCircle2 class="h-4 w-4" /> Guardar</Button>
                </div>
              </div>
            </template>
          </Dialog>
        </TabsContent>
      </Tabs>

      <!-- Modal: alta/edición de usuario -->
      <Dialog v-model:open="userModal" variant="modal" title="Usuario">
        <template #default="{ close }">
          <div class="flex max-h-[92vh] flex-col">
            <div class="shrink-0 border-b border-border px-6 py-4"><h2 class="text-base font-semibold text-foreground">{{ userForm.id ? 'Editar usuario' : 'Nuevo usuario' }}</h2></div>
            <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
              <div class="grid gap-3 sm:grid-cols-2">
                <div class="space-y-1.5"><Label>Nombre</Label><Input v-model="userForm.name" /></div>
                <div class="space-y-1.5">
                  <Label>Usuario</Label><Input v-model="userForm.username" autocomplete="off" autocapitalize="none" :invalid="!!userForm.errors.username" />
                  <p v-if="userForm.errors.username" class="text-xs text-rose-600">{{ userForm.errors.username }}</p>
                </div>
                <div class="space-y-1.5">
                  <Label>Correo (opcional)</Label><Input v-model="userForm.email" type="email" :invalid="!!userForm.errors.email" />
                  <p v-if="userForm.errors.email" class="text-xs text-rose-600">{{ userForm.errors.email }}</p>
                </div>
                <div class="space-y-1.5">
                  <Label>{{ userForm.id ? 'Contraseña temporal (opcional)' : 'Contraseña' }}</Label><Input v-model="userForm.password" type="password" autocomplete="new-password" />
                  <p v-if="userForm.id" class="text-xs text-muted-foreground">Para quien no tiene correo: la escribes aquí, se la das en persona y la cambia en Mi cuenta. Queda en la bitácora.</p>
                </div>
                <div class="space-y-1.5">
                  <Label>Rol</Label>
                  <Select v-model="userForm.role"><option v-for="r in roles" :key="r.value" :value="r.value">{{ r.label }}</option></Select>
                </div>
                <div class="space-y-1.5">
                  <Label>Unidad</Label>
                  <Select v-model="userForm.branch_id"><option :value="null">—</option><option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option></Select>
                </div>
                <!-- MF-04: la cuenta Dependencia solo ve los estudios de su convenio -->
                <div v-if="Number(userForm.role) === 9" class="space-y-1.5 sm:col-span-2">
                  <Label>Convenio de la dependencia</Label>
                  <Select v-model="userForm.payer_id">
                    <option :value="null">Elige el convenio</option>
                    <option v-for="p in payers" :key="p.id" :value="p.id">{{ p.name }}{{ p.active ? '' : ' (inactivo)' }}</option>
                  </Select>
                  <p v-if="userForm.errors.payer_id" class="text-xs text-rose-600">{{ userForm.errors.payer_id }}</p>
                  <p v-else class="text-xs text-muted-foreground">Solo verá los estudios y resultados de este convenio.</p>
                </div>
                <!-- MF-03: el Médico referente solo ve los estudios que él envió -->
                <div v-if="Number(userForm.role) === 4" class="space-y-1.5 sm:col-span-2">
                  <Label>Ficha de médico que envía</Label>
                  <Select v-model="userForm.doctor_id">
                    <option :value="null">Elige al médico</option>
                    <option v-for="d in referringDoctors" :key="d.id" :value="d.id">{{ d.name }}</option>
                  </Select>
                  <p v-if="userForm.errors.doctor_id" class="text-xs text-rose-600">{{ userForm.errors.doctor_id }}</p>
                  <p v-else class="text-xs text-muted-foreground">Solo verá los estudios que este médico envió y sus resultados aprobados.</p>
                </div>
                <div class="space-y-1.5"><Label>Cédula profesional</Label><Input v-model="userForm.professional_id" /></div>
                <!-- Firma del PDF de resultados: se imprimen solo si existen -->
                <div class="space-y-1.5"><Label>Especialidad</Label><Input v-model="userForm.specialty" placeholder="Solo médicos que firman reportes" /></div>
                <div class="space-y-1.5"><Label>Cédula de especialidad</Label><Input v-model="userForm.specialty_professional_id" /></div>
              </div>
              <!-- Firma digitalizada (MF-01): se estampa en el PDF de interpretación de quien aprueba -->
              <div class="space-y-1.5">
                <Label>Firma digitalizada</Label>
                <div v-if="editingSignatureUrl && !userForm.remove_signature" class="flex items-center gap-3">
                  <img :src="editingSignatureUrl" alt="Firma digitalizada" class="h-16 max-w-[240px] rounded border border-border bg-white object-contain p-1" />
                  <Button type="button" size="sm" variant="secondary" @click="userForm.remove_signature = true; userForm.signature = null; if (userSignatureInput) userSignatureInput.value = ''">Quitar firma</Button>
                </div>
                <p v-else-if="userForm.remove_signature" class="text-xs text-amber-700">
                  La firma se quitará al guardar.
                  <button type="button" class="underline" @click="userForm.remove_signature = false">Deshacer</button>
                </p>
                <input
                  ref="userSignatureInput"
                  type="file"
                  accept="image/png,image/jpeg"
                  class="block w-full text-sm text-muted-foreground file:mr-3 file:rounded-md file:border file:border-border file:bg-muted file:px-3 file:py-1.5 file:text-sm file:font-medium file:text-foreground hover:file:bg-muted/70"
                  @change="onUserSignature"
                />
                <p class="text-xs text-muted-foreground">
                  PNG o JPG, máx. 1 MB. Solo para médicos que firman reportes.
                  <span v-if="editingSignatureUrl && !userForm.remove_signature">Subir otra la reemplaza.</span>
                </p>
                <p v-if="userForm.errors.signature" class="text-xs text-rose-600">{{ userForm.errors.signature }}</p>
              </div>
              <div class="flex flex-wrap gap-4">
                <label class="flex items-center gap-2 text-sm"><input v-model="userForm.show_kpis" type="checkbox" class="h-4 w-4 accent-[var(--primary)]" /> Recibe KPIs</label>
                <label class="flex items-center gap-2 text-sm"><input v-model="userForm.active" type="checkbox" class="h-4 w-4 accent-[var(--primary)]" /> Activo</label>
              </div>
            </div>
            <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
              <Button variant="secondary" @click="close">Cancelar</Button>
              <Button variant="primary" :disabled="userForm.processing || !userForm.name || (!userForm.username && !userForm.email)" @click="saveUser">Guardar</Button>
            </div>
          </div>
        </template>
      </Dialog>
    </div>
  </AppLayout>
</template>
