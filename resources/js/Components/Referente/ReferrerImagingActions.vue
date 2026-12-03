<script setup>
import { computed, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { Image as ImageIcon, Images } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';

// Médico referente (numerales 14 y 66): «Ver imágenes» y «Expediente radiológico» del estudio que él
// envió. Solo aparece con el permiso propio `ver-imagenes-referente` (lo enciende el centro). El servidor
// vuelve a validar cada apertura y la anota en la bitácora; esto es solo la interfaz.
const props = defineProps({
  studyId: { type: Number, default: null },
});

const allowed = computed(() => !!usePage().props.auth?.can?.ver_imagenes_referente);
const info = ref(null);

async function load(id) {
  info.value = null;
  if (!allowed.value || !id) return;
  try {
    const res = await fetch(`/referente/imagenes/estudios/${id}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (res.ok && props.studyId === id) info.value = await res.json();
  } catch (_) { /* sin PACS no se bloquea la consulta del informe */ }
}

watch(() => props.studyId, load, { immediate: true });

const open = (url) => url && window.open(url, '_blank', 'noopener');
</script>

<template>
  <div v-if="allowed && info" class="flex flex-wrap items-center gap-2">
    <template v-if="info.viewer_url">
      <Button type="button" size="sm" @click="open(info.viewer_url)">
        <ImageIcon class="h-3.5 w-3.5" /> Ver imágenes
      </Button>
      <Button v-if="info.expediente_url" type="button" size="sm" variant="secondary" @click="open(info.expediente_url)">
        <Images class="h-3.5 w-3.5" /> Expediente radiológico ({{ info.patient_pacs_count }})
      </Button>
      <span v-if="info.matched_by_name" class="text-[11px] font-medium text-amber-700 dark:text-amber-300">
        Imágenes ligadas por nombre y fecha de nacimiento: verifique que sea su paciente.
      </span>
    </template>
    <span v-else class="text-xs text-muted-foreground">Este estudio todavía no tiene imágenes en el PACS.</span>
  </div>
</template>
