<script setup>
import { onBeforeUnmount, ref, watch } from 'vue';
import { useEditor, EditorContent } from '@tiptap/vue-3';
import StarterKit from '@tiptap/starter-kit';
import { TableKit } from '@tiptap/extension-table';
import Image from '@tiptap/extension-image';
import TextAlign from '@tiptap/extension-text-align';
import {
  Bold, Italic, Underline, Strikethrough, Heading2, Heading3, List, ListOrdered, AlignLeft, AlignCenter,
  AlignRight, AlignJustify, Table as TableIcon, ImagePlus, Undo2, Redo2, Rows3, Columns3, Trash2, Upload, Loader2,
} from 'lucide-vue-next';
import { requestJson } from '@/lib/http';
import { plainToHtml, toEditorHtml } from '@/lib/reportText';

// Editor profesional del informe (matriz 2, renglón 60): formato enriquecido, encabezados, listas,
// alineación, tablas e imágenes clave del estudio, sobre TipTap (licencia MIT). Guarda HTML que el
// servidor vuelve a sanear con lista blanca (App\Support\ReportHtml) antes de guardarlo y al
// imprimirlo; las imágenes solo pueden ser las del propio estudio (/informes/imagenes/{id}).
// El dictado, las plantillas y las frases entran por insertPlain() en la posición del cursor.
const props = defineProps({
  modelValue: { type: String, default: '' },
  studyId: { type: [Number, String, null], default: null },
  editable: { type: Boolean, default: true },
  placeholder: { type: String, default: 'Hallazgos del estudio…' },
});
const emit = defineEmits(['update:modelValue']);

// Último HTML que salió del editor: si el v-model trae otra cosa, vino de afuera (plantilla, dictado).
let lastEmitted = null;

const editor = useEditor({
  content: toEditorHtml(props.modelValue),
  editable: props.editable,
  extensions: [
    // Sin enlaces ni código: el informe impreso no los conserva (lista blanca de ReportHtml).
    StarterKit.configure({ link: false, code: false, codeBlock: false, heading: { levels: [2, 3] } }),
    TableKit.configure({ table: { resizable: false } }),
    Image.configure({ inline: false, allowBase64: false }),
    TextAlign.configure({ types: ['heading', 'paragraph'] }),
  ],
  editorProps: {
    attributes: {
      class: 'report-editor min-h-[300px] px-3 py-2 text-sm leading-relaxed focus:outline-none',
      'aria-label': 'Hallazgos del informe',
      role: 'textbox',
      'aria-multiline': 'true',
    },
    // Pegar o soltar una imagen: se sube al estudio y se inserta su enlace (nunca base64 en el informe).
    handlePaste: (_view, event) => uploadFromEvent(event.clipboardData?.files),
    handleDrop: (_view, event) => uploadFromEvent(event.dataTransfer?.files),
  },
  onUpdate: ({ editor: ed }) => {
    lastEmitted = ed.isEmpty ? '' : ed.getHTML();
    emit('update:modelValue', lastEmitted);
  },
});

watch(() => props.modelValue, (value) => {
  if (!editor.value || value === lastEmitted) return;
  lastEmitted = value;
  editor.value.commands.setContent(toEditorHtml(value), { emitUpdate: false });
});
watch(() => props.editable, (v) => editor.value?.setEditable(v));
onBeforeUnmount(() => editor.value?.destroy());

/** Inserta texto llano (frase, dictado) donde está el cursor, respetando los saltos de línea. */
function insertPlain(text) {
  if (!editor.value || !String(text ?? '').trim()) return;
  editor.value.chain().focus().insertContent(plainToHtml(text)).run();
}
defineExpose({ insertPlain, focus: () => editor.value?.commands.focus() });

const btn = 'inline-flex h-7 w-7 items-center justify-center rounded-md text-muted-foreground transition-colors duration-150 ease-out hover:bg-muted hover:text-foreground disabled:opacity-40';
const on = (name, attrs) => editor.value?.isActive(name, attrs);
const run = (fn) => fn(editor.value.chain().focus()).run();

// ── Tablas ──
const inTable = () => editor.value?.isActive('table');

// ── Imágenes clave ──
const imageMenu = ref(false);
const images = ref({ uploaded: [], captures: [] });
const imageError = ref('');
const uploading = ref(false);
const fileInput = ref(null);

async function openImages() {
  imageMenu.value = !imageMenu.value;
  imageError.value = '';
  if (!imageMenu.value || !props.studyId) return;
  const res = await requestJson(`/studies/${props.studyId}/report-images`);
  images.value = res.ok ? res.data : { uploaded: [], captures: [] };
  if (!res.ok) imageError.value = res.message;
}
function insertImage(img) {
  editor.value.chain().focus().setImage({ src: img.src, alt: img.alt || 'Imagen clave' }).run();
  imageMenu.value = false;
}
async function upload(file) {
  if (!props.studyId || !file) return false;
  uploading.value = true;
  const body = new FormData();
  body.append('image', file);
  const res = await requestJson(`/studies/${props.studyId}/report-images`, { method: 'POST', body });
  uploading.value = false;
  if (!res.ok) { imageError.value = res.errors.image || res.message; imageMenu.value = true; return false; }
  insertImage(res.data);
  return true;
}
async function fromCapture(capture) {
  uploading.value = true;
  const res = await requestJson(`/studies/${props.studyId}/report-images/from-capture`, { method: 'POST', body: capture.ref });
  uploading.value = false;
  if (!res.ok) { imageError.value = res.message; return; }
  insertImage(res.data);
}
function uploadFromEvent(files) {
  const file = [...(files || [])].find((f) => /^image\/(png|jpeg)$/.test(f.type));
  if (!file || !props.editable) return false;
  upload(file);
  return true;
}
function onFile(e) {
  const file = e.target.files?.[0];
  e.target.value = '';
  if (file) upload(file);
}
</script>

<template>
  <div class="rounded-md border border-border bg-card focus-within:ring-2 focus-within:ring-ring">
    <div v-if="editable && editor" class="flex flex-wrap items-center gap-0.5 border-b border-border px-1.5 py-1" role="toolbar" aria-label="Formato del informe">
      <button type="button" :class="[btn, on('bold') && 'bg-muted text-foreground']" title="Negritas (Ctrl+B)" aria-label="Negritas" @click="run((c) => c.toggleBold())"><Bold class="h-3.5 w-3.5" /></button>
      <button type="button" :class="[btn, on('italic') && 'bg-muted text-foreground']" title="Cursivas (Ctrl+I)" aria-label="Cursivas" @click="run((c) => c.toggleItalic())"><Italic class="h-3.5 w-3.5" /></button>
      <button type="button" :class="[btn, on('underline') && 'bg-muted text-foreground']" title="Subrayado (Ctrl+U)" aria-label="Subrayado" @click="run((c) => c.toggleUnderline())"><Underline class="h-3.5 w-3.5" /></button>
      <button type="button" :class="[btn, on('strike') && 'bg-muted text-foreground']" title="Tachado" aria-label="Tachado" @click="run((c) => c.toggleStrike())"><Strikethrough class="h-3.5 w-3.5" /></button>
      <span class="mx-1 h-5 w-px bg-border" aria-hidden="true" />
      <button type="button" :class="[btn, on('heading', { level: 2 }) && 'bg-muted text-foreground']" title="Encabezado" aria-label="Encabezado" @click="run((c) => c.toggleHeading({ level: 2 }))"><Heading2 class="h-3.5 w-3.5" /></button>
      <button type="button" :class="[btn, on('heading', { level: 3 }) && 'bg-muted text-foreground']" title="Subencabezado" aria-label="Subencabezado" @click="run((c) => c.toggleHeading({ level: 3 }))"><Heading3 class="h-3.5 w-3.5" /></button>
      <button type="button" :class="[btn, on('bulletList') && 'bg-muted text-foreground']" title="Viñetas" aria-label="Viñetas" @click="run((c) => c.toggleBulletList())"><List class="h-3.5 w-3.5" /></button>
      <button type="button" :class="[btn, on('orderedList') && 'bg-muted text-foreground']" title="Lista numerada" aria-label="Lista numerada" @click="run((c) => c.toggleOrderedList())"><ListOrdered class="h-3.5 w-3.5" /></button>
      <span class="mx-1 h-5 w-px bg-border" aria-hidden="true" />
      <button type="button" :class="[btn, editor.isActive({ textAlign: 'left' }) && 'bg-muted text-foreground']" title="Alinear a la izquierda" aria-label="Alinear a la izquierda" @click="run((c) => c.setTextAlign('left'))"><AlignLeft class="h-3.5 w-3.5" /></button>
      <button type="button" :class="[btn, editor.isActive({ textAlign: 'center' }) && 'bg-muted text-foreground']" title="Centrar" aria-label="Centrar" @click="run((c) => c.setTextAlign('center'))"><AlignCenter class="h-3.5 w-3.5" /></button>
      <button type="button" :class="[btn, editor.isActive({ textAlign: 'right' }) && 'bg-muted text-foreground']" title="Alinear a la derecha" aria-label="Alinear a la derecha" @click="run((c) => c.setTextAlign('right'))"><AlignRight class="h-3.5 w-3.5" /></button>
      <button type="button" :class="[btn, editor.isActive({ textAlign: 'justify' }) && 'bg-muted text-foreground']" title="Justificar" aria-label="Justificar" @click="run((c) => c.setTextAlign('justify'))"><AlignJustify class="h-3.5 w-3.5" /></button>
      <span class="mx-1 h-5 w-px bg-border" aria-hidden="true" />
      <button type="button" :class="btn" title="Insertar tabla" aria-label="Insertar tabla" @click="run((c) => c.insertTable({ rows: 3, cols: 3, withHeaderRow: true }))"><TableIcon class="h-3.5 w-3.5" /></button>
      <template v-if="inTable()">
        <button type="button" :class="btn" title="Agregar renglón" aria-label="Agregar renglón" @click="run((c) => c.addRowAfter())"><Rows3 class="h-3.5 w-3.5" /></button>
        <button type="button" :class="btn" title="Agregar columna" aria-label="Agregar columna" @click="run((c) => c.addColumnAfter())"><Columns3 class="h-3.5 w-3.5" /></button>
        <button type="button" :class="btn" title="Quitar renglón" aria-label="Quitar renglón" @click="run((c) => c.deleteRow())"><Rows3 class="h-3.5 w-3.5 text-rose-600" /></button>
        <button type="button" :class="btn" title="Quitar columna" aria-label="Quitar columna" @click="run((c) => c.deleteColumn())"><Columns3 class="h-3.5 w-3.5 text-rose-600" /></button>
        <button type="button" :class="btn" title="Eliminar tabla" aria-label="Eliminar tabla" @click="run((c) => c.deleteTable())"><Trash2 class="h-3.5 w-3.5" /></button>
      </template>
      <div v-if="studyId" class="relative">
        <button type="button" :class="[btn, imageMenu && 'bg-muted text-foreground']" title="Insertar imagen clave" aria-label="Insertar imagen clave" :aria-expanded="imageMenu" @click="openImages">
          <Loader2 v-if="uploading" class="h-3.5 w-3.5 animate-spin" /><ImagePlus v-else class="h-3.5 w-3.5" />
        </button>
        <div v-if="imageMenu" class="absolute left-0 top-8 z-30 w-80 space-y-2 rounded-lg border border-border bg-card p-3 shadow-[0_8px_24px_rgba(15,23,42,0.12)]">
          <p class="text-xs font-semibold text-foreground">Imágenes clave del estudio</p>
          <p v-if="imageError" class="text-xs text-rose-600">{{ imageError }}</p>
          <div v-if="images.uploaded.length" class="grid grid-cols-4 gap-1.5">
            <button v-for="img in images.uploaded" :key="img.id" type="button" class="overflow-hidden rounded-md border border-border hover:border-primary" :title="img.alt" @click="insertImage(img)">
              <img :src="img.src" :alt="img.alt" class="h-14 w-full object-cover" />
            </button>
          </div>
          <div v-if="images.captures.length">
            <p class="mb-1 text-[11px] text-muted-foreground">Cuadros del estudio cargado</p>
            <div class="grid grid-cols-4 gap-1.5">
              <button v-for="(c, i) in images.captures" :key="i" type="button" class="overflow-hidden rounded-md border border-border hover:border-primary" title="Insertar este cuadro" @click="fromCapture(c)">
                <img :src="c.preview" alt="Cuadro del estudio" class="h-14 w-full object-cover" />
              </button>
            </div>
          </div>
          <p v-if="!images.uploaded.length && !images.captures.length && !imageError" class="text-xs text-muted-foreground">
            Sin imágenes todavía. Sube una captura del visor (PNG o JPG) o pégala en el texto.
          </p>
          <button type="button" class="inline-flex h-8 items-center gap-1.5 rounded-md border border-border px-2.5 text-xs hover:bg-muted" @click="fileInput?.click()">
            <Upload class="h-3.5 w-3.5" /> Subir imagen
          </button>
          <input ref="fileInput" type="file" accept="image/png,image/jpeg" class="hidden" @change="onFile" />
        </div>
      </div>
      <span class="ml-auto" />
      <button type="button" :class="btn" title="Deshacer (Ctrl+Z)" aria-label="Deshacer" :disabled="!editor.can().undo()" @click="run((c) => c.undo())"><Undo2 class="h-3.5 w-3.5" /></button>
      <button type="button" :class="btn" title="Rehacer (Ctrl+Y)" aria-label="Rehacer" :disabled="!editor.can().redo()" @click="run((c) => c.redo())"><Redo2 class="h-3.5 w-3.5" /></button>
    </div>
    <div class="relative max-h-[640px] overflow-y-auto">
      <EditorContent :editor="editor" />
      <p v-if="editor?.isEmpty && editable" class="pointer-events-none absolute left-3 top-2 text-sm text-muted-foreground/70">{{ placeholder }}</p>
    </div>
  </div>
</template>

<style scoped>
/* Tailwind quita márgenes y viñetas: se devuelven solo dentro del editor, como se imprimen. */
:deep(.report-editor p) { margin: 0 0 0.5rem; }
:deep(.report-editor h2) { font-size: 1rem; font-weight: 600; margin: 0.75rem 0 0.25rem; }
:deep(.report-editor h3) { font-size: 0.875rem; font-weight: 600; margin: 0.5rem 0 0.25rem; }
:deep(.report-editor ul) { list-style: disc; padding-left: 1.25rem; margin: 0 0 0.5rem; }
:deep(.report-editor ol) { list-style: decimal; padding-left: 1.25rem; margin: 0 0 0.5rem; }
:deep(.report-editor blockquote) { margin: 0 0 0.5rem 1rem; }
:deep(.report-editor table) { border-collapse: collapse; margin: 0.25rem 0 0.75rem; width: 100%; table-layout: fixed; }
:deep(.report-editor th), :deep(.report-editor td) { border: 1px solid var(--border); padding: 0.25rem 0.5rem; vertical-align: top; }
:deep(.report-editor th) { font-weight: 600; background: var(--surface-2, #f1f5f9); }
:deep(.report-editor .selectedCell) { background: rgba(13, 148, 136, 0.08); }
:deep(.report-editor img) { max-width: 100%; max-height: 360px; margin: 0.25rem 0; border-radius: 6px; }
:deep(.report-editor img.ProseMirror-selectednode) { outline: 2px solid var(--primary, #0d9488); }
</style>
