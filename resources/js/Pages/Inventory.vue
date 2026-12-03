<template>
  <AppLayout>
    <div class="space-y-6">
      <!-- Mensajes -->
      <div
        v-if="successMessage"
        class="flex items-center gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-700"
      >
        <CheckCircle2 class="h-4 w-4 shrink-0" />
        {{ successMessage }}
      </div>
      <div
        v-if="errors && Object.keys(errors).length > 0"
        class="rounded-md border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm text-rose-700"
      >
        <div v-for="(err, key) in errors" :key="key" class="flex items-center gap-2">
          <AlertCircle class="h-4 w-4 shrink-0" />
          {{ err }}
        </div>
      </div>

      <!-- KPIs (sin gradiente — color sólido + jerarquía) -->
      <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <Card class="cr-stagger" :style="{ '--i': 0 }">
          <CardContent class="flex items-center gap-4 p-5">
            <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-md bg-slate-100 text-slate-600">
              <Package class="h-5 w-5" />
            </span>
            <div>
              <span class="block text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]">Catálogo de Materiales</span>
              <span class="font-mono text-2xl font-semibold tabular-nums text-foreground">{{ materials.length }}</span>
              <span class="mt-0.5 block text-xs text-muted-foreground">Materiales registrados</span>
            </div>
          </CardContent>
        </Card>

        <Card class="cr-stagger" :style="{ '--i': 1 }">
          <CardContent class="flex items-center gap-4 p-5">
            <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-md bg-amber-50 text-amber-600">
              <AlertTriangle class="h-5 w-5" />
            </span>
            <div>
              <span class="block text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]">Stock Crítico (Bajo Mínimo)</span>
              <span class="font-mono text-2xl font-semibold tabular-nums" :class="criticalStockCount > 0 ? 'text-amber-600' : 'text-foreground'">{{ criticalStockCount }}</span>
              <span class="mt-0.5 block text-xs text-muted-foreground">Requieren reabastecimiento</span>
            </div>
          </CardContent>
        </Card>

        <Card class="cr-stagger" :style="{ '--i': 2 }">
          <CardContent class="flex items-center gap-4 p-5">
            <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-md bg-teal-50 text-teal-600">
              <Truck class="h-5 w-5" />
            </span>
            <div>
              <span class="block text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]">Últimos Movimientos</span>
              <span class="font-mono text-2xl font-semibold tabular-nums text-foreground">{{ recentEntries.length }}</span>
              <span class="mt-0.5 block text-xs text-muted-foreground">Registros en bitácora reciente</span>
            </div>
          </CardContent>
        </Card>
      </div>

      <!-- Espacio de trabajo -->
      <Card class="cr-rise">
        <CardContent class="p-0">
          <Tabs v-model="tab" class="gap-0">
            <div class="flex flex-col gap-3 border-b border-border px-4 py-2 sm:flex-row sm:items-center sm:justify-between">
              <TabsList class="border-b-0">
                <TabsTrigger value="stock">
                  <ListChecks class="h-4 w-4" />
                  Stock por Unidad
                </TabsTrigger>
                <TabsTrigger value="catalog">
                  <Database class="h-4 w-4" />
                  Catálogo de Materiales
                </TabsTrigger>
                <TabsTrigger value="entries">
                  <History class="h-4 w-4" />
                  Bitácora de Movimientos
                </TabsTrigger>
                <TabsTrigger v-if="hospitalModules" value="ceye">
                  <ShieldCheck class="h-4 w-4" />
                  CEYE
                </TabsTrigger>
                <TabsTrigger v-if="hospitalModules" value="ward">
                  <BedDouble class="h-4 w-4" />
                  Camas / Carro rojo
                </TabsTrigger>
                <TabsTrigger v-if="inventarioAvanzado" value="suppliers">
                  <Truck class="h-4 w-4" />
                  Proveedores
                </TabsTrigger>
                <TabsTrigger v-if="inventarioAvanzado" value="lots">
                  <CalendarClock class="h-4 w-4" />
                  Almacenes / Lotes
                </TabsTrigger>
                <TabsTrigger v-if="inventarioAvanzado" value="po">
                  <ClipboardList class="h-4 w-4" />
                  Órdenes de compra
                </TabsTrigger>
                <TabsTrigger v-if="inventarioAvanzado" value="costing">
                  <DollarSign class="h-4 w-4" />
                  Costeo
                </TabsTrigger>
              </TabsList>

              <div class="flex flex-wrap items-center gap-2">
                <Button v-if="canCreate" variant="secondary" size="sm" @click="openEntryModal">
                  <Plus class="h-4 w-4" />
                  Entrada Stock
                </Button>
                <Button v-if="canEdit" variant="secondary" size="sm" @click="openTransferModal">
                  <ArrowLeftRight class="h-4 w-4" />
                  Traspaso
                </Button>
                <Button v-if="canCreate" variant="primary" size="sm" @click="openMaterialModal">
                  <FlaskConical class="h-4 w-4" />
                  Nuevo Material
                </Button>
              </div>
            </div>

            <div class="p-4">
              <!-- TAB 1: STOCK POR SUCURSAL -->
              <TabsContent value="stock" class="space-y-4">
                <div class="relative max-w-md">
                  <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                  <Input v-model="stockSearch" placeholder="Buscar material en unidades..." class="pl-9" />
                </div>

                <div class="overflow-hidden rounded-lg border border-border">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>Material</TableHead>
                        <TableHead>Medida / Pres.</TableHead>
                        <TableHead v-for="branch in branches" :key="branch.id" class="text-center">
                          {{ branch.name }}
                        </TableHead>
                        <TableHead class="text-center">Estado General</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      <TableRow v-for="material in filteredStockMaterials" :key="material.id">
                        <TableCell>
                          <div class="text-sm font-medium text-foreground">{{ material.name }}</div>
                          <div v-if="material.provider" class="text-xs text-muted-foreground">Prov: {{ material.provider }}</div>
                        </TableCell>
                        <TableCell>
                          <Badge tone="neutral" class="mr-1">{{ material.measure_unit }}</Badge>
                          <!-- Sin repetir la unidad cuando la presentación es la misma («pzapza»). -->
                          <span v-if="hasOwnPresentation(material)" class="text-xs text-muted-foreground">{{ material.presentation }}</span>
                        </TableCell>
                        <TableCell
                          v-for="branch in branches"
                          :key="branch.id"
                          class="text-center font-mono text-sm tabular-nums"
                        >
                          <span :class="getStockClass(getBranchQuantity(material, branch.id), material.min_quantity)">
                            {{ getBranchQuantity(material, branch.id) }}
                          </span>
                        </TableCell>
                        <TableCell class="text-center">
                          <Badge :tone="isStockCritical(material) ? 'rose' : 'emerald'">
                            <component :is="isStockCritical(material) ? AlertCircle : CheckCircle2" class="mr-1 h-3 w-3" />
                            {{ isStockCritical(material) ? 'Crítico' : 'Estable' }}
                          </Badge>
                        </TableCell>
                      </TableRow>
                      <TableRow v-if="filteredStockMaterials.length === 0">
                        <TableCell :colspan="3 + branches.length" class="py-10 text-center">
                          <PackageX class="mx-auto mb-2 h-10 w-10 text-muted-foreground" />
                          <div class="text-sm font-medium text-muted-foreground">No se encontraron materiales.</div>
                        </TableCell>
                      </TableRow>
                    </TableBody>
                  </Table>
                </div>
              </TabsContent>

              <!-- TAB 2: CATALOGO DE MATERIALES -->
              <TabsContent value="catalog" class="space-y-4">
                <div class="relative max-w-md">
                  <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                  <Input v-model="catalogSearch" placeholder="Buscar en catálogo..." class="pl-9" />
                </div>

                <div class="overflow-hidden rounded-lg border border-border">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>Nombre</TableHead>
                        <TableHead>Proveedor</TableHead>
                        <TableHead>Unidad de Medida</TableHead>
                        <TableHead>Presentación</TableHead>
                        <TableHead class="text-right">Costo Unit.</TableHead>
                        <TableHead class="text-center">Cant. Mínima</TableHead>
                        <TableHead class="text-center">Estatus</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      <TableRow v-for="material in filteredCatalogMaterials" :key="material.id">
                        <TableCell class="text-sm font-medium text-foreground">{{ material.name }}</TableCell>
                        <TableCell class="text-sm text-muted-foreground">{{ material.provider || '—' }}</TableCell>
                        <TableCell class="text-sm">{{ material.measure_unit }}</TableCell>
                        <TableCell class="text-sm">{{ material.presentation }}</TableCell>
                        <TableCell class="text-right font-mono text-sm font-medium tabular-nums text-foreground">
                          ${{ parseFloat(material.cost).toFixed(2) }}
                        </TableCell>
                        <TableCell class="text-center font-mono text-sm tabular-nums text-foreground">{{ material.min_quantity }}</TableCell>
                        <TableCell class="text-center">
                          <Badge :tone="material.active ? 'emerald' : 'rose'">
                            {{ material.active ? 'Activo' : 'Inactivo' }}
                          </Badge>
                        </TableCell>
                      </TableRow>
                      <TableRow v-if="filteredCatalogMaterials.length === 0">
                        <TableCell colspan="7" class="py-10 text-center">
                          <PackageX class="mx-auto mb-2 h-10 w-10 text-muted-foreground" />
                          <div class="text-sm font-medium text-muted-foreground">No se encontraron materiales registrados.</div>
                        </TableCell>
                      </TableRow>
                    </TableBody>
                  </Table>
                </div>
              </TabsContent>

              <!-- TAB 3: BITACORA DE MOVIMIENTOS -->
              <TabsContent value="entries" class="space-y-4">
                <div class="relative max-w-md">
                  <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                  <Input v-model="entriesSearch" placeholder="Filtrar movimientos (Material, Factura, Nota)..." class="pl-9" />
                </div>

                <div class="overflow-hidden rounded-lg border border-border">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>Fecha</TableHead>
                        <TableHead>Material</TableHead>
                        <TableHead>Unidad</TableHead>
                        <TableHead class="text-center">Cantidad</TableHead>
                        <TableHead>Factura</TableHead>
                        <TableHead>Notas</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      <TableRow v-for="entry in filteredEntries" :key="entry.id">
                        <TableCell class="whitespace-nowrap font-mono text-xs tabular-nums text-muted-foreground">
                          {{ formatDateTime(entry.entry_date || entry.created_at) }}
                        </TableCell>
                        <TableCell class="text-sm font-medium text-foreground">
                          {{ entry.material ? entry.material.name : 'Material Eliminado' }}
                        </TableCell>
                        <TableCell>
                          <Badge tone="sky">{{ entry.branch ? entry.branch.name : 'N/A' }}</Badge>
                        </TableCell>
                        <TableCell class="text-center font-mono text-sm tabular-nums">
                          <span :class="parseFloat(entry.quantity) >= 0 ? 'text-teal' : 'text-error'">
                            {{ parseFloat(entry.quantity) >= 0 ? '+' : '' }}{{ entry.quantity }}
                          </span>
                        </TableCell>
                        <TableCell class="font-mono text-xs tabular-nums text-foreground">
                          {{ entry.invoice_number || 'N/A' }}
                        </TableCell>
                        <TableCell class="max-w-[250px] truncate text-xs text-muted-foreground">
                          {{ entry.notes || 'Sin anotaciones' }}
                        </TableCell>
                      </TableRow>
                      <TableRow v-if="filteredEntries.length === 0">
                        <TableCell colspan="6" class="py-10 text-center">
                          <History class="mx-auto mb-2 h-10 w-10 text-muted-foreground" />
                          <div class="text-sm font-medium text-muted-foreground">No hay movimientos recientes registrados.</div>
                        </TableCell>
                      </TableRow>
                    </TableBody>
                  </Table>
                </div>
              </TabsContent>

              <!-- CEYE: cargas de esterilización + trazabilidad carga→procedimiento -->
              <TabsContent v-if="hospitalModules" value="ceye" class="space-y-4">
                <div class="rounded-md border border-border bg-muted/40 p-4">
                  <h3 class="mb-3 text-sm font-semibold text-foreground">Registrar carga de esterilización</h3>
                  <div class="grid grid-cols-2 gap-3 sm:grid-cols-10">
                    <div class="sm:col-span-3">
                      <Label class="mb-1 block text-xs">Almacén CEYE *</Label>
                      <select v-model="ceyeForm.warehouse_id" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm">
                        <option :value="null">Seleccione…</option>
                        <option v-for="w in ceyeWarehouses" :key="w.id" :value="w.id">{{ w.branch?.name }} · {{ w.name }}</option>
                      </select>
                    </div>
                    <div class="sm:col-span-2">
                      <Label class="mb-1 block text-xs">Autoclave</Label>
                      <Input v-model="ceyeForm.autoclave" placeholder="ej. AC-1" />
                    </div>
                    <div class="sm:col-span-2">
                      <Label class="mb-1 block text-xs">Ciclo</Label>
                      <Input v-model="ceyeForm.cycle_number" placeholder="ej. 2026-118" class="font-mono tabular-nums" />
                    </div>
                    <div class="sm:col-span-2">
                      <Label class="mb-1 block text-xs">Fecha/hora *</Label>
                      <Input v-model="ceyeForm.load_date" type="datetime-local" />
                    </div>
                    <div class="flex items-end sm:col-span-1">
                      <Button variant="primary" class="w-full" :disabled="!ceyeForm.warehouse_id || !ceyeForm.load_date" @click="saveCeyeLoad">+</Button>
                    </div>
                  </div>
                </div>

                <div class="overflow-hidden rounded-md border border-border">
                  <Table>
                    <TableHeader>
                      <TableRow class="hover:bg-transparent">
                        <TableHead>Carga</TableHead>
                        <TableHead>Autoclave / Ciclo</TableHead>
                        <TableHead>Fecha</TableHead>
                        <TableHead class="text-center">Indicadores</TableHead>
                        <TableHead class="text-center">Estado</TableHead>
                        <TableHead>Procedimientos ligados</TableHead>
                        <TableHead class="text-right">Trazabilidad</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      <TableRow v-for="load in ceyeLoads" :key="load.id">
                        <TableCell class="font-mono text-xs tabular-nums">#{{ load.id }} · {{ load.warehouse?.branch?.name }}</TableCell>
                        <TableCell class="text-sm">{{ load.autoclave || '—' }} <span class="font-mono text-xs tabular-nums text-muted-foreground">{{ load.cycle_number }}</span></TableCell>
                        <TableCell class="font-mono text-xs tabular-nums">{{ formatDate(load.load_date) }}</TableCell>
                        <TableCell class="text-center">
                          <template v-if="canEdit && load.status === 'pendiente'">
                            <Button variant="secondary" size="sm" @click="markIndicators(load, true)">✓ Pasó</Button>
                            <Button variant="secondary" size="sm" class="ml-1" @click="markIndicators(load, false)">✗ Falló</Button>
                          </template>
                          <span v-else class="text-xs text-muted-foreground">
                            Quím {{ load.chemical_indicator ? '✓' : '✗' }} · Bio {{ load.biological_indicator ? '✓' : '✗' }}
                          </span>
                        </TableCell>
                        <TableCell class="text-center">
                          <Badge :tone="load.status === 'conforme' ? 'emerald' : load.status === 'no_conforme' ? 'rose' : 'amber'">
                            {{ load.status === 'conforme' ? 'Conforme' : load.status === 'no_conforme' ? 'NO conforme' : 'Pendiente' }}
                          </Badge>
                        </TableCell>
                        <TableCell class="text-xs">
                          <span v-if="load.studies?.length" class="font-mono tabular-nums">
                            {{ load.studies.map(st => '#' + st.id).join(', ') }}
                          </span>
                          <span v-else class="text-muted-foreground">—</span>
                        </TableCell>
                        <TableCell class="text-right">
                          <div v-if="canEdit" class="flex items-center justify-end gap-1">
                            <Input v-model.number="linkDrafts[load.id]" type="number" placeholder="Folio" class="h-8 w-24 font-mono tabular-nums" />
                            <Button variant="secondary" size="sm" :disabled="!linkDrafts[load.id]" @click="linkLoadStudy(load)">Ligar</Button>
                          </div>
                        </TableCell>
                      </TableRow>
                      <TableRow v-if="!ceyeLoads || ceyeLoads.length === 0">
                        <TableCell colspan="7" class="py-10 text-center">
                          <ShieldCheck class="mx-auto mb-2 h-10 w-10 text-muted-foreground" />
                          <div class="text-sm font-medium text-muted-foreground">Sin cargas de esterilización registradas.</div>
                        </TableCell>
                      </TableRow>
                    </TableBody>
                  </Table>
                </div>
                <p class="text-xs text-muted-foreground">
                  Si el indicador biológico falla, la columna "Procedimientos ligados" identifica de inmediato a qué pacientes contactar.
                </p>
              </TabsContent>

              <!-- Camas y Carro rojo -->
              <TabsContent v-if="hospitalModules" value="ward" class="space-y-6">
                <!-- CAMAS -->
                <div>
                  <div class="mb-2 flex flex-wrap items-end justify-between gap-3">
                    <h3 class="text-sm font-semibold text-foreground">Camas</h3>
                    <div class="flex flex-wrap items-end gap-2">
                      <select v-model="bedForm.branch_id" class="h-9 rounded-md border border-input bg-card px-3 text-sm">
                        <option :value="null">Unidad…</option>
                        <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                      </select>
                      <Input v-model="bedForm.name" placeholder="ej. REC-3" class="w-28" />
                      <select v-model="bedForm.area" class="h-9 rounded-md border border-input bg-card px-3 text-sm">
                        <option v-for="(label, a) in bedAreas" :key="a" :value="a">{{ label }}</option>
                      </select>
                      <Button variant="primary" size="sm" :disabled="!bedForm.branch_id || !bedForm.name" @click="saveBed">+ Cama</Button>
                    </div>
                  </div>
                  <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                    <div
                      v-for="bed in beds" :key="bed.id"
                      class="rounded-md border p-3"
                      :class="bed.status === 'ocupada' ? 'border-amber-200 bg-amber-50' : bed.status === 'disponible' ? 'border-emerald-200 bg-emerald-50/50' : 'border-border bg-muted/40'"
                    >
                      <div class="flex items-center justify-between">
                        <span class="font-mono text-sm font-semibold tabular-nums text-foreground">{{ bed.name }}</span>
                        <Badge :tone="bed.status === 'disponible' ? 'emerald' : bed.status === 'ocupada' ? 'amber' : 'neutral'">{{ bedStatuses[bed.status] ?? bed.status }}</Badge>
                      </div>
                      <p class="mt-0.5 text-xs text-muted-foreground">{{ bed.branch?.name }} · {{ bedAreas[bed.area] ?? bed.area }}</p>
                      <p v-if="bed.current_assignment?.patient" class="mt-1 truncate text-xs font-medium text-foreground">
                        {{ bed.current_assignment.patient.first_name }} {{ bed.current_assignment.patient.paternal_last_name }}
                      </p>
                      <div v-if="canEdit && bed.status !== 'ocupada'" class="mt-2 flex gap-1">
                        <button
                          v-for="(label, st) in bedStatuses" :key="st"
                          v-show="st !== bed.status && st !== 'ocupada'"
                          type="button"
                          class="rounded border border-border bg-card px-1.5 py-0.5 text-[10px] text-muted-foreground hover:text-foreground"
                          @click="setBedStatus(bed, st)"
                        >{{ label }}</button>
                      </div>
                    </div>
                  </div>
                  <p v-if="!beds?.length" class="py-4 text-center text-xs text-muted-foreground">Sin camas registradas.</p>
                </div>

                <!-- CARRO ROJO -->
                <div>
                  <div class="mb-2 flex flex-wrap items-end justify-between gap-3">
                    <h3 class="text-sm font-semibold text-foreground">Carro rojo (revisión diaria)</h3>
                    <div class="flex flex-wrap items-end gap-2">
                      <select v-model="cartForm.branch_id" class="h-9 rounded-md border border-input bg-card px-3 text-sm">
                        <option :value="null">Unidad…</option>
                        <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                      </select>
                      <Input v-model="cartForm.location" placeholder="Ubicación (ej. Quirófano 1)" class="w-44" />
                      <Button variant="primary" size="sm" :disabled="!cartForm.branch_id || !cartForm.location" @click="saveCart">+ Carro</Button>
                    </div>
                  </div>

                  <div v-for="cart in crashCarts" :key="cart.id" class="mb-3 rounded-md border border-border">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-border bg-muted/40 px-4 py-2">
                      <span class="text-sm font-medium text-foreground">
                        🚨 {{ cart.location }} <span class="text-xs text-muted-foreground">· {{ cart.branch?.name }}</span>
                      </span>
                      <span class="flex items-center gap-2 text-xs">
                        <Badge :tone="cart.status === 'sellado' ? 'emerald' : 'rose'">{{ cart.status === 'sellado' ? 'Sellado' : 'Abierto' }}</Badge>
                        <span v-if="cart.seal_number" class="font-mono tabular-nums text-muted-foreground">sello {{ cart.seal_number }}</span>
                        <span class="text-muted-foreground">
                          Última revisión: <span class="font-mono tabular-nums">{{ cart.last_check_at ? formatDate(cart.last_check_at) : 'NUNCA' }}</span>
                        </span>
                        <Button variant="secondary" size="sm" @click="toggleCheck(cart.id)">
                          {{ checkOpen === cart.id ? 'Cerrar' : 'Revisar hoy' }}
                        </Button>
                      </span>
                    </div>
                    <!-- Checklist de revisión -->
                    <div v-if="checkOpen === cart.id" class="space-y-2 p-4">
                      <div
                        v-for="(label, key) in crashCartItems" :key="key"
                        class="grid grid-cols-12 items-center gap-2 text-sm"
                      >
                        <label class="col-span-5 flex items-center gap-2 text-foreground">
                          <input v-model="checkDraft[key].ok" type="checkbox" class="h-4 w-4 rounded border-border accent-[var(--primary)]" />
                          {{ label }}
                        </label>
                        <Input v-model="checkDraft[key].lote" placeholder="Lote" class="col-span-3 h-8 text-xs" />
                        <Input v-model="checkDraft[key].caducidad" type="month" class="col-span-2 h-8 font-mono text-xs tabular-nums" />
                        <Input v-model="checkDraft[key].nota" placeholder="Nota" class="col-span-2 h-8 text-xs" />
                      </div>
                      <div class="flex flex-wrap items-center justify-between gap-2 border-t border-border pt-3">
                        <div class="flex items-center gap-2">
                          <Label class="text-xs">Nuevo sello:</Label>
                          <Input v-model="checkSeal" placeholder="N° sello" class="h-8 w-28 font-mono text-xs tabular-nums" />
                        </div>
                        <Button variant="primary" size="sm" @click="submitCheck(cart)">Registrar revisión</Button>
                      </div>
                    </div>
                    <!-- Última revisión -->
                    <div v-else-if="cart.checks?.length" class="px-4 py-2 text-xs text-muted-foreground">
                      Última: {{ cart.checks[0].all_ok ? '✓ Conforme' : '⚠ Con faltantes' }} ·
                      {{ cart.checks[0].checker?.name ?? '—' }} ·
                      <span class="font-mono tabular-nums">{{ formatDate(cart.checks[0].check_date) }}</span>
                    </div>
                  </div>
                  <p v-if="!crashCarts?.length" class="py-4 text-center text-xs text-muted-foreground">Sin carros rojos registrados.</p>
                </div>
              </TabsContent>

              <!-- Inventario avanzado: Proveedores -->
              <TabsContent v-if="inventarioAvanzado" value="suppliers" class="space-y-3 p-4">
                <div class="flex items-center justify-between">
                  <h3 class="text-sm font-semibold text-foreground">Catálogo de proveedores</h3>
                  <Button v-if="canCreate" variant="primary" size="sm" @click="openSupplierModal()"><Plus class="h-4 w-4" /> Nuevo proveedor</Button>
                </div>
                <Table>
                  <TableHeader><TableRow>
                    <TableHead>Proveedor</TableHead><TableHead>Contacto</TableHead><TableHead>Teléfono</TableHead>
                    <TableHead>RFC</TableHead><TableHead>Estatus</TableHead><TableHead></TableHead>
                  </TableRow></TableHeader>
                  <TableBody>
                    <TableRow v-for="s in suppliers" :key="s.id">
                      <TableCell class="font-medium">{{ s.name }}</TableCell>
                      <TableCell>{{ s.contact_name || '—' }}</TableCell>
                      <TableCell>{{ s.phone || '—' }}</TableCell>
                      <TableCell class="font-mono text-xs">{{ s.rfc || '—' }}</TableCell>
                      <TableCell><Badge :tone="s.active ? 'emerald' : 'neutral'">{{ s.active ? 'Activo' : 'Inactivo' }}</Badge></TableCell>
                      <TableCell><Button v-if="canEdit" variant="ghost" size="sm" @click="openSupplierModal(s)"><Pencil class="h-3.5 w-3.5" /></Button></TableCell>
                    </TableRow>
                    <TableRow v-if="!suppliers.length"><TableCell colspan="6" class="py-4 text-center text-xs text-muted-foreground">Sin proveedores.</TableCell></TableRow>
                  </TableBody>
                </Table>
              </TabsContent>

              <!-- Inventario avanzado: Almacenes / Lotes / Caducidades -->
              <TabsContent v-if="inventarioAvanzado" value="lots" class="space-y-4 p-4">
                <div class="flex items-center justify-between">
                  <h3 class="text-sm font-semibold text-foreground">Almacenes</h3>
                  <Button v-if="canCreate" variant="secondary" size="sm" @click="openWarehouseModal"><Plus class="h-4 w-4" /> Nuevo almacén</Button>
                </div>
                <div class="flex flex-wrap gap-2">
                  <Badge v-for="w in warehouses" :key="w.id" tone="teal">{{ w.branch?.name }} · {{ w.name }} ({{ w.type }})</Badge>
                  <span v-if="!warehouses.length" class="text-xs text-muted-foreground">Sin almacenes.</span>
                </div>

                <div v-if="expiringLots.length" class="rounded-md border border-amber-300 bg-amber-50 p-3">
                  <h4 class="flex items-center gap-1.5 text-sm font-semibold text-amber-800"><AlertTriangle class="h-4 w-4" /> Caducidades próximas (≤90 días) o vencidas</h4>
                  <ul class="mt-1 space-y-0.5 text-xs text-amber-800">
                    <li v-for="l in expiringLots" :key="l.id">
                      {{ l.material?.name }} · Lote {{ l.lot_number || '—' }} · vence {{ shortDate(l.expiry_date) }} · {{ l.quantity }} {{ l.material?.measure_unit }} ({{ l.branch?.name }})
                    </li>
                  </ul>
                </div>

                <h3 class="text-sm font-semibold text-foreground">Existencias por lote</h3>
                <Table>
                  <TableHeader><TableRow>
                    <TableHead>Insumo</TableHead><TableHead>Unidad</TableHead><TableHead>Almacén</TableHead>
                    <TableHead>Lote</TableHead><TableHead>Caducidad</TableHead><TableHead class="text-right">Cantidad</TableHead>
                  </TableRow></TableHeader>
                  <TableBody>
                    <TableRow v-for="l in lots" :key="l.id">
                      <TableCell class="font-medium">{{ l.material?.name }}</TableCell>
                      <TableCell>{{ l.material?.measure_unit }}</TableCell>
                      <TableCell>{{ l.branch?.name }}<span v-if="l.warehouse"> · {{ l.warehouse.name }}</span></TableCell>
                      <TableCell class="font-mono text-xs">{{ l.lot_number || '—' }}</TableCell>
                      <TableCell class="font-mono text-xs">{{ shortDate(l.expiry_date) }}</TableCell>
                      <TableCell class="text-right font-mono tabular-nums">{{ l.quantity }}</TableCell>
                    </TableRow>
                    <TableRow v-if="!lots.length"><TableCell colspan="6" class="py-4 text-center text-xs text-muted-foreground">Sin lotes registrados (ingresa stock con lote/caducidad).</TableCell></TableRow>
                  </TableBody>
                </Table>
              </TabsContent>

              <!-- Inventario avanzado: Órdenes de compra -->
              <TabsContent v-if="inventarioAvanzado" value="po" class="space-y-3 p-4">
                <div class="flex items-center justify-between">
                  <h3 class="text-sm font-semibold text-foreground">Órdenes de compra</h3>
                  <Button v-if="canCreate" variant="primary" size="sm" @click="openPoModal"><Plus class="h-4 w-4" /> Nueva orden</Button>
                </div>
                <div v-for="po in purchaseOrders" :key="po.id" class="rounded-md border border-border bg-card p-3 text-sm">
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="font-medium text-foreground">{{ po.folio }} · {{ po.supplier?.name || 'Sin proveedor' }} · {{ po.branch?.name }}</div>
                    <Badge :tone="po.status === 'recibida' ? 'emerald' : po.status === 'cancelada' ? 'neutral' : 'amber'">{{ po.status }}</Badge>
                  </div>
                  <div class="mt-0.5 text-xs text-muted-foreground">
                    Pedido {{ shortDate(po.order_date) }} · esperado {{ shortDate(po.expected_date) }} · total {{ money(po.total) }}
                  </div>
                  <ul class="mt-1 text-xs text-foreground">
                    <li v-for="it in po.items" :key="it.id">• {{ it.material?.name }}: {{ it.quantity }} {{ it.material?.measure_unit }} @ {{ money(it.unit_cost) }}</li>
                  </ul>
                  <div v-if="canEdit && po.status !== 'recibida' && po.status !== 'cancelada'" class="mt-2 flex gap-2">
                    <Button v-if="po.status === 'borrador'" variant="secondary" size="sm" @click="setPoStatus(po, 'enviada')">Marcar enviada</Button>
                    <Button variant="primary" size="sm" @click="setPoStatus(po, 'recibida')"><CheckCircle2 class="h-3.5 w-3.5" /> Recibir (ingresa stock)</Button>
                    <Button variant="ghost" size="sm" @click="setPoStatus(po, 'cancelada')">Cancelar</Button>
                  </div>
                </div>
                <p v-if="!purchaseOrders.length" class="py-4 text-center text-xs text-muted-foreground">Sin órdenes de compra.</p>
              </TabsContent>

              <!-- Inventario avanzado: Costeo por procedimiento -->
              <TabsContent v-if="inventarioAvanzado" value="costing" class="space-y-3 p-4">
                <h3 class="text-sm font-semibold text-foreground">Costeo de insumos por procedimiento</h3>
                <p class="text-xs text-muted-foreground">Consumo real × costo unitario del catálogo, por estudio.</p>
                <Table>
                  <TableHeader><TableRow>
                    <TableHead>Estudio</TableHead><TableHead>Paciente</TableHead><TableHead>Unidad</TableHead>
                    <TableHead>Fecha</TableHead><TableHead class="text-right">Insumos</TableHead><TableHead class="text-right">Costo</TableHead>
                  </TableRow></TableHeader>
                  <TableBody>
                    <TableRow v-for="c in costing" :key="c.study_id">
                      <TableCell class="font-mono text-xs">#{{ c.study_id }}</TableCell>
                      <TableCell class="font-medium">{{ c.patient }}</TableCell>
                      <TableCell>{{ c.branch }}</TableCell>
                      <TableCell class="font-mono text-xs">{{ shortDate(c.date) }}</TableCell>
                      <TableCell class="text-right">{{ c.items }}</TableCell>
                      <TableCell class="text-right font-mono tabular-nums">{{ money(c.total_cost) }}</TableCell>
                    </TableRow>
                    <TableRow v-if="!costing.length"><TableCell colspan="6" class="py-4 text-center text-xs text-muted-foreground">Sin consumos registrados.</TableCell></TableRow>
                  </TableBody>
                </Table>
              </TabsContent>
            </div>
          </Tabs>
        </CardContent>
      </Card>
    </div>

    <!-- DIÁLOGO 1: ENTRADA STOCK -->
    <Dialog v-model:open="entryModal" variant="modal" title="Entrada de Inventario">
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Entrada de Inventario</h2>
          </div>

          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <div class="space-y-1.5">
              <Label>Seleccionar Material</Label>
              <Select v-model="entryFormPayload.material_id">
                <option v-for="m in materials" :key="m.id" :value="m.id">{{ m.name }}</option>
              </Select>
            </div>
            <div class="space-y-1.5">
              <Label>Unidad Destino</Label>
              <Select v-model="entryFormPayload.branch_id">
                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </Select>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Cantidad</Label>
                <Input v-model="entryFormPayload.quantity" type="number" step="0.01" />
              </div>
              <div class="space-y-1.5">
                <Label>Factura / Remisión</Label>
                <Input v-model="entryFormPayload.invoice_number" />
              </div>
            </div>
            <div class="space-y-1.5">
              <Label>Fecha de Entrada</Label>
              <Input v-model="entryFormPayload.entry_date" type="date" />
            </div>
            <!-- Inventario avanzado: almacén, lote y caducidad -->
            <template v-if="inventarioAvanzado">
              <div class="space-y-1.5">
                <Label>Almacén (opcional)</Label>
                <Select v-model="entryFormPayload.warehouse_id">
                  <option :value="null">Almacén general</option>
                  <option v-for="w in warehouses.filter(w => w.branch_id === entryFormPayload.branch_id)" :key="w.id" :value="w.id">{{ w.name }} ({{ w.type }})</option>
                </Select>
              </div>
              <div class="grid grid-cols-2 gap-3">
                <div class="space-y-1.5">
                  <Label>Lote (opcional)</Label>
                  <Input v-model="entryFormPayload.lot_number" />
                </div>
                <div class="space-y-1.5">
                  <Label>Caducidad (opcional)</Label>
                  <Input v-model="entryFormPayload.expiry_date" type="date" />
                </div>
              </div>
            </template>
            <div class="space-y-1.5">
              <Label>Anotaciones / Observaciones</Label>
              <Textarea v-model="entryFormPayload.notes" rows="3" />
            </div>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveEntry">Ingresar Stock</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO 2: TRASPASO -->
    <Dialog v-model:open="transferModal" variant="modal" title="Traspaso entre Unidades">
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Traspaso entre Unidades</h2>
          </div>

          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <div class="space-y-1.5">
              <Label>Material a Traspasar</Label>
              <Select v-model="transferFormPayload.material_id">
                <option v-for="m in materials" :key="m.id" :value="m.id">{{ m.name }}</option>
              </Select>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Origen</Label>
                <Select v-model="transferFormPayload.from_branch_id">
                  <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                </Select>
              </div>
              <div class="space-y-1.5">
                <Label>Destino</Label>
                <Select v-model="transferFormPayload.to_branch_id">
                  <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                </Select>
              </div>
            </div>
            <div class="space-y-1.5">
              <Label>Cantidad a Enviar</Label>
              <Input v-model="transferFormPayload.quantity" type="number" step="0.01" />
            </div>
            <div class="space-y-1.5">
              <Label>Motivo del Traspaso / Notas</Label>
              <Textarea v-model="transferFormPayload.notes" rows="3" />
            </div>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveTransfer">Completar Traspaso</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO 3: NUEVO MATERIAL -->
    <Dialog v-model:open="materialModal" variant="modal" title="Registrar Nuevo Material">
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Registrar Nuevo Material</h2>
          </div>

          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <div class="space-y-1.5">
              <Label>Nombre del Material</Label>
              <Input v-model="materialFormPayload.name" />
            </div>
            <div class="space-y-1.5">
              <Label>Proveedor</Label>
              <Input v-model="materialFormPayload.provider" />
            </div>
            <div v-if="inventarioAvanzado && suppliers.length" class="space-y-1.5">
              <Label>Proveedor del catálogo (opcional)</Label>
              <Select v-model="materialFormPayload.supplier_id">
                <option :value="null">Ninguno</option>
                <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
              </Select>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Unidad (Pza, Caja, Litro...)</Label>
                <Input v-model="materialFormPayload.measure_unit" />
              </div>
              <div class="space-y-1.5">
                <Label>Presentación (e.g. 50 pzs)</Label>
                <Input v-model="materialFormPayload.presentation" />
              </div>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Costo Unitario ($)</Label>
                <Input v-model="materialFormPayload.cost" type="number" step="0.01" />
              </div>
              <div class="space-y-1.5">
                <Label>Cant. Mínima Alerta</Label>
                <Input v-model="materialFormPayload.min_quantity" type="number" step="0.01" />
              </div>
            </div>
            <label class="flex items-center gap-2.5 text-sm text-foreground">
              <input v-model="materialFormPayload.active" type="checkbox" class="cr-check" />
              Material Activo
            </label>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" @click="saveMaterial">Crear Material</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO 4: PROVEEDOR -->
    <Dialog v-model:open="supplierModal" variant="modal" title="Proveedor">
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">{{ supplierForm.id ? 'Editar proveedor' : 'Nuevo proveedor' }}</h2>
          </div>
          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <div class="space-y-1.5"><Label>Nombre</Label><Input v-model="supplierForm.name" /></div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5"><Label>Contacto</Label><Input v-model="supplierForm.contact_name" /></div>
              <div class="space-y-1.5"><Label>Teléfono</Label><Input v-model="supplierForm.phone" /></div>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5"><Label>Correo</Label><Input v-model="supplierForm.email" type="email" /></div>
              <div class="space-y-1.5"><Label>RFC</Label><Input v-model="supplierForm.rfc" /></div>
            </div>
            <div class="space-y-1.5"><Label>Dirección</Label><Input v-model="supplierForm.address" /></div>
            <div class="space-y-1.5"><Label>Notas</Label><Textarea v-model="supplierForm.notes" rows="2" /></div>
            <label class="flex items-center gap-2.5 text-sm text-foreground">
              <input v-model="supplierForm.active" type="checkbox" class="cr-check" /> Activo
            </label>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" :disabled="!supplierForm.name" @click="saveSupplier">Guardar</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO 5: ALMACÉN -->
    <Dialog v-model:open="warehouseModal" variant="modal" title="Almacén">
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Nuevo almacén</h2>
          </div>
          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <div class="space-y-1.5">
              <Label>Unidad</Label>
              <Select v-model="warehouseForm.branch_id"><option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option></Select>
            </div>
            <div class="space-y-1.5"><Label>Nombre</Label><Input v-model="warehouseForm.name" /></div>
            <div class="space-y-1.5">
              <Label>Tipo</Label>
              <Select v-model="warehouseForm.type">
                <option value="general">General</option><option value="ceye">CEYE</option><option value="quirofano">Quirófano</option>
              </Select>
            </div>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" :disabled="!warehouseForm.name || !warehouseForm.branch_id" @click="saveWarehouse">Crear</Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- DIÁLOGO 6: ORDEN DE COMPRA -->
    <Dialog v-model:open="poModal" variant="modal" title="Orden de compra">
      <template #default="{ close }">
        <div class="flex max-h-[92vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Nueva orden de compra</h2>
          </div>
          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5">
                <Label>Proveedor</Label>
                <Select v-model="poForm.supplier_id">
                  <option :value="null">Sin proveedor</option>
                  <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
                </Select>
              </div>
              <div class="space-y-1.5">
                <Label>Unidad destino</Label>
                <Select v-model="poForm.branch_id"><option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option></Select>
              </div>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1.5"><Label>Fecha de pedido</Label><Input v-model="poForm.order_date" type="date" /></div>
              <div class="space-y-1.5"><Label>Fecha esperada</Label><Input v-model="poForm.expected_date" type="date" /></div>
            </div>

            <div class="space-y-2 rounded-md border border-border p-3">
              <Label class="text-xs">Agregar renglón</Label>
              <div class="grid grid-cols-12 gap-2">
                <Select v-model="poItemDraft.material_id" class="col-span-6">
                  <option v-for="m in materials" :key="m.id" :value="m.id">{{ m.name }}</option>
                </Select>
                <Input v-model="poItemDraft.quantity" type="number" step="0.01" placeholder="Cant." class="col-span-2" />
                <Input v-model="poItemDraft.unit_cost" type="number" step="0.01" placeholder="Costo" class="col-span-3" />
                <Button variant="secondary" size="sm" class="col-span-1" @click="addPoItem"><Plus class="h-4 w-4" /></Button>
              </div>
              <div v-for="(it, i) in poForm.items" :key="i" class="flex items-center justify-between rounded bg-muted/40 px-2 py-1 text-xs">
                <span>{{ it.name }}: {{ it.quantity }} @ {{ money(it.unit_cost) }} = {{ money(it.quantity * it.unit_cost) }}</span>
                <button type="button" class="text-muted-foreground hover:text-rose-600" @click="removePoItem(i)"><Trash2 class="h-3.5 w-3.5" /></button>
              </div>
              <p v-if="!poForm.items.length" class="text-center text-xs text-muted-foreground">Sin renglones.</p>
              <div v-if="poForm.items.length" class="text-right text-sm font-semibold text-foreground">Total: {{ money(poTotal) }}</div>
            </div>

            <div class="space-y-1.5"><Label>Notas</Label><Textarea v-model="poForm.notes" rows="2" /></div>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" :disabled="!poForm.items.length || !poForm.branch_id" @click="savePo">Crear orden</Button>
          </div>
        </div>
      </template>
    </Dialog>
  </AppLayout>
</template>

<script>
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
import { Dialog } from '@/Components/ui/dialog';
import { Tabs, TabsList, TabsTrigger, TabsContent } from '@/Components/ui/tabs';
import { Table, TableHeader, TableBody, TableRow, TableHead, TableCell } from '@/Components/ui/table';
import {
  Package, AlertTriangle, Truck, ListChecks, Database, History, ShieldCheck,
  Plus, ArrowLeftRight, FlaskConical, Search, PackageX, BedDouble,
  CheckCircle2, AlertCircle, CalendarClock, DollarSign, ClipboardList, Pencil, Trash2,
} from 'lucide-vue-next';

export default {
  components: {
    AppLayout,
    Card, CardContent,
    Button, Badge, Input, Label, Select, Textarea, Dialog,
    Tabs, TabsList, TabsTrigger, TabsContent,
    Table, TableHeader, TableBody, TableRow, TableHead, TableCell,
    Package, AlertTriangle, Truck, ListChecks, Database, History, ShieldCheck,
    Plus, ArrowLeftRight, FlaskConical, Search, PackageX, BedDouble,
    CheckCircle2, AlertCircle, CalendarClock, DollarSign, ClipboardList, Pencil, Trash2,
  },
  props: {
    materials: Array,
    branches: Array,
    recentEntries: Array,
    warehouses: Array,
    ceyeLoads: Array,
    beds: Array,
    crashCarts: Array,
    bedAreas: Object,
    bedStatuses: Object,
    crashCartItems: Object,
    // Inventario avanzado (flag propio)
    inventarioAvanzado: { type: Boolean, default: false },
    // CEYE / camas / carro rojo (módulo hospitalario). Apagado en el demo RIS-PACS.
    hospitalModules: { type: Boolean, default: false },
    suppliers: { type: Array, default: () => [] },
    lots: { type: Array, default: () => [] },
    expiringLots: { type: Array, default: () => [] },
    purchaseOrders: { type: Array, default: () => [] },
    poStatuses: { type: Array, default: () => [] },
    costing: { type: Array, default: () => [] },
    successMessage: String,
    errors: Object,
  },
  data() {
    return {
      ceyeForm: { warehouse_id: null, autoclave: '', cycle_number: '', load_date: '' },
      linkDrafts: {},
      bedForm: { branch_id: null, name: '', area: 'recuperacion' },
      cartForm: { branch_id: null, location: '' },
      checkOpen: null,
      checkDraft: {},
      checkSeal: '',
      // Iconos usados dinámicamente en plantilla (component :is)
      AlertCircle,
      CheckCircle2,

      tab: 'stock',
      stockSearch: '',
      catalogSearch: '',
      entriesSearch: '',

      // Modal Triggers
      entryModal: false,
      transferModal: false,
      materialModal: false,
      supplierModal: false,
      warehouseModal: false,
      poModal: false,

      // Form payloads
      entryFormPayload: {
        material_id: null,
        branch_id: null,
        warehouse_id: null,
        quantity: '',
        lot_number: '',
        expiry_date: '',
        invoice_number: '',
        notes: '',
        entry_date: new Date().toISOString().substring(0, 10),
      },
      supplierForm: {
        id: null, name: '', contact_name: '', phone: '', email: '', rfc: '', address: '', notes: '', active: true,
      },
      warehouseForm: { branch_id: null, name: '', type: 'general', active: true },
      poForm: {
        supplier_id: null, branch_id: null, order_date: new Date().toISOString().substring(0, 10),
        expected_date: '', notes: '', items: [],
      },
      poItemDraft: { material_id: null, quantity: '', unit_cost: '' },
      transferFormPayload: {
        material_id: null,
        from_branch_id: null,
        to_branch_id: null,
        quantity: '',
        notes: '',
      },
      materialFormPayload: {
        name: '',
        provider: '',
        supplier_id: null,
        measure_unit: '',
        presentation: '',
        cost: '',
        min_quantity: '',
        active: true,
      },
    };
  },
  computed: {
    // Capacidades por vista (Configuración → Usuarios y permisos). El backend bloquea con cap:.
    caps() {
      return this.$page.props.auth?.caps?.['menu.inventarios'] ?? {};
    },
    canCreate() {
      return this.caps.crear !== false;
    },
    canEdit() {
      return this.caps.editar !== false;
    },
    poTotal() {
      return this.poForm.items.reduce((s, i) => s + i.quantity * i.unit_cost, 0);
    },
    ceyeWarehouses() {
      return (this.warehouses || []).filter(w => w.type === 'ceye');
    },
    criticalStockCount() {
      return this.materials.filter(m => this.isStockCritical(m)).length;
    },
    filteredStockMaterials() {
      if (!this.stockSearch) return this.materials;
      const s = this.stockSearch.toLowerCase();
      return this.materials.filter(m =>
        m.name.toLowerCase().includes(s) ||
        m.provider.toLowerCase().includes(s)
      );
    },
    filteredCatalogMaterials() {
      if (!this.catalogSearch) return this.materials;
      const s = this.catalogSearch.toLowerCase();
      return this.materials.filter(m =>
        m.name.toLowerCase().includes(s) ||
        m.provider.toLowerCase().includes(s) ||
        m.measure_unit.toLowerCase().includes(s)
      );
    },
    filteredEntries() {
      if (!this.entriesSearch) return this.recentEntries;
      const s = this.entriesSearch.toLowerCase();
      return this.recentEntries.filter(e => {
        const matName = e.material ? e.material.name.toLowerCase() : '';
        const invNum = e.invoice_number ? e.invoice_number.toLowerCase() : '';
        const notes = e.notes ? e.notes.toLowerCase() : '';
        const branchName = e.branch ? e.branch.name.toLowerCase() : '';
        return matName.includes(s) || invNum.includes(s) || notes.includes(s) || branchName.includes(s);
      });
    }
  },
  // (CEYE) almacenes tipo ceye para el alta de cargas

  methods: {
    // La presentación solo se muestra si dice algo distinto de la unidad de medida.
    hasOwnPresentation(m) {
      const p = (m.presentation || '').trim().toLowerCase();
      return p !== '' && p !== (m.measure_unit || '').trim().toLowerCase();
    },
    saveBed() {
      router.post('/ward/beds', this.bedForm, {
        preserveScroll: true,
        onSuccess: () => { this.bedForm = { branch_id: null, name: '', area: 'recuperacion' }; },
      });
    },
    setBedStatus(bed, status) {
      router.post(`/ward/beds/${bed.id}/status`, { status }, { preserveScroll: true });
    },
    saveCart() {
      router.post('/ward/crash-carts', this.cartForm, {
        preserveScroll: true,
        onSuccess: () => { this.cartForm = { branch_id: null, location: '' }; },
      });
    },
    toggleCheck(cartId) {
      if (this.checkOpen === cartId) { this.checkOpen = null; return; }
      this.checkOpen = cartId;
      // checklist en blanco para esta revisión
      const draft = {};
      Object.keys(this.crashCartItems || {}).forEach((k) => {
        draft[k] = { ok: false, lote: '', caducidad: '', nota: '' };
      });
      this.checkDraft = draft;
      this.checkSeal = '';
    },
    submitCheck(cart) {
      router.post(`/ward/crash-carts/${cart.id}/check`, {
        items: this.checkDraft,
        new_seal_number: this.checkSeal || null,
      }, {
        preserveScroll: true,
        onSuccess: () => { this.checkOpen = null; },
      });
    },
    saveCeyeLoad() {
      router.post('/ceye/loads', this.ceyeForm, {
        preserveScroll: true,
        onSuccess: () => { this.ceyeForm = { warehouse_id: null, autoclave: '', cycle_number: '', load_date: '' }; },
      });
    },
    markIndicators(load, passed) {
      router.post(`/ceye/loads/${load.id}/status`, {
        chemical_indicator: passed,
        biological_indicator: passed,
      }, { preserveScroll: true });
    },
    linkLoadStudy(load) {
      router.post(`/ceye/loads/${load.id}/link-study`, { study_id: this.linkDrafts[load.id] }, {
        preserveScroll: true,
        onSuccess: () => { this.linkDrafts[load.id] = null; },
      });
    },
    getBranchQuantity(material, branchId) {
      const stock = material.stocks?.find(s => s.branch_id === branchId);
      return stock ? parseFloat(stock.quantity) : 0.00;
    },
    isStockCritical(material) {
      // Stock is critical if total quantity or individual branch quantities is below minimum
      if (!material.stocks || material.stocks.length === 0) return true;
      const min = parseFloat(material.min_quantity);
      return material.stocks.some(s => parseFloat(s.quantity) < min);
    },
    getStockClass(quantity, minQuantity) {
      const q = parseFloat(quantity);
      const min = parseFloat(minQuantity);
      if (q < 0) return 'text-error font-semibold';
      if (q < min) return 'text-warning font-semibold';
      return 'text-teal font-semibold';
    },
    logout() {
      router.post('/logout');
    },
    formatDateTime(isoStr) {
      if (!isoStr) return '';
      const d = new Date(isoStr);
      return d.toLocaleDateString('es-MX', {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit'
      });
    },

    // Modal triggers
    openEntryModal() {
      this.entryFormPayload.material_id = this.materials[0]?.id || null;
      this.entryFormPayload.branch_id = this.branches[0]?.id || null;
      this.entryFormPayload.warehouse_id = null;
      this.entryFormPayload.quantity = '';
      this.entryFormPayload.lot_number = '';
      this.entryFormPayload.expiry_date = '';
      this.entryFormPayload.invoice_number = '';
      this.entryFormPayload.notes = '';
      this.entryFormPayload.entry_date = new Date().toISOString().substring(0, 10);
      this.entryModal = true;
    },
    openTransferModal() {
      this.transferFormPayload.material_id = this.materials[0]?.id || null;
      this.transferFormPayload.from_branch_id = this.branches[0]?.id || null;
      this.transferFormPayload.to_branch_id = this.branches[1]?.id || null;
      this.transferFormPayload.quantity = '';
      this.transferFormPayload.notes = '';
      this.transferModal = true;
    },
    openMaterialModal() {
      this.materialFormPayload.name = '';
      this.materialFormPayload.provider = '';
      this.materialFormPayload.supplier_id = null;
      this.materialFormPayload.measure_unit = '';
      this.materialFormPayload.presentation = '';
      this.materialFormPayload.cost = '';
      this.materialFormPayload.min_quantity = '';
      this.materialFormPayload.active = true;
      this.materialModal = true;
    },

    // Save Handlers
    saveEntry() {
      router.post('/inventory/stock', this.entryFormPayload, {
        onSuccess: () => {
          this.entryModal = false;
        }
      });
    },
    saveTransfer() {
      router.post('/inventory/transfer', this.transferFormPayload, {
        onSuccess: () => {
          this.transferModal = false;
        }
      });
    },
    saveMaterial() {
      router.post('/inventory/materials', this.materialFormPayload, {
        onSuccess: () => {
          this.materialModal = false;
        }
      });
    },

    // ── Inventario avanzado: proveedores ──
    openSupplierModal(s = null) {
      this.supplierForm = s
        ? { id: s.id, name: s.name, contact_name: s.contact_name ?? '', phone: s.phone ?? '', email: s.email ?? '', rfc: s.rfc ?? '', address: s.address ?? '', notes: s.notes ?? '', active: !!s.active }
        : { id: null, name: '', contact_name: '', phone: '', email: '', rfc: '', address: '', notes: '', active: true };
      this.supplierModal = true;
    },
    saveSupplier() {
      router.post('/inventory/suppliers', this.supplierForm, {
        preserveScroll: true, onSuccess: () => { this.supplierModal = false; },
      });
    },

    // ── Inventario avanzado: almacenes ──
    openWarehouseModal() {
      this.warehouseForm = { branch_id: this.branches[0]?.id || null, name: '', type: 'general', active: true };
      this.warehouseModal = true;
    },
    saveWarehouse() {
      router.post('/inventory/warehouses', this.warehouseForm, {
        preserveScroll: true, onSuccess: () => { this.warehouseModal = false; },
      });
    },

    // ── Inventario avanzado: órdenes de compra ──
    openPoModal() {
      this.poForm = {
        supplier_id: this.suppliers[0]?.id || null,
        branch_id: this.branches[0]?.id || null,
        order_date: new Date().toISOString().substring(0, 10),
        expected_date: '', notes: '', items: [],
      };
      this.poItemDraft = { material_id: this.materials[0]?.id || null, quantity: '', unit_cost: '' };
      this.poModal = true;
    },
    addPoItem() {
      if (!this.poItemDraft.material_id || !(parseFloat(this.poItemDraft.quantity) > 0)) return;
      const mat = this.materials.find(m => m.id === this.poItemDraft.material_id);
      this.poForm.items.push({
        material_id: this.poItemDraft.material_id,
        name: mat?.name ?? `#${this.poItemDraft.material_id}`,
        quantity: parseFloat(this.poItemDraft.quantity),
        unit_cost: parseFloat(this.poItemDraft.unit_cost) || 0,
      });
      this.poItemDraft = { material_id: this.materials[0]?.id || null, quantity: '', unit_cost: '' };
    },
    removePoItem(i) { this.poForm.items.splice(i, 1); },
    savePo() {
      if (!this.poForm.items.length) return;
      router.post('/inventory/purchase-orders', this.poForm, {
        preserveScroll: true, onSuccess: () => { this.poModal = false; },
      });
    },
    setPoStatus(po, status) {
      router.post(`/inventory/purchase-orders/${po.id}/status`, { status }, { preserveScroll: true });
    },
    money(n) {
      return '$' + Number(n || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    },
    shortDate(d) {
      return d ? new Date(d).toISOString().substring(0, 10) : '—';
    },
  },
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
/* Clases de color de stock devueltas por getStockClass() — tonos sobrios (DESIGN-SYSTEM §3). */
.text-teal {
  color: var(--primary);
}
.text-warning {
  color: #d97706; /* amber-600 */
}
.text-error {
  color: #e11d48; /* rose-600 */
}
</style>
