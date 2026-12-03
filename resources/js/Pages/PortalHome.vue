<script setup>
import { Head, router } from '@inertiajs/vue3';
import { LogOut, FileText, ShieldCheck, Users, Clock, Image as ImageIcon, CreditCard, Mail, Phone, Eye } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import BrandMark from '@/Components/BrandMark.vue';
import PortalPrivacyNotice from '@/Components/PortalPrivacyNotice.vue';
import { useBrand } from '@/composables/useBrand';

const brand = useBrand();

const props = defineProps({
  account: Object, channels: Array, links: Array, studies: Array, accessLog: Array, successMessage: String,
  // Caja (feat/caja): saldo de cliente frecuente por expediente [{ patient_id, name, balance }].
  loyalty: { type: Array, default: () => [] },
});
const fmtPts = (n) => Number(n || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

function logout() { router.post('/portal/logout'); }
// «Agregar contacto» se quitó (29-nov-2026, H8): un contacto agregado no se podía verificar y no servía para
// entrar. Vuelve cuando exista la verificación por código del contacto nuevo.

const relLabel = { self: 'Yo', representative: 'Represento', tutor: 'Tutor de' };
const actionLabel = {
  PATIENT_PORTAL_TOKEN_OPENED: 'Se abrió un enlace o QR',
  PATIENT_PORTAL_TOKEN_ACCESS: 'Acceso por enlace (fecha de nacimiento correcta)',
  PATIENT_PORTAL_2FA_FAILED: 'Fecha de nacimiento incorrecta',
  PATIENT_PORTAL_TOKEN_LOCKED: 'Enlace bloqueado por intentos fallidos',
  PATIENT_PORTAL_TOKEN_REJECTED: 'Intento con un enlace vencido o revocado',
  PATIENT_ACCOUNT_LOGIN: 'Inicio de sesión',
  RESULT_REPORT_VIEW: 'Consulta de la interpretación',
  RESULT_PDF_VIEW: 'Consulta del PDF',
  RESULT_PDF_DOWNLOAD: 'Descarga del PDF',
  RESULT_IMAGES_VIEW: 'Apertura del visor de imágenes',
  RESULT_TOKEN_ISSUED: 'La clínica emitió un enlace',
  RESULT_TOKEN_REISSUED: 'Recepción reemitió un enlace',
  RESULT_FICHA_PRINTED: 'Recepción imprimió una ficha con QR',
  RESULT_TOKEN_REVOKED: 'La clínica revocó un enlace',
};
const viaLabel = { token: 'por enlace', account: 'con su cuenta', staff: 'personal de la clínica' };
function fmt(iso) { return iso ? new Date(iso).toLocaleString('es-MX', { dateStyle: 'medium', timeStyle: 'short' }) : ''; }
function studyPdf(id) { window.open(`/resultados/pdf/${id}`, '_blank'); }
// El visor se abre con un enlace firmado de 30 min atado a ese estudio (queda en la bitácora).
function openImages(id) { window.open(`/resultados/estudio/${id}/imagenes`, '_blank'); }
</script>

<template>
  <Head title="Mi cuenta · Portal de pacientes"><meta name="robots" content="noindex, nofollow" /></Head>

  <div class="font-sans flex min-h-screen flex-col bg-background text-foreground">
    <header class="border-b border-border bg-card">
      <div class="mx-auto flex h-14 max-w-6xl items-center gap-3 px-4 sm:px-6">
        <BrandMark size="sm" :title="brand.clinic_name" :subtitle="'Mi cuenta' + (account?.name ? ' · ' + account.name : '')" />
        <Button class="ml-auto" variant="secondary" size="sm" @click="logout"><LogOut class="h-4 w-4" />Cerrar sesión</Button>
      </div>
    </header>

    <main class="mx-auto w-full max-w-6xl flex-1 space-y-6 px-4 py-6 sm:px-6">
      <p v-if="successMessage" class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm text-emerald-700">{{ successMessage }}</p>

      <!-- Expedientes ligados -->
      <section>
        <h2 class="mb-2 flex items-center gap-1.5 text-sm font-semibold text-muted-foreground"><Users class="h-4 w-4" />Expedientes en su cuenta</h2>
        <div class="flex flex-wrap gap-2">
          <Badge v-for="l in links" :key="l.patient_id" :tone="l.relationship === 'self' ? 'teal' : 'neutral'">
            {{ relLabel[l.relationship] }}: {{ l.name }}
          </Badge>
          <span v-if="!links?.length" class="text-sm text-muted-foreground">Sin expedientes ligados.</span>
        </div>
      </section>

      <!-- Caja (feat/caja): saldo de la tarjeta de cliente frecuente -->
      <section v-if="loyalty.length">
        <h2 class="mb-2 flex items-center gap-1.5 text-sm font-semibold text-muted-foreground"><CreditCard class="h-4 w-4" />Mis puntos de cliente frecuente</h2>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
          <div v-for="l in loyalty" :key="l.patient_id" class="rounded-lg border border-border bg-card p-4">
            <div class="text-xs text-muted-foreground">{{ l.name }}</div>
            <div class="mt-1 font-mono text-2xl font-semibold tabular-nums text-foreground">{{ fmtPts(l.balance) }} pts</div>
            <div class="text-xs text-muted-foreground">1 punto = $1 en su siguiente estudio.</div>
          </div>
        </div>
      </section>

      <!-- Historial de estudios -->
      <section>
        <h2 class="mb-3 flex items-center gap-1.5 text-sm font-semibold text-muted-foreground"><FileText class="h-4 w-4" />Todos mis estudios ({{ studies?.length || 0 }})</h2>
        <div v-if="!studies?.length" class="rounded-lg border border-border bg-muted/40 py-8 text-center text-sm text-muted-foreground">Aún no hay estudios en su expediente.</div>
        <div v-else class="grid gap-3 sm:grid-cols-2">
          <div v-for="s in studies" :key="s.id" class="rounded-lg border border-border bg-card p-4">
            <div class="mb-1 flex items-center justify-between">
              <span class="text-sm font-semibold">Estudio #{{ s.id }}</span>
              <Badge tone="teal">{{ s.branch?.name }}</Badge>
            </div>
            <p class="text-xs text-muted-foreground">{{ (s.study_date || '').substring(0,10) }} · {{ s.patient?.first_name }} {{ s.patient?.paternal_last_name }}</p>
            <div class="mt-2 flex flex-wrap gap-1">
              <Badge v-for="t in s.study_types" :key="t.id" tone="neutral">{{ t.name }}</Badge>
            </div>
            <div class="mt-3 flex items-center justify-between border-t border-border pt-2">
              <!-- Biopsias: has_biopsy_result = resultado de biopsia firmado (lo calcula el servidor). -->
              <span class="text-xs" :class="s.interpretations?.length || s.has_biopsy_result ? 'text-emerald-600' : 'text-muted-foreground'">
                {{ s.interpretations?.length ? 'Interpretación aprobada' : s.has_biopsy_result ? 'Resultado de biopsia firmado' : 'En proceso' }}
              </span>
              <div class="flex gap-2">
                <Button as="a" :href="`/resultados/estudio/${s.id}`" size="sm" variant="secondary"><Eye class="h-4 w-4" />Ver resultado</Button>
                <Button v-if="s.pacs_study_uid" size="sm" variant="secondary" @click="openImages(s.id)"><ImageIcon class="h-4 w-4" />Ver imágenes</Button>
                <Button v-if="s.interpretations?.length || s.has_biopsy_result" size="sm" variant="secondary" @click="studyPdf(s.id)"><FileText class="h-4 w-4" />Ver PDF</Button>
              </div>
            </div>
          </div>
        </div>
      </section>

      <div class="grid gap-6 lg:grid-cols-2">
        <!-- Trazabilidad -->
        <section>
          <h2 class="mb-3 flex items-center gap-1.5 text-sm font-semibold text-muted-foreground"><Clock class="h-4 w-4" />Accesos a su expediente (trazabilidad)</h2>
          <div class="rounded-lg border border-border bg-card divide-y divide-border">
            <div v-for="(a, i) in accessLog" :key="i" class="flex items-center justify-between px-4 py-2 text-sm">
              <span>{{ actionLabel[a.action] || a.action }}<span v-if="a.study_id" class="text-muted-foreground"> · estudio #{{ a.study_id }}</span><span v-if="a.via && viaLabel[a.via]" class="text-muted-foreground"> · {{ viaLabel[a.via] }}</span></span>
              <span class="text-xs text-muted-foreground">{{ fmt(a.at) }}</span>
            </div>
            <div v-if="!accessLog?.length" class="px-4 py-6 text-center text-sm text-muted-foreground">Sin accesos registrados.</div>
          </div>
        </section>

        <!-- Canales de contacto -->
        <section>
          <h2 class="mb-3 flex items-center gap-1.5 text-sm font-semibold text-muted-foreground"><ShieldCheck class="h-4 w-4" />Mis contactos</h2>
          <div class="rounded-lg border border-border bg-card divide-y divide-border">
            <div v-for="c in channels" :key="c.id" class="flex items-center justify-between px-4 py-2 text-sm">
              <span class="inline-flex items-center gap-1.5"><Mail v-if="c.type === 'email'" class="h-4 w-4 text-muted-foreground" /><Phone v-else class="h-4 w-4 text-muted-foreground" />{{ c.value }}</span>
              <Badge :tone="c.verified_at ? 'emerald' : 'amber'">{{ c.verified_at ? 'Verificado' : 'Sin verificar' }}</Badge>
            </div>
          </div>
          <p class="mt-2 text-xs text-muted-foreground">Si cambia de correo o de número, avise a la clínica para actualizarlo.</p>
        </section>
      </div>
    </main>

    <PortalPrivacyNotice class="mx-auto w-full max-w-6xl px-4 pb-6 sm:px-6" />
  </div>
</template>
