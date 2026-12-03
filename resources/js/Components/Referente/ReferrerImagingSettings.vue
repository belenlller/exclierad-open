<script setup>
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { ScanEye } from 'lucide-vue-next';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Badge } from '@/Components/ui/badge';
import { cn } from '@/lib/utils';

// Configuración › Sistema (solo administrador). Numerales 14 y 66: el médico referente abre las imágenes
// y lee los informes aprobados de los estudios que él envió. Permiso propio, apagado por omisión: se
// enciende para el centro y se retira a un médico en particular. Cada cambio queda en la bitácora.
const props = defineProps({
  data: { type: Object, default: () => ({ enabled: false, users: [] }) },
});

const enabled = ref(!!props.data.enabled);
const saving = ref(false);
const savingUser = ref(null);

function toggleCenter() {
  enabled.value = !enabled.value;
  saving.value = true;
  router.put('/configuracion/referente-imagenes', { enabled: enabled.value }, {
    preserveScroll: true,
    onError: () => { enabled.value = !enabled.value; },
    onFinish: () => { saving.value = false; },
  });
}

function toggleUser(u) {
  savingUser.value = u.id;
  router.put(`/configuracion/usuarios/${u.id}/referente-imagenes`, { revoked: !u.revoked }, {
    preserveScroll: true,
    onFinish: () => { savingUser.value = null; },
  });
}

const switchClass = (on, disabled) => cn(
  'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors duration-150',
  'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
  on ? 'bg-primary' : 'bg-input',
  disabled && 'cursor-not-allowed opacity-60',
);
const knobClass = (on) => cn('inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform duration-150', on ? 'translate-x-5' : 'translate-x-0.5');
</script>

<template>
  <Card class="cr-rise">
    <CardHeader>
      <CardTitle class="flex items-center gap-2">
        <ScanEye class="h-[18px] w-[18px] text-primary" /> Imágenes para médicos referentes
      </CardTitle>
    </CardHeader>
    <CardContent class="space-y-4">
      <p class="text-xs text-muted-foreground">
        Encendido, cada médico referente abre en el visor las imágenes y lee los informes aprobados de los estudios que él envió, también fuera de la unidad.
        No ve borradores, otros pacientes, caja ni herramientas de edición. Cada consulta queda en la bitácora.
      </p>

      <div class="flex items-center justify-between gap-4 rounded-lg border border-border bg-muted/30 px-4 py-3">
        <div>
          <div class="text-sm font-medium text-foreground">Acceso del centro</div>
          <span class="mt-1 inline-block text-xs font-medium" :class="enabled ? 'text-emerald-600' : 'text-muted-foreground'">
            {{ enabled ? 'Activado' : 'Desactivado: los referentes solo consultan sus informes aprobados' }}
          </span>
        </div>
        <button type="button" role="switch" :aria-checked="enabled" aria-label="Acceso del centro" :disabled="saving"
          :class="switchClass(enabled, saving)" @click="toggleCenter">
          <span :class="knobClass(enabled)" />
        </button>
      </div>

      <div v-if="data.users.length" class="divide-y divide-border rounded-lg border border-border">
        <div v-for="u in data.users" :key="u.id" class="flex items-center justify-between gap-4 px-4 py-2.5">
          <div class="min-w-0">
            <div class="truncate text-sm text-foreground">{{ u.name }}</div>
            <div class="flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground">
              <span>{{ u.doctor || 'Sin ficha de médico: no ve nada' }}</span>
              <Badge v-if="!u.active" tone="neutral">Inactiva</Badge>
              <Badge v-if="u.revoked" tone="amber">Acceso retirado</Badge>
            </div>
          </div>
          <button type="button" role="switch" :aria-checked="!u.revoked" :aria-label="`Imágenes para ${u.name}`"
            :disabled="savingUser === u.id" :class="switchClass(!u.revoked, savingUser === u.id)" @click="toggleUser(u)">
            <span :class="knobClass(!u.revoked)" />
          </button>
        </div>
      </div>
      <p v-else class="text-xs text-muted-foreground">No hay cuentas de médico referente. Se dan de alta en Usuarios y permisos.</p>
    </CardContent>
  </Card>
</template>
