<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import { FileStack, Save, Mail } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import InformesNav from '@/Components/Informes/InformesNav.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';

// Avisos automáticos al médico remitente (matriz 2, renglón 33). Apagado por omisión. El correo lleva
// solo folio, fecha, estudio, estatus e iniciales del paciente, y un enlace de baja.
const props = defineProps({ settings: Object, statuses: Array, pending: Array, optedOut: Number });
const form = useForm({ ...props.settings, statuses: [...props.settings.statuses] });
const toggle = (v) => {
  const i = form.statuses.indexOf(v);
  if (i >= 0) form.statuses.splice(i, 1); else form.statuses.push(v);
};
const save = () => form.put('/informes/avisos-remitente', { preserveScroll: true });
</script>

<template>
  <Head title="Avisos al médico remitente" />
  <AppLayout>
    <div class="mx-auto max-w-[1280px] space-y-5">
      <div>
        <h1 class="flex items-center gap-2 text-lg font-semibold text-foreground"><FileStack class="h-5 w-5" /> Informes</h1>
        <p class="text-sm text-muted-foreground">Correo automático a cada médico remitente con el estatus de los estudios que refirió.</p>
      </div>
      <InformesNav />

      <div class="grid gap-5 lg:grid-cols-[1fr_300px]">
        <Card>
          <CardContent class="pt-4">
            <form class="space-y-4" @submit.prevent="save">
              <label class="inline-flex items-center gap-2 text-sm font-medium">
                <input v-model="form.enabled" type="checkbox" /> Enviar avisos automáticos (cada hora, un resumen por médico)
              </label>
              <div class="space-y-1.5">
                <Label for="r-subject">Asunto</Label>
                <Input id="r-subject" v-model="form.subject" maxlength="120" />
                <p v-if="form.errors.subject" class="text-xs text-rose-600">{{ form.errors.subject }}</p>
              </div>
              <div class="space-y-1.5">
                <Label for="r-intro">Texto del correo</Label>
                <Textarea id="r-intro" v-model="form.intro" rows="4" maxlength="1000" />
                <p v-if="form.errors.intro" class="text-xs text-rose-600">{{ form.errors.intro }}</p>
              </div>
              <fieldset>
                <legend class="mb-1 text-sm font-medium text-muted-foreground">Estatus que se avisan</legend>
                <div class="flex flex-wrap gap-2">
                  <label v-for="s in statuses" :key="s.value" class="inline-flex items-center gap-1.5 rounded-md border border-border px-2 py-1 text-xs">
                    <input type="checkbox" :checked="form.statuses.includes(s.value)" @change="toggle(s.value)" /> {{ s.label }}
                  </label>
                </div>
                <p v-if="form.errors.statuses" class="mt-1 text-xs text-rose-600">{{ form.errors.statuses }}</p>
              </fieldset>
              <div class="w-48 space-y-1.5">
                <Label for="r-days">Revisar cambios de los últimos (días)</Label>
                <Input id="r-days" v-model="form.lookback_days" type="number" min="1" max="30" class="font-mono tabular-nums" />
              </div>
              <Button type="submit" :disabled="form.processing"><Save class="h-4 w-4" /> Guardar</Button>
            </form>
          </CardContent>
        </Card>
        <Card>
          <CardContent class="space-y-3 pt-4 text-sm">
            <p class="flex items-center gap-1.5 font-medium text-foreground"><Mail class="h-4 w-4" /> Qué lleva el correo</p>
            <p class="text-xs text-muted-foreground">Folio, fecha, estudio, estatus e iniciales del paciente. Nunca el informe, diagnósticos ni el nombre completo. Cada correo trae su enlace de baja.</p>
            <p class="text-xs text-muted-foreground">Médicos dados de baja: <span class="font-mono tabular-nums">{{ optedOut }}</span></p>
            <div>
              <p class="text-xs font-medium text-foreground">Pendientes de avisar</p>
              <p v-if="!pending.length" class="text-xs text-muted-foreground">Ninguno.</p>
              <ul class="mt-1 space-y-0.5 text-xs">
                <li v-for="p in pending" :key="p.doctor" class="flex justify-between"><span>{{ p.doctor }}</span><span class="font-mono tabular-nums">{{ p.count }}</span></li>
              </ul>
            </div>
          </CardContent>
        </Card>
      </div>
    </div>
  </AppLayout>
</template>
