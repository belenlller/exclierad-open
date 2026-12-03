<script setup>
// Accesos temporales al estudio (matriz 2, renglón 15): conceder a otra cuenta ver este estudio y sus imágenes
// por unas horas, y revocarlo. El servidor decide quién concede (StudyAccessGrantController) y deja bitácora;
// si quien mira no concede, el componente no se pinta.
import { computed, ref, watch } from 'vue';
import { requestJson } from '@/lib/http';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Badge } from '@/Components/ui/badge';
import { KeyRound } from 'lucide-vue-next';

const props = defineProps({ studyId: { type: Number, required: true } });

const allowed = ref(false);
const grants = ref([]);
const users = ref([]);
const form = ref({ user_id: null, hours: 24, reason: '' });
const error = ref('');
const busy = ref(false);

async function load() {
  const res = await requestJson(`/estudios/${props.studyId}/accesos`);
  allowed.value = res.ok;
  if (res.ok) { grants.value = res.data.grants; users.value = res.data.users; }
}
watch(() => props.studyId, load, { immediate: true });

const active = computed(() => grants.value.filter((g) => g.active));
const fmt = (iso) => (iso ? new Date(iso).toLocaleString('es-MX', { dateStyle: 'short', timeStyle: 'short' }) : '');

async function grant() {
  busy.value = true; error.value = '';
  const res = await requestJson(`/estudios/${props.studyId}/accesos`, { method: 'POST', body: form.value });
  busy.value = false;
  if (!res.ok) { error.value = res.message || Object.values(res.errors)[0] || 'No se pudo conceder.'; return; }
  form.value = { user_id: null, hours: 24, reason: '' };
  load();
}
async function revoke(g) {
  busy.value = true;
  await requestJson(`/estudios/${props.studyId}/accesos/${g.id}/revocar`, { method: 'POST' });
  busy.value = false;
  load();
}
</script>

<template>
  <details v-if="allowed" class="rounded-md border border-border p-3 text-sm" data-access-grants>
    <summary class="flex cursor-pointer items-center gap-1.5 text-xs font-medium uppercase tracking-wide text-muted-foreground">
      <KeyRound class="h-3.5 w-3.5" /> Accesos temporales
      <Badge v-if="active.length" tone="amber" class="ml-1 normal-case">{{ active.length }} vigente{{ active.length === 1 ? '' : 's' }}</Badge>
    </summary>
    <p class="mt-2 text-xs text-muted-foreground">Permite a otra cuenta ver este estudio y sus imágenes hasta la hora indicada. No le permite editar ni firmar. Queda en la bitácora.</p>
    <form class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-6" @submit.prevent="grant">
      <div class="sm:col-span-3">
        <Label for="grant-user" class="text-xs">Cuenta</Label>
        <Select id="grant-user" v-model="form.user_id">
          <option :value="null">Elegir…</option>
          <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }} · {{ u.role }}</option>
        </Select>
      </div>
      <div class="sm:col-span-1">
        <Label for="grant-hours" class="text-xs">Horas</Label>
        <Input id="grant-hours" v-model.number="form.hours" type="number" min="1" max="720" />
      </div>
      <div class="sm:col-span-2">
        <Label for="grant-reason" class="text-xs">Motivo</Label>
        <Input id="grant-reason" v-model="form.reason" maxlength="255" placeholder="Segunda opinión, sesión clínica…" />
      </div>
      <div class="flex justify-end sm:col-span-6">
        <Button type="submit" size="sm" :disabled="busy || !form.user_id">Conceder acceso</Button>
      </div>
    </form>
    <p v-if="error" class="mt-1 text-xs text-rose-600" role="alert">{{ error }}</p>
    <ul v-if="grants.length" class="mt-3 space-y-1">
      <li v-for="g in grants" :key="g.id" class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-border px-2 py-1 text-xs">
        <span>
          <span class="font-medium text-foreground">{{ g.user.name }}</span> · hasta <span class="font-mono tabular-nums">{{ fmt(g.expires_at) }}</span>
          <span class="text-muted-foreground"> · concedió {{ g.granted_by }}<template v-if="g.reason"> · {{ g.reason }}</template></span>
        </span>
        <Badge v-if="g.revoked_at" tone="rose">Revocado por {{ g.revoked_by }}</Badge>
        <Badge v-else-if="!g.active" tone="neutral">Vencido</Badge>
        <Button v-else type="button" variant="ghost" size="sm" :disabled="busy" @click="revoke(g)">Revocar</Button>
      </li>
    </ul>
  </details>
</template>
