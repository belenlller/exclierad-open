<script setup>
// Seguridad de acceso (matriz 2, renglones 5 y 8): sesión única por cuenta y vencimiento de la contraseña.
// Solo el Administrador la cambia; el servidor (AccessPolicyController) valida y deja bitácora.
import { useForm } from '@inertiajs/vue3';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { ShieldCheck } from 'lucide-vue-next';

const props = defineProps({
  policy: { type: Object, required: true },
  isAdmin: { type: Boolean, default: false },
});

const form = useForm({
  single_session: !!props.policy.single_session,
  password_max_age_days: props.policy.password_max_age_days ?? 0,
});
const save = () => form.put('/configuracion/seguridad-acceso', { preserveScroll: true });
</script>

<template>
  <Card class="cr-rise lg:col-span-2">
    <CardHeader>
      <CardTitle class="flex items-center gap-2"><ShieldCheck class="h-[18px] w-[18px] text-primary" /> Seguridad de acceso</CardTitle>
    </CardHeader>
    <CardContent>
      <form class="space-y-4" @submit.prevent="save">
        <label class="flex items-start gap-3 rounded-lg border border-border bg-muted/30 px-4 py-3">
          <input v-model="form.single_session" type="checkbox" class="mt-1 h-4 w-4 accent-teal-600" :disabled="!isAdmin" />
          <span>
            <span class="block text-sm font-medium text-foreground">Una sola sesión por usuario</span>
            <span class="block text-xs text-muted-foreground">Si la persona entra en otro equipo, o de nuevo en el mismo, la sesión anterior se cierra y la nueva sigue. Las cuentas de demostración no la llevan.</span>
          </span>
        </label>
        <div class="rounded-lg border border-border bg-muted/30 px-4 py-3">
          <Label for="pwd-max-age" class="text-sm font-medium text-foreground">Pedir cambio de contraseña cada (días)</Label>
          <p class="text-xs text-muted-foreground">0 = la contraseña no vence. Vencida, la persona solo puede cambiarla en Mi cuenta. No aplica a cuentas del directorio de la institución.</p>
          <Input id="pwd-max-age" v-model.number="form.password_max_age_days" type="number" min="0" max="730" class="mt-2 w-32" :disabled="!isAdmin" />
          <p v-if="form.errors.password_max_age_days" class="mt-1 text-xs text-rose-600">{{ form.errors.password_max_age_days }}</p>
        </div>
        <p class="text-xs text-muted-foreground">Usuario y contraseña solo admiten caracteres ASCII: letras sin acento, números y signos del teclado.</p>
        <div v-if="isAdmin" class="flex justify-end">
          <Button type="submit" size="sm" :disabled="form.processing">Guardar</Button>
        </div>
      </form>
    </CardContent>
  </Card>
</template>
