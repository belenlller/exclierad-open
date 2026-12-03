<template>
  <AppLayout>
    <div class="mx-auto max-w-[1400px] space-y-6">
      <!-- Feedback de éxito -->
      <Card v-if="successMessage" class="cr-rise border-emerald-200 bg-emerald-50/60">
        <CardContent class="flex items-center gap-2 py-3 text-sm font-medium text-emerald-700">
          <CheckCircle2 class="h-4 w-4 shrink-0" />
          {{ successMessage }}
        </CardContent>
      </Card>

      <!-- Cabecera -->
      <div>
        <span class="text-xs font-medium uppercase tracking-wider text-primary">Consentimientos</span>
        <h1 class="mt-1 text-2xl font-semibold text-foreground">Documentos legales</h1>
        <p class="mt-1 text-sm text-muted-foreground">
          Administre de forma segura los textos y avisos legales oficiales que se firman o entregan a los pacientes.
        </p>
      </div>

      <!-- Tarjetas de documentos -->
      <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
        <Card v-for="doc in documents" :key="doc.id" class="cr-rise flex flex-col">
          <CardContent class="flex flex-1 flex-col">
            <div class="mb-4 flex items-start justify-between">
              <div class="flex h-11 w-11 items-center justify-center rounded-md bg-teal-50 text-primary">
                <component :is="getDocumentIcon(doc.code)" class="h-5 w-5" />
              </div>
              <div class="flex items-center gap-1.5">
                <Badge tone="teal">v{{ doc.version }}</Badge>
                <Badge :tone="doc.active ? 'emerald' : 'neutral'">
                  {{ doc.active ? 'Activo' : 'Inactivo' }}
                </Badge>
              </div>
            </div>

            <h3 class="mb-2 text-base font-semibold text-foreground">{{ doc.title }}</h3>

            <p class="cr-clamp flex-1 text-sm text-muted-foreground">{{ doc.content }}</p>

            <div class="mt-5 border-t border-border pt-4">
              <Button v-if="canEdit" variant="primary" class="w-full" @click="editDocument(doc)">
                <Pencil class="h-4 w-4" />
                Editar contenido
              </Button>
            </div>
          </CardContent>
        </Card>
      </div>
    </div>

    <!-- EDICIÓN -->
    <Dialog v-model:open="editModal" variant="modal" title="Editar documento legal" content-class="max-w-2xl">
      <template #default="{ close }">
        <div v-if="selectedDoc" class="flex max-h-[92vh] flex-col">
          <div class="flex shrink-0 items-start justify-between gap-3 border-b border-border px-6 py-4">
            <div>
              <h2 class="text-base font-semibold text-foreground">Editar documento legal</h2>
              <p class="mt-1 text-sm text-muted-foreground">Cada cambio genera una nueva versión vigente.</p>
            </div>
            <Badge tone="teal">v{{ selectedDoc.version }}</Badge>
          </div>

          <form class="flex-1 space-y-4 overflow-y-auto px-6 py-5" @submit.prevent="saveDocument">
            <div class="space-y-1.5">
              <Label>Título del documento</Label>
              <Input v-model="editFormPayload.title" required />
            </div>

            <div class="space-y-1.5">
              <Label>Contenido legal</Label>
              <Textarea v-model="editFormPayload.content" rows="12" required />
            </div>

            <label class="flex items-center gap-2.5 text-sm text-foreground">
              <input v-model="editFormPayload.active" type="checkbox" class="cr-check" />
              Documento activo (disponible para firma)
            </label>
          </form>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveDocument(close)">
              <Save class="h-4 w-4" />
              Guardar cambios
            </Button>
          </div>
        </div>
      </template>
    </Dialog>
  </AppLayout>
</template>

<script>
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import {
  ShieldCheck, FileText, Handshake, Gavel, Pencil, Save, CheckCircle2,
} from 'lucide-vue-next';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Textarea } from '@/Components/ui/textarea';
import { Label } from '@/Components/ui/label';
import { Dialog } from '@/Components/ui/dialog';

export default {
  components: {
    AppLayout,
    ShieldCheck, FileText, Handshake, Gavel, Pencil, Save, CheckCircle2,
    Card, CardContent, Button, Badge, Input, Textarea, Label, Dialog,
  },
  props: {
    documents: Array,
    successMessage: String,
  },
  data() {
    return {
      editModal: false,
      selectedDoc: null,
      editFormPayload: {
        id: null,
        title: '',
        content: '',
        active: true,
      }
    };
  },
  computed: {
    canEdit() {
      return (this.$page.props.auth?.caps?.['menu.legales']?.editar) !== false;
    },
  },
  methods: {
    logout() {
      router.post('/logout');
    },
    getDocumentIcon(code) {
      return matchCode(code, {
        privacy_notice: ShieldCheck,
        terms_conditions: FileText,
        liability_release: Handshake,
        default: Gavel,
      });
    },
    editDocument(doc) {
      this.selectedDoc = doc;
      this.editFormPayload.id = doc.id;
      this.editFormPayload.title = doc.title;
      this.editFormPayload.content = doc.content;
      this.editFormPayload.active = doc.active;
      this.editModal = true;
    },
    saveDocument(close) {
      router.post(`/documentoslegales/${this.editFormPayload.id}`, this.editFormPayload, {
        onSuccess: () => {
          if (typeof close === 'function') close();
          else this.editModal = false;
        }
      });
    }
  }
};

// Helper for conditional mapping
function matchCode(code, cases) {
  return cases[code] || cases['default'];
}
</script>

<style scoped>
/* Checkbox sobrio con acento teal (DESIGN-SYSTEM §3). */
.cr-check {
  height: 1rem;
  width: 1rem;
  border-radius: 4px;
  accent-color: var(--primary);
  cursor: pointer;
}
/* Recorte de vista previa del contenido. */
.cr-clamp {
  display: -webkit-box;
  -webkit-line-clamp: 6;
  -webkit-box-orient: vertical;
  overflow: hidden;
  text-overflow: ellipsis;
  line-height: 1.6;
}
</style>
