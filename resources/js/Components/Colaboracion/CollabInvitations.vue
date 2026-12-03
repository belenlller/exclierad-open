<script setup>
import { onBeforeUnmount, onMounted } from 'vue';
import { Users } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import { useCollab } from '@/composables/useCollab';

// Sesiones de colaboración activas en las que participo (aviso al invitado). Se revisa cada 20 segundos.
const { enabled, invitations, refresh } = useCollab();
let timer = null;
onMounted(() => {
  timer = setInterval(() => enabled.value && refresh(), 20000);
});
onBeforeUnmount(() => clearInterval(timer));

function join(s) {
  window.open(s.join_url, '_blank');
}
</script>

<template>
  <div v-if="enabled && invitations.length" class="rounded-lg border border-sky-200 bg-sky-50 px-3 py-2 text-sm dark:border-sky-900 dark:bg-sky-950" data-collab-invitations>
    <p class="mb-1 flex items-center gap-1.5 text-xs font-medium text-sky-700 dark:text-sky-300">
      <Users class="h-3.5 w-3.5" /> Sesiones de colaboración
    </p>
    <div v-for="s in invitations" :key="s.uuid" class="flex flex-wrap items-center justify-between gap-2 py-0.5">
      <span class="text-xs text-foreground">
        {{ s.is_host ? 'Tu sesión' : `Te invita ${s.host}` }} · {{ s.patient }}
      </span>
      <Button type="button" size="sm" variant="primary" :data-collab-join="s.uuid" @click="join(s)">Entrar</Button>
    </div>
  </div>
</template>
