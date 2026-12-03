<script setup>
// Estudios compartidos conmigo (matriz 2, renglón 15): los accesos temporales vigentes de esta cuenta. Cada
// fila vence sola; quien lo concedió puede revocarlo en cualquier momento.
import { Head } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { KeyRound, Images } from 'lucide-vue-next';

defineProps({ grants: { type: Array, default: () => [] } });
const fmt = (iso) => (iso ? new Date(iso).toLocaleString('es-MX', { dateStyle: 'short', timeStyle: 'short' }) : '');
</script>

<template>
  <Head title="Estudios compartidos conmigo" />
  <AppLayout>
    <div class="mx-auto max-w-5xl space-y-4 p-4">
      <Card>
        <CardHeader>
          <CardTitle class="flex items-center gap-2"><KeyRound class="h-[18px] w-[18px] text-primary" /> Estudios compartidos conmigo</CardTitle>
        </CardHeader>
        <CardContent>
          <p v-if="!grants.length" class="text-sm text-muted-foreground">No tienes accesos temporales vigentes.</p>
          <ul v-else class="divide-y divide-border">
            <li v-for="g in grants" :key="g.id" class="flex flex-wrap items-center justify-between gap-3 py-2 text-sm" data-shared-study>
              <div>
                <div class="font-medium text-foreground">{{ g.patient }} <span class="font-mono text-xs text-muted-foreground">#{{ g.study_id }}</span></div>
                <div class="text-xs text-muted-foreground">{{ g.services }} · {{ g.branch }} · {{ fmt(g.study_date) }}</div>
                <div class="text-xs text-muted-foreground">Concedió {{ g.granted_by }}<template v-if="g.reason"> ({{ g.reason }})</template> · vence <span class="font-mono tabular-nums">{{ fmt(g.expires_at) }}</span></div>
              </div>
              <a v-if="g.images_url" :href="g.images_url" target="_blank" rel="noopener" class="inline-flex items-center gap-1 rounded-md border border-border px-2 py-1 text-xs hover:bg-muted">
                <Images class="h-3.5 w-3.5" /> Ver imágenes
              </a>
            </li>
          </ul>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
