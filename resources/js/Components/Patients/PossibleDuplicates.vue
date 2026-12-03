<script setup>
// Aviso de posibles duplicados al registrar un paciente (Pacientes y Agenda).
// Los candidatos y el umbral "alto" vienen del servidor (POST /patients/duplicates). Continuar con
// un candidato de coincidencia alta exige confirmar; el servidor vuelve a exigirlo al guardar.
import { computed, ref, watch } from 'vue';
import { AlertTriangle } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import MatchScore from '@/Components/Patients/MatchScore.vue';

const props = defineProps({
  candidates: { type: Array, default: () => [] },
  high: { type: Number, default: 75 },
  chooseLabel: { type: String, default: 'Abrir expediente' },
  busy: { type: Boolean, default: false },
  compact: { type: Boolean, default: false },
});
const emit = defineEmits(['choose', 'continue', 'back']);

const confirmed = ref(false);
const hasHigh = computed(() => props.candidates.some((c) => c.score >= props.high));
watch(() => props.candidates, () => { confirmed.value = false; });

const fmtDate = (d) => (d ? new Date(`${d}T00:00:00`).toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric' }) : 's/f');
</script>

<template>
  <div class="space-y-3">
    <div class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
      <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
      <div>
        <p class="font-medium">Posibles duplicados</p>
        <p class="text-xs">Antes de registrar, revisa si la persona ya tiene expediente.</p>
      </div>
    </div>

    <ul class="space-y-2" :class="compact ? 'max-h-64 overflow-y-auto pr-1' : ''">
      <li v-for="c in candidates" :key="c.id" class="rounded-md border border-border bg-card p-3">
        <div class="flex flex-wrap items-start justify-between gap-2">
          <div class="min-w-0">
            <p class="truncate text-sm font-medium text-foreground">{{ c.full_name }}</p>
            <p class="text-xs text-muted-foreground">
              Expediente <span class="font-mono tabular-nums">#{{ c.id }}</span>
              · <span class="font-mono tabular-nums">{{ fmtDate(c.birth_date) }}</span>
              · <span class="font-mono tabular-nums">{{ c.phone_primary || 'sin teléfono' }}</span>
              · {{ c.studies_count }} estudio(s)
            </p>
          </div>
          <MatchScore :score="c.score" :level="c.level" />
        </div>
        <ul class="mt-2 flex flex-wrap gap-1">
          <li v-for="r in c.reasons" :key="r.key" class="rounded-md bg-muted px-2 py-0.5 text-[11px] text-muted-foreground">
            <span class="font-mono tabular-nums">+{{ r.points }}</span> {{ r.label }}
          </li>
        </ul>
        <div class="mt-2 flex justify-end">
          <Button type="button" size="sm" variant="secondary" @click="emit('choose', c)">{{ chooseLabel }}</Button>
        </div>
      </li>
    </ul>

    <label v-if="hasHigh" class="flex items-start gap-2 text-sm text-foreground">
      <input v-model="confirmed" type="checkbox" class="mt-0.5 h-4 w-4 cursor-pointer accent-[var(--primary)]" />
      Confirmo que es una persona distinta de los expedientes con coincidencia alta.
    </label>

    <div class="flex justify-end gap-2">
      <Button type="button" variant="ghost" size="sm" @click="emit('back')">Volver a la captura</Button>
      <Button type="button" variant="primary" size="sm" :disabled="busy || (hasHigh && !confirmed)" @click="emit('continue', hasHigh)">
        Registrar de todos modos
      </Button>
    </div>
  </div>
</template>
