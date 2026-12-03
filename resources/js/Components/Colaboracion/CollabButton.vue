<script setup>
import { computed, ref } from 'vue';
import { Users, Loader2 } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import { Dialog } from '@/Components/ui/dialog';
import { requestJson } from '@/lib/http';
import { useCollab } from '@/composables/useCollab';

// «Colaborar» (cédula 55 a 59): abre una sesión sobre el estudio, invita a uno o varios usuarios que pueden ver
// sus imágenes y abre el visor con la sesión. Cada invitado la ve en «Sesiones de colaboración» y entra con un clic.
const props = defineProps({
  studyId: { type: Number, required: true },
  studyImageId: { type: Number, default: null },
  studyInstanceUid: { type: String, default: null },
  size: { type: String, default: 'sm' },
});

const { enabled, refresh } = useCollab();
const open = ref(false);
const loading = ref(false);
const users = ref([]);
const chosen = ref([]);
const mode = ref('all');
const filter = ref('');
const error = ref('');

const target = computed(() => ({
  study_id: props.studyId,
  ...(props.studyImageId ? { study_image_id: props.studyImageId } : {}),
  ...(props.studyInstanceUid ? { study_instance_uid: props.studyInstanceUid } : {}),
}));
const shown = computed(() => {
  const f = filter.value.trim().toLowerCase();
  return f ? users.value.filter((u) => `${u.name} ${u.role || ''}`.toLowerCase().includes(f)) : users.value;
});

async function start() {
  error.value = '';
  chosen.value = [];
  loading.value = true;
  open.value = true;
  const q = new URLSearchParams(Object.entries(target.value).map(([k, v]) => [k, String(v)]));
  const r = await requestJson('/colaboracion/usuarios?' + q.toString());
  loading.value = false;
  if (!r.ok) {
    error.value = r.message;
    return;
  }
  users.value = r.data.users || [];
}

async function create() {
  if (!chosen.value.length) {
    error.value = 'Elige al menos a una persona.';
    return;
  }
  const w = window.open('about:blank', '_blank');
  loading.value = true;
  const r = await requestJson('/colaboracion', { method: 'POST', body: { ...target.value, mode: mode.value, user_ids: chosen.value } });
  loading.value = false;
  if (!r.ok) {
    if (w && !w.closed) w.close();
    error.value = r.message;
    return;
  }
  open.value = false;
  refresh();
  if (w && !w.closed) w.location.href = r.data.join_url;
  else window.location.href = r.data.join_url;
}
</script>

<template>
  <template v-if="enabled">
    <Button type="button" :size="size" variant="secondary" data-collab-start @click="start">
      <Users class="h-3.5 w-3.5" /> Colaborar
    </Button>
    <Dialog v-model:open="open" variant="modal" title="Colaborar sobre este estudio" content-class="max-w-md">
      <div class="flex min-h-0 flex-col">
        <div class="shrink-0 border-b border-border px-5 py-4 pr-12">
          <h2 class="text-base font-semibold text-foreground">Colaborar sobre este estudio</h2>
          <p class="mt-1 text-xs text-muted-foreground">
            Cada quien ve las imágenes en su propio equipo, con calidad diagnóstica; lo que uno hace en el visor aparece en los demás.
          </p>
        </div>
        <div class="space-y-3 px-5 py-4 text-sm">
          <p v-if="error" class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700" role="alert">{{ error }}</p>
          <div v-if="loading && !users.length" class="flex items-center gap-2 text-muted-foreground"><Loader2 class="h-4 w-4 animate-spin" /> Cargando…</div>
          <template v-else>
            <input v-model="filter" type="search" placeholder="Buscar por nombre o puesto" class="h-8 w-full rounded-md border border-border bg-card px-2 text-sm" aria-label="Buscar usuario" />
            <div class="max-h-64 space-y-1 overflow-y-auto rounded-md border border-border p-2">
              <p v-if="!shown.length" class="text-xs text-muted-foreground">Nadie más puede ver las imágenes de este estudio.</p>
              <label v-for="u in shown" :key="u.id" class="flex cursor-pointer items-center gap-2 rounded px-1 py-0.5 hover:bg-muted">
                <input v-model="chosen" type="checkbox" :value="u.id" :data-collab-user="u.id" />
                <span class="flex-1">{{ u.name }}</span>
                <span class="text-xs text-muted-foreground">{{ u.role }}</span>
              </label>
            </div>
            <fieldset class="space-y-1">
              <legend class="text-xs font-medium text-muted-foreground">Quién controla la imagen</legend>
              <label class="flex items-center gap-2"><input v-model="mode" type="radio" value="all" /> Todos los participantes</label>
              <label class="flex items-center gap-2"><input v-model="mode" type="radio" value="host" /> Solo yo (anfitrión)</label>
            </fieldset>
          </template>
        </div>
        <div class="flex shrink-0 justify-end gap-2 border-t border-border px-5 py-3">
          <Button variant="secondary" @click="open = false">Cancelar</Button>
          <Button variant="primary" :disabled="loading || !chosen.length" data-collab-create @click="create">
            <Loader2 v-if="loading" class="h-3.5 w-3.5 animate-spin" /> Abrir sesión ({{ chosen.length }})
          </Button>
        </div>
      </div>
    </Dialog>
  </template>
</template>
