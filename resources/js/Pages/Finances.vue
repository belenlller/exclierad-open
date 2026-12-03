<template>
  <AppLayout>
    <div class="space-y-6">
      <!-- Filtros -->
      <Card class="cr-rise">
        <CardContent class="p-4">
          <form @submit.prevent="applyFilters" class="grid grid-cols-1 gap-3 sm:grid-cols-12 sm:items-end">
            <div class="space-y-1.5 sm:col-span-3">
              <Label for="f-branch">Unidad</Label>
              <Select
                id="f-branch"
                v-model="filterForm.branch_id"
                :disabled="$page.props.auth?.user?.role !== 1 && !!$page.props.auth?.user?.branch_id"
              >
                <option :value="null">Todas</option>
                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </Select>
            </div>

            <div class="space-y-1.5 sm:col-span-3">
              <Label for="f-start">Desde</Label>
              <Input id="f-start" v-model="filterForm.start_date" type="date" />
            </div>

            <div class="space-y-1.5 sm:col-span-3">
              <Label for="f-end">Hasta</Label>
              <Input id="f-end" v-model="filterForm.end_date" type="date" />
            </div>

            <div class="flex gap-2 sm:col-span-3">
              <Button type="submit" variant="primary" class="flex-1">
                <Search class="h-4 w-4" />
                Filtrar
              </Button>
              <Button type="button" variant="secondary" @click="openEntryModal">
                <PlusCircle class="h-4 w-4" />
                Nuevo
              </Button>
            </div>
          </form>
        </CardContent>
      </Card>

      <!-- KPIs (sin gradiente — color sólido + jerarquía) -->
      <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <Card class="cr-stagger" :style="{ '--i': 0 }">
          <CardContent class="p-5">
            <div class="flex items-center justify-between">
              <span class="text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]">Ingresos Totales</span>
              <span class="flex h-8 w-8 items-center justify-center rounded-md bg-emerald-50 text-emerald-600">
                <CashPlus class="h-4 w-4" />
              </span>
            </div>
            <div class="mt-2 font-mono text-2xl font-semibold tabular-nums text-emerald-600">
              ${{ formatMoney(kpis.total_income) }}
            </div>
            <p class="mt-1 text-xs text-muted-foreground">Recepción + ajustes manuales</p>
          </CardContent>
        </Card>

        <Card class="cr-stagger" :style="{ '--i': 1 }">
          <CardContent class="p-5">
            <div class="flex items-center justify-between">
              <span class="text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]">Egresos Totales</span>
              <span class="flex h-8 w-8 items-center justify-center rounded-md bg-rose-50 text-rose-600">
                <CashMinus class="h-4 w-4" />
              </span>
            </div>
            <div class="mt-2 font-mono text-2xl font-semibold tabular-nums text-rose-600">
              ${{ formatMoney(kpis.total_expense) }}
            </div>
            <p class="mt-1 text-xs text-muted-foreground">Insumos, caja chica y egresos generales</p>
          </CardContent>
        </Card>

        <Card class="cr-stagger" :style="{ '--i': 2 }">
          <CardContent class="p-5">
            <div class="flex items-center justify-between">
              <span class="text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]">Utilidad Neta / Flujo</span>
              <span class="flex h-8 w-8 items-center justify-center rounded-md bg-slate-100 text-slate-600">
                <Scale class="h-4 w-4" />
              </span>
            </div>
            <div
              class="mt-2 font-mono text-2xl font-semibold tabular-nums"
              :class="parseFloat(kpis.net_balance) < 0 ? 'text-rose-600' : 'text-foreground'"
            >
              ${{ formatMoney(kpis.net_balance) }}
            </div>
            <p class="mt-1 text-xs text-muted-foreground">Ingresos vs egresos del periodo</p>
          </CardContent>
        </Card>
      </div>

      <!-- Espacio de trabajo -->
      <div class="grid grid-cols-1 gap-6 lg:grid-cols-12">
        <!-- Cuentas bancarias -->
        <Card class="cr-rise lg:col-span-4">
          <CardHeader>
            <CardTitle class="flex items-center gap-2">
              <Landmark class="h-4 w-4 text-primary" />
              Cuentas Bancarias
            </CardTitle>
            <Button
              v-if="$page.props.auth?.user?.role === 1"
              variant="secondary"
              size="icon"
              title="Nueva Cuenta"
              @click="openAccountModal()"
            >
              <Plus class="h-4 w-4" />
            </Button>
          </CardHeader>
          <CardContent class="space-y-3 pt-4">
            <div
              v-for="account in bankAccounts"
              :key="account.id"
              class="group relative rounded-lg border border-border bg-muted/40 p-4 transition-colors duration-150 ease-out hover:bg-muted/70"
            >
              <div class="flex items-center justify-between gap-2">
                <span class="text-sm font-semibold text-foreground">{{ account.alias }}</span>
                <Badge :tone="account.active ? 'emerald' : 'rose'">
                  {{ account.active ? 'Activa' : 'Inactiva' }}
                </Badge>
              </div>
              <div class="mt-1 text-xs text-muted-foreground">
                {{ account.bank_name }} · {{ account.account_number }}
              </div>
              <div v-if="account.clabe" class="text-xs text-muted-foreground">
                CLABE: {{ account.clabe }}
              </div>
              <div class="mt-3 text-right font-mono text-lg font-semibold tabular-nums text-foreground">
                ${{ formatMoney(account.estimated_balance) }}
              </div>
              <button
                v-if="$page.props.auth?.user?.role === 1"
                type="button"
                class="absolute right-2 top-2 flex h-7 w-7 items-center justify-center rounded-md text-muted-foreground transition-colors duration-150 ease-out hover:bg-card hover:text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                title="Editar cuenta"
                @click="openAccountModal(account)"
              >
                <Pencil class="h-3.5 w-3.5" />
              </button>
            </div>
            <p v-if="bankAccounts.length === 0" class="py-6 text-center text-sm text-muted-foreground">
              No hay cuentas registradas.
            </p>
          </CardContent>
        </Card>

        <!-- Libro de movimientos -->
        <Card class="cr-rise lg:col-span-8">
          <CardContent class="p-0">
            <Tabs v-model="activeLedgerTab" class="gap-0">
              <TabsList class="px-4 pt-2">
                <TabsTrigger value="income">
                  <CashPlus class="h-4 w-4 text-emerald-600" />
                  Entradas de Ingresos
                </TabsTrigger>
                <TabsTrigger value="expense">
                  <CashMinus class="h-4 w-4 text-rose-600" />
                  Salidas de Egresos
                </TabsTrigger>
              </TabsList>

              <!-- Ingresos -->
              <TabsContent value="income" class="p-4">
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Fecha</TableHead>
                      <TableHead>Concepto</TableHead>
                      <TableHead class="text-center">Unidad</TableHead>
                      <TableHead class="text-center">Categoría</TableHead>
                      <TableHead class="text-right">Monto</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    <TableRow v-for="entry in incomeEntries" :key="entry.id">
                      <TableCell class="whitespace-nowrap font-mono text-xs tabular-nums text-muted-foreground">
                        {{ formatDate(entry.entry_date) }}
                      </TableCell>
                      <TableCell>
                        <div class="text-sm font-medium text-foreground">{{ entry.concept }}</div>
                        <div class="text-xs text-muted-foreground">
                          Registrado por: {{ entry.user?.name }}
                          <span v-if="entry.payment?.studies?.[0]?.patient">
                            · Paciente: {{ entry.payment.studies[0].patient.first_name }} {{ entry.payment.studies[0].patient.paternal_last_name }}
                          </span>
                        </div>
                      </TableCell>
                      <TableCell class="text-center">
                        <Badge tone="sky">{{ entry.branch?.name }}</Badge>
                      </TableCell>
                      <TableCell class="text-center">
                        <Badge tone="neutral">{{ entry.type_label ?? entry.type }}</Badge>
                      </TableCell>
                      <TableCell class="text-right font-mono text-sm font-medium tabular-nums text-emerald-600">
                        +${{ formatMoney(entry.amount) }}
                      </TableCell>
                    </TableRow>
                    <TableRow v-if="incomeEntries.length === 0">
                      <TableCell colspan="5" class="py-8 text-center text-sm text-muted-foreground">
                        Sin entradas de ingresos en el periodo.
                      </TableCell>
                    </TableRow>
                  </TableBody>
                </Table>
              </TabsContent>

              <!-- Egresos -->
              <TabsContent value="expense" class="p-4">
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Fecha</TableHead>
                      <TableHead>Concepto</TableHead>
                      <TableHead class="text-center">Unidad</TableHead>
                      <TableHead class="text-center">Categoría</TableHead>
                      <TableHead class="text-right">Monto</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    <TableRow v-for="entry in expenseEntries" :key="entry.id">
                      <TableCell class="whitespace-nowrap font-mono text-xs tabular-nums text-muted-foreground">
                        {{ formatDate(entry.entry_date) }}
                      </TableCell>
                      <TableCell>
                        <div class="text-sm font-medium text-foreground">{{ entry.concept }}</div>
                        <div class="text-xs text-muted-foreground">
                          Registrado por: {{ entry.user?.name }}
                        </div>
                      </TableCell>
                      <TableCell class="text-center">
                        <Badge tone="sky">{{ entry.branch?.name }}</Badge>
                      </TableCell>
                      <TableCell class="text-center">
                        <Badge tone="rose">{{ entry.type_label ?? entry.type }}</Badge>
                      </TableCell>
                      <TableCell class="text-right font-mono text-sm font-medium tabular-nums text-rose-600">
                        -${{ formatMoney(entry.amount) }}
                      </TableCell>
                    </TableRow>
                    <TableRow v-if="expenseEntries.length === 0">
                      <TableCell colspan="5" class="py-8 text-center text-sm text-muted-foreground">
                        Sin salidas de egresos en el periodo.
                      </TableCell>
                    </TableRow>
                  </TableBody>
                </Table>
              </TabsContent>
            </Tabs>
          </CardContent>
        </Card>
      </div>
    </div>

    <!-- DIÁLOGO: CUENTA BANCARIA -->
    <Dialog v-model:open="accountModal" variant="modal" :title="accountForm.id ? 'Editar Cuenta' : 'Nueva Cuenta Bancaria'">
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">
              {{ accountForm.id ? 'Editar Cuenta' : 'Nueva Cuenta Bancaria' }}
            </h2>
          </div>

          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <div class="space-y-1.5">
              <Label>Nombre / Alias de la Cuenta</Label>
              <Input v-model="accountForm.alias" />
            </div>
            <div class="space-y-1.5">
              <Label>Banco</Label>
              <Input v-model="accountForm.bank_name" />
            </div>
            <div class="space-y-1.5">
              <Label>Número de Cuenta</Label>
              <Input v-model="accountForm.account_number" />
            </div>
            <div class="space-y-1.5">
              <Label>CLABE Interbancaria</Label>
              <Input v-model="accountForm.clabe" />
            </div>
            <div class="space-y-1.5">
              <Label>Saldo Estimado</Label>
              <Input v-model="accountForm.estimated_balance" type="number" step="0.01" />
            </div>
            <label class="flex items-center gap-2.5 text-sm text-foreground">
              <input v-model="accountForm.active" type="checkbox" class="cr-check" />
              Cuenta Activa
            </label>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveAccount">Guardar</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO: MOVIMIENTO DE CAJA -->
    <Dialog v-model:open="entryModal" variant="modal" title="Registrar Movimiento de Caja">
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Registrar Movimiento de Caja</h2>
          </div>

          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <div class="flex gap-2">
              <button
                type="button"
                class="flex-1 rounded-md border px-3 py-2 text-sm font-medium transition-colors duration-150 ease-out"
                :class="entryForm.mode === 'income'
                  ? 'border-emerald-600 bg-emerald-50 text-emerald-700'
                  : 'border-border text-muted-foreground hover:bg-muted'"
                @click="entryForm.mode = 'income'"
              >Ingreso</button>
              <button
                type="button"
                class="flex-1 rounded-md border px-3 py-2 text-sm font-medium transition-colors duration-150 ease-out"
                :class="entryForm.mode === 'expense'
                  ? 'border-rose-600 bg-rose-50 text-rose-700'
                  : 'border-border text-muted-foreground hover:bg-muted'"
                @click="entryForm.mode = 'expense'"
              >Egreso</button>
            </div>

            <div class="space-y-1.5">
              <Label>Monto</Label>
              <Input v-model="entryForm.amount" type="number" step="0.01" />
            </div>
            <div class="space-y-1.5">
              <Label>Concepto / Descripción</Label>
              <Input v-model="entryForm.concept" />
            </div>
            <div class="space-y-1.5">
              <Label>Categoría</Label>
              <Select v-model="entryForm.type">
                <option
                  v-for="opt in (entryForm.mode === 'income' ? incomeTypes : expenseTypes)"
                  :key="opt.value"
                  :value="opt.value"
                >{{ opt.title }}</option>
              </Select>
            </div>
            <div class="space-y-1.5">
              <Label>Unidad de Destino</Label>
              <Select v-model="entryForm.branch_id">
                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </Select>
            </div>
            <div class="space-y-1.5">
              <Label>Fecha del Movimiento</Label>
              <Input v-model="entryForm.entry_date" type="date" />
            </div>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveEntry">Registrar Movimiento</Button>
          </div>
        </div>
      </template>
    </Dialog>
  </AppLayout>
</template>

<script>
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Dialog } from '@/Components/ui/dialog';
import { Tabs, TabsList, TabsTrigger, TabsContent } from '@/Components/ui/tabs';
import { Table, TableHeader, TableBody, TableRow, TableHead, TableCell } from '@/Components/ui/table';
import {
  Search, PlusCircle, Plus, Pencil, Landmark, Scale,
  ArrowUpCircle as CashPlus,
  ArrowDownCircle as CashMinus,
} from 'lucide-vue-next';

export default {
  components: {
    AppLayout,
    Card, CardHeader, CardTitle, CardContent,
    Button, Badge, Input, Label, Select, Dialog,
    Tabs, TabsList, TabsTrigger, TabsContent,
    Table, TableHeader, TableBody, TableRow, TableHead, TableCell,
    Search, PlusCircle, Plus, Pencil, Landmark, Scale, CashPlus, CashMinus,
  },
  props: {
    bankAccounts: Array,
    incomeEntries: Array,
    expenseEntries: Array,
    branches: Array,
    kpis: Object,
    filters: Object,
  },
  data() {
    return {
      activeLedgerTab: 'income',
      accountModal: false,
      entryModal: false,

      filterForm: {
        branch_id: this.filters.branch_id,
        start_date: this.filters.start_date,
        end_date: this.filters.end_date,
      },

      accountForm: {
        id: null,
        alias: '',
        bank_name: '',
        account_number: '',
        clabe: '',
        estimated_balance: 0,
        active: true
      },

      entryForm: {
        mode: 'income',
        amount: '',
        concept: '',
        type: 'manual_adjustment',
        branch_id: null,
        entry_date: new Date().toISOString().substring(0, 10),
      },

      incomeTypes: [
        { title: 'Ajuste Manual / Caja', value: 'manual_adjustment' },
        { title: 'Inyección de Capital', value: 'capital' },
        { title: 'Reembolso', value: 'reimbursement' },
      ],
      expenseTypes: [
        { title: 'Compra de Insumos', value: 'materials' },
        { title: 'Caja Chica', value: 'petty_cash' },
        { title: 'Servicios (Luz, Agua, Internet)', value: 'services' },
        { title: 'Renta', value: 'rent' },
        { title: 'Mantenimiento de Equipos', value: 'maintenance' },
        { title: 'Honorarios Médicos', value: 'fees' },
      ],
    };
  },
  mounted() {
    if (this.branches.length > 0 && !this.entryForm.branch_id) {
      this.entryForm.branch_id = this.branches[0].id;
    }
  },
  methods: {
    formatMoney(val) {
      return parseFloat(val || 0).toLocaleString('es-MX', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
      });
    },
    formatDate(dateStr) {
      if (!dateStr) return '';
      const d = new Date(dateStr);
      return d.toLocaleDateString('es-MX', {
        year: 'numeric',
        month: 'short',
        day: 'numeric'
      });
    },
    logout() {
      router.post('/logout');
    },
    applyFilters() {
      router.get('/finances', this.filterForm, { preserveState: true });
    },

    // Bank account actions
    openAccountModal(account = null) {
      if (account) {
        this.accountForm.id = account.id;
        this.accountForm.alias = account.alias;
        this.accountForm.bank_name = account.bank_name;
        this.accountForm.account_number = account.account_number;
        this.accountForm.clabe = account.clabe || '';
        this.accountForm.estimated_balance = account.estimated_balance;
        this.accountForm.active = !!account.active;
      } else {
        this.accountForm.id = null;
        this.accountForm.alias = '';
        this.accountForm.bank_name = '';
        this.accountForm.account_number = '';
        this.accountForm.clabe = '';
        this.accountForm.estimated_balance = 0;
        this.accountForm.active = true;
      }
      this.accountModal = true;
    },
    saveAccount() {
      router.post('/finances/accounts', this.accountForm, {
        onSuccess: () => {
          this.accountModal = false;
        }
      });
    },

    // Ledger actions
    openEntryModal() {
      this.entryForm.amount = '';
      this.entryForm.concept = '';
      this.entryForm.type = this.entryForm.mode === 'income' ? 'manual_adjustment' : 'petty_cash';
      this.entryForm.entry_date = new Date().toISOString().substring(0, 10);
      if (this.$page.props.auth?.user?.branch_id) {
        this.entryForm.branch_id = this.$page.props.auth?.user?.branch_id;
      }
      this.entryModal = true;
    },
    saveEntry() {
      router.post('/finances/entries', this.entryForm, {
        onSuccess: () => {
          this.entryModal = false;
        }
      });
    }
  }
};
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
</style>
