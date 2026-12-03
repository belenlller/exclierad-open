<script setup>
import { ref, computed } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Badge } from '@/Components/ui/badge';
import { Table, TableHeader, TableBody, TableRow, TableHead, TableCell } from '@/Components/ui/table';
import { Activity, Wallet, Coins, DollarSign, AlertTriangle, Plus } from 'lucide-vue-next';
import { alertDialog } from '@/composables/useDialogs';

const props = defineProps({
  balance: Number,
  totals: Object,
  byFeature: Array,
  byUser: Array,
  packages: Array,
  recentRecharges: Array,
  logs: Array,
  stripeEnabled: Boolean,
  filters: Object,
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success);

const fmtCredits = (n) => Number(n ?? 0).toLocaleString('es-MX', { maximumFractionDigits: 4 });
const fmtMoney = (n) => '$' + Number(n ?? 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const kpis = computed(() => [
  { label: 'Saldo (créditos)', value: fmtCredits(props.balance), icon: Wallet, tone: 'text-teal-600', wrap: 'bg-teal-50 text-teal-600' },
  { label: 'Llamadas (periodo)', value: props.totals?.calls ?? 0, icon: Activity, tone: 'text-indigo-600', wrap: 'bg-indigo-50 text-indigo-600' },
  { label: 'Créditos usados', value: fmtCredits(props.totals?.credits), icon: Coins, tone: 'text-amber-600', wrap: 'bg-amber-50 text-amber-600' },
  { label: 'Costo proveedor (USD)', value: '$' + Number(props.totals?.cost_usd ?? 0).toFixed(4), icon: DollarSign, tone: 'text-emerald-600', wrap: 'bg-emerald-50 text-emerald-600' },
  { label: 'Errores', value: props.totals?.errors ?? 0, icon: AlertTriangle, tone: 'text-rose-600', wrap: 'bg-rose-50 text-rose-600' },
]);

// Filtro de periodo
const filterForm = useForm({
  start_date: props.filters?.start_date || '',
  end_date: props.filters?.end_date || '',
});
const applyFilter = () => router.get('/ai-credits', filterForm.data(), { preserveState: true, preserveScroll: true });

// Recarga manual
const rechargeForm = useForm({ credits: '', amount_mxn: '', reason: '' });
const submitRecharge = () => {
  rechargeForm.post('/ai-credits/recharge', {
    preserveScroll: true,
    onSuccess: () => rechargeForm.reset(),
  });
};

// Recarga con Stripe (requiere Stripe.js cargado en la página; aquí solo creamos el intent).
const buying = ref(null);
const buyPackage = async (pkg) => {
  buying.value = pkg.id;
  try {
    const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');
    const res = await fetch('/ai-credits/stripe-intent', {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': xsrf, 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({ package_id: pkg.id }),
      credentials: 'same-origin',
    });
    const data = await res.json();
    if (!res.ok) { alertDialog(data.error || 'No se pudo iniciar el pago.'); return; }
    // El cobro se confirma con Stripe.js (Elements) usando data.client_secret.
    // Pendiente de UI de tarjeta; el client_secret queda listo para integrarse.
    alertDialog('PaymentIntent creado. Integra Stripe Elements con el client_secret para cobrar la tarjeta.');
  } finally {
    buying.value = null;
  }
};
</script>

<template>
  <AppLayout>
    <div class="space-y-6 p-4 sm:p-6">
      <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 class="text-xl font-semibold">Créditos de IA</h1>
          <p class="text-sm text-muted-foreground">Monedero de la clínica, consumo y recargas.</p>
        </div>
        <div class="flex items-end gap-2">
          <div>
            <Label class="mb-1 block text-xs">Desde</Label>
            <Input v-model="filterForm.start_date" type="date" />
          </div>
          <div>
            <Label class="mb-1 block text-xs">Hasta</Label>
            <Input v-model="filterForm.end_date" type="date" />
          </div>
          <Button variant="secondary" @click="applyFilter">Aplicar</Button>
        </div>
      </div>

      <div v-if="flashSuccess" class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm text-emerald-700">
        {{ flashSuccess }}
      </div>

      <!-- KPIs -->
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
        <Card v-for="k in kpis" :key="k.label">
          <CardContent class="flex items-center gap-3 p-4">
            <span :class="['flex h-9 w-9 items-center justify-center rounded-md', k.wrap]"><component :is="k.icon" class="h-5 w-5" /></span>
            <div>
              <div :class="['text-lg font-semibold', k.tone]">{{ k.value }}</div>
              <div class="text-xs text-muted-foreground">{{ k.label }}</div>
            </div>
          </CardContent>
        </Card>
      </div>

      <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <!-- Recarga manual -->
        <Card class="lg:col-span-1">
          <CardContent class="space-y-3 p-4">
            <h2 class="text-sm font-semibold uppercase tracking-wide text-muted-foreground">Recarga manual</h2>
            <div>
              <Label class="mb-1 block text-xs">Créditos a acreditar*</Label>
              <Input v-model="rechargeForm.credits" type="number" step="0.01" min="0.01" />
            </div>
            <div>
              <Label class="mb-1 block text-xs">Monto pagado (MXN)</Label>
              <Input v-model="rechargeForm.amount_mxn" type="number" step="0.01" min="0" />
            </div>
            <div>
              <Label class="mb-1 block text-xs">Motivo / referencia</Label>
              <Input v-model="rechargeForm.reason" placeholder="Ej. recarga inicial" />
            </div>
            <Button :disabled="rechargeForm.processing" @click="submitRecharge">
              <Plus class="h-4 w-4" /> Acreditar créditos
            </Button>
          </CardContent>
        </Card>

        <!-- Paquetes -->
        <Card class="lg:col-span-2">
          <CardContent class="p-4">
            <div class="mb-3 flex items-center justify-between">
              <h2 class="text-sm font-semibold uppercase tracking-wide text-muted-foreground">Paquetes de recarga</h2>
              <Badge v-if="!stripeEnabled" variant="secondary">Stripe no configurado</Badge>
            </div>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
              <div v-for="pkg in packages" :key="pkg.id" class="rounded-md border border-border p-3">
                <div class="text-sm font-semibold">{{ pkg.name }}</div>
                <div class="text-2xl font-bold">{{ fmtCredits(pkg.credits) }}</div>
                <div class="text-xs text-muted-foreground">créditos</div>
                <div class="mt-1 text-sm">{{ fmtMoney(pkg.price_mxn) }}
                  <span v-if="pkg.discount_percent > 0" class="text-emerald-600">(-{{ pkg.discount_percent }}%)</span>
                </div>
                <Button class="mt-2 w-full" variant="secondary" :disabled="!stripeEnabled || buying === pkg.id" @click="buyPackage(pkg)">
                  {{ buying === pkg.id ? 'Procesando…' : 'Comprar' }}
                </Button>
              </div>
            </div>
          </CardContent>
        </Card>
      </div>

      <!-- Consumo por función / usuario -->
      <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
        <Card>
          <CardContent class="p-4">
            <h2 class="mb-2 text-sm font-semibold uppercase tracking-wide text-muted-foreground">Consumo por función</h2>
            <Table>
              <TableHeader><TableRow><TableHead>Función</TableHead><TableHead class="text-right">Llamadas</TableHead><TableHead class="text-right">Créditos</TableHead></TableRow></TableHeader>
              <TableBody>
                <TableRow v-for="r in byFeature" :key="r.feature">
                  <TableCell>{{ r.feature }}</TableCell>
                  <TableCell class="text-right">{{ r.calls }}</TableCell>
                  <TableCell class="text-right">{{ fmtCredits(r.credits) }}</TableCell>
                </TableRow>
                <TableRow v-if="!byFeature?.length"><TableCell colspan="3" class="text-center text-muted-foreground">Sin uso en el periodo.</TableCell></TableRow>
              </TableBody>
            </Table>
          </CardContent>
        </Card>

        <Card>
          <CardContent class="p-4">
            <h2 class="mb-2 text-sm font-semibold uppercase tracking-wide text-muted-foreground">Consumo por usuario</h2>
            <Table>
              <TableHeader><TableRow><TableHead>Usuario</TableHead><TableHead class="text-right">Llamadas</TableHead><TableHead class="text-right">Créditos</TableHead></TableRow></TableHeader>
              <TableBody>
                <TableRow v-for="(r, i) in byUser" :key="i">
                  <TableCell>{{ r.user }}</TableCell>
                  <TableCell class="text-right">{{ r.calls }}</TableCell>
                  <TableCell class="text-right">{{ fmtCredits(r.credits) }}</TableCell>
                </TableRow>
                <TableRow v-if="!byUser?.length"><TableCell colspan="3" class="text-center text-muted-foreground">Sin uso en el periodo.</TableCell></TableRow>
              </TableBody>
            </Table>
          </CardContent>
        </Card>
      </div>

      <!-- Bitácora: resumen de cada uso de IA -->
      <Card>
        <CardContent class="p-4">
          <h2 class="mb-2 text-sm font-semibold uppercase tracking-wide text-muted-foreground">Bitácora de uso de IA</h2>
          <div class="overflow-x-auto">
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Fecha</TableHead><TableHead>Función</TableHead><TableHead>Modelo</TableHead>
                  <TableHead>Usuario</TableHead><TableHead>Unidad</TableHead>
                  <TableHead class="text-right">Tokens</TableHead><TableHead class="text-right">Créditos</TableHead><TableHead>Contexto</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="l in logs" :key="l.id">
                  <TableCell class="whitespace-nowrap">{{ l.created_at }}</TableCell>
                  <TableCell>
                    {{ l.feature }}
                    <Badge v-if="l.is_error" variant="secondary" class="ml-1 text-rose-600">error</Badge>
                  </TableCell>
                  <TableCell>{{ l.model }}</TableCell>
                  <TableCell>{{ l.user || '—' }}</TableCell>
                  <TableCell>{{ l.branch || '—' }}</TableCell>
                  <TableCell class="text-right">{{ l.tokens }}</TableCell>
                  <TableCell class="text-right">{{ fmtCredits(l.credits) }}</TableCell>
                  <TableCell class="text-muted-foreground">{{ l.context || '—' }}</TableCell>
                </TableRow>
                <TableRow v-if="!logs?.length"><TableCell colspan="8" class="text-center text-muted-foreground">Sin registros en el periodo.</TableCell></TableRow>
              </TableBody>
            </Table>
          </div>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
