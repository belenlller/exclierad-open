<script setup>
import { computed, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { Search, Printer, CheckCircle2, CreditCard, PlusCircle } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import LoyaltyStatement from '@/Components/Caja/LoyaltyStatement.vue';

// Administración de la tarjeta de cliente frecuente: la tarjeta es de la PERSONA (expediente).
const props = defineProps({
  q: { type: String, default: '' },
  cards: { type: Array, default: () => [] },
  withoutCard: { type: Array, default: () => [] },
  selected: { type: Object, default: null },
  canAdjust: Boolean,
  maxAdjustment: { type: Number, default: 500 },
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success);
const errors = computed(() => page.props.errors || {});
const fmt = (n) => Number(n || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const search = ref(props.q);
function buscar() {
  router.get('/tarjetas', search.value ? { q: search.value } : {}, { preserveState: true });
}
function ver(patientId) {
  router.get('/tarjetas', { ...(props.q ? { q: props.q } : {}), patient: patientId }, { preserveScroll: true });
}
const imprimir = (patientId) => window.open(`/tarjetas/${patientId}/imprimir`, '_blank');
const marcarImpresa = (patientId) => router.post(`/tarjetas/${patientId}/impresa`, {}, { preserveScroll: true });

const ajuste = ref({ points: null, reason: '' });
const ajustando = ref(false);
function ajustar() {
  ajustando.value = true;
  router.post(`/tarjetas/${props.selected.patient.id}/ajuste`, ajuste.value, {
    preserveScroll: true,
    onSuccess: () => { ajuste.value = { points: null, reason: '' }; },
    onFinish: () => { ajustando.value = false; },
  });
}
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-[1300px] space-y-5">
      <div>
        <h2 class="text-xl font-semibold text-foreground">Tarjetas de cliente frecuente</h2>
        <p class="text-sm text-muted-foreground">
          La tarjeta es de la persona y se liga por expediente. Acumula solo Público en General; 1 punto = $1.
          El canje es una forma de pago que en el corte va a "no cobrado".
        </p>
      </div>

      <div v-if="flashSuccess" class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm text-emerald-700">{{ flashSuccess }}</div>

      <Card>
        <CardContent class="flex flex-wrap items-end gap-3 pt-5">
          <div class="relative w-full max-w-sm">
            <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
            <Input v-model="search" class="pl-9" placeholder="Nombre o número de expediente" @keyup.enter="buscar" />
          </div>
          <Button variant="secondary" @click="buscar">Buscar</Button>
        </CardContent>
      </Card>

      <div class="grid grid-cols-1 gap-5 xl:grid-cols-5">
        <Card class="xl:col-span-2">
          <CardHeader><CardTitle class="flex items-center gap-2"><CreditCard class="h-4 w-4" /> Tarjetas</CardTitle></CardHeader>
          <CardContent class="pt-3">
            <table class="w-full text-sm">
              <thead>
                <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                  <th class="pb-2 pr-2">Paciente</th><th class="pb-2 pr-2 text-right">Saldo</th><th class="pb-2 pr-2">Impresa</th><th class="pb-2"></th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="c in cards" :key="c.id"
                  :class="['border-b border-border/60 last:border-0 hover:bg-muted/40', selected?.patient?.id === c.patient_id ? 'bg-teal-50/60' : '']"
                >
                  <td class="py-2 pr-2">
                    <button type="button" class="text-left font-medium text-foreground hover:text-primary" @click="ver(c.patient_id)">{{ c.patient }}</button>
                    <div class="font-mono text-xs text-muted-foreground">
                      Exp. #{{ c.patient_id }}
                      <Badge v-if="!c.active" tone="neutral" class="ml-1 font-sans">Inactiva</Badge>
                    </div>
                  </td>
                  <td class="py-2 pr-2 text-right font-mono tabular-nums">{{ fmt(c.balance) }}</td>
                  <td class="py-2 pr-2">
                    <Badge v-if="c.printed_at" tone="emerald">Sí</Badge>
                    <Badge v-else tone="amber">No</Badge>
                  </td>
                  <td class="whitespace-nowrap py-2 text-right">
                    <Button variant="ghost" size="sm" title="Imprimir tarjeta" @click="imprimir(c.patient_id)"><Printer class="h-3.5 w-3.5" /></Button>
                    <Button v-if="!c.printed_at" variant="ghost" size="sm" title="Marcar como impresa" @click="marcarImpresa(c.patient_id)"><CheckCircle2 class="h-3.5 w-3.5" /></Button>
                  </td>
                </tr>
                <tr v-if="!cards.length"><td colspan="4" class="py-6 text-center text-xs text-muted-foreground">Sin tarjetas{{ q ? ' que coincidan' : '' }}.</td></tr>
              </tbody>
            </table>

            <div v-if="withoutCard.length" class="mt-4 space-y-1">
              <div class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Sin tarjeta (alta implícita)</div>
              <div v-for="p in withoutCard" :key="p.id" class="flex items-center justify-between rounded-md bg-muted/40 px-2.5 py-1.5 text-sm">
                <button type="button" class="text-left hover:text-primary" @click="ver(p.id)">{{ p.name }} <span class="font-mono text-xs text-muted-foreground">#{{ p.id }}</span></button>
                <Button variant="ghost" size="sm" title="Imprimir tarjeta (la da de alta)" @click="imprimir(p.id)"><PlusCircle class="h-3.5 w-3.5" /> Tarjeta</Button>
              </div>
            </div>
          </CardContent>
        </Card>

        <Card class="xl:col-span-3">
          <CardHeader>
            <CardTitle>{{ selected ? selected.patient.name + ' · Exp. #' + selected.patient.id : 'Estado de cuenta' }}</CardTitle>
            <div v-if="selected" class="flex gap-2">
              <Button variant="secondary" size="sm" @click="imprimir(selected.patient.id)"><Printer class="h-3.5 w-3.5" /> Imprimir</Button>
              <Button v-if="!selected.card?.printed_at" variant="secondary" size="sm" @click="marcarImpresa(selected.patient.id)">
                <CheckCircle2 class="h-3.5 w-3.5" /> Marcar impresa
              </Button>
            </div>
          </CardHeader>
          <CardContent class="space-y-5 pt-3">
            <p v-if="!selected" class="py-8 text-center text-sm text-muted-foreground">Elige un paciente para ver su estado de cuenta.</p>
            <template v-else>
              <LoyaltyStatement :statement="selected" :can-reverse="canAdjust" />

              <div v-if="canAdjust" class="rounded-md border border-border p-3">
                <div class="mb-2 text-xs font-medium uppercase tracking-wide text-muted-foreground">Ajuste manual (tope ±{{ maxAdjustment }} pts)</div>
                <div class="grid grid-cols-1 gap-2 sm:grid-cols-[140px_1fr_auto] sm:items-end">
                  <div>
                    <Label for="aj-points" class="mb-1 block text-xs">Puntos (+/−)</Label>
                    <Input id="aj-points" v-model.number="ajuste.points" type="number" step="0.01" :min="-maxAdjustment" :max="maxAdjustment" class="font-mono tabular-nums" />
                  </div>
                  <div>
                    <Label for="aj-reason" class="mb-1 block text-xs">Motivo *</Label>
                    <Input id="aj-reason" v-model="ajuste.reason" maxlength="255" placeholder="Obligatorio" />
                  </div>
                  <Button :disabled="ajustando || !ajuste.points || !ajuste.reason" @click="ajustar">Registrar ajuste</Button>
                </div>
                <p v-if="errors.points || errors.reason" class="mt-1 text-xs text-rose-600">{{ errors.points || errors.reason }}</p>
              </div>
            </template>
          </CardContent>
        </Card>
      </div>
    </div>
  </AppLayout>
</template>
