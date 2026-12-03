<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import { FileStack, Save, RotateCcw } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import InformesNav from '@/Components/Informes/InformesNav.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';

// Formato del informe impreso (matriz 2, renglón 69). El membrete (logotipo, nombre, razón social,
// contacto y datos sanitarios) se edita por sede en Configuración; aquí, lo propio del informe.
// Aplica igual al PDF y al Word.
const props = defineProps({ format: Object, defaults: Object });
const form = useForm({ ...props.format });
const save = () => form.put('/informes/formato', { preserveScroll: true });
const reset = () => Object.assign(form, { ...props.defaults });
</script>

<template>
  <Head title="Formato del informe" />
  <AppLayout>
    <div class="mx-auto max-w-[1280px] space-y-5">
      <div>
        <h1 class="flex items-center gap-2 text-lg font-semibold text-foreground"><FileStack class="h-5 w-5" /> Informes</h1>
        <p class="text-sm text-muted-foreground">Encabezado y formato del informe diagnóstico impreso (PDF y Word).</p>
      </div>
      <InformesNav />

      <Card>
        <CardContent class="space-y-4 pt-4">
          <p class="text-xs text-muted-foreground">
            El logotipo, el nombre, la razón social, el contacto y los datos sanitarios del membrete salen de cada sede
            (Configuración y Catálogos). Lo de esta página aplica a todos los informes.
          </p>
          <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="save">
            <div class="space-y-1.5">
              <Label for="f-title">Título del documento</Label>
              <Input id="f-title" v-model="form.title" maxlength="80" />
              <p v-if="form.errors.title" class="text-xs text-rose-600">{{ form.errors.title }}</p>
            </div>
            <div class="space-y-1.5">
              <Label for="f-size">Tamaño de la letra del cuerpo</Label>
              <Input id="f-size" v-model="form.body_pt" type="number" min="9" max="14" step="0.5" class="font-mono tabular-nums" />
              <p v-if="form.errors.body_pt" class="text-xs text-rose-600">{{ form.errors.body_pt }}</p>
            </div>
            <div class="space-y-1.5">
              <Label for="f-tec">Rótulo de la técnica</Label>
              <Input id="f-tec" v-model="form.label_tecnica" maxlength="60" />
            </div>
            <div class="space-y-1.5">
              <Label for="f-hal">Rótulo de los hallazgos</Label>
              <Input id="f-hal" v-model="form.label_hallazgos" maxlength="60" />
            </div>
            <div class="space-y-1.5">
              <Label for="f-imp">Rótulo de la impresión</Label>
              <Input id="f-imp" v-model="form.label_impresion" maxlength="60" />
            </div>
            <label class="inline-flex items-center gap-2 self-end text-sm">
              <input v-model="form.show_authorship" type="checkbox" /> Imprimir el cuadro de autoría (quién reportó, revisó y aprobó)
            </label>
            <div class="space-y-1.5 sm:col-span-2">
              <Label for="f-note">Nota al final de cada informe (opcional)</Label>
              <Textarea id="f-note" v-model="form.closing_note" rows="2" maxlength="500" />
              <p v-if="form.errors.closing_note" class="text-xs text-rose-600">{{ form.errors.closing_note }}</p>
            </div>
            <div class="flex gap-2 sm:col-span-2">
              <Button type="submit" :disabled="form.processing"><Save class="h-4 w-4" /> Guardar formato</Button>
              <Button type="button" variant="ghost" @click="reset"><RotateCcw class="h-4 w-4" /> Valores de fábrica</Button>
            </div>
          </form>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
