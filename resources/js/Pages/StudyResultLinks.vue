<script setup>
import { ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { Link2, Printer, RefreshCw, Ban, Copy, MessageCircle, ArrowLeft, CheckCircle2, AlertCircle } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { useBrand } from '@/composables/useBrand';
import { promptDialog, confirmDialog } from '@/composables/useDialogs';

// Enlaces del portal de un estudio (recepción): estado, reemisión, ficha con QR y revocación.
// El enlace en claro solo se ve una vez, al emitirlo; en la base vive su hash.
const page = usePage();
const brand = useBrand();

const props = defineProps({
  study: Object,
  tokens: { type: Array, default: () => [] },
  canRevoke: Boolean,
  ttlHours: Number,
  csrfToken: String,
});

const revokePrevious = ref(true);
const issued = ref(null);
const issuing = ref(false);
const copied = ref(false);
const error = ref(null);

const channelLabel = {
  qr_pdf: 'QR del PDF', email: 'Correo', whatsapp: 'WhatsApp', self_service: 'Autoservicio (correo)',
  ficha: 'Ficha de recepción', staff: 'Reemisión',
};
const stateTone = { vigente: 'emerald', vencido: 'neutral', revocado: 'rose', bloqueado: 'amber' };

function fmt(iso) { return iso ? new Date(iso).toLocaleString('es-MX', { dateStyle: 'medium', timeStyle: 'short' }) : '—'; }

function xsrf() {
  return decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');
}

async function reissue() {
  issuing.value = true;
  error.value = null;
  copied.value = false;
  try {
    const res = await fetch(`/studies/${props.study.id}/enlaces`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
      credentials: 'same-origin',
      body: JSON.stringify({ revoke_previous: revokePrevious.value }),
    });
    const data = await res.json();
    if (!res.ok) throw new Error(data.message || 'No se pudo emitir el enlace.');
    issued.value = data;
    router.reload({ only: ['tokens'] });
  } catch (e) {
    error.value = e.message;
  } finally {
    issuing.value = false;
  }
}

async function copyLink() {
  await navigator.clipboard.writeText(issued.value.url);
  copied.value = true;
}

function whatsapp() {
  const msg = `Resultados de su estudio (${brand.value.clinic_name}): ${issued.value.url}`;
  const phone = String(issued.value.patient_phone || '').replace(/\D/g, '');
  window.open(phone ? `https://wa.me/52${phone}?text=${encodeURIComponent(msg)}` : `https://wa.me/?text=${encodeURIComponent(msg)}`, '_blank');
}

// La ficha se abre en otra pestaña (formulario normal); al volver, la tabla refleja el enlace nuevo.
function onFichaSubmit() {
  setTimeout(() => router.reload({ only: ['tokens'] }), 800);
}

async function revoke(t) {
  const reason = await promptDialog({
    title: 'Revocar enlace', message: 'El enlace deja de abrir de inmediato.',
    label: 'Motivo de la revocación (opcional)', confirmText: 'Revocar', tone: 'destructive',
  });
  if (reason === null) return;
  router.post(`/studies/${props.study.id}/enlaces/${t.id}/revocar`, { reason }, { preserveScroll: true });
}

async function revokeAll() {
  if (!(await confirmDialog({
    title: 'Revocar todos los enlaces',
    message: '¿Revocar todos los enlaces vigentes de este estudio? Dejan de abrir de inmediato.',
    confirmText: 'Revocar todos', tone: 'destructive',
  }))) return;
  router.post(`/studies/${props.study.id}/enlaces/revocar-todos`, {}, { preserveScroll: true });
}
</script>

<template>
  <Head title="Enlaces del portal" />
  <AppLayout>
    <div class="mx-auto max-w-[1100px] space-y-5">
      <div class="flex items-center gap-3">
        <Button as="a" href="/main" variant="ghost" size="sm"><ArrowLeft class="h-4 w-4" />Lista de trabajo</Button>
      </div>
      <div>
        <h2 class="flex items-center gap-2 text-lg font-semibold text-foreground">
          <Link2 class="h-[18px] w-[18px] text-primary" /> Enlaces del portal · estudio <span class="font-mono tabular-nums">#{{ study.id }}</span>
        </h2>
        <p class="mt-1 text-sm text-muted-foreground">
          {{ study.patient_name }} · {{ study.study_types.join(', ') }} · {{ fmt(study.study_date) }}
        </p>
      </div>

      <p v-if="page.props.flash?.success" class="flex items-center gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-700" role="status">
        <CheckCircle2 class="h-4 w-4" />{{ page.props.flash.success }}
      </p>
      <p v-if="!study.has_report" class="flex items-center gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
        <AlertCircle class="h-4 w-4" />El estudio aún no tiene un reporte aprobado: el paciente verá «en proceso de dictamen».
      </p>

      <Card>
        <CardHeader class="border-b border-border pb-3">
          <CardTitle class="text-base">Reemitir enlace (vence en {{ ttlHours }} h)</CardTitle>
          <p class="text-sm text-muted-foreground">
            Pide una identificación oficial (INE) antes de reemitir. El paciente confirmará su fecha de nacimiento al abrirlo.
            No le des ningún otro dato como acceso: la entrada es este enlace o su QR.
          </p>
        </CardHeader>
        <CardContent class="space-y-4 p-5">
          <label class="flex items-center gap-2 text-sm">
            <input v-model="revokePrevious" type="checkbox" class="h-4 w-4 rounded border-border" />
            Revocar los enlaces vigentes anteriores (recomendado si el papel o el celular se perdió)
          </label>
          <div class="flex flex-wrap gap-2">
            <form :action="`/studies/${study.id}/enlaces/ficha`" method="POST" target="_blank" @submit="onFichaSubmit">
              <input type="hidden" name="_token" :value="csrfToken" />
              <input type="hidden" name="revoke_previous" :value="revokePrevious ? 1 : 0" />
              <Button type="submit"><Printer class="h-4 w-4" />Imprimir ficha con QR</Button>
            </form>
            <Button variant="secondary" :disabled="issuing" @click="reissue">
              <RefreshCw class="h-4 w-4" />{{ issuing ? 'Emitiendo…' : 'Reemitir enlace' }}
            </Button>
          </div>
          <p v-if="error" class="text-sm text-rose-600" role="alert">{{ error }}</p>

          <div v-if="issued" class="space-y-2 rounded-md border border-border bg-muted/40 p-3">
            <p class="text-xs text-muted-foreground">Enlace nuevo (solo se muestra ahora) · vence {{ fmt(issued.expires_at) }}</p>
            <p class="break-all font-mono text-xs text-foreground">{{ issued.url }}</p>
            <div class="flex flex-wrap gap-2">
              <Button size="sm" variant="secondary" @click="copyLink"><Copy class="h-4 w-4" />{{ copied ? 'Copiado' : 'Copiar' }}</Button>
              <Button size="sm" variant="secondary" @click="whatsapp"><MessageCircle class="h-4 w-4" />WhatsApp</Button>
            </div>
          </div>
        </CardContent>
      </Card>

      <Card>
        <CardHeader class="flex flex-row items-center justify-between border-b border-border pb-3">
          <CardTitle class="text-base">Enlaces emitidos ({{ tokens.length }})</CardTitle>
          <Button v-if="canRevoke && tokens.some(t => t.state === 'vigente')" variant="secondary" size="sm" @click="revokeAll">
            <Ban class="h-4 w-4" />Revocar todos los vigentes
          </Button>
        </CardHeader>
        <CardContent class="p-0">
          <div class="overflow-x-auto">
            <table class="w-full text-sm">
              <thead>
                <tr class="border-b border-border text-left text-xs uppercase tracking-wide text-muted-foreground">
                  <th class="px-4 py-2.5 font-medium">Emitido</th>
                  <th class="px-4 py-2.5 font-medium">Canal</th>
                  <th class="px-4 py-2.5 font-medium">Vence</th>
                  <th class="px-4 py-2.5 font-medium">Estado</th>
                  <th class="px-4 py-2.5 text-right font-medium">Usos</th>
                  <th class="px-4 py-2.5 text-right font-medium">Fallos</th>
                  <th class="px-4 py-2.5 font-medium">Último uso</th>
                  <th class="px-4 py-2.5"></th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="t in tokens" :key="t.id" class="border-b border-border hover:bg-muted">
                  <td class="px-4 py-2.5">
                    {{ fmt(t.created_at) }}
                    <div v-if="t.issued_by" class="text-xs text-muted-foreground">{{ t.issued_by }}</div>
                  </td>
                  <td class="px-4 py-2.5">{{ channelLabel[t.channel] || t.channel || '—' }}</td>
                  <td class="px-4 py-2.5">{{ fmt(t.expires_at) }}</td>
                  <td class="px-4 py-2.5">
                    <Badge :tone="stateTone[t.state]" class="capitalize">{{ t.state }}</Badge>
                    <div v-if="t.revoked_at" class="mt-0.5 text-xs text-muted-foreground">
                      {{ t.revoked_by || 'Sistema' }}<span v-if="t.revoke_reason"> · {{ t.revoke_reason }}</span>
                    </div>
                  </td>
                  <td class="px-4 py-2.5 text-right font-mono tabular-nums">{{ t.use_count }}</td>
                  <td class="px-4 py-2.5 text-right font-mono tabular-nums">{{ t.failed_attempts }}</td>
                  <td class="px-4 py-2.5">{{ fmt(t.last_used_at) }}</td>
                  <td class="px-4 py-2.5 text-right">
                    <Button v-if="canRevoke && t.state === 'vigente'" variant="ghost" size="sm" @click="revoke(t)">
                      <Ban class="h-4 w-4" />Revocar
                    </Button>
                  </td>
                </tr>
                <tr v-if="!tokens.length">
                  <td colspan="8" class="px-4 py-8 text-center text-sm text-muted-foreground">Aún no se ha emitido ningún enlace para este estudio.</td>
                </tr>
              </tbody>
            </table>
          </div>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
