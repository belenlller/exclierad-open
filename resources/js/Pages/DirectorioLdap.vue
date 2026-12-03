<script setup>
import { computed } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { Network, CheckCircle2, AlertCircle, Plus, Pencil, Trash2, RefreshCw, PlugZap, ArrowLeft } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { confirmDialog } from '@/composables/useDialogs';

// Configuración › Directorio LDAP (numerales 4 y 74; docs/LDAP.md). Solo el Administrador.
// La conexión vive en .env (la contraseña de la cuenta de servicio nunca llega aquí); en pantalla se
// mapean grupos del directorio a los roles y unidades que ya existen, se prueba y se sincroniza.
const props = defineProps({
  status: Object,
  mappings: { type: Array, default: () => [] },
  roles: { type: Array, default: () => [] },
  branches: { type: Array, default: () => [] },
  directoryUsers: { type: Array, default: () => [] },
  testResult: { type: Object, default: null },
});

const page = usePage();
const blank = { id: null, group: '', role: '', branch_id: '', priority: 100 };
const form = useForm({ ...blank });
const testForm = useForm({ username: '' });

const editing = computed(() => form.id !== null);
const encryptionLabel = computed(() => ({ ldaps: 'LDAPS', starttls: 'StartTLS' }[props.status?.encryption] ?? 'No válido'));

function edit(m) {
  Object.assign(form, { id: m.id, group: m.group, role: m.role, branch_id: m.branch_id ?? '', priority: m.priority });
}
function reset() {
  form.reset();
  Object.assign(form, { ...blank });
  form.clearErrors();
}
function save() {
  form.transform((d) => ({ ...d, branch_id: d.branch_id === '' ? null : d.branch_id }))
    .post('/configuracion/directorio/mapeos', { preserveScroll: true, onSuccess: reset });
}
async function remove(m) {
  const ok = await confirmDialog({
    title: 'Eliminar mapeo',
    message: `Quien solo pertenece a «${m.group}» dejará de tener acceso en su siguiente acceso o sincronización.`,
    confirmText: 'Eliminar',
    tone: 'destructive',
  });
  if (ok) router.delete(`/configuracion/directorio/mapeos/${m.id}`, { preserveScroll: true });
}
function test() {
  testForm.post('/configuracion/directorio/probar', { preserveScroll: true });
}
function sync() {
  router.post('/configuracion/directorio/sincronizar', {}, { preserveScroll: true });
}
</script>

<template>
  <Head title="Directorio LDAP" />
  <AppLayout>
    <div class="mx-auto max-w-[1280px] space-y-5">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 class="flex items-center gap-2 text-lg font-semibold text-foreground"><Network class="h-5 w-5" /> Directorio LDAP</h1>
          <p class="text-sm text-muted-foreground">
            Acceso con las cuentas del directorio de la institución (LDAP o Active Directory). Las cuentas locales, como la del administrador de emergencia, siguen entrando con su contraseña.
          </p>
        </div>
        <Button variant="secondary" size="sm" @click="router.visit('/configuracion?tab=usuarios')"><ArrowLeft class="h-4 w-4" /> Usuarios y permisos</Button>
      </div>

      <div v-if="page.props.flash?.success" class="flex items-center gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-700">
        <CheckCircle2 class="h-4 w-4" /> {{ page.props.flash.success }}
      </div>
      <div v-if="page.props.flash?.error" class="flex items-center gap-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700">
        <AlertCircle class="h-4 w-4" /> {{ page.props.flash.error }}
      </div>

      <!-- Estado de la conexión (solo lectura; se configura en .env) -->
      <Card>
        <CardHeader>
          <CardTitle class="flex flex-wrap items-center justify-between gap-2 text-base">
            <span>Conexión</span>
            <Badge :tone="status.enabled ? 'emerald' : 'neutral'">{{ status.enabled ? 'Encendido' : 'Apagado' }}</Badge>
          </CardTitle>
        </CardHeader>
        <CardContent class="space-y-3 text-sm">
          <dl class="grid grid-cols-1 gap-x-6 gap-y-2 sm:grid-cols-2">
            <div><dt class="text-xs text-muted-foreground">Servidor</dt><dd class="font-mono text-xs">{{ status.host || 'Sin configurar' }}<span v-if="status.port">:{{ status.port }}</span></dd></div>
            <div><dt class="text-xs text-muted-foreground">Cifrado</dt><dd>{{ encryptionLabel }} <span class="text-xs text-muted-foreground">{{ status.ca_cert ? '(CA propia)' : '(CAs del sistema)' }}</span></dd></div>
            <div><dt class="text-xs text-muted-foreground">Base de búsqueda</dt><dd class="font-mono text-xs break-all">{{ status.base_dn || 'Sin configurar' }}</dd></div>
            <div><dt class="text-xs text-muted-foreground">Cuenta de servicio</dt><dd class="font-mono text-xs break-all">{{ status.bind_dn || 'Sin configurar' }} <Badge :tone="status.bind_password_set ? 'emerald' : 'amber'">{{ status.bind_password_set ? 'Contraseña en .env' : 'Falta contraseña' }}</Badge></dd></div>
            <div class="sm:col-span-2"><dt class="text-xs text-muted-foreground">Filtro de usuario</dt><dd class="font-mono text-xs break-all">{{ status.user_filter }}</dd></div>
            <div><dt class="text-xs text-muted-foreground">Grupos por atributo</dt><dd class="font-mono text-xs">{{ status.group_attribute || 'No' }}</dd></div>
            <div><dt class="text-xs text-muted-foreground">Grupos por búsqueda</dt><dd class="font-mono text-xs break-all">{{ status.group_filter || 'No' }}</dd></div>
          </dl>
          <p v-if="!status.extension" class="flex items-center gap-2 text-rose-700"><AlertCircle class="h-4 w-4" /> La extensión ldap de PHP no está instalada en este servidor.</p>

          <form class="flex flex-wrap items-end gap-2 border-t border-border pt-3" @submit.prevent="test">
            <div class="w-full max-w-xs">
              <Label class="mb-1 block text-xs">Usuario a consultar (opcional, sin contraseña)</Label>
              <Input v-model="testForm.username" placeholder="p. ej. jperez" autocomplete="off" />
            </div>
            <Button type="submit" variant="secondary" size="sm" :disabled="testForm.processing"><PlugZap class="h-4 w-4" /> Probar conexión</Button>
            <Button type="button" variant="secondary" size="sm" :disabled="!status.enabled" @click="sync"><RefreshCw class="h-4 w-4" /> Sincronizar ahora</Button>
          </form>

          <div v-if="testResult" class="rounded-md border px-3 py-2" :class="testResult.ok ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-rose-200 bg-rose-50 text-rose-800'">
            <p class="flex items-center gap-2"><component :is="testResult.ok ? CheckCircle2 : AlertCircle" class="h-4 w-4" /> {{ testResult.message }}</p>
            <div v-if="testResult.user" class="mt-2 space-y-1 text-xs text-foreground">
              <p><span class="text-muted-foreground">DN:</span> <span class="font-mono break-all">{{ testResult.user.dn }}</span></p>
              <p><span class="text-muted-foreground">Nombre:</span> {{ testResult.user.name }} <span v-if="testResult.user.email">({{ testResult.user.email }})</span></p>
              <p><span class="text-muted-foreground">Grupos:</span> <span class="font-mono break-all">{{ testResult.user.groups.length ? testResult.user.groups.join('; ') : 'Ninguno' }}</span></p>
              <p>
                <span class="text-muted-foreground">Rol que recibiría:</span>
                <Badge v-if="testResult.user.role" tone="teal">{{ testResult.user.role }}</Badge>
                <span v-else class="text-rose-700">ninguno (no entraría)</span>
                <span v-if="testResult.user.branch" class="ml-1">en {{ testResult.user.branch }}</span>
              </p>
            </div>
          </div>
        </CardContent>
      </Card>

      <!-- Mapeo de grupos a roles y unidades -->
      <Card>
        <CardHeader>
          <CardTitle class="text-base">Grupos del directorio y su rol</CardTitle>
          <p class="text-sm text-muted-foreground">
            Escribe el DN completo del grupo: un nombre solo coincidiría con grupos del mismo nombre en cualquier OU. Sin grupo mapeado no hay acceso. Si alguien está en varios, gana la prioridad más baja y, a igual prioridad, el rol con menos permisos.
          </p>
        </CardHeader>
        <CardContent class="space-y-4">
          <form class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-12" @submit.prevent="save">
            <div class="lg:col-span-5">
              <Label class="mb-1 block text-xs">Grupo</Label>
              <Input v-model="form.group" placeholder="cn=rad-tecnicos,ou=grupos,dc=hospital,dc=gob" />
              <p v-if="form.errors.group" class="mt-1 text-xs text-rose-600">{{ form.errors.group }}</p>
            </div>
            <div class="lg:col-span-3">
              <Label class="mb-1 block text-xs">Rol</Label>
              <Select v-model="form.role">
                <option value="" disabled>Elige un rol</option>
                <option v-for="r in roles" :key="r.value" :value="r.value">{{ r.label }}</option>
              </Select>
              <p v-if="form.errors.role" class="mt-1 text-xs text-rose-600">{{ form.errors.role }}</p>
            </div>
            <div class="lg:col-span-2">
              <Label class="mb-1 block text-xs">Unidad</Label>
              <Select v-model="form.branch_id">
                <option value="">Sin unidad</option>
                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </Select>
            </div>
            <div class="lg:col-span-1">
              <Label class="mb-1 block text-xs">Prioridad</Label>
              <Input v-model="form.priority" type="number" min="0" max="999" class="font-mono tabular-nums" />
            </div>
            <div class="flex items-end gap-1 lg:col-span-1">
              <Button type="submit" size="sm" :disabled="form.processing" :title="editing ? 'Guardar cambios' : 'Agregar mapeo'">
                <component :is="editing ? Pencil : Plus" class="h-4 w-4" />
              </Button>
              <Button v-if="editing" type="button" variant="ghost" size="sm" @click="reset">Cancelar</Button>
            </div>
          </form>

          <div class="overflow-x-auto rounded-md border border-border">
            <table class="w-full text-sm">
              <thead class="bg-muted/50 text-xs text-muted-foreground">
                <tr>
                  <th class="px-3 py-2 text-left font-medium">Grupo</th>
                  <th class="px-3 py-2 text-left font-medium">Rol</th>
                  <th class="px-3 py-2 text-left font-medium">Unidad</th>
                  <th class="px-3 py-2 text-right font-medium">Prioridad</th>
                  <th class="px-3 py-2"></th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="m in mappings" :key="m.id" class="border-t border-border hover:bg-muted/40">
                  <td class="px-3 py-2 font-mono text-xs break-all">
                    {{ m.group }}
                    <Badge v-if="!m.applies" tone="amber" class="ml-1 font-sans">No se aplica: falta el DN completo</Badge>
                  </td>
                  <td class="px-3 py-2"><Badge tone="teal">{{ m.role_label }}</Badge></td>
                  <td class="px-3 py-2">{{ m.branch ?? 'Sin unidad' }}</td>
                  <td class="px-3 py-2 text-right font-mono tabular-nums">{{ m.priority }}</td>
                  <td class="px-3 py-2">
                    <div class="flex items-center justify-end gap-1">
                      <Button variant="ghost" size="sm" title="Editar" @click="edit(m)"><Pencil class="h-3.5 w-3.5" /></Button>
                      <Button variant="ghost" size="sm" title="Eliminar" @click="remove(m)"><Trash2 class="h-3.5 w-3.5" /></Button>
                    </div>
                  </td>
                </tr>
                <tr v-if="!mappings.length"><td colspan="5" class="px-3 py-4 text-center text-xs text-muted-foreground">Sin mapeos: nadie del directorio puede entrar todavía.</td></tr>
              </tbody>
            </table>
          </div>
        </CardContent>
      </Card>

      <!-- Cuentas que vienen del directorio -->
      <Card>
        <CardHeader><CardTitle class="text-base">Cuentas del directorio</CardTitle></CardHeader>
        <CardContent>
          <div class="overflow-x-auto rounded-md border border-border">
            <table class="w-full text-sm">
              <thead class="bg-muted/50 text-xs text-muted-foreground">
                <tr>
                  <th class="px-3 py-2 text-left font-medium">Nombre</th>
                  <th class="px-3 py-2 text-left font-medium">Usuario</th>
                  <th class="px-3 py-2 text-left font-medium">Rol</th>
                  <th class="px-3 py-2 text-left font-medium">Estado</th>
                  <th class="px-3 py-2 text-left font-medium">Última lectura</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="u in directoryUsers" :key="u.id" class="border-t border-border">
                  <td class="px-3 py-2 font-medium">{{ u.name }}</td>
                  <td class="px-3 py-2 font-mono text-xs">{{ u.username }}</td>
                  <td class="px-3 py-2"><Badge tone="teal">{{ u.role_label }}</Badge></td>
                  <td class="px-3 py-2">
                    <Badge :tone="u.active ? 'emerald' : 'neutral'">{{ u.active ? 'Activa' : (u.disabled_by_directory ? 'Baja en el directorio' : 'Desactivada aquí') }}</Badge>
                  </td>
                  <td class="px-3 py-2 font-mono text-xs tabular-nums">{{ u.synced_at ?? 'Nunca' }}</td>
                </tr>
                <tr v-if="!directoryUsers.length"><td colspan="5" class="px-3 py-4 text-center text-xs text-muted-foreground">Nadie ha entrado todavía con su cuenta del directorio.</td></tr>
              </tbody>
            </table>
          </div>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
