<script setup>
// Agenda › Reglas y festivos (matriz 2, renglones 52 y 54): reglas de conflicto entre pruebas, días festivos y
// bloqueos por modalidad (equipo en reparación, ausencia de técnicos). El servidor valida y deja bitácora.
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Badge } from '@/Components/ui/badge';
import { ShieldAlert, CalendarOff, Wrench, ChevronLeft } from 'lucide-vue-next';

const props = defineProps({
  rules: { type: Array, default: () => [] },
  holidays: { type: Array, default: () => [] },
  modalityBlocks: { type: Array, default: () => [] },
  catalogs: { type: Object, default: () => ({}) },
  can: { type: Object, default: () => ({}) },
});

const ruleForm = useForm({ type: 'exclusion', study_type_id: null, other_study_type_id: null, hours: 24, allowed_gender: null, min_age: null, max_age: null, message: '' });
const holidayForm = useForm({ date: '', branch_id: null, name: '' });
const blockForm = useForm({ branch_id: props.catalogs.branches?.[0]?.id ?? null, modality_id: null, starts_at: '', ends_at: '', reason: '' });

const saveRule = () => ruleForm.post('/agenda/reglas/conflictos', { preserveScroll: true, onSuccess: () => ruleForm.reset() });
const toggleRule = (r) => router.post(`/agenda/reglas/conflictos/${r.id}/alternar`, {}, { preserveScroll: true });
const saveHoliday = () => holidayForm.post('/agenda/reglas/festivos', { preserveScroll: true, onSuccess: () => holidayForm.reset() });
const removeHoliday = (h) => router.delete(`/agenda/reglas/festivos/${h.id}`, { preserveScroll: true });
const saveBlock = () => blockForm.post('/agenda/reglas/bloqueos-modalidad', { preserveScroll: true, onSuccess: () => blockForm.reset('starts_at', 'ends_at', 'reason') });
const fmt = (iso) => new Date(iso).toLocaleString('es-MX', { dateStyle: 'short', timeStyle: 'short' });
const err = (f) => Object.values(f.errors)[0];
</script>

<template>
  <Head title="Reglas y festivos de la agenda" />
  <AppLayout>
    <div class="mx-auto max-w-6xl space-y-4 p-4">
      <Link href="/agenda" class="inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground"><ChevronLeft class="h-4 w-4" /> Agenda</Link>

      <Card>
        <CardHeader><CardTitle class="flex items-center gap-2"><ShieldAlert class="h-[18px] w-[18px] text-primary" /> Reglas de conflicto entre pruebas</CardTitle></CardHeader>
        <CardContent class="space-y-3">
          <p class="text-xs text-muted-foreground">Se revisan al agendar, al mover una cita y en las citas múltiples, contra las otras citas del mismo paciente.</p>
          <ul class="divide-y divide-border text-sm">
            <li v-for="r in rules" :key="r.id" class="flex flex-wrap items-center justify-between gap-2 py-2" data-rule>
              <span>
                <Badge :tone="r.active ? 'teal' : 'neutral'">{{ r.active ? 'Activa' : 'Inactiva' }}</Badge>
                <span class="ml-2 font-medium">{{ r.study_type }}</span><template v-if="r.other_study_type"> y {{ r.other_study_type }}</template>
                <span class="text-muted-foreground"> · {{ r.type_label }}<template v-if="r.hours"> ({{ r.hours }} h)</template>
                  <template v-if="r.allowed_gender"> · solo {{ r.allowed_gender === 'F' ? 'mujeres' : 'hombres' }}</template>
                  <template v-if="r.min_age !== null"> · desde {{ r.min_age }} años</template><template v-if="r.max_age !== null"> · hasta {{ r.max_age }} años</template></span>
              </span>
              <Button v-if="can.rules" size="sm" variant="ghost" @click="toggleRule(r)">{{ r.active ? 'Desactivar' : 'Activar' }}</Button>
            </li>
            <li v-if="!rules.length" class="py-2 text-muted-foreground">Sin reglas.</li>
          </ul>
          <form v-if="can.rules" class="grid grid-cols-1 gap-2 border-t border-border pt-3 sm:grid-cols-6" @submit.prevent="saveRule">
            <div class="sm:col-span-2"><Label for="r-type" class="text-xs">Tipo</Label>
              <Select id="r-type" v-model="ruleForm.type"><option v-for="t in catalogs.types" :key="t.value" :value="t.value">{{ t.label }}</option></Select></div>
            <div class="sm:col-span-2"><Label for="r-a" class="text-xs">Prueba</Label>
              <Select id="r-a" v-model="ruleForm.study_type_id"><option :value="null">Elegir…</option><option v-for="s in catalogs.studyTypes" :key="s.id" :value="s.id">{{ s.name }}</option></Select></div>
            <div v-if="ruleForm.type !== 'patient'" class="sm:col-span-2"><Label for="r-b" class="text-xs">{{ ruleForm.type === 'max_interval' ? 'Segunda prueba (va después)' : 'Otra prueba' }}</Label>
              <Select id="r-b" v-model="ruleForm.other_study_type_id"><option :value="null">Elegir…</option><option v-for="s in catalogs.studyTypes" :key="s.id" :value="s.id">{{ s.name }}</option></Select></div>
            <div v-if="ruleForm.type !== 'patient'"><Label for="r-h" class="text-xs">Horas</Label><Input id="r-h" v-model.number="ruleForm.hours" type="number" min="1" /></div>
            <template v-else>
              <div><Label for="r-g" class="text-xs">Sexo</Label><Select id="r-g" v-model="ruleForm.allowed_gender"><option :value="null">Cualquiera</option><option value="F">Mujeres</option><option value="M">Hombres</option></Select></div>
              <div><Label for="r-min" class="text-xs">Edad mínima</Label><Input id="r-min" v-model.number="ruleForm.min_age" type="number" min="0" /></div>
              <div><Label for="r-max" class="text-xs">Edad máxima</Label><Input id="r-max" v-model.number="ruleForm.max_age" type="number" min="0" /></div>
            </template>
            <div class="sm:col-span-4"><Label for="r-msg" class="text-xs">Mensaje para recepción (opcional)</Label><Input id="r-msg" v-model="ruleForm.message" maxlength="255" /></div>
            <div class="flex items-end justify-end sm:col-span-1"><Button type="submit" size="sm" :disabled="ruleForm.processing">Agregar regla</Button></div>
            <p v-if="err(ruleForm)" class="text-xs text-rose-600 sm:col-span-6">{{ err(ruleForm) }}</p>
          </form>
        </CardContent>
      </Card>

      <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <Card>
          <CardHeader><CardTitle class="flex items-center gap-2"><CalendarOff class="h-[18px] w-[18px] text-primary" /> Días festivos</CardTitle></CardHeader>
          <CardContent class="space-y-3">
            <ul class="divide-y divide-border text-sm">
              <li v-for="h in holidays" :key="h.id" class="flex items-center justify-between gap-2 py-1.5" data-holiday>
                <span><span class="font-mono tabular-nums">{{ h.date }}</span> · {{ h.name }} <span class="text-muted-foreground">· {{ h.branch || 'Todas las unidades' }}</span></span>
                <Button v-if="can.rules" size="sm" variant="ghost" @click="removeHoliday(h)">Quitar</Button>
              </li>
              <li v-if="!holidays.length" class="py-1.5 text-muted-foreground">Sin días festivos próximos.</li>
            </ul>
            <form v-if="can.rules" class="grid grid-cols-1 gap-2 border-t border-border pt-3 sm:grid-cols-3" @submit.prevent="saveHoliday">
              <div><Label for="h-date" class="text-xs">Fecha</Label><Input id="h-date" v-model="holidayForm.date" type="date" /></div>
              <div><Label for="h-branch" class="text-xs">Unidad</Label><Select id="h-branch" v-model="holidayForm.branch_id"><option :value="null">Todas</option><option v-for="b in catalogs.branches" :key="b.id" :value="b.id">{{ b.name }}</option></Select></div>
              <div><Label for="h-name" class="text-xs">Nombre</Label><Input id="h-name" v-model="holidayForm.name" maxlength="120" /></div>
              <div class="flex justify-end sm:col-span-3"><Button type="submit" size="sm" :disabled="holidayForm.processing">Agregar festivo</Button></div>
              <p v-if="err(holidayForm)" class="text-xs text-rose-600 sm:col-span-3">{{ err(holidayForm) }}</p>
            </form>
          </CardContent>
        </Card>

        <Card>
          <CardHeader><CardTitle class="flex items-center gap-2"><Wrench class="h-[18px] w-[18px] text-primary" /> Bloqueo por modalidad</CardTitle></CardHeader>
          <CardContent class="space-y-3">
            <p class="text-xs text-muted-foreground">Aparta todos los equipos de una modalidad: equipo en reparación, ausencia de técnicos o procedimientos atípicos.</p>
            <ul class="divide-y divide-border text-sm">
              <li v-for="b in modalityBlocks" :key="b.id" class="py-1.5" data-modality-block>
                {{ b.modality }} · {{ b.branch }} · <span class="font-mono tabular-nums">{{ fmt(b.starts_at) }}</span> a <span class="font-mono tabular-nums">{{ fmt(b.ends_at) }}</span> <span class="text-muted-foreground">· {{ b.reason }}</span>
              </li>
              <li v-if="!modalityBlocks.length" class="py-1.5 text-muted-foreground">Sin bloqueos por modalidad vigentes.</li>
            </ul>
            <form v-if="can.blocks" class="grid grid-cols-1 gap-2 border-t border-border pt-3 sm:grid-cols-2" @submit.prevent="saveBlock">
              <div><Label for="b-branch" class="text-xs">Unidad</Label><Select id="b-branch" v-model="blockForm.branch_id"><option v-for="b in catalogs.branches" :key="b.id" :value="b.id">{{ b.name }}</option></Select></div>
              <div><Label for="b-mod" class="text-xs">Modalidad</Label><Select id="b-mod" v-model="blockForm.modality_id"><option :value="null">Elegir…</option><option v-for="m in catalogs.modalities" :key="m.id" :value="m.id">{{ m.code }} · {{ m.name }}</option></Select></div>
              <div><Label for="b-start" class="text-xs">Desde</Label><Input id="b-start" v-model="blockForm.starts_at" type="datetime-local" /></div>
              <div><Label for="b-end" class="text-xs">Hasta</Label><Input id="b-end" v-model="blockForm.ends_at" type="datetime-local" /></div>
              <div class="sm:col-span-2"><Label for="b-reason" class="text-xs">Motivo</Label><Input id="b-reason" v-model="blockForm.reason" maxlength="255" placeholder="Equipo en reparación, ausencia de técnico…" /></div>
              <div class="flex justify-end sm:col-span-2"><Button type="submit" size="sm" :disabled="blockForm.processing">Bloquear modalidad</Button></div>
              <p v-if="err(blockForm)" class="text-xs text-rose-600 sm:col-span-2">{{ err(blockForm) }}</p>
            </form>
          </CardContent>
        </Card>
      </div>
    </div>
  </AppLayout>
</template>
