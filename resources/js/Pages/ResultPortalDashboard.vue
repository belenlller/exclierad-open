<script setup>
import { computed } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import {
  LogOut, FileText, Download, Image as ImageIcon, BadgeCheck, Clock, MapPin,
  UserCircle, ShieldCheck, History,
} from 'lucide-vue-next';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import BrandMark from '@/Components/BrandMark.vue';
import PortalPrivacyNotice from '@/Components/PortalPrivacyNotice.vue';
import { useBrand } from '@/composables/useBrand';

// Pantalla del resultado de UN estudio (D-11): interpretación aprobada (HTML saneado en el servidor)
// + PDF + «Ver imágenes» (visor atado a este estudio por enlace firmado). Por enlace/QR solo se ve
// este estudio; el historial completo es con cuenta.
const brand = useBrand();

const props = defineProps({
  via: String, // 'token' | 'account'
  patient: Object,
  study: Object,
  reports: { type: Array, default: () => [] },
  images: { type: Object, default: () => ({ pacs: false }) },
  sessionEndsAt: String,
  claimUntil: String,
  hasAccount: Boolean,
});

const pdfUrl = computed(() => `/resultados/pdf/${props.study.id}`);
const imagesUrl = computed(() => `/resultados/estudio/${props.study.id}/imagenes`);

function fmtDate(iso, withTime = false) {
  if (!iso) return '';
  const opts = withTime ? { dateStyle: 'long', timeStyle: 'short' } : { day: '2-digit', month: 'long', year: 'numeric' };
  return new Date(iso).toLocaleString('es-MX', opts);
}

function logout() {
  if (props.via === 'account') router.post('/portal/logout');
  else router.post('/resultados/logout');
}
</script>

<template>
  <Head title="Mi resultado">
    <meta name="robots" content="noindex, nofollow" />
  </Head>

  <div class="app-shell font-sans flex min-h-screen flex-col bg-background text-foreground">
    <header class="border-b border-border bg-card">
      <div class="mx-auto flex h-14 max-w-5xl items-center gap-3 px-4 sm:px-6">
        <BrandMark size="sm" :title="brand.clinic_name" subtitle="Portal de pacientes" />
        <div class="ml-auto flex items-center gap-3">
          <span v-if="patient?.full_name" class="hidden items-center gap-1.5 text-sm text-muted-foreground sm:flex">
            <UserCircle class="h-4 w-4" />
            <span class="font-medium text-foreground">{{ patient.full_name }}</span>
          </span>
          <Button v-if="via === 'account'" as="a" href="/portal" variant="secondary" size="sm">
            <History class="h-4 w-4" />Todos mis estudios
          </Button>
          <Button variant="secondary" size="sm" @click="logout">
            <LogOut class="h-4 w-4" />Cerrar sesión
          </Button>
        </div>
      </div>
    </header>

    <main class="mx-auto w-full max-w-5xl flex-1 space-y-5 px-4 py-6 sm:px-6">
      <!-- Datos del estudio -->
      <Card class="cr-rise">
        <CardContent class="flex flex-col gap-3 p-5 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <p class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Estudio #{{ study.id }}</p>
            <h1 class="mt-1 text-lg font-semibold">{{ study.study_types.join(', ') || 'Estudio de imagen' }}</h1>
            <p class="mt-1 flex flex-wrap items-center gap-x-3 text-sm text-muted-foreground">
              <span>{{ fmtDate(study.study_date) }}</span>
              <span v-if="study.branch" class="inline-flex items-center gap-1"><MapPin class="h-3.5 w-3.5" />{{ study.branch }}</span>
            </p>
          </div>
          <Badge v-if="study.has_report" tone="emerald" class="gap-1 self-start sm:self-center">
            <BadgeCheck class="h-3.5 w-3.5" />Autorizado y firmado
          </Badge>
          <Badge v-else tone="amber" class="gap-1 self-start sm:self-center">
            <Clock class="h-3.5 w-3.5" />En proceso de dictamen
          </Badge>
        </CardContent>
      </Card>

      <!-- Acciones: PDF e imágenes -->
      <div class="flex flex-wrap gap-2">
        <Button v-if="study.has_report" as="a" :href="pdfUrl" target="_blank" rel="noopener">
          <FileText class="h-4 w-4" />Ver PDF
        </Button>
        <Button v-if="study.has_report" as="a" :href="`${pdfUrl}?descargar=1`" variant="secondary">
          <Download class="h-4 w-4" />Descargar PDF
        </Button>
        <Button v-if="images.pacs" as="a" :href="imagesUrl" target="_blank" rel="noopener" variant="secondary">
          <ImageIcon class="h-4 w-4" />Ver imágenes
        </Button>
      </div>

      <!-- Interpretación aprobada (HTML saneado en el servidor: ClinicalHtmlSanitizer) -->
      <Card v-for="r in reports" :key="r.id" class="cr-rise">
        <CardHeader class="border-b border-border pb-3">
          <CardTitle class="text-base">{{ r.study_type || 'Interpretación' }}</CardTitle>
          <p class="text-xs text-muted-foreground">
            <span v-if="r.signed_by">Firmado por {{ r.signed_by }}</span>
            <span v-if="r.approved_at"> · {{ fmtDate(r.approved_at) }}</span>
          </p>
        </CardHeader>
        <CardContent class="space-y-4 p-5 text-sm leading-relaxed">
          <div v-if="r.tecnica">
            <p class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Técnica</p>
            <p class="whitespace-pre-line">{{ r.tecnica }}</p>
          </div>
          <div>
            <p class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Hallazgos</p>
            <div class="report-html space-y-2" v-html="r.text_html"></div>
          </div>
          <div v-if="r.impresion">
            <p class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Impresión diagnóstica</p>
            <p class="whitespace-pre-line font-medium">{{ r.impresion }}</p>
          </div>
          <div v-if="r.diagnoses?.length">
            <p class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Diagnósticos</p>
            <p v-for="(d, i) in r.diagnoses" :key="i"><span class="font-mono">{{ d.code }}</span> {{ d.description }}</p>
          </div>
        </CardContent>
      </Card>

      <Card v-if="!reports.length" class="cr-rise">
        <CardContent class="p-5 text-sm text-muted-foreground">
          <template v-if="study.has_biopsy_result">El resultado de su biopsia está firmado: ábralo con «Ver PDF».</template>
          <template v-else>Su interpretación aún no está lista. Vuelva a abrir su enlace más tarde o consulte en recepción.</template>
        </CardContent>
      </Card>

      <!-- Cuenta: historial completo -->
      <div v-if="via === 'token' && !hasAccount" class="flex flex-col items-start gap-2 rounded-lg border border-teal-200 bg-teal-50 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
        <p class="text-sm text-teal-900">
          Con este enlace solo ve este estudio. Cree su cuenta para ver <strong>todo su historial</strong> cuando quiera
          <span v-if="claimUntil"> (puede hacerlo hasta el {{ fmtDate(claimUntil, true) }})</span>.
        </p>
        <Button as="a" href="/portal/crear-cuenta" size="sm">Crear mi cuenta</Button>
      </div>

      <p class="flex items-center gap-1.5 text-xs text-muted-foreground">
        <ShieldCheck class="h-3.5 w-3.5 text-teal-600" />
        Cada consulta queda registrada.
        <span v-if="sessionEndsAt"> Esta sesión termina el {{ fmtDate(sessionEndsAt, true) }}.</span>
      </p>
    </main>

    <PortalPrivacyNotice class="mx-auto w-full max-w-5xl px-4 pb-6 sm:px-6" />
  </div>
</template>

<style scoped>
.report-html :deep(table) { width: 100%; border-collapse: collapse; }
.report-html :deep(td),
.report-html :deep(th) { border: 1px solid var(--border); padding: 4px 6px; }
.report-html :deep(ul) { list-style: disc; padding-left: 1.25rem; }
.report-html :deep(ol) { list-style: decimal; padding-left: 1.25rem; }
</style>
