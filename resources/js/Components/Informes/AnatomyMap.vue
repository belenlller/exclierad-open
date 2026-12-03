<script setup>
import { computed, ref } from 'vue';
import { X } from 'lucide-vue-next';

// Mapa anatómico anotable del generador de formularios (cédula 139). Dibujos propios y simples en
// SVG; cada marca guarda su posición relativa (0 a 1) y un texto. Solo lectura con `readonly`.
const props = defineProps({
  map: { type: String, default: 'cuerpo' },
  modelValue: { type: Array, default: () => [] },
  readonly: { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue']);
const svg = ref(null);
const marks = computed(() => (Array.isArray(props.modelValue) ? props.modelValue : []));

const VIEWS = { cuerpo: [200, 420], mama: [360, 200], pie: [300, 300], mano: [320, 300] };
const size = computed(() => VIEWS[props.map] || VIEWS.cuerpo);

function add(e) {
  if (props.readonly || !svg.value) return;
  const r = svg.value.getBoundingClientRect();
  const x = Math.round(((e.clientX - r.left) / r.width) * 10000) / 10000;
  const y = Math.round(((e.clientY - r.top) / r.height) * 10000) / 10000;
  emit('update:modelValue', [...marks.value, { x, y, text: '' }]);
}
function setText(i, text) {
  emit('update:modelValue', marks.value.map((m, idx) => (idx === i ? { ...m, text } : m)));
}
function remove(i) {
  emit('update:modelValue', marks.value.filter((_, idx) => idx !== i));
}
</script>

<template>
  <div class="grid gap-3 sm:grid-cols-[minmax(0,240px)_1fr]">
    <svg
      ref="svg"
      :viewBox="`0 0 ${size[0]} ${size[1]}`"
      :class="['mx-auto w-full max-w-[240px] rounded-md border border-border bg-card', readonly ? '' : 'cursor-crosshair']"
      role="img"
      :aria-label="`Mapa anatómico: ${map}. ${readonly ? '' : 'Haz clic para agregar una marca.'}`"
      @click="add"
    >
      <g fill="none" stroke="#94a3b8" stroke-width="2" stroke-linejoin="round">
        <template v-if="map === 'cuerpo'">
          <circle cx="100" cy="38" r="24" />
          <path d="M88 60 L88 74 L52 84 L36 170 L28 236 M112 60 L112 74 L148 84 L164 170 L172 236" />
          <path d="M60 86 L64 200 L70 236 L76 400 M140 86 L136 200 L130 236 L124 400 M100 236 L94 400 M100 236 L106 400 M70 236 L130 236" />
        </template>
        <template v-else-if="map === 'mama'">
          <circle cx="95" cy="100" r="70" /><circle cx="95" cy="100" r="8" />
          <circle cx="265" cy="100" r="70" /><circle cx="265" cy="100" r="8" />
          <path d="M95 30 L95 170 M25 100 L165 100 M265 30 L265 170 M195 100 L335 100" stroke-dasharray="4 4" />
          <text x="95" y="192" text-anchor="middle" font-size="12" fill="#64748b" stroke="none">Derecha</text>
          <text x="265" y="192" text-anchor="middle" font-size="12" fill="#64748b" stroke="none">Izquierda</text>
        </template>
        <template v-else-if="map === 'pie'">
          <path d="M70 280 C40 280 36 220 44 160 C52 100 60 40 92 32 C124 28 130 70 124 120 C118 180 122 230 112 262 C104 280 90 280 70 280 Z" />
          <path d="M230 280 C260 280 264 220 256 160 C248 100 240 40 208 32 C176 28 170 70 176 120 C182 180 178 230 188 262 C196 280 210 280 230 280 Z" />
          <text x="84" y="298" text-anchor="middle" font-size="12" fill="#64748b" stroke="none">Derecho</text>
          <text x="216" y="298" text-anchor="middle" font-size="12" fill="#64748b" stroke="none">Izquierdo</text>
        </template>
        <template v-else>
          <path d="M60 290 L60 180 L36 120 M60 180 L58 70 M80 170 L84 40 M100 170 L106 50 M120 175 L126 80 M60 290 L130 290 L134 180" />
          <path d="M260 290 L260 180 L284 120 M260 180 L262 70 M240 170 L236 40 M220 170 L214 50 M200 175 L194 80 M260 290 L190 290 L186 180" />
        </template>
      </g>
      <g v-for="(m, i) in marks" :key="i">
        <circle :cx="m.x * size[0]" :cy="m.y * size[1]" r="9" fill="#0d9488" />
        <text :x="m.x * size[0]" :y="m.y * size[1] + 4" text-anchor="middle" font-size="11" fill="#fff" font-weight="600">{{ i + 1 }}</text>
      </g>
    </svg>
    <ol class="space-y-2 text-sm">
      <li v-if="!marks.length" class="text-xs text-muted-foreground">{{ readonly ? 'Sin marcas.' : 'Haz clic en el dibujo para marcar un hallazgo.' }}</li>
      <li v-for="(m, i) in marks" :key="i" class="flex items-center gap-2">
        <span class="font-mono text-xs tabular-nums text-muted-foreground">{{ i + 1 }}</span>
        <input
          v-if="!readonly" :value="m.text" maxlength="300" placeholder="Descripción de la marca"
          class="h-8 w-full rounded-md border border-input bg-card px-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
          @input="setText(i, $event.target.value)"
        />
        <span v-else class="text-foreground">{{ m.text || 'marca' }}</span>
        <button v-if="!readonly" type="button" class="text-muted-foreground hover:text-rose-600" :aria-label="`Quitar marca ${i + 1}`" @click="remove(i)">
          <X class="h-4 w-4" />
        </button>
      </li>
    </ol>
  </div>
</template>
