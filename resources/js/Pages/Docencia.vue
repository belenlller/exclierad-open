<script setup>
import { ref, computed } from 'vue';
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import {
  GraduationCap, Trophy, Ban, Medal, Star, Flame, TrendingUp, Award,
  Printer, UserPlus, ChevronDown, ChevronUp, Crown, RotateCcw,
} from 'lucide-vue-next';
import { confirmDialog } from '@/composables/useDialogs';

// Hospital Escuela — Docencia (Fases 2 y 3). Tablero docente + perfil gamificado del residente.
const props = defineProps({
  isTeacher: Boolean,
  residents: { type: Array, default: () => [] },
  byProgram: { type: Object, default: () => ({}) },
  catalog: { type: Array, default: () => [] },
  myProfile: { type: Object, default: () => null },
  levelTitles: { type: Object, default: () => ({}) },
  levelThresholds: { type: Array, default: () => [] },
  candidates: { type: Array, default: () => [] },
  mentors: { type: Array, default: () => [] },
  grades: { type: Array, default: () => [] },
  isDemo: { type: Boolean, default: false },
  successMessage: String,
  errorMessage: String,
});

// Reinicio de gamificación demo (solo cuentas demo, marca is_demo): vuelve a mostrar el desbloqueo de logros.
const resetting = ref(false);
async function resetDemo() {
  if (!(await confirmDialog({
    title: 'Reiniciar gamificación demo',
    message: '¿Reiniciar la gamificación de los residentes demo? Se borran sus logros, XP y prácticas para volver a mostrarlos desde cero.',
    confirmText: 'Reiniciar', tone: 'destructive',
  }))) return;
  resetting.value = true;
  router.post('/docencia/reset-gamification', {}, {
    preserveScroll: true,
    onFinish: () => { resetting.value = false; },
  });
}

const tierColor = (tier) => ({
  bronce: 'text-amber-700 border-amber-200 bg-amber-50',
  plata: 'text-slate-600 border-slate-200 bg-slate-50',
  oro: 'text-amber-600 border-amber-300 bg-amber-100',
  platino: 'text-sky-700 border-sky-300 bg-sky-50',
}[tier] || 'text-slate-600 border-slate-200 bg-slate-50');

const logros = computed(() => props.catalog.filter((a) => a.kind === 'logro'));
const antilogros = computed(() => props.catalog.filter((a) => a.kind === 'antilogro'));

// Progreso de XP del residente hacia el siguiente nivel.
const xpProgress = (p) => {
  if (!p) return { pct: 0, next: null, into: 0, span: 0 };
  const t = props.levelThresholds;
  const lvlIdx = p.level - 1;
  const base = t[lvlIdx] ?? 0;
  const next = t[lvlIdx + 1] ?? null;
  if (next === null) return { pct: 100, next: null, into: p.xp - base, span: 0 };
  const span = next - base;
  const into = p.xp - base;
  return { pct: Math.min(100, Math.round((into / span) * 100)), next, into, span };
};

const has = (p, key) => (p?.achievement_keys || []).includes(key);

// Inscripción (maestro).
const showEnroll = ref(false);
const enrollForm = ref({ user_id: '', grade: 'R1', program: 'Radiología e Imagen', rotation: '', mentor_id: '' });
const submitEnroll = () => {
  router.post('/docencia/enroll', enrollForm.value, {
    preserveScroll: true,
    onSuccess: () => { showEnroll.value = false; enrollForm.value.user_id = ''; },
  });
};
const unenroll = async (userId) => {
  if (await confirmDialog({ title: 'Dar de baja', message: '¿Dar de baja a este residente del programa?', confirmText: 'Dar de baja', tone: 'destructive' })) {
    router.post(`/docencia/${userId}/unenroll`, {}, { preserveScroll: true });
  }
};

const expanded = ref(null);
const toggle = (id) => { expanded.value = expanded.value === id ? null : id; };
const programs = computed(() => Object.keys(props.byProgram));
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-7xl space-y-6 p-4 md:p-6">
      <div class="flex items-center gap-3">
        <div class="flex h-10 w-10 items-center justify-center rounded-lg bg-primary/10 text-primary">
          <GraduationCap class="h-5 w-5" />
        </div>
        <div>
          <h1 class="text-xl font-semibold text-foreground">Hospital Escuela</h1>
          <p class="text-sm text-muted-foreground">Programa Residentes Aplicados · docencia, evaluación y reconocimiento</p>
        </div>
        <!-- Solo cuentas DEMO (is_demo): reiniciar la gamificación para volver a mostrar los logros -->
        <Button v-if="isDemo" variant="outline" size="sm" class="ml-auto text-rose-600 hover:bg-rose-50 hover:text-rose-700"
                :disabled="resetting" title="Borra logros, XP y prácticas de los residentes demo para mostrarlos de nuevo"
                @click="resetDemo">
          <RotateCcw class="h-4 w-4" /> {{ resetting ? 'Reiniciando…' : 'Reiniciar demo' }}
        </Button>
      </div>

      <div v-if="successMessage" class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm text-emerald-700">{{ successMessage }}</div>
      <div v-if="errorMessage" class="rounded-md border border-rose-200 bg-rose-50 px-4 py-2 text-sm text-rose-700">{{ errorMessage }}</div>

      <!-- ============ PERFIL DEL RESIDENTE (Mi progreso) ============ -->
      <Card v-if="myProfile" class="overflow-hidden">
        <div class="bg-gradient-to-r from-primary/10 to-transparent p-5">
          <div class="flex flex-wrap items-center justify-between gap-4">
            <div class="flex items-center gap-4">
              <div class="flex h-16 w-16 items-center justify-center rounded-full bg-primary text-2xl font-bold text-primary-foreground">
                {{ myProfile.level }}
              </div>
              <div>
                <p class="text-lg font-semibold text-foreground">{{ myProfile.name }}</p>
                <p class="text-sm text-muted-foreground">
                  Nivel {{ myProfile.level }} · {{ myProfile.level_title }} · {{ myProfile.grade }} · {{ myProfile.program }}
                </p>
              </div>
            </div>
            <div class="text-right">
              <p class="text-2xl font-bold text-primary">{{ Number(myProfile.xp).toLocaleString() }} XP</p>
              <p class="text-xs text-muted-foreground">
                {{ myProfile.logros }} logros · {{ myProfile.antilogros }} anti-logros
              </p>
            </div>
          </div>
          <!-- Barra de XP -->
          <div class="mt-4">
            <div class="h-2.5 w-full overflow-hidden rounded-full bg-muted">
              <div class="h-full rounded-full bg-primary transition-all" :style="{ width: xpProgress(myProfile).pct + '%' }" />
            </div>
            <p class="mt-1 text-xs text-muted-foreground">
              <template v-if="xpProgress(myProfile).next !== null">
                {{ xpProgress(myProfile).into }} / {{ xpProgress(myProfile).span }} XP al nivel {{ myProfile.level + 1 }}
              </template>
              <template v-else>Nivel máximo alcanzado 🏆</template>
            </p>
            <p class="mt-1 text-[11px] text-muted-foreground/80">
              Para los logros de volumen solo cuentan prácticas con impresión + diagnóstico CIE y tiempo razonable, hasta 12 al día. La calidad (calificación del maestro) pesa más que el volumen.
            </p>
          </div>
        </div>
        <CardContent class="grid grid-cols-2 gap-3 pt-4 sm:grid-cols-4">
          <div class="rounded-lg border border-border p-3 text-center">
            <p class="text-2xl font-bold text-foreground">{{ myProfile.practices_count }}</p>
            <p class="text-xs text-muted-foreground">Prácticas</p>
          </div>
          <div class="rounded-lg border border-border p-3 text-center">
            <p class="text-2xl font-bold text-foreground">{{ myProfile.graded_count }}</p>
            <p class="text-xs text-muted-foreground">Calificadas</p>
          </div>
          <div class="rounded-lg border border-border p-3 text-center">
            <p class="text-2xl font-bold text-foreground">{{ myProfile.grade_avg ?? '—' }}</p>
            <p class="text-xs text-muted-foreground">Promedio</p>
          </div>
          <div class="rounded-lg border border-border p-3 text-center">
            <p class="text-2xl font-bold text-foreground">{{ myProfile.longest_streak }}</p>
            <p class="text-xs text-muted-foreground">Mejor racha (días)</p>
          </div>
        </CardContent>
      </Card>

      <!-- ============ TABLERO DOCENTE (maestro/admin) ============ -->
      <Card v-if="isTeacher">
        <CardHeader class="flex flex-row items-center justify-between">
          <CardTitle class="text-base">Residentes del programa</CardTitle>
          <Button size="sm" variant="outline" @click="showEnroll = !showEnroll">
            <UserPlus class="mr-1.5 h-4 w-4" /> Inscribir residente
          </Button>
        </CardHeader>
        <CardContent>
          <!-- Formulario de inscripción -->
          <div v-if="showEnroll" class="mb-4 grid gap-3 rounded-lg border border-border bg-muted/30 p-4 sm:grid-cols-2 lg:grid-cols-5">
            <div>
              <label class="text-xs font-medium text-muted-foreground">Residente</label>
              <select v-model="enrollForm.user_id" class="mt-1 h-9 w-full rounded-md border border-input bg-card px-2 text-sm">
                <option value="">Seleccionar…</option>
                <option v-for="c in candidates" :key="c.id" :value="c.id">{{ c.name }}</option>
              </select>
            </div>
            <div>
              <label class="text-xs font-medium text-muted-foreground">Grado</label>
              <select v-model="enrollForm.grade" class="mt-1 h-9 w-full rounded-md border border-input bg-card px-2 text-sm">
                <option v-for="g in grades" :key="g" :value="g">{{ g }}</option>
              </select>
            </div>
            <div>
              <label class="text-xs font-medium text-muted-foreground">Programa</label>
              <input v-model="enrollForm.program" class="mt-1 h-9 w-full rounded-md border border-input bg-card px-2 text-sm" />
            </div>
            <div>
              <label class="text-xs font-medium text-muted-foreground">Rotación</label>
              <input v-model="enrollForm.rotation" class="mt-1 h-9 w-full rounded-md border border-input bg-card px-2 text-sm" />
            </div>
            <div>
              <label class="text-xs font-medium text-muted-foreground">Tutor</label>
              <select v-model="enrollForm.mentor_id" class="mt-1 h-9 w-full rounded-md border border-input bg-card px-2 text-sm">
                <option value="">Sin tutor</option>
                <option v-for="m in mentors" :key="m.id" :value="m.id">{{ m.name }}</option>
              </select>
            </div>
            <div class="sm:col-span-2 lg:col-span-5">
              <Button size="sm" :disabled="!enrollForm.user_id" @click="submitEnroll">Inscribir</Button>
            </div>
          </div>

          <div v-if="!residents.length" class="py-8 text-center text-sm text-muted-foreground">
            Aún no hay residentes inscritos.
          </div>
          <div v-else class="overflow-x-auto">
            <table class="w-full text-sm">
              <thead>
                <tr class="border-b border-border text-left text-xs text-muted-foreground">
                  <th class="py-2 pr-2">#</th>
                  <th class="py-2 pr-2">Residente</th>
                  <th class="py-2 pr-2">Grado</th>
                  <th class="py-2 pr-2">Nivel</th>
                  <th class="py-2 pr-2 text-right">XP</th>
                  <th class="py-2 pr-2 text-right">Prácticas</th>
                  <th class="py-2 pr-2 text-right">Promedio</th>
                  <th class="py-2 pr-2 text-right">Racha</th>
                  <th class="py-2 pr-2 text-center">Logros</th>
                  <th class="py-2 pr-2"></th>
                </tr>
              </thead>
              <tbody>
                <template v-for="(r, i) in residents" :key="r.user_id">
                  <tr class="border-b border-border/60">
                    <td class="py-2 pr-2 font-medium text-muted-foreground">{{ i + 1 }}</td>
                    <td class="py-2 pr-2 font-medium text-foreground">{{ r.name }}</td>
                    <td class="py-2 pr-2">{{ r.grade }}</td>
                    <td class="py-2 pr-2">
                      <span class="inline-flex items-center gap-1">
                        <span class="flex h-6 w-6 items-center justify-center rounded-full bg-primary/10 text-xs font-bold text-primary">{{ r.level }}</span>
                        <span class="text-xs text-muted-foreground">{{ r.level_title }}</span>
                      </span>
                    </td>
                    <td class="py-2 pr-2 text-right font-semibold text-primary">{{ Number(r.xp).toLocaleString() }}</td>
                    <td class="py-2 pr-2 text-right">{{ r.practices_count }}</td>
                    <td class="py-2 pr-2 text-right">{{ r.grade_avg ?? '—' }}</td>
                    <td class="py-2 pr-2 text-right">{{ r.current_streak }}🔥</td>
                    <td class="py-2 pr-2 text-center">
                      <span class="font-medium text-emerald-600">{{ r.logros }}</span>
                      <span v-if="r.antilogros" class="ml-1 text-rose-500">/ {{ r.antilogros }}✗</span>
                    </td>
                    <td class="py-2 pr-2 text-right">
                      <div class="flex justify-end gap-1">
                        <a :href="`/docencia/${r.user_id}/cuadro-de-honor`" target="_blank"
                           class="inline-flex h-7 items-center rounded-md border border-border px-2 text-xs hover:bg-muted" title="Cuadro de Honor">
                          <Printer class="h-3.5 w-3.5" />
                        </a>
                        <button class="inline-flex h-7 w-7 items-center justify-center rounded-md border border-border hover:bg-muted" @click="toggle(r.user_id)">
                          <component :is="expanded === r.user_id ? ChevronUp : ChevronDown" class="h-3.5 w-3.5" />
                        </button>
                      </div>
                    </td>
                  </tr>
                  <tr v-if="expanded === r.user_id">
                    <td colspan="10" class="bg-muted/20 px-3 py-3">
                      <div class="flex flex-wrap gap-1.5">
                        <span v-for="a in catalog.filter(x => r.achievement_keys.includes(x.key))" :key="a.key"
                              :class="['inline-flex items-center gap-1 rounded-md border px-2 py-1 text-xs', tierColor(a.tier)]">
                          <component :is="a.kind === 'antilogro' ? Ban : Trophy" class="h-3 w-3" />
                          {{ a.name }}
                        </span>
                        <span v-if="!r.achievement_keys.length" class="text-xs text-muted-foreground">Sin logros aún.</span>
                        <button class="ml-2 inline-flex h-6 items-center rounded-md px-2 text-xs text-rose-600 hover:bg-rose-50" @click="unenroll(r.user_id)">Dar de baja</button>
                      </div>
                    </td>
                  </tr>
                </template>
              </tbody>
            </table>
          </div>
        </CardContent>
      </Card>

      <!-- ============ RANKING POR PROGRAMA ============ -->
      <Card v-for="prog in programs" :key="prog">
        <CardHeader>
          <CardTitle class="flex items-center gap-2 text-base">
            <Trophy class="h-4 w-4 text-amber-500" /> Ranking · {{ prog }}
          </CardTitle>
        </CardHeader>
        <CardContent>
          <div class="space-y-2">
            <div v-for="(r, i) in byProgram[prog]" :key="r.user_id"
                 class="flex items-center gap-3 rounded-lg border border-border px-3 py-2"
                 :class="myProfile && myProfile.user_id === r.user_id ? 'ring-1 ring-primary/40' : ''">
              <div class="flex h-8 w-8 items-center justify-center rounded-full text-sm font-bold"
                   :class="i === 0 ? 'bg-amber-100 text-amber-700' : i === 1 ? 'bg-slate-100 text-slate-600' : i === 2 ? 'bg-orange-100 text-orange-700' : 'bg-muted text-muted-foreground'">
                <component :is="i === 0 ? Crown : Medal" v-if="i < 3" class="h-4 w-4" />
                <span v-else>{{ i + 1 }}</span>
              </div>
              <div class="flex-1">
                <p class="text-sm font-medium text-foreground">{{ r.name }}</p>
                <p class="text-xs text-muted-foreground">{{ r.grade }} · Nivel {{ r.level }} {{ r.level_title }}</p>
              </div>
              <div class="text-right">
                <p class="text-sm font-semibold text-primary">{{ Number(r.xp).toLocaleString() }} XP</p>
                <p class="text-xs text-muted-foreground">{{ r.practices_count }} prácticas · prom {{ r.grade_avg ?? '—' }}</p>
              </div>
            </div>
          </div>
        </CardContent>
      </Card>

      <!-- ============ MURO DE TROFEOS (catálogo) ============ -->
      <Card>
        <CardHeader>
          <CardTitle class="flex items-center gap-2 text-base">
            <Award class="h-4 w-4 text-primary" /> Logros disponibles
            <span class="ml-1 text-xs font-normal text-muted-foreground">({{ logros.length }} logros · {{ antilogros.length }} anti-logros)</span>
          </CardTitle>
        </CardHeader>
        <CardContent>
          <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
            <div v-for="a in logros" :key="a.key"
                 :class="['flex items-start gap-2 rounded-lg border p-2.5 text-sm', myProfile && has(myProfile, a.key) ? tierColor(a.tier) : 'border-border bg-card opacity-70']">
              <component :is="a.key === 'platino' ? Crown : Trophy" class="mt-0.5 h-4 w-4 shrink-0" />
              <div>
                <p class="font-medium leading-tight">{{ a.name }}
                  <span v-if="a.points" class="ml-1 text-[10px] text-muted-foreground">+{{ a.points }} XP</span>
                </p>
                <p class="text-xs text-muted-foreground">{{ a.description }}</p>
              </div>
            </div>
          </div>
          <details class="mt-4">
            <summary class="cursor-pointer text-xs font-medium text-muted-foreground">Ver anti-logros (no cuentan para el Cuadro de Honor)</summary>
            <div class="mt-2 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
              <div v-for="a in antilogros" :key="a.key"
                   :class="['flex items-start gap-2 rounded-lg border p-2.5 text-sm', myProfile && has(myProfile, a.key) ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-border bg-card opacity-70']">
                <Ban class="mt-0.5 h-4 w-4 shrink-0" />
                <div>
                  <p class="font-medium leading-tight">{{ a.name }}</p>
                  <p class="text-xs text-muted-foreground">{{ a.description }}</p>
                </div>
              </div>
            </div>
          </details>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
