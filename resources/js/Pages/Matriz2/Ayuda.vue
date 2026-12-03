<script setup>
// Ayuda en línea (matriz 2, renglón 43): el manual de usuario del RIS dentro del sistema, con índice, búsqueda en
// todo el texto y apertura en el capítulo de la pantalla de donde se llegó (?pantalla=/ruta o ?capitulo=slug).
import { computed, onMounted, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Input } from '@/Components/ui/input';
import { BookOpen, Search } from 'lucide-vue-next';

const props = defineProps({ chapters: { type: Array, default: () => [] } });
const q = ref('');
const active = ref(props.chapters[0]?.slug ?? null);
const fold = (s) => String(s || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
const visible = computed(() => {
  const term = fold(q.value.trim());
  return term ? props.chapters.filter((c) => fold(c.title + ' ' + c.text).includes(term)) : props.chapters;
});
const current = computed(() => props.chapters.find((c) => c.slug === active.value) || visible.value[0] || null);

onMounted(() => {
  const params = new URLSearchParams(window.location.search);
  const chapter = params.get('capitulo');
  const screen = params.get('pantalla');
  const byScreen = screen && props.chapters.find((c) => c.routes.some((r) => screen === r || screen.startsWith(r + '/')));
  active.value = (chapter && props.chapters.some((c) => c.slug === chapter) ? chapter : byScreen?.slug) || active.value;
});
</script>

<template>
  <Head title="Ayuda" />
  <AppLayout>
    <div class="mx-auto grid max-w-6xl grid-cols-1 gap-4 p-4 lg:grid-cols-[16rem_1fr]">
      <aside class="space-y-2">
        <div class="flex items-center gap-2 text-sm font-semibold text-foreground"><BookOpen class="h-4 w-4 text-primary" /> Manual de usuario</div>
        <div class="relative">
          <Search class="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-muted-foreground" />
          <Input v-model="q" class="h-8 pl-8 text-xs" placeholder="Buscar en el manual…" aria-label="Buscar en el manual" />
        </div>
        <nav aria-label="Capítulos">
          <ul class="space-y-0.5">
            <li v-for="c in visible" :key="c.slug">
              <button type="button" :class="['w-full rounded-md px-2 py-1 text-left text-sm', current?.slug === c.slug ? 'bg-primary/10 text-primary' : 'text-foreground hover:bg-muted']" :aria-current="current?.slug === c.slug ? 'page' : undefined" @click="active = c.slug">{{ c.title }}</button>
            </li>
            <li v-if="!visible.length" class="px-2 text-xs text-muted-foreground">Nada coincide con la búsqueda.</li>
          </ul>
        </nav>
      </aside>
      <Card>
        <CardContent>
          <!-- HTML generado en el servidor a partir del manual (Markdown sin HTML propio). -->
          <article v-if="current" class="cr-manual space-y-3 text-sm leading-relaxed text-foreground" data-help-chapter v-html="current.html" />
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>

<style scoped>
.cr-manual :deep(h1) { font-size: 1.25rem; font-weight: 600; margin-bottom: .5rem; }
.cr-manual :deep(h2) { font-size: 1rem; font-weight: 600; margin-top: 1rem; }
.cr-manual :deep(ul) { list-style: disc; padding-left: 1.25rem; }
.cr-manual :deep(ol) { list-style: decimal; padding-left: 1.25rem; }
.cr-manual :deep(li) { margin: .15rem 0; }
</style>
