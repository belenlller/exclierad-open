<script setup>
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { Undo2 } from 'lucide-vue-next';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { promptDialog } from '@/composables/useDialogs';

// Estado de cuenta de puntos (cliente frecuente): saldo corriente por movimiento, el más
// reciente arriba. El saldo lo calcula el servidor (suma de movimientos con signo).
const props = defineProps({
  statement: { type: Object, default: () => ({ card: null, movements: [], balance: 0 }) },
  canReverse: { type: Boolean, default: false },
});

const fmt = (n) => Number(n || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const tone = { gana: 'emerald', canje: 'sky', ajuste: 'amber', reverso: 'neutral' };
const reversed = (m) => props.statement.movements.some((x) => x.reverses_id === m.id);
const busy = ref(false);

async function reverse(m) {
  const reason = await promptDialog({
    title: 'Reversar movimiento',
    message: `Movimiento #${m.id} (${fmt(m.points)} pts).`,
    label: 'Motivo del reverso', required: true, multiline: true, confirmText: 'Reversar',
  });
  if (!reason || !reason.trim()) return;
  busy.value = true;
  router.post(`/tarjetas/movimientos/${m.id}/reverso`, { reason }, {
    preserveScroll: true,
    onFinish: () => { busy.value = false; },
  });
}
</script>

<template>
  <div class="space-y-3">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <div class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Saldo de puntos</div>
        <div class="font-mono text-2xl font-semibold tabular-nums text-foreground">{{ fmt(statement.balance) }} pts</div>
      </div>
      <div v-if="statement.card" class="text-right text-xs text-muted-foreground">
        Tarjeta #{{ statement.card.id }} · alta {{ statement.card.issued_on }}
        <div>
          <Badge v-if="statement.card.printed_at" tone="emerald">Impresa {{ statement.card.printed_at }}</Badge>
          <Badge v-else tone="amber">Sin imprimir</Badge>
        </div>
      </div>
      <p v-else class="text-xs text-muted-foreground">Sin tarjeta: se da de alta sola con su primer movimiento.</p>
    </div>

    <table v-if="statement.movements.length" class="w-full text-sm">
      <thead>
        <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
          <th class="pb-2 pr-3">Fecha</th><th class="pb-2 pr-3">Movimiento</th><th class="pb-2 pr-3">Concepto</th>
          <th class="pb-2 pr-3 text-right">Puntos</th><th class="pb-2 pr-3 text-right">Saldo</th><th class="pb-2 pr-3">Usuario</th><th class="pb-2"></th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="m in statement.movements" :key="m.id" class="border-b border-border/60 align-top last:border-0">
          <td class="py-2 pr-3 font-mono text-xs tabular-nums">{{ m.date }}</td>
          <td class="py-2 pr-3"><Badge :tone="tone[m.type] || 'neutral'">{{ m.type_label }}</Badge></td>
          <td class="py-2 pr-3">
            {{ m.concept }}
            <div v-if="m.receipt_folio" class="text-xs text-muted-foreground">Nota {{ m.receipt_folio }}</div>
            <div v-if="m.reason" class="text-xs text-muted-foreground">Motivo: {{ m.reason }}</div>
          </td>
          <td class="py-2 pr-3 text-right font-mono tabular-nums" :class="m.points < 0 ? 'text-rose-600' : 'text-emerald-700'">
            {{ m.points > 0 ? '+' : '' }}{{ fmt(m.points) }}
          </td>
          <td class="py-2 pr-3 text-right font-mono tabular-nums">{{ fmt(m.balance) }}</td>
          <td class="py-2 pr-3 text-xs text-muted-foreground">{{ m.user }}</td>
          <td class="py-2 text-right">
            <Button
              v-if="canReverse && m.type !== 'reverso' && !reversed(m)" variant="ghost" size="sm"
              :disabled="busy" title="Reversar movimiento" @click="reverse(m)"
            ><Undo2 class="h-3.5 w-3.5" /></Button>
            <span v-else-if="reversed(m)" class="text-[11px] text-muted-foreground">reversado</span>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else class="py-4 text-center text-xs text-muted-foreground">Sin movimientos.</p>
  </div>
</template>
