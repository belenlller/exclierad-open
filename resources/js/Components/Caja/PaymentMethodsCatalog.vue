<script setup>
import { ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { Save, Eye, EyeOff } from 'lucide-vue-next';
import { Card } from '@/Components/ui/card';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Table, TableHeader, TableBody, TableRow, TableHead, TableCell } from '@/Components/ui/table';

// Catálogo de formas de pago (Catálogos → Formas de pago): solo RENOMBRAR u OCULTAR.
// La clase (caja / banco / no cobrado) la fija el sistema porque de ella depende que el corte
// cuadre; no hay borrado porque los cobros registrados apuntan a la forma.
const props = defineProps({
  methods: { type: Array, default: () => [] },
  canEdit: { type: Boolean, default: false },
});

const rows = ref([]);
watch(() => props.methods, (list) => {
  rows.value = list.map((m) => ({ ...m, draft: m.label }));
}, { immediate: true });

const kindTone = { caja: 'emerald', banco: 'sky', no_cobrado: 'neutral' };
const saving = ref(null);

function save(row, active = row.active) {
  saving.value = row.method;
  router.put(`/catalogs/payment-methods/${row.method}`, { label: row.draft, active }, {
    preserveScroll: true,
    preserveState: true,
    onFinish: () => { saving.value = null; },
  });
}
</script>

<template>
  <div class="space-y-3">
    <p class="text-sm text-muted-foreground">
      Las formas de pago se pueden renombrar u ocultar del punto de venta. No se borran: hay cobros que las usan.
      Su clase la fija el sistema, porque decide si el monto entra a caja, a banco o queda como no cobrado en el corte.
    </p>
    <Card class="overflow-hidden">
      <Table>
        <TableHeader>
          <TableRow class="hover:bg-transparent">
            <TableHead>Nombre visible</TableHead>
            <TableHead>Clave</TableHead>
            <TableHead>Clase en el corte</TableHead>
            <TableHead>En el punto de venta</TableHead>
            <TableHead class="text-right">Acciones</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          <TableRow v-for="row in rows" :key="row.method">
            <TableCell>
              <Input v-model="row.draft" :disabled="!canEdit" maxlength="80" class="max-w-xs" />
              <div v-if="row.draft !== row.default_label" class="mt-0.5 text-[11px] text-muted-foreground">Original: {{ row.default_label }}</div>
            </TableCell>
            <TableCell class="font-mono text-xs text-muted-foreground">{{ row.method }}</TableCell>
            <TableCell><Badge :tone="kindTone[row.kind]">{{ row.kind_label }}</Badge></TableCell>
            <TableCell class="text-sm">
              <span v-if="!row.selectable_in_pos" class="text-muted-foreground">Solo por canje de la tarjeta</span>
              <Badge v-else-if="row.active" tone="emerald">Visible</Badge>
              <Badge v-else tone="amber">Oculta</Badge>
            </TableCell>
            <TableCell class="text-right">
              <div v-if="canEdit" class="flex justify-end gap-1">
                <Button
                  v-if="row.method !== 'efectivo'" variant="ghost" size="sm" :disabled="saving === row.method"
                  :title="row.active ? 'Ocultar del punto de venta' : 'Mostrar en el punto de venta'"
                  @click="save(row, !row.active)"
                >
                  <EyeOff v-if="row.active" class="h-4 w-4" /><Eye v-else class="h-4 w-4" />
                  {{ row.active ? 'Ocultar' : 'Mostrar' }}
                </Button>
                <Button variant="secondary" size="sm" :disabled="saving === row.method || !row.draft || row.draft === row.label" @click="save(row)">
                  <Save class="h-4 w-4" /> Guardar
                </Button>
              </div>
            </TableCell>
          </TableRow>
        </TableBody>
      </Table>
    </Card>
  </div>
</template>
