<script setup>
import { computed } from 'vue';
import AnatomyMap from '@/Components/Informes/AnatomyMap.vue';
import { evaluateCalc, withCalcs } from '@/lib/formCalc';

// Pinta un formulario del generador (cédula 138): texto, número, cálculo en vivo, listas de
// vocabulario, sí/no, fecha y mapas anatómicos. El servidor valida y recalcula al guardar.
const props = defineProps({
  fields: { type: Array, default: () => [] },
  modelValue: { type: Object, default: () => ({}) },
  errors: { type: Object, default: () => ({}) },
  readonly: { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue']);
const values = computed(() => withCalcs(props.fields, props.modelValue || {}));
const set = (k, v) => emit('update:modelValue', { ...(props.modelValue || {}), [k]: v });
const opts = (f) => f.resolved_options || f.options || [];
const toggle = (f, code) => {
  const cur = Array.isArray(props.modelValue?.[f.key]) ? props.modelValue[f.key] : [];
  set(f.key, cur.includes(code) ? cur.filter((c) => c !== code) : [...cur, code]);
};
const fmt = (v) => (v === null || v === undefined ? 'sin dato' : String(v));
const inputCls = 'h-9 w-full rounded-md border border-input bg-card px-3 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-70';
</script>

<template>
  <div class="space-y-4">
    <template v-for="f in fields" :key="f.key">
      <h4 v-if="f.type === 'section'" class="border-b border-border pb-1 text-sm font-semibold text-foreground">{{ f.label }}</h4>
      <div v-else class="space-y-1.5">
        <label :for="`ff-${f.key}`" class="text-sm font-medium text-muted-foreground">
          {{ f.label }}<span v-if="f.required" class="text-rose-600"> *</span>
          <span v-if="f.unit" class="ml-1 text-xs text-muted-foreground">({{ f.unit }})</span>
        </label>
        <input v-if="f.type === 'text'" :id="`ff-${f.key}`" :class="inputCls" :disabled="readonly" maxlength="500"
               :value="modelValue?.[f.key] ?? ''" @input="set(f.key, $event.target.value)" />
        <textarea v-else-if="f.type === 'textarea'" :id="`ff-${f.key}`" rows="3" :disabled="readonly"
                  class="w-full rounded-md border border-input bg-card px-3 py-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                  :value="modelValue?.[f.key] ?? ''" @input="set(f.key, $event.target.value)" />
        <input v-else-if="f.type === 'number'" :id="`ff-${f.key}`" type="number" step="any" :min="f.min ?? undefined" :max="f.max ?? undefined"
               :class="[inputCls, 'font-mono tabular-nums']" :disabled="readonly"
               :value="modelValue?.[f.key] ?? ''" @input="set(f.key, $event.target.value === '' ? null : Number($event.target.value))" />
        <div v-else-if="f.type === 'calc'" :id="`ff-${f.key}`" class="flex h-9 items-center rounded-md border border-dashed border-border bg-muted/30 px-3 font-mono text-sm tabular-nums">
          {{ fmt(readonly ? modelValue?.[f.key] : evaluateCalc(f.expression, values)) }}
          <span class="ml-auto text-[11px] text-muted-foreground">= {{ f.expression }}</span>
        </div>
        <select v-else-if="f.type === 'select'" :id="`ff-${f.key}`" :class="inputCls" :disabled="readonly"
                :value="modelValue?.[f.key] ?? ''" @change="set(f.key, $event.target.value || null)">
          <option value="">Elegir</option>
          <option v-for="o in opts(f)" :key="o.code" :value="o.code">{{ o.label }}</option>
        </select>
        <div v-else-if="f.type === 'multiselect'" class="flex flex-wrap gap-2">
          <label v-for="o in opts(f)" :key="o.code" class="inline-flex items-center gap-1.5 rounded-md border border-border px-2 py-1 text-sm">
            <input type="checkbox" :disabled="readonly" :checked="(modelValue?.[f.key] || []).includes(o.code)" @change="toggle(f, o.code)" />
            {{ o.label }}
          </label>
        </div>
        <div v-else-if="f.type === 'yesno'" class="flex gap-3 text-sm">
          <label class="inline-flex items-center gap-1.5"><input type="radio" :name="`ff-${f.key}`" :disabled="readonly" :checked="modelValue?.[f.key] === true" @change="set(f.key, true)" /> Sí</label>
          <label class="inline-flex items-center gap-1.5"><input type="radio" :name="`ff-${f.key}`" :disabled="readonly" :checked="modelValue?.[f.key] === false" @change="set(f.key, false)" /> No</label>
        </div>
        <input v-else-if="f.type === 'date'" :id="`ff-${f.key}`" type="date" :class="inputCls" :disabled="readonly"
               :value="modelValue?.[f.key] ?? ''" @input="set(f.key, $event.target.value || null)" />
        <AnatomyMap v-else-if="f.type === 'anatomy'" :map="f.map" :readonly="readonly"
                    :model-value="modelValue?.[f.key] || []" @update:model-value="set(f.key, $event)" />
        <p v-if="errors[`data.${f.key}`]" class="text-xs text-rose-600">{{ errors[`data.${f.key}`] }}</p>
      </div>
    </template>
  </div>
</template>
