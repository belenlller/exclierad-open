<script setup>
import { ref, reactive } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { Building2, ShieldCheck, UploadCloud, Tag, Plus, Power, CheckCircle2, AlertCircle } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useCaps } from '@/composables/useCaps';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { requestJson } from '@/lib/http';

const page = usePage();
const { can: vcan } = useCaps();
const props = defineProps({
  emisores: { type: Array, default: () => [] },
  discountReasons: { type: Array, default: () => [] },
});

// Estado editable por emisor (defaults + archivos de CSD).
const forms = reactive({});
props.emisores.forEach((e) => {
  forms[e.id] = {
    name: e.name, rfc: e.rfc, default_sat_product_key: e.default_sat_product_key,
    default_sat_unit_key: e.default_sat_unit_key, default_cfdi_use: e.default_cfdi_use,
    series: e.series, active: e.active,
    razon_social: e.razon_social, regimen_fiscal: e.regimen_fiscal, codigo_postal: e.codigo_postal,
    calle: e.calle, num_ext: e.num_ext, num_int: e.num_int, colonia: e.colonia,
    municipio: e.municipio, estado: e.estado, pais: e.pais ?? 'MEX',
    email: e.email, telefono: e.telefono,
    cer: null, key: null, password: '',
  };
});

function saveEmisor(id) {
  const f = forms[id];
  router.put(`/emisores/${id}`, {
    name: f.name, rfc: f.rfc, default_sat_product_key: f.default_sat_product_key,
    default_sat_unit_key: f.default_sat_unit_key, default_cfdi_use: f.default_cfdi_use,
    series: f.series, active: f.active,
    razon_social: f.razon_social, regimen_fiscal: f.regimen_fiscal, codigo_postal: f.codigo_postal,
    calle: f.calle, num_ext: f.num_ext, num_int: f.num_int, colonia: f.colonia,
    municipio: f.municipio, estado: f.estado, pais: f.pais,
    email: f.email, telefono: f.telefono,
  }, { preserveScroll: true });
}

function uploadCsd(id) {
  const f = forms[id];
  router.post(`/emisores/${id}/csd`, { cer: f.cer, key: f.key, password: f.password }, {
    forceFormData: true, preserveScroll: true,
    onSuccess: () => { f.cer = null; f.key = null; f.password = ''; },
  });
}

// ---- Motivos de descuento (CRUD vía JSON) ----
const reasons = ref([...props.discountReasons]);
const newReason = ref('');
const reasonError = ref(''); // mensaje real del servidor (p. ej. motivo repetido)

async function addReason() {
  if (!newReason.value.trim()) return;
  const r = await requestJson('/discount-reasons', { method: 'POST', body: { name: newReason.value } });
  reasonError.value = r.ok ? '' : (r.errors.name || r.message);
  if (r.ok) { reasons.value.push(r.data); newReason.value = ''; }
}

async function toggleReason(reason) {
  const r = await requestJson(`/discount-reasons/${reason.id}`, { method: 'PUT', body: { name: reason.name, active: !reason.active } });
  reasonError.value = r.ok ? '' : (r.errors.name || r.message);
  if (r.ok) reason.active = !reason.active;
}
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-[1200px] space-y-6">
      <h2 class="flex items-center gap-2 text-lg font-semibold text-foreground">
        <Building2 class="h-[18px] w-[18px] text-primary" /> Facturación · Configuración
      </h2>

      <div v-if="page.props.flash?.success" class="flex items-center gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
        <CheckCircle2 class="h-4 w-4" /> {{ page.props.flash.success }}
      </div>
      <div v-if="page.props.errors?.csd" class="flex items-center gap-2 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">
        <AlertCircle class="h-4 w-4" /> {{ page.props.errors.csd }}
      </div>

      <!-- Emisores -->
      <Card v-for="e in emisores" :key="e.id" class="cr-rise">
        <CardHeader>
          <CardTitle class="flex items-center justify-between">
            <span>{{ e.name }}</span>
            <Badge :tone="e.rfc ? 'emerald' : 'amber'">{{ e.rfc || 'Sin RFC / CSD' }}</Badge>
          </CardTitle>
        </CardHeader>
        <CardContent class="space-y-4">
          <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <label class="block sm:col-span-2">
              <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Nombre comercial</span>
              <input v-model="forms[e.id].name" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
            </label>
            <label class="block">
              <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Serie</span>
              <input v-model="forms[e.id].series" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
            </label>
            <label class="block">
              <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Uso CFDI default</span>
              <input v-model="forms[e.id].default_cfdi_use" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
            </label>
            <label class="block">
              <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Clave ProdServ default</span>
              <input v-model="forms[e.id].default_sat_product_key" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
            </label>
            <label class="block">
              <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Clave Unidad default</span>
              <input v-model="forms[e.id].default_sat_unit_key" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
            </label>
          </div>
          <!-- Datos fiscales de la empresa (emisor) -->
          <div class="rounded-lg border border-border bg-muted/20 p-4">
            <h4 class="mb-3 flex items-center gap-1.5 text-sm font-semibold text-foreground">
              <Building2 class="h-4 w-4 text-primary" /> Datos fiscales de la empresa
            </h4>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
              <label class="block sm:col-span-2">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Razón social</span>
                <input v-model="forms[e.id].razon_social" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
              </label>
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">RFC</span>
                <input v-model="forms[e.id].rfc" maxlength="13" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm uppercase" />
              </label>
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Régimen fiscal (SAT)</span>
                <input v-model="forms[e.id].regimen_fiscal" maxlength="5" placeholder="601" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
              </label>
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">CP fiscal</span>
                <input v-model="forms[e.id].codigo_postal" maxlength="5" placeholder="14080" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
              </label>
              <label class="block sm:col-span-2">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Calle</span>
                <input v-model="forms[e.id].calle" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
              </label>
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Núm. ext.</span>
                <input v-model="forms[e.id].num_ext" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
              </label>
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Núm. int.</span>
                <input v-model="forms[e.id].num_int" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
              </label>
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Colonia</span>
                <input v-model="forms[e.id].colonia" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
              </label>
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Municipio / Alcaldía</span>
                <input v-model="forms[e.id].municipio" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
              </label>
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Estado</span>
                <input v-model="forms[e.id].estado" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
              </label>
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">País</span>
                <input v-model="forms[e.id].pais" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
              </label>
              <label class="block sm:col-span-2">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Email</span>
                <input v-model="forms[e.id].email" type="email" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
              </label>
              <label class="block sm:col-span-2">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Teléfono</span>
                <input v-model="forms[e.id].telefono" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
              </label>
            </div>
            <p class="mt-2 text-xs text-muted-foreground">La identidad fiscal autoritativa se confirma al subir el CSD; estos campos son el espejo administrable en el sistema.</p>
          </div>

          <div>
            <Button v-if="vcan('menu.config_facturacion', 'editar')" variant="secondary" size="sm" @click="saveEmisor(e.id)">Guardar configuración</Button>
          </div>

          <!-- Autoservicio de CSD -->
          <div class="rounded-lg border border-dashed border-border bg-muted/30 p-4">
            <h4 class="mb-2 flex items-center gap-1.5 text-sm font-semibold text-foreground">
              <ShieldCheck class="h-4 w-4 text-primary" /> Certificado de Sello Digital (CSD)
            </h4>
            <p class="mb-3 text-xs text-muted-foreground">Sube/renueva tu propio CSD. El certificado caduca: cuando llegue uno nuevo, súbelo aquí y listo.</p>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Archivo .cer</span>
                <input type="file" accept=".cer" @change="forms[e.id].cer = $event.target.files[0]" class="block w-full text-xs file:mr-2 file:rounded file:border-0 file:bg-primary/10 file:px-2 file:py-1 file:text-primary" />
              </label>
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Archivo .key</span>
                <input type="file" accept=".key" @change="forms[e.id].key = $event.target.files[0]" class="block w-full text-xs file:mr-2 file:rounded file:border-0 file:bg-primary/10 file:px-2 file:py-1 file:text-primary" />
              </label>
              <label class="block">
                <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Contraseña de la llave</span>
                <input v-model="forms[e.id].password" type="password" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm" />
              </label>
            </div>
            <div class="mt-3">
              <Button v-if="vcan('menu.config_facturacion', 'editar')" variant="primary" size="sm" :disabled="!forms[e.id].cer || !forms[e.id].key || !forms[e.id].password" @click="uploadCsd(e.id)">
                <UploadCloud class="h-4 w-4" /> Subir CSD
              </Button>
            </div>
          </div>
        </CardContent>
      </Card>

      <!-- Motivos de descuento -->
      <Card class="cr-rise">
        <CardHeader>
          <CardTitle class="flex items-center gap-2"><Tag class="h-[18px] w-[18px] text-primary" /> Motivos de descuento</CardTitle>
        </CardHeader>
        <CardContent class="space-y-3">
          <div class="flex gap-2">
            <input v-model="newReason" placeholder="Nuevo motivo (ej. Convenio escolar)" class="h-9 flex-1 rounded-md border border-input bg-card px-3 text-sm" @keyup.enter="addReason" />
            <Button variant="secondary" size="sm" @click="addReason"><Plus class="h-4 w-4" /> Agregar</Button>
          </div>
          <p v-if="reasonError" class="text-xs text-rose-600">{{ reasonError }}</p>
          <div class="divide-y divide-border/60 rounded-md border border-border">
            <div v-for="r in reasons" :key="r.id" class="flex items-center justify-between px-3 py-2">
              <span class="text-sm" :class="r.active ? 'text-foreground' : 'text-muted-foreground line-through'">{{ r.name }}</span>
              <button @click="toggleReason(r)" class="flex items-center gap-1 text-xs" :class="r.active ? 'text-emerald-600' : 'text-muted-foreground'">
                <Power class="h-3.5 w-3.5" /> {{ r.active ? 'Activo' : 'Inactivo' }}
              </button>
            </div>
          </div>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
