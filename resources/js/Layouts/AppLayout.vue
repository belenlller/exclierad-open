<script setup>
import { ref, computed, onMounted } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import {
  LayoutDashboard, Calendar, ClipboardList, FileText, Users, FolderCog,
  Wallet, BarChart3, Warehouse, Megaphone, FileCheck2,
  ChevronLeft, ChevronRight, LogOut, PanelLeft, Activity, ReceiptText, BadgeDollarSign, Network, Settings, Calculator, Scissors, GraduationCap, Pin,
  CreditCard, // Caja (feat/caja)
} from 'lucide-vue-next';
// Biopsias: ícono del módulo (import aparte para no tocar la lista compartida).
import { Microscope } from 'lucide-vue-next';
// Hemodiálisis (solo en la instancia que la enciende): ícono del módulo.
import { Droplets } from 'lucide-vue-next';
// Matriz 2, renglón 15: estudios compartidos conmigo (acceso temporal).
import { KeyRound, CircleHelp } from 'lucide-vue-next';
// Informes (cédula PACS/RIS): ícono del módulo.
import { FileStack } from 'lucide-vue-next';
// PACS: bandeja de ligado de estudios de Orthanc.
import { ScanSearch } from 'lucide-vue-next';
import { Disc3 } from 'lucide-vue-next';
import { ScrollText } from 'lucide-vue-next';
// Interfaz HL7 v2.x.
import { Cable } from 'lucide-vue-next';
// Demo público: aviso de solo consulta en cuentas y configuración.
import { Lock } from 'lucide-vue-next';
import PublicDemoNotice from '@/Components/PublicDemoNotice.vue';
import { cn } from '@/lib/utils';
import BrandMark from '@/Components/BrandMark.vue';
import BranchSelector from '@/Components/BranchSelector.vue';
import { useBrand } from '@/composables/useBrand';
// BX-14/BX-20: diálogos propios (confirmar, pedir dato, avisar) en lugar de los nativos del navegador.
import { AppDialogs } from '@/Components/ui/dialog';

const page = usePage();
const brand = useBrand();
const rail = ref(false);

const user = computed(() => page.props.auth?.user);
// Unidades del selector global (HandleInertiaRequests::branchScope): activas y a su alcance.
const branchScope = computed(() => page.props.branchScope ?? { branches: [], active_id: null, sees_all: false });

// Navegación — iconos Lucide con propósito (DESIGN-SYSTEM §1).
// `can` = clave de permiso (C-2); si está presente, el ítem solo se muestra si el rol lo tiene.
// `feature` = feature flag de instalación (separación RIS/LIS); si está, el ítem se oculta
// cuando el flag correspondiente está apagado en Configuración del Sistema.
// `view` = llave del registro de vistas (control por usuario/rol, 3.ª capa). El resolver del
// backend (ViewAccess) ya incorpora el flag global y el permiso por rol; aquí solo se consume.
const navItems = [
  { title: 'Inicio', icon: LayoutDashboard, path: '/dashboard' },
  { title: 'Agenda', icon: Calendar, path: '/agenda', view: 'menu.agenda' },
  { title: 'AgendaQX', icon: Scissors, path: '/agenda-qx', view: 'menu.agenda_qx' },
  { title: 'Lista de Trabajo', icon: ClipboardList, path: '/main', view: 'menu.worklist' },
  { title: 'Procedimientos', icon: FileText, path: '/interpretations', view: 'menu.interpretaciones' },
  // Informes (cédula PACS/RIS): administración, plantillas y frases, formularios y reportes propios.
  { title: 'Informes', icon: FileStack, path: '/informes', view: 'menu.interpretaciones', can: 'consultar_interpretaciones' },
  // Biopsias (procedimientos intervencionistas): bandera biopsias_enabled + Gate ver-biopsias.
  { title: 'Biopsias', icon: Microscope, path: '/biopsias', view: 'menu.biopsias' },
  // Hemodiálisis: la vista solo existe con la bandera de instancia features.hemodialisis.
  { title: 'Hemodiálisis', icon: Droplets, path: '/hemodialisis', view: 'menu.hemodialisis' },
  { title: 'Hospital Escuela', icon: GraduationCap, path: '/docencia', view: 'menu.docencia' },
  { title: 'Pacientes', icon: Users, path: '/patients', view: 'menu.pacientes' },
  { title: 'Catálogos', icon: FolderCog, path: '/catalogs', view: 'menu.catalogos' },
  { title: 'DICOM / Worklist', icon: Network, path: '/dicom', view: 'menu.dicom' },
  { title: 'Integración HL7', icon: Cable, path: '/integraciones/hl7', view: 'menu.hl7' }, // docs/HL7.md
  { title: 'Ligado PACS', icon: ScanSearch, path: '/imagenes/revision', view: 'menu.pacs' },
  // `match`: el menú también se marca en /medios/importar (importación de estudios previos).
  { title: 'Discos DICOM', icon: Disc3, path: '/medios/discos', match: '/medios/', view: 'menu.medios' },
  { title: 'Finanzas', icon: Wallet, path: '/finances', view: 'menu.finanzas' },
  { title: 'Corte de Caja', icon: Calculator, path: '/corte', view: 'menu.corte' },
  { title: 'Tarjetas', icon: CreditCard, path: '/tarjetas', view: 'menu.tarjetas' }, // Caja (feat/caja): cliente frecuente
  { title: 'Facturación', icon: ReceiptText, path: '/facturas', view: 'menu.facturacion' },
  { title: 'Config. Facturación', icon: BadgeDollarSign, path: '/emisores', view: 'menu.config_facturacion' },
  { title: 'Reportes', icon: BarChart3, path: '/reports', view: 'menu.reportes' },
  { title: 'Inventarios', icon: Warehouse, path: '/inventory', view: 'menu.inventarios' },
  { title: 'Marketing', icon: Megaphone, path: '/marketing', view: 'menu.marketing' },
  { title: 'Doc. Legales', icon: FileCheck2, path: '/documentoslegales', view: 'menu.legales' },
  { title: 'Bitácora', icon: ScrollText, path: '/bitacora', view: 'menu.bitacora' }, // PA-09, solo Admin
  { title: 'Créditos IA', icon: Activity, path: '/ai-credits', view: 'menu.creditos' },
  // Matriz 2, renglón 15: solo aparece con algún acceso temporal vigente (`shared`).
  { title: 'Compartidos conmigo', icon: KeyRound, path: '/estudios-compartidos', shared: true },
  { title: 'Configuración', icon: Settings, path: '/configuracion' }, // siempre visible (anti-bloqueo)
];

// Filtra por permisos del backend (C-2). Sin `can` = visible para todo autenticado.
// `adminOnly` = solo rol ADMIN (1) mientras C-2 migra a Policies/Gates.
// `feature` = feature flag de instalación (separación RIS/LIS).
const perms = computed(() => page.props.auth?.can ?? {});
const settings = computed(() => page.props.settings ?? {});
// Visibilidad efectiva por usuario/rol (3.ª capa). Sin `view` = siempre visible (Inicio, Configuración).
const views = computed(() => page.props.auth?.views ?? {});
const visibleNavItems = computed(() => navItems.filter(
  (i) => (!i.view || views.value[i.view] === true) && (!i.can || perms.value[i.can] === true)
    && (!i.shared || (user.value?.shared_studies ?? 0) > 0),
));

const currentPath = computed(() => page.url.split('?')[0]);
const isActive = (path) =>
  path === '/dashboard' ? currentPath.value === '/dashboard' : currentPath.value.startsWith(path);

const currentTitle = computed(() => navItems.find((i) => isActive(i.match ?? i.path))?.title ?? 'Panel');

const userInitials = computed(() => {
  const n = user.value?.name?.trim() ?? '';
  const parts = n.split(/\s+/);
  return ((parts[0]?.[0] ?? 'U') + (parts[1]?.[0] ?? '')).toUpperCase();
});

const userBranchName = computed(() => {
  if (!user.value?.branch_id) return 'Corporativo';
  return branchScope.value.branches.find((b) => b.id === user.value.branch_id)?.short_name ?? 'Unidad';
});

const navigate = (path) => router.get(path, {}, { preserveState: true, preserveScroll: true });
const logout = () => router.post('/logout');

// --- Pacientes fijados (M-006): atajo omnipresente a los seguimientos del usuario ---
// Solo staff clínico (gate `fijar-pacientes` del backend); el paciente nunca lo ve.
const canPin = computed(() => perms.value.fijar_pacientes === true);
const pinned = ref([]);
const pinnedCount = computed(() => pinned.value.length);
const pinnedOpen = ref(false);

// Carga bajo demanda (ligera, no en cada respuesta de Inertia). Fail-silent: un atajo roto
// nunca debe tumbar el layout. El color del nivel llega YA resuelto desde el backend.
const refreshPinned = async () => {
  if (!canPin.value) return;
  try {
    const res = await fetch('/pinned-patients', {
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin',
    });
    if (!res.ok) return;
    const data = await res.json();
    pinned.value = Array.isArray(data.patients) ? data.patients : [];
  } catch (_) {
    /* fail-silent */
  }
};

const togglePinned = () => {
  pinnedOpen.value = !pinnedOpen.value;
  if (pinnedOpen.value) refreshPinned();
};

const gotoPatient = (patientId) => {
  pinnedOpen.value = false;
  router.get(`/patients/${patientId}/expediente`);
};

onMounted(refreshPinned);
</script>

<template>
  <div class="app-shell flex min-h-screen">
    <!-- Sidebar (única zona oscura, slate-900) -->
    <aside
      :class="cn(
        'flex shrink-0 flex-col border-r border-nav-2 bg-nav text-slate-300 transition-[width] duration-150 ease-out',
        rail ? 'w-16' : 'w-64',
      )"
    >
      <!-- Marca (config/brand.php): logotipo para fondo oscuro o logotipo tipográfico -->
      <div class="flex h-16 items-center px-4">
        <BrandMark surface="dark" size="sm" :compact="rail" :title="brand.product" :subtitle="brand.clinic_short" :subtitle-with-logo="false" />
      </div>

      <!-- Perfil -->
      <div v-if="user" class="mx-3 mb-2 flex items-center gap-3 rounded-lg bg-nav-2/60 px-3 py-2.5" :class="{ 'justify-center': rail }">
        <div class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-primary text-xs font-semibold text-white">
          {{ userInitials }}
        </div>
        <div v-show="!rail" class="min-w-0">
          <div class="truncate text-sm font-medium text-white" :title="user.name">{{ user.name }}</div>
          <div class="mt-0.5 flex items-center gap-1.5">
            <span class="rounded bg-teal-500/15 px-1.5 py-0.5 text-[11px] font-medium text-teal-300">{{ user.role_label }}</span>
            <span class="truncate text-[11px] text-slate-400">{{ userBranchName }}</span>
          </div>
        </div>
      </div>

      <!-- Navegación -->
      <nav class="flex-1 space-y-0.5 px-2 py-2">
        <button
          v-for="item in visibleNavItems"
          :key="item.path"
          type="button"
          @click="navigate(item.path)"
          :title="rail ? item.title : undefined"
          :class="cn(
            'group flex w-full items-center gap-3 rounded-md px-3 py-2 text-sm font-medium transition-colors duration-150 ease-out',
            'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1 focus-visible:ring-offset-nav',
            isActive(item.match ?? item.path)
              ? 'bg-nav-2 text-white'
              : 'text-slate-300 hover:bg-white/5 hover:text-white',
            rail && 'justify-center',
          )"
        >
          <span :class="cn('flex items-center', isActive(item.match ?? item.path) && '-ml-px border-l-2 border-primary pl-2.5')">
            <component :is="item.icon" class="h-[18px] w-[18px] shrink-0" />
          </span>
          <span v-show="!rail" class="truncate">{{ item.title }}</span>
        </button>
      </nav>

      <!-- Pie: colapsar + logout -->
      <div class="space-y-0.5 border-t border-nav-2 px-2 py-2">
        <button
          type="button"
          @click="rail = !rail"
          class="flex w-full items-center gap-3 rounded-md px-3 py-2 text-xs font-medium text-slate-400 transition-colors hover:bg-white/5 hover:text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
          :class="{ 'justify-center': rail }"
        >
          <ChevronRight v-if="rail" class="h-4 w-4" />
          <ChevronLeft v-else class="h-4 w-4" />
          <span v-show="!rail">Contraer menú</span>
        </button>
        <button
          type="button"
          @click="logout"
          class="flex w-full items-center gap-3 rounded-md px-3 py-2 text-xs font-medium text-rose-300 transition-colors hover:bg-rose-500/10 hover:text-rose-200 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose-400"
          :class="{ 'justify-center': rail }"
        >
          <LogOut class="h-4 w-4" />
          <span v-show="!rail">Cerrar sesión</span>
        </button>
      </div>
    </aside>

    <!-- Columna principal -->
    <div class="flex min-w-0 flex-1 flex-col">
      <!-- Topbar -->
      <header class="flex h-16 shrink-0 items-center gap-3 border-b border-border bg-card px-6">
        <button
          type="button"
          @click="rail = !rail"
          class="flex h-9 w-9 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
        >
          <PanelLeft class="h-[18px] w-[18px]" />
        </button>
        <h1 class="text-base font-semibold text-foreground">{{ currentTitle }}</h1>

        <div class="ml-auto flex items-center gap-3">
          <!-- Matriz 2, renglón 43: ayuda en línea, abierta en el capítulo de esta pantalla. -->
          <a
            :href="`/ayuda?pantalla=${encodeURIComponent(currentPath)}`"
            aria-label="Ayuda: manual de usuario de esta pantalla"
            class="flex h-9 w-9 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
          >
            <CircleHelp class="h-[18px] w-[18px]" />
          </a>
          <!-- Pacientes fijados (M-006): pin verde + badge de conteo, presente en TODAS las páginas.
               Solo staff clínico (gate del backend). Carga bajo demanda al abrir. -->
          <div v-if="canPin" class="relative">
            <button
              type="button"
              @click="togglePinned"
              title="Pacientes fijados"
              class="relative flex h-9 w-9 items-center justify-center rounded-md text-emerald-600 transition-colors hover:bg-emerald-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            >
              <Pin class="h-[18px] w-[18px]" />
              <span
                v-if="pinnedCount"
                class="absolute -right-0.5 -top-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-emerald-600 px-1 text-[10px] font-semibold leading-none text-white"
              >{{ pinnedCount }}</span>
            </button>

            <!-- Menú desplegable -->
            <div
              v-if="pinnedOpen"
              class="absolute right-0 z-40 mt-2 w-72 overflow-hidden rounded-md border border-border bg-card shadow-lg"
            >
              <div class="flex items-center justify-between border-b border-border px-3 py-2">
                <span class="text-sm font-semibold text-foreground">Pacientes fijados</span>
                <button type="button" class="text-xs text-primary hover:underline" @click="navigate('/dashboard')">Ver todos</button>
              </div>
              <div v-if="!pinnedCount" class="px-3 py-4 text-center text-sm text-muted-foreground">
                Sin pacientes fijados
              </div>
              <ul v-else class="max-h-80 overflow-y-auto py-1">
                <li v-for="p in pinned" :key="p.id">
                  <button
                    type="button"
                    @click="gotoPatient(p.patient_id)"
                    class="flex w-full items-start gap-2 px-3 py-2 text-left transition-colors hover:bg-muted focus-visible:outline-none focus-visible:bg-muted"
                  >
                    <Pin :class="['mt-0.5 h-4 w-4 shrink-0', p.color]" />
                    <span class="min-w-0 flex-1">
                      <span class="block truncate text-sm font-medium text-foreground">{{ p.name }}</span>
                      <span class="block truncate text-xs text-muted-foreground">{{ p.reason || p.level_label }}</span>
                    </span>
                  </button>
                </li>
              </ul>
            </div>
          </div>

          <span class="hidden text-sm text-muted-foreground md:block">{{ user?.name }}</span>
          <!-- Unidad activa: selector para quien ve todas (y hay más de una); etiqueta para los demás. -->
          <BranchSelector
            v-if="user"
            :branches="branchScope.branches"
            :active-id="branchScope.active_id"
            :allow-all="branchScope.sees_all"
          />
        </div>
      </header>
      <!-- Demo público: aviso discreto en toda la app (es demostración, datos ficticios, se borra; créditos). -->
      <PublicDemoNotice />

      <!-- Contenido -->
      <main class="flex-1 overflow-y-auto bg-background p-6">
        <!-- Demo público: cuentas, permisos y configuración se consultan, pero no se cambian (DemoPublicoBloqueaConfiguracion). -->
        <p
          v-if="page.props.publicDemoNotice"
          role="status"
          class="mb-4 flex items-center gap-2 rounded-md border border-border bg-muted px-3 py-2 text-sm text-muted-foreground"
        >
          <Lock class="h-4 w-4 shrink-0" aria-hidden="true" />
          En la demostración pública los cambios de configuración, cuentas y permisos están deshabilitados; aquí solo se consulta.
        </p>
        <slot />
      </main>
    </div>
    <AppDialogs />
  </div>
</template>
