<template>
  <AppLayout>
    <div class="mx-auto max-w-[1400px] space-y-6">
      <!-- Mensajes de éxito / error -->
      <div
        v-if="$page.props.errors.error"
        class="flex items-start gap-2 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700"
        role="alert"
      >
        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
        <span>{{ $page.props.errors.error }}</span>
      </div>
      <div
        v-if="successMessage"
        class="flex items-start gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700"
        role="status"
      >
        <CheckCircle2 class="mt-0.5 h-4 w-4 shrink-0" />
        <span>{{ successMessage }}</span>
      </div>

      <!-- KPIs -->
      <section class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <Card v-for="(k, i) in kpiCards" :key="k.label" :style="{ '--i': i }" class="cr-stagger">
          <CardContent>
            <div class="flex items-start justify-between">
              <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">{{ k.label }}</div>
              <span class="flex h-8 w-8 items-center justify-center rounded-md" :class="k.iconWrap">
                <component :is="k.icon" class="h-4 w-4" />
              </span>
            </div>
            <div :class="['mt-2 font-mono text-2xl font-semibold tabular-nums', k.tone]">{{ k.value }}</div>
            <div class="mt-1 text-xs text-muted-foreground">{{ k.hint }}</div>
          </CardContent>
        </Card>
      </section>

      <!-- Filtros + tabla (+ panel derecho de recepción al seleccionar una fila) -->
      <!-- Cuando hay estudio seleccionado, el panel es un DRAWER fijo a la derecha (ver abajo); el
           contenido recibe padding derecho en pantallas grandes para no quedar tapado. En pantallas
           chicas el drawer se sobrepone (la tabla sigue navegable a la izquierda). -->
      <div :class="[selectedStudy ? 'lg:pr-[35rem]' : '']">
      <ListAutoRefresh :state="autoRefresh" class="mb-2 justify-end" />
      <Card class="cr-rise overflow-hidden">
        <!-- Barra de filtros -->
        <div class="border-b border-border bg-muted/40 p-4">
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-12">
            <div class="lg:col-span-2">
              <Label for="f-branch" class="mb-1 block text-xs">Unidad</Label>
              <Select
                id="f-branch"
                v-model="filterForm.branch_id"
                :disabled="$page.props.auth?.user?.role !== 1 && !!$page.props.auth?.user?.branch_id"
              >
                <!-- Quien ve todas las unidades puede no filtrar: sin esta opción el selector quedaba en blanco. -->
                <option
                  v-if="$page.props.auth?.user?.role === 1 || filters.branch_id == null"
                  :value="null"
                >Todas</option>
                <option v-for="b in catalogs.branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </Select>
            </div>
            <div class="lg:col-span-2">
              <Label for="f-start" class="mb-1 block text-xs">Desde</Label>
              <Input id="f-start" v-model="filterForm.start_date" type="date" />
            </div>
            <div class="lg:col-span-2">
              <Label for="f-end" class="mb-1 block text-xs">Hasta</Label>
              <Input id="f-end" v-model="filterForm.end_date" type="date" />
            </div>
            <div class="lg:col-span-2">
              <Label for="f-status" class="mb-1 block text-xs">Estado</Label>
              <Select id="f-status" v-model="filterForm.status">
                <option :value="null">Todos</option>
                <option v-for="s in catalogs.statuses" :key="s.value" :value="s.value">{{ s.label }}</option>
              </Select>
            </div>
            <div class="lg:col-span-3">
              <Label for="f-search" class="mb-1 block text-xs">Buscar</Label>
              <div class="relative">
                <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                <Input
                  id="f-search"
                  v-model="filterForm.search"
                  placeholder="Paciente, titular, notas o números: 1024, 2048…"
                  class="pl-9"
                  @keyup.enter="applyFilters"
                />
              </div>
            </div>
            <div class="flex items-end lg:col-span-1">
              <Button variant="primary" class="w-full" @click="applyFilters">Filtrar</Button>
            </div>
          </div>
          <!-- Lista por técnico, sala, modalidad, etapa y prioridad (cédula 113 y 114); filtros guardados y
               columnas de cada usuario (cédula 114, 118, 135 y 137). -->
          <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-12">
            <div class="lg:col-span-2">
              <Label for="f-tech" class="mb-1 block text-xs">{{ term('worklist.col_tecnico', 'Técnico') }}</Label>
              <Select id="f-tech" v-model="filterForm.technician_id">
                <option :value="null">Todos</option>
                <option value="me">Asignados a mí</option>
                <option v-for="t in catalogs.technicians" :key="t.id" :value="t.id">{{ t.name }}</option>
              </Select>
            </div>
            <div class="lg:col-span-2">
              <Label for="f-room" class="mb-1 block text-xs">Sala</Label>
              <Select id="f-room" v-model="filterForm.equipment_id">
                <option :value="null">Todas</option>
                <option v-for="r in catalogs.rooms || []" :key="r.id" :value="r.id">{{ r.code || r.name }}</option>
              </Select>
            </div>
            <div class="lg:col-span-2">
              <Label for="f-modality" class="mb-1 block text-xs">Modalidad</Label>
              <Select id="f-modality" v-model="filterForm.modality_id">
                <option :value="null">Todas</option>
                <option v-for="m in catalogs.modalities || []" :key="m.id" :value="m.id">{{ m.code }} · {{ m.name }}</option>
              </Select>
            </div>
            <div class="lg:col-span-2">
              <Label for="f-stage" class="mb-1 block text-xs">Etapa</Label>
              <Select id="f-stage" v-model="filterForm.stage">
                <option :value="null">Todas</option>
                <option v-for="st in catalogs.stages || []" :key="st.value" :value="st.value">{{ st.label }}</option>
              </Select>
            </div>
            <div class="lg:col-span-1">
              <Label for="f-priority" class="mb-1 block text-xs">Prioridad</Label>
              <Select id="f-priority" v-model="filterForm.priority">
                <option :value="null">Todas</option>
                <option value="urgente">Urgente</option>
                <option value="normal">Normal</option>
              </Select>
            </div>
            <div class="lg:col-span-3">
              <Label for="f-saved" class="mb-1 block text-xs">Mis listas</Label>
              <div class="flex gap-1">
                <Select id="f-saved" v-model="savedFilterName" class="min-w-0" @update:model-value="applySavedFilter">
                  <option :value="null">Elegir…</option>
                  <option v-for="f in listPrefsState.saved_filters" :key="f.name" :value="f.name">{{ f.name }}</option>
                </Select>
                <Button variant="secondary" size="icon" title="Guardar estos filtros como lista" aria-label="Guardar filtros" @click="saveCurrentFilter"><Bookmark class="h-4 w-4" /></Button>
                <Button v-if="savedFilterName" variant="secondary" size="icon" title="Borrar esta lista guardada" aria-label="Borrar lista guardada" @click="deleteSavedFilter"><Trash2 class="h-4 w-4" /></Button>
                <Button variant="secondary" size="icon" title="Columnas y orden" aria-label="Columnas y orden" @click="openColumnsDialog"><Columns3 class="h-4 w-4" /></Button>
              </div>
            </div>
          </div>
          <!-- Matriz 2, renglones 41 y 58: lector de códigos de barras y QR (etiqueta, tarjeta, QR del resultado,
               credencial del asegurado). Busca en todo el histórico. -->
          <div class="mt-3 max-w-xl"><ScanSearch @found="onScan" /></div>
          <!-- Estados obligatorios de la prueba (matriz 2, renglón 44): visibles y filtrables con un clic. -->
          <div class="mt-3 flex flex-wrap items-center gap-1.5" role="group" aria-label="Filtrar por estado de la prueba">
            <span class="mr-1 text-xs font-medium text-muted-foreground">Estado de la prueba:</span>
            <button
              type="button"
              :class="['rounded-md border px-2 py-0.5 text-xs', !filterForm.test_state ? 'border-primary bg-primary/10 text-primary' : 'border-border text-muted-foreground hover:bg-muted']"
              :aria-pressed="!filterForm.test_state"
              @click="filterForm.test_state = null; applyFilters()"
            >Todos</button>
            <button
              v-for="ts in catalogs.testStates || []"
              :key="ts.value"
              type="button"
              :data-test-state="ts.value"
              :class="['inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-xs', filterForm.test_state === ts.value ? 'border-primary bg-primary/10 text-primary' : 'border-border text-muted-foreground hover:bg-muted',
                (catalogs.myTestSteps || []).includes(ts.value) ? 'ring-1 ring-amber-400 ring-offset-1' : '']"
              :title="(catalogs.myTestSteps || []).includes(ts.value) ? 'Paso que te toca' : undefined"
              :aria-pressed="filterForm.test_state === ts.value"
              @click="filterForm.test_state = ts.value; applyFilters()"
            ><StageIcon :name="ts.icon" class="h-3 w-3" /> {{ ts.label }}</button>
          </div>
        </div>

        <!-- Cabecera de la tabla -->
        <div class="flex items-center justify-between border-b border-border px-4 py-3">
          <div class="flex items-center gap-2">
            <ClipboardList class="h-[18px] w-[18px] text-primary" />
            <h2 class="text-sm font-semibold text-foreground">{{ term('worklist.titulo_lista', 'Estudios en lista de trabajo') }}</h2>
          </div>
          <Button v-if="canCreateWorklist" variant="primary" size="sm" @click="openCreateDrawer">
            <Plus class="h-4 w-4" /> {{ term('worklist.nuevo_registro', 'Nuevo Registro') }}
          </Button>
        </div>

        <!-- Tabla densa -->
        <div class="overflow-x-auto">
          <table class="w-full border-collapse">
            <thead>
              <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                <th
                  v-for="col in visibleColumns"
                  :key="col.key"
                  :class="['select-none px-3 py-2 font-medium', col.sort ? 'cursor-pointer hover:text-foreground' : '', col.align === 'right' ? 'text-right' : col.align === 'center' ? 'text-center' : '']"
                  @click="col.sort && sortBy(col.key)"
                >{{ col.label }}<span class="text-primary">{{ sortArrow(col.key) }}</span></th>
                <th class="px-3 py-2 text-center font-medium">Acciones</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="studies.length === 0">
                <td :colspan="tableCols" class="px-3 py-10 text-center text-sm text-muted-foreground">
                  {{ term('worklist.sin_registros', 'No se encontraron estudios registrados para los filtros seleccionados.') }}
                </td>
              </tr>
              <template v-for="study in sortedStudies" :key="study.id">
                <tr
                  class="cursor-pointer border-b border-border/60 align-top transition-colors hover:bg-muted/50"
                  :class="{
                    'bg-muted/60': isRowExpanded(study.id),
                    'bg-teal-50/60 ring-1 ring-inset ring-teal-200': selectedStudy?.id === study.id,
                  }"
                  @click="selectStudy(study)"
                  @dblclick.stop="openStudyImages(study)"
                >
                  <template v-for="col in visibleColumns" :key="col.key">
                  <td v-if="col.key === 'id'" class="px-3 py-2.5 font-mono text-xs font-medium text-muted-foreground tabular-nums">#{{ study.id }}</td>
                  <td v-else-if="col.key === 'fecha'" class="px-3 py-2.5 font-mono text-xs text-muted-foreground tabular-nums">{{ formatDate(study.study_date) }}</td>
                  <td v-else-if="col.key === 'paciente'" class="px-3 py-2.5">
                    <!-- Matriz 2, renglón 42: tooltip con expediente, estudio y estado al pasar el ratón. -->
                    <div class="text-sm font-medium text-foreground" :data-tip="`Expediente ${study.patient_id} · estudio #${study.id} · ${study.test_state?.label || ''}${study.study_types?.length ? ' · ' + study.study_types.map((t) => t.name).join(', ') : ''}`">
                      {{ study.patient.first_name }} {{ study.patient.paternal_last_name }} {{ study.patient.maternal_last_name }}
                    </div>
                    <div class="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-muted-foreground">
                      <span class="inline-flex items-center gap-1"><Cake class="h-3 w-3" />{{ calculateAge(study.patient.birth_date) }} años</span>
                      <span class="inline-flex items-center gap-1"><User class="h-3 w-3" />{{ study.patient.gender }}</span>
                      <span class="inline-flex items-center gap-1"><Phone class="h-3 w-3" />{{ study.patient.phone_primary }}</span>
                    </div>
                    <div v-if="study.flags?.length" class="mt-1 flex flex-wrap gap-1">
                      <Badge v-for="f in study.flags" :key="f.code" :tone="f.tone" class="gap-1 px-1.5 text-[11px]"><Flag class="h-3 w-3" /> {{ f.label }}</Badge>
                    </div>
                  </td>
                  <td v-else-if="col.key === 'unidad'" class="px-3 py-2.5">
                    <Badge tone="teal">{{ study.branch.name }}</Badge>
                  </td>
                  <td v-else-if="col.key === 'convenio'" class="px-3 py-2.5">
                    <Badge tone="neutral">{{ study.payer.name }}</Badge>
                  </td>
                  <td v-else-if="col.key === 'procedimiento'" class="px-3 py-2.5">
                    <div class="flex max-w-[260px] flex-wrap gap-1">
                      <span
                        v-for="st in study.study_types"
                        :key="st.id"
                        class="inline-flex items-center rounded-md border border-border px-1.5 py-0.5 text-xs font-medium text-muted-foreground"
                      >{{ st.name }}</span>
                    </div>
                  </td>
                  <td v-else-if="col.key === 'total'" class="px-3 py-2.5 text-right font-mono text-sm font-medium text-foreground tabular-nums">
                    ${{ formatPrice(calculateStudyTotal(study)) }}
                  </td>
                  <td v-else-if="col.key === 'estado'" class="px-3 py-2.5 text-center">
                    <!-- Aprobado (11) o Retraso (5) = listo para entregar: clicable → entrega (mail/WhatsApp/persona) -->
                    <button
                      v-if="canDeliver && [11, 5].includes(study.status)"
                      type="button"
                      title="Entregar resultados (correo / WhatsApp / en persona)"
                      class="focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring rounded-md"
                      @click.stop="openDeliver(study)"
                    >
                      <Badge :tone="study.status === 5 ? 'rose' : 'amber'" class="cursor-pointer gap-1 hover:opacity-80">
                        <PackageCheck class="h-3 w-3" /> {{ study.status === 5 ? 'Retraso · entregar' : term('worklist.para_entrega', 'Para entrega') }}
                      </Badge>
                    </button>
                    <Badge v-else :tone="statusTone(study.status)">{{ getStatusLabel(study.status) }}</Badge>
                    <div v-if="study.delivered_to" class="mt-0.5 text-[11px] text-muted-foreground">
                      a {{ study.delivered_to }}
                    </div>
                  </td>
                  <td v-else-if="col.key === 'pago'" class="px-3 py-2.5 text-center">
                    <Badge :tone="pagoPill(study).tone">{{ pagoPill(study).label }}</Badge>
                    <Badge v-if="facturaPill(study)" tone="emerald" class="mt-1" :title="facturaPill(study).uuid">{{ facturaPill(study).label }}</Badge>
                  </td>
                  <td v-else-if="col.key === 'prueba'" class="px-3 py-2.5">
                    <Badge v-if="study.test_state" :tone="study.test_state.tone" class="gap-1 whitespace-nowrap"><StageIcon :name="study.test_state.icon" class="h-3 w-3" /> {{ study.test_state.label }}</Badge>
                  </td>
                  <td v-else-if="col.key === 'etapa'" class="px-3 py-2.5">
                    <Badge v-if="study.stage" :tone="study.stage.tone" class="gap-1 whitespace-nowrap"><StageIcon :name="study.stage.icon" class="h-3 w-3" /> {{ study.stage.label }}</Badge>
                  </td>
                  <td v-else-if="col.key === 'imagenes'" class="px-3 py-2.5 text-center">
                    <span
                      v-if="study.images_state"
                      :class="['inline-flex items-center gap-1 text-xs', imagesTone(study)]"
                      :title="study.images_state.label + (study.images_state.dicom_names?.length ? ': ' + study.images_state.dicom_names.join(', ') : '')"
                    >
                      <component :is="imagesIcon(study)" class="h-4 w-4" />
                      <span class="sr-only">{{ study.images_state.label }}</span>
                      <span v-if="study.images_state.count" class="font-mono tabular-nums">{{ study.images_state.count }}</span>
                    </span>
                    <StudyImagePreview v-if="study.images_state?.count" :study-id="study.id" />
                  </td>
                  <td v-else-if="col.key === 'sala'" class="px-3 py-2.5 text-xs text-muted-foreground">{{ study.equipment?.code || study.equipment?.name || '' }}</td>
                  <td v-else-if="col.key === 'tecnico'" class="px-3 py-2.5 text-xs text-muted-foreground">{{ study.technician?.name || '' }}</td>
                  <td v-else-if="col.key === 'radiologo'" class="px-3 py-2.5 text-xs text-muted-foreground">{{ study.radiologist?.name || '' }}</td>
                  </template>
                  <td class="px-3 py-2.5">
                    <div class="flex items-center justify-center gap-1">
                      <button
                        v-if="showMoney"
                        type="button"
                        @click.stop="toggleRow(study.id)"
                        :title="isRowExpanded(study.id) ? 'Contraer detalle' : 'Ver desglose financiero'"
                        :aria-expanded="isRowExpanded(study.id)"
                        class="flex h-8 w-8 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                      >
                        <ChevronUp v-if="isRowExpanded(study.id)" class="h-4 w-4" />
                        <ChevronDown v-else class="h-4 w-4" />
                      </button>
                      <!-- Reporte aprobado: imprimir o descargar el PDF en mostrador (paridad con el sistema anterior) -->
                      <button
                        v-if="canPrintReport(study)"
                        type="button"
                        title="Imprimir o descargar el reporte aprobado (PDF)"
                        aria-label="Imprimir reporte"
                        class="flex h-8 w-8 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        @click.stop="printReport(study)"
                      >
                        <FileText class="h-4 w-4" />
                      </button>
                      <template v-if="showMoney">
                      <Button
                        v-if="canCharge(study)"
                        variant="primary"
                        size="sm"
                        @click.stop="openCheckoutModal(study)"
                      >
                        <DollarSign class="h-3.5 w-3.5" /> Cobrar
                      </Button>
                      <Badge v-else-if="isStudyPaid(study)" tone="emerald" class="gap-1">
                        <CheckCircle2 class="h-3.5 w-3.5" /> Pagado
                      </Badge>
                      <!-- BX-25: cancelado no es «Sin caja» (esa leyenda es solo de las sedes sin módulo de caja) -->
                      <Badge v-else-if="study.status === 6" tone="neutral">Cancelado</Badge>
                      <Badge v-else tone="neutral" :title="term('worklist.sin_caja', 'La unidad de este estudio no tiene caja')">Sin caja</Badge>
                      </template>
                    </div>
                  </td>
                </tr>

                <!-- Fila expandida: desglose -->
                <tr v-if="showMoney && isRowExpanded(study.id)" class="border-b border-border bg-muted/40">
                  <td :colspan="tableCols" class="px-4 py-4">
                    <div class="grid grid-cols-1 gap-5 lg:grid-cols-12">
                      <!-- Desglose de costos -->
                      <div class="lg:col-span-7">
                        <div class="mb-2 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                          <Receipt class="h-4 w-4 text-primary" />
                          Desglose de costos y honorarios
                        </div>
                        <div class="overflow-hidden rounded-md border border-border bg-card">
                          <table class="w-full border-collapse">
                            <thead>
                              <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                                <th class="px-3 py-2 font-medium">{{ term('worklist.col_estudio', 'Estudio') }}</th>
                                <th class="px-3 py-2 text-right font-medium">Base s/IVA</th>
                                <th class="px-3 py-2 text-right font-medium">Hon. médico</th>
                                <th class="px-3 py-2 text-right font-medium">{{ term('worklist.hon_tecnico', 'Hon. técnico') }}</th>
                                <th class="px-3 py-2 text-right font-medium">Material</th>
                              </tr>
                            </thead>
                            <tbody>
                              <tr v-for="cost in study.costs" :key="cost.id" class="border-b border-border/60 last:border-0">
                                <td class="px-3 py-2 text-sm text-foreground">{{ cost.study_type.name }}</td>
                                <td class="px-3 py-2 text-right font-mono text-sm text-foreground tabular-nums">${{ formatPrice(cost.price) }}</td>
                                <td class="px-3 py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">${{ formatPrice(cost.doctor_fee) }}</td>
                                <td class="px-3 py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">${{ formatPrice(cost.technician_fee) }}</td>
                                <td class="px-3 py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">${{ formatPrice(cost.material_cost) }}</td>
                              </tr>
                              <tr class="border-t border-border bg-muted/40 font-semibold">
                                <td class="px-3 py-2 text-xs uppercase tracking-wide text-foreground">Total s/IVA</td>
                                <td class="px-3 py-2 text-right font-mono text-sm text-foreground tabular-nums">${{ formatPrice(calculateStudyTotal(study)) }}</td>
                                <td class="px-3 py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">${{ formatPrice(sumStudyField(study, 'doctor_fee')) }}</td>
                                <td class="px-3 py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">${{ formatPrice(sumStudyField(study, 'technician_fee')) }}</td>
                                <td class="px-3 py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">${{ formatPrice(sumStudyField(study, 'material_cost')) }}</td>
                              </tr>
                            </tbody>
                          </table>
                        </div>
                      </div>

                      <!-- Historial de pagos -->
                      <div class="lg:col-span-5">
                        <div class="mb-2 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                          <CreditCard class="h-4 w-4 text-primary" />
                          Historial de pagos registrados
                        </div>
                        <div
                          v-if="study.payments.length === 0"
                          class="rounded-md border border-border bg-card px-4 py-4 text-center text-xs text-muted-foreground"
                        >
                          {{ term('worklist.sin_pagos', 'No existen pagos vinculados a este estudio en base de datos.') }}
                        </div>
                        <div v-else class="space-y-2">
                          <div v-for="pay in study.payments" :key="pay.id" class="rounded-md border border-border bg-card p-3">
                            <div class="mb-1 flex items-center justify-between text-xs">
                              <span class="font-mono font-semibold text-foreground tabular-nums">PAGO #{{ pay.id }}</span>
                              <span class="font-mono text-muted-foreground tabular-nums">{{ formatDate(pay.created_at) }}</span>
                            </div>
                            <div class="grid grid-cols-2 gap-x-3 gap-y-0.5 text-xs">
                              <span class="text-muted-foreground">Forma de pago:
                                <span class="font-medium text-foreground">{{ methodLabel(pay.payment_method) }}</span>
                                <span v-if="pay.card_last4" class="font-mono tabular-nums"> ·•••• {{ pay.card_last4 }} {{ pay.card_bank }}</span>
                                <span v-else-if="pay.reference" class="font-mono tabular-nums"> · ref {{ pay.reference }}</span>
                              </span>
                              <span class="text-right text-muted-foreground">Subtotal: <span class="font-mono font-medium text-foreground tabular-nums">${{ formatPrice(pay.subtotal) }}</span></span>
                              <span class="text-muted-foreground">Folio: <span class="font-medium text-foreground">{{ pay.billing_folio || 'N/A' }}</span></span>
                              <span class="text-right text-muted-foreground">Descuento: <span class="font-mono font-medium text-foreground tabular-nums">${{ formatPrice(pay.discount_amount) }}</span></span>
                              <span class="text-muted-foreground">Recaudó: <span class="font-medium text-foreground">{{ pay.collected_by?.name ?? 'N/D' }}</span></span>
                              <span class="text-right font-semibold text-primary">Total c/IVA: <span class="font-mono tabular-nums">${{ formatPrice(pay.total) }}</span></span>
                            </div>
                            <!-- Nota de venta imprimible: folio consecutivo (se asigna al primer recibo en pagos migrados) -->
                            <div class="mt-2 flex items-center justify-between border-t border-border/60 pt-2">
                              <span class="text-xs text-muted-foreground">
                                Nota de venta (folio propio):
                                <span class="font-mono font-medium text-foreground tabular-nums">{{ pay.receipt_folio ?? 'se asigna al imprimir (pago migrado)' }}</span>
                              </span>
                              <Button variant="secondary" size="sm" @click="openReceipt(pay.id)">
                                <Printer class="h-3.5 w-3.5" /> Recibo
                              </Button>
                            </div>
                          </div>
                        </div>
                        <div v-if="study.notes" class="mt-3 text-xs">
                          <span class="font-medium text-foreground">Notas clínicas:</span>
                          <span class="ml-1 italic text-muted-foreground">"{{ study.notes }}"</span>
                        </div>
                      </div>
                    </div>
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>
      </Card>

      <!-- PANEL DERECHO DE RECEPCIÓN (paridad v1): Información / Solicitud / Cobro -->
      <Card v-if="selectedStudy" class="fixed right-3 top-20 bottom-3 z-40 flex w-[34rem] max-w-[calc(100vw-1.5rem)] flex-col overflow-y-auto shadow-2xl">
        <!-- Cabecera del panel -->
        <div class="flex items-center justify-between border-b border-border px-4 py-3">
          <div class="min-w-0">
            <div class="text-xs font-medium uppercase tracking-wide text-muted-foreground">
              {{ term('worklist.seleccionado', 'Estudio seleccionado') }} · <span class="font-mono tabular-nums">#{{ selectedStudy.id }}</span>
            </div>
            <div class="truncate text-sm font-semibold text-foreground">
              {{ selectedStudy.patient.first_name }} {{ selectedStudy.patient.paternal_last_name }} {{ selectedStudy.patient.maternal_last_name }}
            </div>
          </div>
          <button
            type="button"
            class="rounded-md p-1.5 text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            aria-label="Cerrar panel"
            @click="closePanel"
          >
            <X class="h-4 w-4" />
          </button>
        </div>

        <!-- Tabs -->
        <div class="flex border-b border-border">
          <button
            v-for="t in panelTabs"
            :key="t.key"
            type="button"
            :class="['flex flex-1 items-center justify-center gap-1.5 px-2 py-2.5 text-xs font-medium transition-colors',
              panelTab === t.key
                ? 'border-b-2 border-primary text-primary'
                : 'text-muted-foreground hover:text-foreground']"
            @click="panelTab = t.key"
          >
            <component :is="t.icon" class="h-3.5 w-3.5" /> {{ t.label }}
          </button>
        </div>

        <CardContent class="space-y-4">
          <!-- Borrador recuperable (autoguardado) -->
          <div
            v-if="panelDraft.restoreAvailable.value"
            class="flex items-center justify-between gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-700"
          >
            <span class="flex items-center gap-1.5"><History class="h-3.5 w-3.5" /> Hay cambios sin guardar.</span>
            <span class="flex gap-2">
              <button type="button" class="font-medium underline" @click="panelDraft.restore()">Recuperar</button>
              <button type="button" class="text-amber-600/80" @click="panelDraft.discard()">Descartar</button>
            </span>
          </div>

          <!-- Hemodiálisis (BM-20): sin portal de pacientes ni sobre/CD; solo se imprime la nota cerrada. -->
          <div v-if="hemodialysis && [11, 5, 4].includes(selectedStudy.status) && canPrintReport(selectedStudy)" class="rounded-md border border-emerald-200 bg-emerald-50/60 p-3">
            <p class="mb-2 flex items-center gap-1.5 text-xs font-semibold text-emerald-800">
              <PackageCheck class="h-3.5 w-3.5" /> Nota de la sesión
            </p>
            <Button variant="secondary" size="sm" @click="printReport(selectedStudy)">
              <FileText class="h-4 w-4" /> Imprimir nota
            </Button>
          </div>

          <!-- Envío de la interpretación firmada (recepción la manda manual por correo/WhatsApp) -->
          <div v-if="!hemodialysis && [11, 5, 4].includes(selectedStudy.status)" class="rounded-md border border-emerald-200 bg-emerald-50/60 p-3">
            <p class="mb-2 flex items-center gap-1.5 text-xs font-semibold text-emerald-800">
              <PackageCheck class="h-3.5 w-3.5" />
              {{ selectedStudy.status === 4 ? 'Resultados entregados · reenviar' : 'Enviar resultados al paciente' }}
            </p>
            <div class="flex flex-wrap gap-2">
              <Button v-if="canPrintReport(selectedStudy)" variant="secondary" size="sm" @click="printReport(selectedStudy)">
                <FileText class="h-4 w-4" /> Imprimir reporte
              </Button>
              <!-- PA-08: etiqueta del sobre y carátula del CD (como en el sistema anterior) -->
              <Button v-if="canPrintReport(selectedStudy)" variant="secondary" size="sm" @click="printLabel(selectedStudy, 'etiqueta-sobre')">
                <Printer class="h-4 w-4" /> Etiqueta sobre
              </Button>
              <Button v-if="canPrintReport(selectedStudy)" variant="secondary" size="sm" @click="printLabel(selectedStudy, 'caratula-cd')">
                <Printer class="h-4 w-4" /> Carátula CD
              </Button>
              <Button v-if="canDeliver && branchHasPortal(selectedStudy)" variant="secondary" size="sm" :disabled="delivering" @click="sendSelectedByEmail">
                <Mail class="h-4 w-4" /> Enviar por correo
              </Button>
              <Button v-if="canDeliver && branchHasPortal(selectedStudy)" variant="secondary" size="sm" :disabled="delivering" @click="sendSelectedByWhatsApp">
                <MessageCircle class="h-4 w-4" /> WhatsApp
              </Button>
              <Button
                v-if="canDeliver && selectedStudy.doctor?.email"
                variant="secondary" size="sm" :disabled="delivering"
                :title="`Enviar el reporte a ${selectedStudy.doctor.email}`"
                @click="sendSelectedToDoctor"
              >
                <Mail class="h-4 w-4" /> Correo al médico
              </Button>
            </div>
            <p v-if="branchHasPortal(selectedStudy)" class="mt-1.5 text-[11px] text-emerald-700/80">Envía el enlace seguro de la interpretación firmada.</p>
          </div>

          <!-- TAB: INFORMACIÓN (verificación de recepción + GUARDAR) -->
          <template v-if="panelTab === 'info'">
            <div
              v-if="selectedStudy.status === 8 && !worklistReadOnly"
              class="rounded-md border border-sky-200 bg-sky-50 px-3 py-2 text-xs text-sky-700"
            >
              Cita <span class="font-semibold">Agendada</span>: al GUARDAR confirmas que el paciente
              <span class="font-semibold">{{ term('worklist.esta_en', 'está en el edificio') }}</span> y {{ term('worklist.el_estudio', 'el estudio') }} pasa a "En proceso".
            </div>

            <!-- Paridad con el viejo: lo registrado o cobrado solo lo modifica el Administrador -->
            <div
              v-if="worklistReadOnly"
              class="flex items-start gap-1.5 rounded-md border border-border bg-muted/50 px-3 py-2 text-xs text-muted-foreground"
            >
              <Lock class="mt-0.5 h-3.5 w-3.5 shrink-0" />
              <span>Solo consulta: la Lista de trabajo la operan Recepción y el Administrador.</span>
            </div>
            <div
              v-else-if="panelLocked"
              class="flex items-start gap-1.5 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800"
            >
              <Lock class="mt-0.5 h-3.5 w-3.5 shrink-0" />
              <span>
                {{ term('worklist.estudio', 'Estudio') }} ya <span class="font-semibold">{{ term('worklist.registrado_cobrado', 'registrado o cobrado') }}</span>: fecha, convenio,
                {{ term('worklist.doctor_envia_min', 'médico que envía') }}, servicios y notas solo los cambia el Administrador.
                Puedes cambiar {{ term('worklist.asignables', 'el técnico y el médico que interpreta') }}.
              </span>
            </div>

            <div class="space-y-3">
              <div>
                <Label class="mb-1 block text-xs">{{ term('worklist.fecha', 'Fecha del estudio') }}</Label>
                <Input v-model="panelForm.study_date" type="datetime-local" :disabled="panelLocked" />
              </div>
              <div>
                <Label class="mb-1 block text-xs">Dependencia / Convenio</Label>
                <Select v-model="panelForm.payer_id" :disabled="panelLocked">
                  <option v-for="p in catalogs.payers" :key="p.id" :value="p.id">{{ p.name }}</option>
                </Select>
              </div>
              <div>
                <Label class="mb-1 block text-xs">{{ term('worklist.doctor_envia', 'Doctor que envía') }}</Label>
                <!-- La lista de médicos llega diferida: al llegar, el select se vuelve a montar y muestra el elegido. -->
                <Select :key="lookups.doctors.length" v-model="panelForm.doctor_id" :disabled="panelLocked">
                  <option :value="null">Sin asignar</option>
                  <option v-for="d in lookups.doctors" :key="d.id" :value="d.id">{{ d.name }}</option>
                </Select>
              </div>
              <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div>
                  <Label class="mb-1 block text-xs">{{ term('worklist.tecnico', 'Técnico') }}</Label>
                  <Select v-model="panelForm.technician_id" :disabled="worklistReadOnly">
                    <option :value="null">Seleccione</option>
                    <option v-for="t in catalogs.technicians" :key="t.id" :value="t.id">{{ t.name }}</option>
                  </Select>
                </div>
                <div>
                  <Label class="mb-1 block text-xs">{{ term('worklist.medico_interpreta', 'Médico que interpreta') }}</Label>
                  <Select v-model="panelForm.radiologist_id" :disabled="worklistReadOnly">
                    <option :value="null">Seleccione</option>
                    <option v-for="r in catalogs.radiologists" :key="r.id" :value="r.id">{{ r.name }}</option>
                  </Select>
                </div>
              </div>
              <div>
                <Label class="mb-1 block text-xs">{{ term('worklist.estudios_a_realizar', 'Estudio(s) a realizar') }}</Label>
                <!-- Misma UX que la agenda: escribir → filtrar con precio (Meili/Scout) -->
                <div v-if="!panelLocked" class="relative">
                  <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                  <Input v-model="panelStudyQuery" class="pl-9" :placeholder="term('worklist.buscar_estudios', 'Escriba para buscar estudios…')" />
                </div>
                <div v-if="!panelLocked && panelStudyResults.length" class="mt-1 max-h-40 overflow-y-auto rounded-md border border-border">
                  <button
                    v-for="st in panelStudyResults"
                    :key="st.id"
                    type="button"
                    class="flex w-full items-center justify-between gap-2 px-3 py-1.5 text-left text-sm text-foreground transition-colors hover:bg-muted focus-visible:bg-muted focus-visible:outline-none"
                    @click="addPanelStudy(st)"
                  >
                    <span>{{ st.name }} <span class="text-xs text-muted-foreground">{{ st.modalityCode }}</span></span>
                    <span v-if="showMoney" class="font-mono text-xs tabular-nums text-muted-foreground">
                      {{ st.price != null ? '$' + formatPrice(st.price) : 's/precio' }}
                    </span>
                  </button>
                </div>
                <p v-else-if="!panelLocked && panelStudyQuery.length >= 2" class="mt-1 text-xs text-muted-foreground">Sin coincidencias.</p>

                <!-- Seleccionados -->
                <div v-if="panelSelectedStudies.length" class="mt-2 space-y-1">
                  <div
                    v-for="st in panelSelectedStudies"
                    :key="st.id"
                    class="flex items-center justify-between gap-2 rounded-md border border-teal-100 bg-teal-50/60 px-3 py-1.5 text-sm text-teal-800"
                  >
                    <span>{{ st.name }}</span>
                    <span class="flex items-center gap-2">
                      <span v-if="showMoney" class="font-mono text-xs tabular-nums">${{ formatPrice(st.price) }}</span>
                      <button v-if="!panelLocked" type="button" class="rounded p-0.5 text-teal-600 hover:bg-teal-100" @click="removePanelStudy(st.id)">
                        <X class="h-3.5 w-3.5" />
                      </button>
                    </span>
                  </div>
                </div>
                <p v-if="showMoney" class="mt-1 text-right text-xs text-muted-foreground">
                  Subtotal s/IVA:
                  <span class="font-mono font-semibold tabular-nums text-foreground">${{ formatPrice(panelSubtotal) }}</span>
                </p>
              </div>
              <div>
                <Label class="mb-1 block text-xs">Notas / indicaciones</Label>
                <textarea
                  v-model="panelForm.notes"
                  :disabled="panelLocked"
                  rows="2"
                  class="w-full rounded-md border border-input bg-card px-3 py-2 text-sm text-foreground placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                ></textarea>
              </div>

              <Button v-if="!worklistReadOnly" variant="primary" class="w-full" :disabled="panelSaving" @click="savePanel">
                <Save class="h-4 w-4" />
                {{ panelSaving ? 'Guardando…' : (selectedStudy.status === 8 ? term('worklist.guardar_llegada', 'Guardar · paciente en el edificio') : 'Guardar') }}
              </Button>
            </div>
          </template>

          <!-- TAB: SOLICITUD DE ESTUDIOS (desglose de costos, solo lectura) -->
          <template v-else-if="panelTab === 'solicitud'">
            <div class="space-y-2">
              <div
                v-for="cost in selectedStudy.costs"
                :key="cost.id"
                class="rounded-md border border-border bg-card p-3 text-sm"
              >
                <div class="flex items-center justify-between">
                  <span class="font-medium text-foreground">{{ cost.study_type.name }}</span>
                  <span v-if="showMoney" class="font-mono tabular-nums text-foreground">${{ formatPrice(cost.price) }}</span>
                </div>
                <div v-if="showMoney" class="mt-1 grid grid-cols-3 gap-1 text-xs text-muted-foreground">
                  <span>Hon. méd: <span class="font-mono tabular-nums">${{ formatPrice(cost.doctor_fee) }}</span></span>
                  <span>Hon. téc: <span class="font-mono tabular-nums">${{ formatPrice(cost.technician_fee) }}</span></span>
                  <span>Material: <span class="font-mono tabular-nums">${{ formatPrice(cost.material_cost) }}</span></span>
                </div>
              </div>
              <div v-if="showMoney" class="flex items-center justify-between rounded-md border border-teal-200 bg-teal-50 px-3 py-2">
                <span class="text-xs font-semibold uppercase tracking-wide text-teal-700">Total s/IVA</span>
                <span class="font-mono text-lg font-semibold tabular-nums text-teal-700">${{ formatPrice(calculateStudyTotal(selectedStudy)) }}</span>
              </div>

              <!-- Orden de solicitud adjunta (queda en el expediente del paciente) -->
              <div class="space-y-2 rounded-md border border-border p-3">
                <div class="flex items-center gap-1.5 text-xs font-medium uppercase tracking-wide text-muted-foreground">
                  <Paperclip class="h-3.5 w-3.5" /> Orden de solicitud
                </div>
                <div v-if="!(selectedStudy.request_files || []).length" class="text-xs text-muted-foreground">Sin archivos adjuntos.</div>
                <div
                  v-for="f in selectedStudy.request_files || []" :key="f.id"
                  class="flex items-center justify-between gap-2 rounded-md bg-muted/40 px-2.5 py-1.5 text-xs"
                >
                  <a :href="`/request-files/${f.id}`" target="_blank" class="truncate font-medium text-primary hover:underline">{{ f.title }}</a>
                  <span class="flex shrink-0 items-center gap-2 text-muted-foreground">
                    <span class="font-mono tabular-nums">{{ Math.max(1, Math.round((f.size || 0) / 1024)) }} KB</span>
                    <button
                      v-if="$page.props.auth.can.eliminar" type="button" title="Eliminar adjunto"
                      class="rounded p-0.5 transition-colors hover:bg-muted hover:text-rose-600"
                      @click="deleteRequestFile(f)"
                    ><Trash2 class="h-3.5 w-3.5" /></button>
                  </span>
                </div>
                <div v-if="viewCan('menu.worklist', 'crear')" class="flex items-center gap-2">
                  <input
                    ref="requestFileInput" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp"
                    class="min-w-0 flex-1 text-xs text-muted-foreground file:mr-2 file:rounded-md file:border file:border-border file:bg-card file:px-2 file:py-1 file:text-xs file:text-foreground"
                    @change="(e) => requestFile = e.target.files?.[0] ?? null"
                  />
                  <Button variant="secondary" size="sm" :disabled="!requestFile || uploadingRequestFile" @click="uploadRequestFile">
                    <Upload class="h-3.5 w-3.5" /> {{ uploadingRequestFile ? 'Subiendo…' : 'Adjuntar' }}
                  </Button>
                </div>
                <p class="text-[11px] text-muted-foreground">PDF o imagen, hasta 25 MB (orden médica, pase de aseguradora, envío).</p>
              </div>
            </div>
          </template>

          <!-- TAB: SALA (flujo del estudio: etapa, protocolo, notas, banderas e imágenes) -->
          <template v-else-if="panelTab === 'flujo'">
            <StudyFlowPanel :study-id="selectedStudy.id" :read-only="worklistReadOnly" @changed="reloadStudies" />
          </template>

          <!-- TAB: COBRO (estado de pago + POS) -->
          <template v-else-if="showMoney">
            <div class="space-y-3">
              <div class="flex items-center justify-between">
                <span class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Estado del pago</span>
                <Badge :tone="pagoPill(selectedStudy).tone">{{ pagoPill(selectedStudy).label }}</Badge>
              </div>
              <div
                v-if="selectedStudy.payments.length === 0"
                class="rounded-md border border-border bg-muted/40 px-3 py-3 text-center text-xs text-muted-foreground"
              >
                Sin pagos registrados.
              </div>
              <div v-else class="space-y-2">
                <div v-for="pay in selectedStudy.payments" :key="pay.id" class="rounded-md border border-border bg-card p-3 text-xs">
                  <div class="flex items-center justify-between">
                    <span class="font-mono font-semibold tabular-nums text-foreground">PAGO #{{ pay.id }}</span>
                    <span class="font-mono font-semibold tabular-nums text-primary">${{ formatPrice(pay.total) }}</span>
                  </div>
                  <div class="mt-0.5 text-muted-foreground">
                    {{ formatDate(pay.created_at) }} · {{ methodLabel(pay.payment_method) }}
                    <span v-if="pay.card_last4" class="font-mono tabular-nums">·•••• {{ pay.card_last4 }}</span>
                  </div>
                  <div v-if="pay.change_given != null" class="mt-0.5 text-muted-foreground">
                    Recibí ${{ formatPrice(pay.amount_tendered) }} · Cambio
                    <span class="font-medium text-foreground">${{ formatPrice(pay.change_given) }}</span>
                  </div>
                  <div class="mt-2 flex justify-end border-t border-border/60 pt-2">
                    <Button variant="secondary" size="sm" @click="openReceipt(pay.id)">
                      <Printer class="h-3.5 w-3.5" /> Ver recibo
                    </Button>
                  </div>
                </div>
              </div>
              <Button
                v-if="canCharge(selectedStudy)"
                variant="primary"
                class="w-full"
                @click="openCheckoutModal(selectedStudy)"
              >
                <DollarSign class="h-4 w-4" /> Cobrar ahora
              </Button>
              <Button
                v-if="isStudyPaid(selectedStudy) && $page.props.auth.can.facturar"
                variant="secondary"
                class="w-full"
                @click="openFactura(selectedStudy)"
              >
                <Receipt class="h-4 w-4" /> Facturar (CFDI)
              </Button>
            </div>
          </template>
        </CardContent>
      </Card>
      </div>
    </div>

    <!-- DRAWER: ALTA DE NUEVO ESTUDIO -->
    <Dialog
      v-model:open="createDrawer"
      variant="drawer"
      :title="term('worklist.registrar_nuevo', 'Registrar nuevo estudio')"
      :description="term('worklist.registrar_desc', 'Alta de paciente y orden de estudios')"
    >
      <!-- Cabecera del drawer (slate-900) -->
      <div class="flex h-16 shrink-0 items-center gap-2 bg-nav px-5 text-white">
        <FilePlus class="h-[18px] w-[18px] text-teal-400" />
        <h2 class="text-sm font-semibold">{{ term('worklist.registrar_nuevo', 'Registrar nuevo estudio') }}</h2>
      </div>

      <form class="flex min-h-0 flex-1 flex-col" @submit.prevent="submitCreateStudy">
        <div class="min-h-0 flex-1 space-y-5 overflow-y-auto p-5">
          <!-- 1. Paciente -->
          <div>
            <div class="mb-3 flex items-center justify-between">
              <span class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Información del paciente</span>
              <div class="inline-flex rounded-md border border-border p-0.5">
                <button
                  type="button"
                  @click="patientSearchMode = true; anonMode = false"
                  :class="cn('rounded px-3 py-1 text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                    patientSearchMode && !anonMode ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted')"
                >Buscar existente</button>
                <button
                  type="button"
                  @click="patientSearchMode = false; anonMode = false"
                  :class="cn('rounded px-3 py-1 text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                    !patientSearchMode && !anonMode ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted')"
                >Nuevo paciente</button>
                <button
                  type="button"
                  @click="anonMode = true"
                  :class="cn('rounded px-3 py-1 text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                    anonMode ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted')"
                >Urgencia sin identificar</button>
              </div>
            </div>

            <!-- Modo urgencias: paciente no identificado (cédula 100) -->
            <div v-if="anonMode" class="grid grid-cols-1 gap-3 rounded-md border border-amber-200 bg-amber-50/60 p-4 sm:grid-cols-3">
              <p class="text-xs text-amber-800 sm:col-span-3">
                Se registra con un expediente temporal «NO IDENTIFICADO URG-número» y prioridad urgente. Cuando se sepa quién es, se unifica
                con su expediente desde Pacientes (la unificación conserva el alias y se puede revertir).
              </p>
              <div>
                <Label for="anon-age" class="mb-1 block text-xs">Edad estimada*</Label>
                <Input id="anon-age" v-model="createStudyForm.estimated_age" type="number" min="0" max="120" required />
              </div>
              <div>
                <Label for="anon-gender" class="mb-1 block text-xs">Sexo</Label>
                <Select id="anon-gender" v-model="createStudyForm.gender">
                  <option value="M">M</option>
                  <option value="F">F</option>
                  <option value="Otro">Sin determinar</option>
                </Select>
              </div>
            </div>

            <!-- Modo A: buscar paciente existente -->
            <div v-else-if="patientSearchMode" class="rounded-md border border-border bg-muted/40 p-4">
              <Label for="patient-search" class="mb-1 block text-xs">Buscar paciente</Label>
              <div class="relative">
                <UserSearch class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                <Input
                  id="patient-search"
                  v-model="patientSearchQuery"
                  class="pl-9"
                  placeholder="Escriba nombre o teléfono…"
                  autocomplete="off"
                  @focus="patientListOpen = true"
                  @input="patientListOpen = true"
                  @keydown.esc="patientListOpen = false"
                />
                <!-- Lista de resultados -->
                <ul
                  v-if="patientListOpen && patientAutocompleteList.length"
                  class="absolute z-20 mt-1 max-h-56 w-full overflow-y-auto rounded-md border border-border bg-card py-1 shadow-[0_8px_24px_rgba(15,23,42,0.12)]"
                >
                  <li v-for="p in patientAutocompleteList" :key="p.id">
                    <button
                      type="button"
                      @click="selectPatientFromList(p)"
                      class="flex w-full items-center px-3 py-1.5 text-left text-sm text-foreground transition-colors hover:bg-muted focus-visible:bg-muted focus-visible:outline-none"
                    >{{ p.label }}</button>
                  </li>
                </ul>
                <p
                  v-else-if="patientListOpen && patientSearchQuery.length >= 2"
                  class="absolute z-20 mt-1 w-full rounded-md border border-border bg-card px-3 py-2 text-xs text-muted-foreground shadow-[0_8px_24px_rgba(15,23,42,0.12)]"
                >Sin coincidencias.</p>
              </div>

              <div v-if="selectedPatientObj" class="mt-3 grid grid-cols-2 gap-x-3 gap-y-1 text-xs">
                <span class="text-muted-foreground">Nombre: <span class="font-medium text-foreground">{{ selectedPatientObj.first_name }} {{ selectedPatientObj.paternal_last_name }}</span></span>
                <span class="text-muted-foreground">Teléfono: <span class="font-medium text-foreground">{{ selectedPatientObj.phone_primary }}</span></span>
                <span class="col-span-2 text-muted-foreground">Dirección: <span class="font-medium text-foreground">{{ selectedPatientObj.address || 'N/A' }}</span></span>
              </div>
            </div>

            <!-- Modo B: nuevo paciente -->
            <div v-else class="grid grid-cols-1 gap-3 rounded-md border border-border bg-muted/40 p-4 sm:grid-cols-3">
              <!-- Captura por foto de identificación (IA) -->
              <div class="sm:col-span-3 flex flex-wrap items-center gap-3 rounded-md border border-dashed border-border bg-background/60 p-3">
                <input ref="idFileInput" type="file" accept="image/*" capture="environment" class="hidden" @change="onIdFileSelected" />
                <Button type="button" variant="secondary" :disabled="scanState.loading" @click="triggerIdScan">
                  <Loader2 v-if="scanState.loading" class="h-4 w-4 animate-spin" />
                  <Camera v-else class="h-4 w-4" />
                  {{ scanState.loading ? 'Leyendo identificación…' : 'Escanear identificación (IA)' }}
                </Button>
                <span class="text-xs text-muted-foreground">Toma o sube una foto del INE/IFE/credencial y la IA rellena los datos.</span>
                <p v-if="scanState.error" class="w-full text-xs text-rose-600">{{ scanState.error }}</p>
                <p v-else-if="scanState.result" class="w-full text-xs text-emerald-600">
                  Datos prellenados desde {{ scanState.result.document_type }}. Revisa y corrige antes de guardar.
                </p>
              </div>
              <div>
                <Label for="np-first" class="mb-1 block text-xs">Nombre(s)*</Label>
                <Input id="np-first" v-model="createStudyForm.first_name" required />
              </div>
              <div>
                <Label for="np-pat" class="mb-1 block text-xs">Ape. paterno*</Label>
                <Input id="np-pat" v-model="createStudyForm.paternal_last_name" required />
              </div>
              <div>
                <Label for="np-mat" class="mb-1 block text-xs">Ape. materno</Label>
                <Input id="np-mat" v-model="createStudyForm.maternal_last_name" />
              </div>
              <div class="sm:col-span-1">
                <Label for="np-gender" class="mb-1 block text-xs">Género*</Label>
                <Select id="np-gender" v-model="createStudyForm.gender" required>
                  <option value="M">M</option>
                  <option value="F">F</option>
                </Select>
              </div>
              <div class="sm:col-span-2">
                <Label for="np-birth" class="mb-1 block text-xs">Fecha nacimiento*</Label>
                <Input id="np-birth" v-model="createStudyForm.birth_date" type="date" required />
              </div>
              <div class="sm:col-span-1">
                <Label for="np-phone" class="mb-1 block text-xs">Teléfono primario*</Label>
                <Input id="np-phone" v-model="createStudyForm.phone_primary" required />
              </div>
              <div class="sm:col-span-2">
                <Label for="np-email" class="mb-1 block text-xs">Correo electrónico</Label>
                <Input id="np-email" v-model="createStudyForm.email" type="email" />
              </div>
              <div class="sm:col-span-3">
                <Label for="np-addr" class="mb-1 block text-xs">Dirección completa</Label>
                <Input id="np-addr" v-model="createStudyForm.address" />
              </div>
            </div>
          </div>

          <!-- 2. Orden de estudios -->
          <div>
            <div class="mb-3 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Información de la orden</div>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <div>
                <Label for="os-branch" class="mb-1 block text-xs">Unidad de atención*</Label>
                <Select
                  id="os-branch"
                  v-model="createStudyForm.branch_id"
                  required
                  :disabled="$page.props.auth?.user?.role !== 1 && !!$page.props.auth?.user?.branch_id"
                >
                  <option v-for="b in catalogs.branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                </Select>
              </div>
              <div>
                <Label for="os-payer" class="mb-1 block text-xs">Convenio / aseguradora*</Label>
                <Select id="os-payer" v-model="createStudyForm.payer_id" required @update:model-value="onPayerChanged">
                  <option v-for="p in catalogs.payers" :key="p.id" :value="p.id">{{ p.name }}</option>
                </Select>
              </div>

              <!-- Médico solicitante (autocomplete) -->
              <div class="sm:col-span-2">
                <Label for="os-doctor" class="mb-1 block text-xs">Médico solicitante</Label>
                <div class="relative">
                  <Stethoscope class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                  <Input
                    id="os-doctor"
                    v-model="doctorSearchQuery"
                    class="pl-9"
                    placeholder="Escriba para buscar o registrar nuevo…"
                    autocomplete="off"
                    @focus="doctorListOpen = true"
                    @input="doctorListOpen = true"
                    @keydown.esc="doctorListOpen = false"
                  />
                  <ul
                    v-if="doctorListOpen && doctorAutocompleteList.length"
                    class="absolute z-20 mt-1 max-h-56 w-full overflow-y-auto rounded-md border border-border bg-card py-1 shadow-[0_8px_24px_rgba(15,23,42,0.12)]"
                  >
                    <li v-for="d in doctorAutocompleteList" :key="d.id">
                      <button
                        type="button"
                        @click="selectDoctorFromList(d)"
                        class="flex w-full items-center px-3 py-1.5 text-left text-sm text-foreground transition-colors hover:bg-muted focus-visible:bg-muted focus-visible:outline-none"
                      >{{ d.label }}</button>
                    </li>
                  </ul>
                </div>
                <!-- Registro de médico nuevo por texto libre -->
                <div v-if="!selectedDoctorObj" class="mt-2">
                  <Input
                    v-model="createStudyForm.doctor_name"
                    placeholder="Ej. Dr. Juan Pérez (médico nuevo)"
                  />
                  <p class="mt-1 text-xs text-muted-foreground">
                    Si no selecciona un médico existente, escriba el nombre aquí para registrarlo automáticamente.
                  </p>
                </div>
              </div>

              <!-- Estudios a realizar: misma UX que la agenda (escribir → filtrar con precio) -->
              <div class="sm:col-span-2">
                <Label class="mb-1 block text-xs">{{ term('worklist.estudios_a_realizar', 'Estudios a realizar (uno o varios)') }}*</Label>
                <div class="relative">
                  <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                  <Input v-model="createStudyQuery" class="pl-9" :placeholder="term('worklist.buscar_estudios', 'Escriba para buscar estudios (ej. tomografía)…')" />
                </div>
                <div v-if="createStudyResults.length" class="mt-1 max-h-44 overflow-y-auto rounded-md border border-border bg-card">
                  <button
                    v-for="st in createStudyResults"
                    :key="st.id"
                    type="button"
                    class="flex w-full items-center justify-between gap-2 px-3 py-1.5 text-left text-sm text-foreground transition-colors hover:bg-muted focus-visible:bg-muted focus-visible:outline-none"
                    @click="addCreateStudy(st)"
                  >
                    <span>{{ st.name }} <span class="text-xs text-muted-foreground">{{ st.modalityCode }}</span></span>
                    <span v-if="showMoney" class="font-mono text-xs tabular-nums text-muted-foreground">
                      {{ st.price != null ? '$' + formatPrice(st.price) : 's/precio' }}
                    </span>
                  </button>
                </div>
                <p v-else-if="createStudyQuery.length >= 2" class="mt-1 text-xs text-muted-foreground">Sin coincidencias.</p>

                <!-- Seleccionados (con precio del convenio elegido) -->
                <div v-if="createStudyForm.study_type_ids.length" class="mt-2 space-y-1">
                  <div
                    v-for="id in createStudyForm.study_type_ids"
                    :key="id"
                    class="flex items-center justify-between gap-2 rounded-md border border-teal-100 bg-teal-50/60 px-3 py-1.5 text-sm text-teal-800"
                  >
                    <span>{{ studyTypeName(id) }}</span>
                    <span class="flex items-center gap-2">
                      <span v-if="showMoney" class="font-mono text-xs tabular-nums">${{ formatPrice(getStudyTypePrice(id, createStudyForm.payer_id)) }}</span>
                      <button type="button" @click="removeStudyType(id)" class="rounded p-0.5 text-teal-600 hover:bg-teal-100" aria-label="Quitar">
                        <X class="h-3.5 w-3.5" />
                      </button>
                    </span>
                  </div>
                </div>
              </div>

              <div class="sm:col-span-2">
                <Label for="os-reason" class="mb-1 block text-xs">Causa / a quién corresponda</Label>
                <Input id="os-reason" v-model="createStudyForm.placeholder_reason" placeholder="Ej. A QUIEN CORRESPONDA…" />
              </div>

              <div class="sm:col-span-2">
                <label class="inline-flex cursor-pointer items-center gap-2 text-xs font-medium text-foreground">
                  <input v-model="createStudyForm.urgent" type="checkbox" class="h-4 w-4 accent-teal-600" />
                  Urgente (bandera visible en las listas)
                </label>
              </div>

              <div class="sm:col-span-2">
                <Label for="os-notes" class="mb-1 block text-xs">Notas clínicas / indicaciones</Label>
                <textarea
                  id="os-notes"
                  v-model="createStudyForm.notes"
                  rows="2"
                  class="w-full rounded-md border border-input bg-card px-3 py-2 text-sm text-foreground placeholder:text-muted-foreground transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                ></textarea>
              </div>
            </div>

            <!-- Preview subtotal -->
            <div v-if="showMoney" class="mt-4 flex items-center justify-between rounded-md border border-teal-200 bg-teal-50 px-4 py-3">
              <span class="text-xs font-semibold uppercase tracking-wide text-teal-700">Subtotal estimado (s/IVA)</span>
              <span class="font-mono text-2xl font-semibold text-teal-700 tabular-nums">${{ formatPrice(computedClientSubtotal) }}</span>
            </div>
          </div>
        </div>

        <!-- Acciones del drawer (footer fijo) -->
        <div class="flex shrink-0 gap-3 border-t border-border bg-card p-4">
          <Button type="button" variant="secondary" class="flex-1" @click="createDrawer = false">Cancelar</Button>
          <Button type="submit" variant="primary" class="flex-1" :disabled="savingStudy">
            {{ savingStudy ? 'Registrando…' : 'Registrar' }}
          </Button>
        </div>
      </form>
    </Dialog>

    <!-- DIALOG: COBRO POS -->
    <Dialog
      v-model:open="checkoutDialog"
      variant="modal"
      :title="term('worklist.pos_titulo', 'Punto de venta: cobro de estudios')"
      :description="term('worklist.pos_desc', 'Cobro POS del estudio')"
    >
      <template v-if="checkoutStudy">
        <!-- Cabecera POS (teal) -->
        <div class="flex h-14 shrink-0 items-center gap-2 rounded-t-lg bg-nav px-5 text-white">
          <CashRegister class="h-[18px] w-[18px] text-teal-400" />
          <h2 class="text-sm font-semibold">Punto de venta (POS) · Cobro</h2>
        </div>

        <div class="min-h-0 flex-1 space-y-4 overflow-y-auto p-5">
          <!-- Rechazo del servidor (la autoridad del cobro): visible dentro del POS -->
          <div v-if="$page.props.errors.error" class="flex items-start gap-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
            <AlertTriangle class="mt-0.5 h-3.5 w-3.5 shrink-0" /> {{ $page.props.errors.error }}
          </div>
          <!-- Resumen -->
          <div>
            <div class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Orden #{{ checkoutStudy.id }}</div>
            <div class="text-base font-semibold text-foreground">{{ checkoutStudy.patient.first_name }} {{ checkoutStudy.patient.paternal_last_name }}</div>
            <div class="text-xs text-muted-foreground">Convenio activo: <span class="font-medium text-foreground">{{ checkoutStudy.payer.name }}</span></div>
            <div class="mt-3 space-y-1 rounded-md border border-border bg-muted/40 p-3">
              <div
                v-for="st in checkoutStudy.study_types"
                :key="st.id"
                class="flex items-center justify-between text-sm"
              >
                <span class="text-foreground">{{ st.name }}</span>
                <span class="font-mono font-medium text-foreground tabular-nums">${{ formatPrice(getStudyTypePrice(st.id, checkoutStudy.payer_id)) }}</span>
              </div>
            </div>
          </div>

          <!-- Descuento -->
          <div class="grid grid-cols-2 gap-3">
            <div>
              <Label for="co-disc-type" class="mb-1 block text-xs">Tipo descuento</Label>
              <Select id="co-disc-type" v-model="checkoutForm.discount_type">
                <option value="pesos">Pesos ($)</option>
                <option value="percentage">Porcentaje (%)</option>
              </Select>
            </div>
            <div>
              <Label for="co-disc-amt" class="mb-1 block text-xs">Cantidad</Label>
              <Input id="co-disc-amt" v-model.number="checkoutForm.discount_amount" type="number" min="0" />
            </div>
          </div>

          <!-- Motivo de descuento (catálogo): obligatorio cuando hay descuento -->
          <div v-if="(parseFloat(checkoutForm.discount_amount) || 0) > 0">
            <Label for="co-disc-reason" class="mb-1 block text-xs">Motivo del descuento *</Label>
            <Select id="co-disc-reason" v-model="checkoutForm.discount_reason_id">
              <option :value="null" disabled>Selecciona el motivo…</option>
              <option v-for="r in (catalogs.discountReasons || [])" :key="r.id" :value="r.id">{{ r.name }}</option>
            </Select>
            <p v-if="!catalogs.discountReasons || catalogs.discountReasons.length === 0" class="mt-1 text-[11px] text-amber-600">
              No hay motivos de descuento configurados. Agrégalos en Config. Facturación.
            </p>
          </div>

          <!-- Descuento > 10 %: aprobación de un Administrador por su PIN (el servidor verifica el rol) -->
          <div v-if="discountNeedsApproval" class="rounded-md border border-amber-200 bg-amber-50 p-3">
            <Label for="co-disc-pin" class="mb-1 block text-xs text-amber-800">
              Descuento de {{ checkoutDiscountPercent.toFixed(1) }} %: PIN del Administrador que lo aprueba *
            </Label>
            <Input
              id="co-disc-pin" v-model="checkoutForm.discount_approver_pin" type="password"
              inputmode="numeric" maxlength="4" autocomplete="off" placeholder="••••" class="w-32 font-mono tabular-nums"
            />
            <p class="mt-1 text-[11px] text-amber-700">Arriba del 10 % el descuento lo autoriza un Administrador; queda en la bitácora.</p>
          </div>

          <!-- Tarjeta de cliente frecuente (solo Público en General): el canje es la forma Puntos -->
          <div v-if="loyaltyEligible" class="rounded-md border border-teal-200 bg-teal-50/50 p-3">
            <div class="flex items-center justify-between gap-2">
              <span class="flex items-center gap-1.5 text-xs font-semibold text-teal-800">
                <CreditCard class="h-3.5 w-3.5" /> Tarjeta de cliente frecuente
              </span>
              <span class="font-mono text-sm font-semibold tabular-nums text-teal-800">Saldo {{ formatPrice(loyaltyBalance) }} pts</span>
            </div>
            <div v-if="loyaltyBalance > 0" class="mt-2 flex flex-wrap items-center gap-2">
              <Input
                v-model.number="pointsToApply" type="number" min="0" step="0.01" :max="maxRedeemable"
                :disabled="pointsApplied > 0" class="w-32 text-right font-mono tabular-nums" aria-label="Puntos a canjear"
              />
              <Button v-if="pointsApplied <= 0" variant="secondary" size="sm" :disabled="!(pointsToApply > 0)" @click="applyPoints">Aplicar</Button>
              <Button v-else variant="ghost" size="sm" @click="removePoints">Quitar</Button>
              <span class="text-[11px] text-teal-700">Máximo {{ formatPrice(maxRedeemable) }} pts (1 punto = $1)</span>
            </div>
            <p class="mt-1.5 text-[11px] text-teal-700">
              Con este cobro gana ≈ <span class="font-mono font-semibold tabular-nums">{{ formatPrice(pointsToEarn) }}</span> pts.
              El canje no es cobro: en el corte va a "no cobrado".
            </p>
          </div>

          <!-- Formas de pago (una o varias: efectivo + tarjeta, etc.) -->
          <div class="space-y-2">
            <div class="flex items-center justify-between">
              <Label class="text-xs">Forma(s) de pago*</Label>
              <button type="button" class="flex items-center gap-1 text-xs font-medium text-primary hover:underline" @click="addTender">
                <Plus class="h-3.5 w-3.5" /> Agregar forma
              </button>
            </div>
            <div v-for="(t, i) in checkoutForm.tenders" :key="i" class="space-y-2 rounded-md border border-border bg-card p-2.5">
              <div class="flex items-center gap-2">
                <div v-if="t.method === 'puntos'" class="flex h-9 flex-1 items-center rounded-md border border-teal-200 bg-teal-50 px-3 text-sm text-teal-800">
                  {{ methodLabel('puntos') }}
                </div>
                <Select v-else v-model="t.method" class="flex-1">
                  <option v-for="m in selectableMethods" :key="m.value" :value="m.value">{{ m.label }}</option>
                </Select>
                <Input v-model.number="t.amount" type="number" min="0" step="0.01" placeholder="0.00" :disabled="t.method === 'puntos'" class="w-28 text-right font-mono tabular-nums" />
                <button
                  v-if="checkoutForm.tenders.length > 1 && t.method !== 'puntos'" type="button"
                  class="rounded p-1 text-muted-foreground transition-colors hover:bg-muted hover:text-rose-600"
                  title="Quitar forma" @click="removeTender(i)"
                >
                  <X class="h-4 w-4" />
                </button>
              </div>
              <!-- Tarjeta: datos OPCIONALES (hay tarjetas que ya no traen los dígitos impresos) -->
              <div v-if="tenderCapturesCard(t.method)" class="grid grid-cols-2 gap-2">
                <Input v-model="t.card_last4" maxlength="4" inputmode="numeric" placeholder="Últimos 4 (opcional)" class="font-mono tabular-nums" />
                <Select v-model="t.card_bank">
                  <option value="">Banco (opcional)</option>
                  <option v-for="b in catalogs.banks" :key="b" :value="b">{{ b }}</option>
                </Select>
              </div>
              <Input
                v-if="tenderCapturesReference(t.method)" v-model="t.reference"
                :placeholder="t.method === 'cheque' ? 'Número de cheque (opcional)' : 'Referencia / SPEI (opcional)'"
                class="font-mono tabular-nums"
              />
              <!-- Pago mixto: qué ampara esta forma (obligatorio, lo valida el servidor) -->
              <div v-if="checkoutForm.tenders.length > 1" class="rounded-md bg-muted/40 px-2.5 py-2">
                <div class="mb-1 text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Ampara</div>
                <label v-for="line in checkoutLines" :key="line.key" class="flex items-center gap-2 py-0.5 text-xs text-foreground">
                  <input v-model="t.covers" type="checkbox" :value="line.key" class="h-3.5 w-3.5 rounded border-input accent-[var(--primary)]" />
                  {{ line.label }}
                </label>
                <p v-if="!t.covers.length" class="mt-1 text-[11px] text-rose-600">Marca al menos un servicio.</p>
              </div>
            </div>
            <p v-if="coversMissing" class="text-[11px] text-rose-600">Pago mixto: entre todas las formas deben amparar todos los servicios.</p>
            <p v-if="nonCashExceeds" class="text-[11px] text-rose-600">Solo el efectivo da cambio: las demás formas no pueden pasar del total.</p>
          </div>

          <!-- Intención de factura (dato del cobro; un mixto sin marca se trata como PG) -->
          <div class="grid grid-cols-2 gap-3">
            <div>
              <Label for="co-intent" class="mb-1 block text-xs">Factura</Label>
              <Select id="co-intent" v-model="checkoutForm.invoice_intent">
                <option value="">Sin factura</option>
                <option value="PG">Público en general (PG)</option>
                <option value="CD">Con datos fiscales (CD)</option>
              </Select>
            </div>
            <label class="mt-5 flex items-center gap-2 text-xs text-foreground">
              <input v-model="checkoutForm.is_drill" type="checkbox" class="h-3.5 w-3.5 rounded border-input accent-violet-600" />
              Cobro de simulacro (capacitación, no cuenta en el corte)
            </label>
          </div>

          <!-- Recálculo (espejo del server-side) -->
          <div class="space-y-1.5 rounded-md border border-border bg-muted/40 p-4 text-sm">
            <div class="flex justify-between text-muted-foreground">
              <span>Subtotal s/IVA</span>
              <span class="font-mono font-medium text-foreground tabular-nums">${{ formatPrice(checkoutCalculatedMath.subtotal) }}</span>
            </div>
            <div class="flex justify-between text-rose-600">
              <span>Descuento aplicado</span>
              <span class="font-mono font-medium tabular-nums">-${{ formatPrice(checkoutCalculatedMath.discountReal) }}</span>
            </div>
            <div class="flex justify-between border-t border-border pt-1.5 text-muted-foreground">
              <span>Base gravable</span>
              <span class="font-mono font-medium text-foreground tabular-nums">${{ formatPrice(checkoutCalculatedMath.netSubtotal) }}</span>
            </div>
            <div class="flex justify-between text-muted-foreground">
              <span>IVA recalculado (16%)</span>
              <span class="font-mono font-medium text-foreground tabular-nums">${{ formatPrice(checkoutCalculatedMath.tax) }}</span>
            </div>
            <div class="mt-1 flex items-center justify-between border-t border-border pt-2">
              <span class="text-sm font-semibold text-foreground">Total neto c/IVA</span>
              <span class="font-mono text-2xl font-semibold text-primary tabular-nums">${{ formatPrice(checkoutCalculatedMath.total) }}</span>
            </div>
          </div>

          <!-- Resumen: total vs suma de formas vs cambio/faltante -->
          <div class="grid grid-cols-3 gap-3 rounded-md border border-teal-100 bg-teal-50/50 p-4 text-center">
            <div>
              <div class="text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Total</div>
              <div class="font-mono text-lg font-semibold tabular-nums text-foreground">${{ formatPrice(checkoutCalculatedMath.total) }}</div>
            </div>
            <div>
              <div class="text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Suma formas</div>
              <div class="font-mono text-lg font-semibold tabular-nums" :class="checkoutShort > 0 ? 'text-rose-600' : 'text-foreground'">${{ formatPrice(tendersSum) }}</div>
            </div>
            <div>
              <div class="text-[11px] font-medium uppercase tracking-wide text-muted-foreground">{{ checkoutShort > 0 ? 'Faltan' : 'Cambio' }}</div>
              <div
                class="font-mono text-lg font-semibold tabular-nums"
                :class="checkoutShort > 0 ? 'text-rose-600' : (checkoutChange > 0 ? 'text-emerald-600' : 'text-foreground')"
              >${{ formatPrice(checkoutShort > 0 ? checkoutShort : checkoutChange) }}</div>
            </div>
          </div>

          <div>
            <!-- El folio propio (nota de venta) lo asigna el sistema al cobrar;
                 este campo es SOLO para el folio de factura externa. -->
            <Label for="co-folio" class="mb-1 block text-xs">Folio de factura (opcional)</Label>
            <Input id="co-folio" v-model="checkoutForm.billing_folio" />
            <p class="mt-1 text-xs text-muted-foreground">
              La nota de venta recibe su folio consecutivo propio automáticamente al cobrar.
            </p>
          </div>
          <div>
            <Label for="co-notes" class="mb-1 block text-xs">Notas del cobro</Label>
            <textarea
              id="co-notes"
              v-model="checkoutForm.notes"
              rows="2"
              class="w-full rounded-md border border-input bg-card px-3 py-2 text-sm text-foreground placeholder:text-muted-foreground transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
            ></textarea>
          </div>
        </div>

        <!-- Acciones POS -->
        <div class="flex shrink-0 gap-3 border-t border-border bg-card p-4">
          <Button type="button" variant="secondary" class="flex-1" @click="checkoutDialog = false">Cancelar</Button>
          <Button type="button" variant="primary" class="flex-1" :disabled="payingPOS || checkoutBlocker !== null" @click="submitPOSPayment">
            {{ payingPOS ? 'Cobrando…' : (checkoutBlocker ?? 'Confirmar y cobrar') }}
          </Button>
        </div>
      </template>
    </Dialog>

    <!-- DIALOG: ENTREGA DE RESULTADOS (3 → 4, con a quién se entrega) -->
    <!-- Columnas y orden de la lista (cédula 118, 135 y 137): de cada usuario -->
    <Dialog v-model:open="columnsDialog" variant="modal" title="Columnas de la lista" content-class="max-w-md">
      <div class="flex min-h-0 flex-col">
        <div class="shrink-0 border-b border-border px-5 py-4 pr-12">
          <h2 class="text-base font-semibold text-foreground">Columnas y orden</h2>
          <p class="text-xs text-muted-foreground">Solo cambia tu lista. Doble clic en una fila abre sus imágenes.</p>
        </div>
        <ul class="min-h-0 flex-1 space-y-1 overflow-y-auto px-5 py-4">
          <li v-for="(c, i) in columnsDraft" :key="c.key" class="flex items-center gap-2 rounded-md border border-border px-2 py-1.5">
            <label class="flex flex-1 cursor-pointer items-center gap-2 text-sm">
              <input v-model="c.visible" type="checkbox" class="h-4 w-4 accent-teal-600" />
              {{ c.label }}
            </label>
            <button type="button" class="rounded p-1 text-muted-foreground hover:bg-muted disabled:opacity-40" :disabled="i === 0" :aria-label="`Subir ${c.label}`" @click="moveColumn(i, -1)"><ArrowUp class="h-4 w-4" /></button>
            <button type="button" class="rounded p-1 text-muted-foreground hover:bg-muted disabled:opacity-40" :disabled="i === columnsDraft.length - 1" :aria-label="`Bajar ${c.label}`" @click="moveColumn(i, 1)"><ArrowDown class="h-4 w-4" /></button>
          </li>
        </ul>
        <div class="flex shrink-0 justify-between gap-2 border-t border-border px-5 py-3">
          <Button variant="ghost" @click="resetColumns">Restaurar</Button>
          <div class="flex gap-2">
            <Button variant="secondary" @click="columnsDialog = false">Cancelar</Button>
            <Button variant="primary" @click="saveColumns">Guardar</Button>
          </div>
        </div>
      </div>
    </Dialog>

    <Dialog v-model:open="deliverDialog" variant="modal" title="Registrar entrega" content-class="max-w-md">
      <template #default="{ close }">
        <div v-if="deliverStudyObj" class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="flex items-center gap-2 text-base font-semibold text-foreground">
              <PackageCheck class="h-[18px] w-[18px] text-primary" />
              Registrar entrega de resultados
            </h2>
          </div>
          <div class="space-y-3 px-6 py-5">
            <p class="text-sm text-muted-foreground">
              {{ term('worklist.estudio', 'Estudio') }} <span class="font-mono font-medium tabular-nums text-foreground">#{{ deliverStudyObj.id }}</span> de
              <span class="font-medium text-foreground">
                {{ deliverStudyObj.patient.first_name }} {{ deliverStudyObj.patient.paternal_last_name }}
              </span>. {{ term('worklist.el_estudio_inicio', 'El estudio') }} pasará a <span class="font-semibold text-foreground">{{ getStatusLabel(4) }}</span>.
            </p>
            <div>
              <Label class="mb-1 block text-xs">¿A quién se entrega? (entrega en persona)</Label>
              <Input
                v-model="deliverForm.delivered_to"
                placeholder="ej. al paciente / a su esposa María…"
                @keyup.enter="deliverForm.delivered_to && submitDeliver()"
              />
            </div>
            <div v-if="branchHasPortal(deliverStudyObj)" class="rounded-md border border-border bg-muted/30 p-3">
              <p class="mb-2 text-xs font-medium text-muted-foreground">O entregar por canal digital (envía el enlace seguro de resultados):</p>
              <!-- PA-08: copia del reporte al médico que envía, como en el sistema anterior -->
              <label v-if="deliverStudyObj.doctor?.email" class="mb-2 flex items-center gap-2 text-xs text-foreground">
                <input v-model="deliverForm.notify_doctor" type="checkbox" class="h-4 w-4 accent-[var(--primary)]" />
                También enviar el correo al médico que envía ({{ deliverStudyObj.doctor.email }})
              </label>
              <div class="flex flex-wrap gap-2">
                <Button variant="secondary" size="sm" :disabled="delivering" @click="deliverByEmail">
                  <Mail class="h-4 w-4" /> Enviar por correo
                </Button>
                <Button variant="secondary" size="sm" :disabled="delivering" @click="deliverByWhatsApp">
                  <MessageCircle class="h-4 w-4" /> WhatsApp
                </Button>
              </div>
              <!-- Reemisión con INE, ficha impresa con QR y revocación de enlaces (portal de pacientes). -->
              <a
                :href="`/studies/${deliverStudyObj.id}/enlaces`"
                class="mt-2 inline-flex items-center gap-1.5 text-xs font-medium text-primary hover:underline"
              >
                <QrCode class="h-3.5 w-3.5" /> Reemitir enlace / imprimir ficha con QR
              </a>
            </div>
          </div>
          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button variant="secondary" @click="close">Cancelar</Button>
            <Button variant="primary" :disabled="!deliverForm.delivered_to || delivering" @click="submitDeliver()">
              <PackageCheck class="h-4 w-4" />
              {{ delivering ? 'Registrando…' : 'Entregar en persona' }}
            </Button>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- Modal de facturación (CFDI) desde el cobro -->
    <FacturarNormalModal v-model:open="facturaOpen" :payment-id="facturaPaymentId" :patient="facturaPatient" />
  </AppLayout>
</template>

<script setup>
import { ref, computed, watch } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useCaps } from '@/composables/useCaps';
import { cn } from '@/lib/utils';
import { toCents, fromCents, sumCents } from '@/lib/money';
import { Card, CardContent } from '@/Components/ui/card';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Dialog } from '@/Components/ui/dialog';
import {
  AlertTriangle, CheckCircle2, Search, ClipboardList, Plus, Cake, User, Phone,
  ChevronUp, ChevronDown, DollarSign, Receipt, CreditCard, FilePlus, UserSearch,
  Stethoscope, X, Banknote as CashRegister, Camera, Loader2, Printer,
  Save, PackageCheck, History, Info, ListChecks, Wallet, Mail, MessageCircle,
  Paperclip, Trash2, Upload, QrCode, FileText, Lock,
  ScanLine, Flag, Images, ImageOff, ShieldAlert, Columns3, Bookmark, ArrowUp, ArrowDown,
} from 'lucide-vue-next';
import StudyFlowPanel from '@/Components/Ris/StudyFlowPanel.vue';
import StageIcon from '@/Components/Ris/StageIcon.vue';
import ScanSearch from '@/Components/Matriz2/ScanSearch.vue';
import { useWorklistColumns } from '@/composables/useWorklistColumns';
import { useAutosave } from '@/composables/useAutosave';
import { useBrand } from '@/composables/useBrand';
import { useTerms } from '@/composables/useTerms';
import FacturarNormalModal from '@/Components/Facturacion/FacturarNormalModal.vue';
import { confirmDialog, alertDialog, promptDialog } from '@/composables/useDialogs';
import { requestJson } from '@/lib/http';
import { askWhatsAppDigits } from '@/composables/useWhatsApp';
// Segunda matriz (renglones 10, 11, 19 y 23): lista que se actualiza sola, vista previa de imágenes y visor en su monitor.
import { useListAutoRefresh, inertiaReload } from '@/composables/useListAutoRefresh';
import ListAutoRefresh from '@/Components/ListAutoRefresh.vue';
import StudyImagePreview from '@/Components/Pacs/StudyImagePreview.vue';
import { openViewer, preloadViewerPrefs } from '@/lib/viewerWindow';

// Marca (nombre del centro en mensajes; estado/municipio por defecto de pacientes nuevos).
const brand = useBrand();
const term = useTerms();

const props = defineProps({
  studies: Array,
  filters: Object,
  kpis: Object,
  catalogs: Object,
  // Catálogos pesados (servicios, médicos que envían y precios por convenio): prop diferida que llega
  // justo después de pintar la lista; los filtros no la vuelven a pedir (C-1).
  heavyCatalogs: { type: Object, default: null },
  // Caja (feat/caja): { public_payer_id, balances: { patient_id: saldo } } de cliente frecuente.
  loyalty: { type: Object, default: () => ({ public_payer_id: null, balances: {} }) },
  // ¿Quien mira cobra? Si no (el técnico), el servidor no manda precios, pagos ni totales.
  showMoney: { type: Boolean, default: true },
  // Centro de hemodiálisis (features.hemodialisis): sin portal de pacientes, sin sobre ni CD; se imprime la nota (BM-20).
  hemodialysis: { type: Boolean, default: false },
  // Columnas, orden y filtros guardados de quien mira (ListPreferenceController).
  listPrefs: { type: Object, default: () => ({ columns: null, saved_filters: [] }) },
});

// ----------------------------------------------------
// LISTA PERSONALIZABLE (cédula 113, 114, 118, 132, 133, 134, 135 y 137)
// ----------------------------------------------------
const {
  listPrefsState, visibleColumns, columnsDialog, columnsDraft, openColumnsDialog, moveColumn, saveColumns, resetColumns,
  savedFilterName, rangeDates,
} = useWorklistColumns(props);

// Filtros guardados: se aplican sobre el formulario y recargan la lista.
function applySavedFilter(name) {
  const saved = listPrefsState.value.saved_filters.find((f) => f.name === name);
  if (!saved) return;
  const f = saved.filters || {};
  filterForm.value = {
    ...filterForm.value,
    status: f.status ?? null, search: f.search ?? '', technician_id: f.technician_id ?? null,
    equipment_id: f.equipment_id ?? null, modality_id: f.modality_id ?? null, stage: f.stage ?? null,
    test_state: f.test_state ?? null, priority: f.priority ?? null, ...(f.branch_id ? { branch_id: f.branch_id } : {}),
    ...(f.range ? rangeDates(f.range) : {}),
  };
  applyFilters();
}
async function saveCurrentFilter() {
  const name = await promptDialog({ title: 'Guardar lista', message: 'Guarda los filtros actuales (sin las fechas) para usarlos cualquier día.', label: 'Nombre', required: true, value: savedFilterName.value || '' });
  if (!name) return;
  const res = await requestJson('/listas/worklist/filtros', { method: 'POST', body: { name, filters: { ...filterForm.value, start_date: undefined, end_date: undefined, range: 'hoy' } } });
  if (res.ok) { listPrefsState.value = res.data; savedFilterName.value = name.trim(); }
  else alertDialog(res.message);
}
async function deleteSavedFilter() {
  if (!(await confirmDialog({ title: 'Borrar lista guardada', message: `¿Borrar «${savedFilterName.value}»?`, tone: 'destructive', confirmText: 'Borrar' }))) return;
  const res = await requestJson('/listas/worklist/filtros', { method: 'DELETE', body: { name: savedFilterName.value } });
  if (res.ok) { listPrefsState.value = res.data; savedFilterName.value = null; }
}

// Imágenes: ícono por estado y doble clic que abre el visor del PACS, con alerta si no son del paciente.
const imagesIcon = (study) => ({ none: ImageOff, received: Images, mismatch: ShieldAlert }[study.images_state?.state] || ImageOff);
const imagesTone = (study) => ({ none: 'text-muted-foreground', received: 'text-emerald-700', mismatch: 'text-rose-700' }[study.images_state?.state] || '');
async function openStudyImages(study) {
  if (!inertiaPage.props.auth?.can?.ver_imagenes) return;
  const state = study.images_state?.state;
  if (state === 'none' || !state) {
    alertDialog({ title: 'Sin imágenes', message: 'Este estudio todavía no tiene imágenes en el PACS.' });
    return;
  }
  if (state === 'mismatch') {
    const go = await confirmDialog({
      title: 'Las imágenes no corresponden al paciente',
      message: `Paciente en la lista: ${study.patient.first_name} ${study.patient.paternal_last_name} ${study.patient.maternal_last_name || ''}\nNombre en las imágenes: ${study.images_state.dicom_names.join(', ')}\n\nRevisa el ligado antes de interpretar o entregar.`,
      tone: 'destructive',
      confirmText: 'Abrir de todos modos',
    });
    if (!go) return;
  }
  openViewer(`/imagenes/estudios/${study.id}/ver`);
}

// El panel «Sala» avisa cuando cambió algo: se recarga solo la lista.
function reloadStudies() {
  router.reload({ only: ['studies', 'kpis'], preserveScroll: true, onSuccess: () => {
    if (selectedStudy.value) selectedStudy.value = props.studies.find((x) => x.id === selectedStudy.value.id) ?? selectedStudy.value;
  } });
}

// Sin dinero (paridad con el sistema anterior): sin columnas Total y Pago, sin desglose ni pestaña Cobro.
const tableCols = computed(() => visibleColumns.value.length + 1);
const panelTabs = computed(() => [
  { key: 'info', label: 'Información', icon: Info },
  { key: 'solicitud', label: 'Solicitud', icon: ListChecks },
  // Flujo de sala (cédula 80, 98, 105, 108, 110, 116, 134 y 140).
  { key: 'flujo', label: 'Sala', icon: ScanLine },
  ...(props.showMoney ? [{ key: 'cobro', label: 'Cobro', icon: Wallet }] : []),
]);

// Capacidades por vista (Configuración → Usuarios y permisos). El backend bloquea con cap:.
const { can: viewCan } = useCaps();
const canCreateWorklist = computed(() => viewCan('menu.worklist', 'crear'));

const successMessage = ref(null);

// --- Facturación (CFDI) desde el cobro ---
const facturaOpen = ref(false);
const facturaPaymentId = ref(null);
const facturaPatient = ref(null);
function openFactura(study) {
  const pay = (study.payments || [])[0];
  if (!pay) return;
  facturaPaymentId.value = pay.id;
  facturaPatient.value = {
    id: study.patient?.id,
    full_name: [study.patient?.first_name, study.patient?.paternal_last_name, study.patient?.maternal_last_name].filter(Boolean).join(' '),
    email: study.patient?.email,
  };
  facturaOpen.value = true;
}

// Row Expand State
const expandedRows = ref([]);
const isRowExpanded = (id) => expandedRows.value.includes(id);
const toggleRow = (id) => {
  if (expandedRows.value.includes(id)) {
    expandedRows.value = expandedRows.value.filter(rowId => rowId !== id);
  } else {
    expandedRows.value.push(id);
  }
};

// Filters Setup
const filterForm = ref({
  branch_id: props.filters.branch_id || null,
  start_date: props.filters.start_date || '',
  end_date: props.filters.end_date || '',
  status: props.filters.status || null,
  search: props.filters.search || '',
  technician_id: props.filters.technician_id || null,
  equipment_id: props.filters.equipment_id || null,
  modality_id: props.filters.modality_id || null,
  stage: props.filters.stage || null,
  test_state: props.filters.test_state || null,
  priority: props.filters.priority || null,
});

// Mientras llegan los catálogos pesados, listas vacías: el drawer y el panel siguen funcionando.
const lookups = computed(() => props.heavyCatalogs ?? { studyTypes: [], doctors: [], pricingMatrix: {} });

// Los filtros y la búsqueda recargan solo la lista y sus totales (C-1): los catálogos ya están en la
// página. Cambiar de unidad sí los recarga, porque de la unidad dependen los servicios que se ofrecen y si
// se ve dinero.
// Código leído (matriz 2, renglones 41 y 58): su búsqueda en todo el histórico, sin fechas.
function onScan(result) {
  filterForm.value = { ...filterForm.value, search: result.query, start_date: '', end_date: '', test_state: null, status: null };
  applyFilters();
}

const applyFilters = () => {
  const sameBranch = String(filterForm.value.branch_id ?? '') === String(props.filters.branch_id ?? '');
  router.get('/main', filterForm.value, {
    preserveState: true,
    preserveScroll: true,
    ...(sameBranch ? { only: ['studies', 'kpis', 'filters', 'loyalty'] } : {}),
  });
};

// Dynamic role & branch text helpers
const userRoleLabel = (role) => {
  const mapping = {
    1: 'Administrador',
    2: 'Administrativo',
    3: 'Médico Radiólogo',
    4: 'Médico referente',
    5: 'Técnico',
    6: 'Médico Externo',
    7: 'Capturista',
    9: 'Dependencia'
  };
  // Terminología de la instancia (rol.<valor>): en hemodiálisis el técnico es Enfermería (BM-06).
  return mapping[role] ? term(`rol.${role}`, mapping[role]) : 'Usuario';
};

const userBranch = computed(() => {
  const currentBranchId = router.page?.props?.auth?.user?.branch_id;
  if (!currentBranchId) return null;
  return props.catalogs.branches.find(b => b.id === currentBranchId) || null;
});

const getStatusLabel = (status) => {
  const match = props.catalogs.statuses.find(s => s.value === status);
  return match ? match.label : 'Desconocido';
};

const getStatusColor = (status) => {
  const mapping = {
    1: 'blue',      // En proceso
    2: 'purple',    // Generado
    3: 'teal',      // Para entrega
    4: 'success',   // Entregado
    5: 'error',     // Retraso
    6: 'grey',      // Cancelado
    7: 'amber',     // En espera
    8: 'indigo',    // Agendado
    9: 'orange',    // En revisión
    10: 'blue-grey',// Revisado
    11: 'success'   // Aprobado
  };
  return mapping[status] || 'grey';
};

// Tonos de badge por estado (DESIGN-SYSTEM §3, §7): fondo color/10 + texto color/700.
// Mapea StudyStatus a las tonalidades del design system.
const statusTone = (status) => ({
  1: 'sky',     // En proceso
  2: 'sky',     // Generado
  3: 'amber',   // Para entrega
  4: 'emerald', // Entregado
  5: 'rose',    // Retraso
  6: 'rose',    // Cancelado
  7: 'amber',   // En espera
  8: 'sky',     // Agendado
  9: 'amber',   // En revisión
  10: 'sky',    // Revisado
  11: 'emerald',// Aprobado
}[status] ?? 'neutral');

// Math Helpers
const formatPrice = (price) => {
  const num = parseFloat(price);
  if (isNaN(num)) return '0.00';
  return num.toFixed(2).replace(/\d(?=(\d{3})+\.)/g, '$&,');
};

const calculateStudyTotal = (study) => {
  return study.costs.reduce((sum, cost) => sum + parseFloat(cost.price), 0);
};

// Segunda matriz, renglón 10: actualización automática, con F5 y al pulsar un encabezado.
const autoRefresh = useListAutoRefresh(() => inertiaReload(router, ['studies', 'kpis']).then(() => {
  if (selectedStudy.value) selectedStudy.value = props.studies.find((x) => x.id === selectedStudy.value.id) ?? selectedStudy.value;
}));
preloadViewerPrefs();

// ── Ordenamiento de la tabla al clic en el encabezado (1er clic = mayor a menor) ──
const sortKey = ref(null);
const sortDir = ref('desc');
function sortBy(key) {
  if (sortKey.value === key) { sortDir.value = sortDir.value === 'desc' ? 'asc' : 'desc'; }
  else { sortKey.value = key; sortDir.value = 'desc'; }
  autoRefresh.refresh(true);
}
function sortArrow(col) {
  if (sortKey.value !== col) return '';
  return sortDir.value === 'desc' ? ' ↓' : ' ↑';
}
function sortValue(study, key) {
  switch (key) {
    case 'id': return study.id;
    case 'fecha': return study.study_date ? new Date(study.study_date).getTime() : 0;
    case 'paciente': return `${study.patient?.paternal_last_name || ''} ${study.patient?.maternal_last_name || ''} ${study.patient?.first_name || ''}`.toLowerCase();
    case 'unidad': return (study.branch?.name || '').toLowerCase();
    case 'convenio': return (study.payer?.name || '').toLowerCase();
    case 'procedimiento': return (study.study_types?.[0]?.name || '').toLowerCase();
    case 'total': return calculateStudyTotal(study);
    case 'estado': return study.status;
    case 'pago': return isStudyPaid(study) ? 1 : 0;
    case 'prueba': return study.test_state?.position ?? 0;
    case 'etapa': return ['citado', 'diferido', 'admitido', 'en_proceso', 'terminado', 'cancelado'].indexOf(study.stage?.value);
    case 'imagenes': return study.images_state?.count ?? 0;
    case 'sala': return (study.equipment?.code || study.equipment?.name || '').toLowerCase();
    case 'tecnico': return (study.technician?.name || '').toLowerCase();
    case 'radiologo': return (study.radiologist?.name || '').toLowerCase();
    default: return 0;
  }
}
const sortedStudies = computed(() => {
  if (!sortKey.value) return props.studies;
  const arr = [...props.studies];
  const dir = sortDir.value === 'desc' ? -1 : 1;
  return arr.sort((a, b) => {
    const va = sortValue(a, sortKey.value); const vb = sortValue(b, sortKey.value);
    if (va < vb) return -1 * dir;
    if (va > vb) return 1 * dir;
    return 0;
  });
});

const sumStudyField = (study, field) => {
  return study.costs.reduce((sum, cost) => sum + parseFloat(cost[field] || 0), 0);
};

// Módulos por unidad: en una sede sin caja no se ofrece «Cobrar» (el servidor también lo rechaza).
const branchHasCaja = (study) => {
  const branches = inertiaPage.props.branchScope?.branches ?? [];
  const b = branches.find((x) => x.id === study.branch_id);
  return !b || (b.active !== false && (b.modules ?? []).includes('caja'));
};
// Portal de pacientes (módulo `portal` por sede, D-20; nunca en hemodiálisis, BM-20): sin él no se ofrecen
// correo, WhatsApp ni enlaces seguros (el servidor los rechaza igual).
const branchHasPortal = (study) => {
  if (props.hemodialysis) return false;
  const branches = inertiaPage.props.branchScope?.branches ?? [];
  const b = branches.find((x) => x.id === study?.branch_id);
  return !b || (b.modules ?? []).includes('portal');
};
// «Cobrar» solo si hay saldo, la sede cobra y el estudio no está cancelado (PV-02; el servidor lo rechaza igual).
const canCharge = (study) => study?.status !== 6 && !isStudyPaid(study) && branchHasCaja(study);
// Reporte firmado (Aprobado, Retraso o Entregado): Recepción lo imprime o descarga para el sobre.
const canPrintReport = (study) => !!inertiaPage.props.auth?.can?.consultar_interpretaciones
  && [11, 5, 4].includes(study?.status);
// En hemodiálisis el documento firmado es la nota de la sesión, no una interpretación (BM-20).
const printReport = (study) => window.open(props.hemodialysis
  ? `/hemodialisis/sesion/${study.id}/nota.pdf`
  : `/studies/${study.id}/interpretations/pdf`, '_blank');
const printLabel = (study, kind) => window.open(`/studies/${study.id}/${kind}.pdf`, '_blank');

const isStudyPaid = (study) => {
  return study.payments && study.payments.length > 0;
};

// Columna Pago: SOLO estado de cobro (revisión de producto: nunca repetir "Agendado"
// aquí). Derivado de payments (verdad del cobro), nunca de flags.
const pagoPill = (study) => {
  if (isStudyPaid(study)) return { tone: 'emerald', label: 'Pagado' };
  // Cancelado sin pago: no se debe nada (PV-02).
  return study.status === 6 ? { tone: 'neutral', label: 'No se cobra' } : { tone: 'amber', label: 'Sin pago' };
};

// Indicador de facturación (CFDI) del estudio: null = no facturado; si no, tipo legible.
const facturaTipoLabel = { global: 'Global PG', concentradora: 'Dependencia', normal: 'Individual' };
const facturaPill = (study) => {
  const inv = (study.invoices || []).find((i) => i.status === 'stamped');
  return inv ? { label: 'CFDI ' + (facturaTipoLabel[inv.type] || ''), uuid: inv.uuid } : null;
};

// ----------------------------------------------------
// PANEL DERECHO DE RECEPCIÓN (paridad v1: Información / Solicitud / Cobro).
// GUARDAR = paciente en el edificio (AGENDADO → EN PROCESO, ciclo RIS).
// ----------------------------------------------------
const selectedStudy = ref(null);
const panelTab = ref('info');
const panelSaving = ref(false);
// Paridad con el viejo (PA-06): lo ya registrado o cobrado solo lo modifica el Administrador. El backend
// lo rechaza de todos modos; aquí solo se bloquean los campos para no perder lo capturado.
const panelLocked = computed(() => worklistReadOnly.value || (!!selectedStudy.value?.reception_locked
  && !inertiaPage.props.auth?.can?.editar_estudio_registrado));
// PA-13: el médico radiólogo consulta la lista sin operarla (sin guardar, entregar ni dinero).
const worklistReadOnly = computed(() => !viewCan('menu.worklist', 'editar'));
const canDeliver = computed(() => !!inertiaPage.props.auth?.can?.entregar_resultados);

const panelForm = ref({
  study_id: null, patient_id: null, payer_id: null, doctor_id: null,
  technician_id: null, radiologist_id: null, study_date: '', study_type_ids: [], notes: '',
});

// Autoguardado del panel (un borrador; solo se ofrece si es del mismo estudio).
const panelDraft = useAutosave('worklist.panel', panelForm);

const toLocalInput = (dateStr) => {
  const d = new Date(dateStr);
  return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().substring(0, 16);
};

// Buscador de estudios del panel (misma UX que la agenda: escribir → filtrar con precio).
const panelStudyQuery = ref('');
const panelStudyResults = ref([]);
const panelSelectedStudies = ref([]); // [{id, name, price}]
let panelStudyTimer = null;

watch(panelStudyQuery, (val) => {
  clearTimeout(panelStudyTimer);
  if (!val || val.length < 2) { panelStudyResults.value = []; return; }
  panelStudyTimer = setTimeout(async () => {
    try {
      const payer = panelForm.value.payer_id ?? '';
      const res = await fetch(`/agenda/study-types?q=${encodeURIComponent(val)}&payer_id=${payer}`);
      panelStudyResults.value = await res.json();
    } catch { panelStudyResults.value = []; }
  }, 250);
});

// Si cambia el convenio, refrescar precios de los chips desde la matriz local.
watch(() => panelForm.value.payer_id, (payerId) => {
  panelSelectedStudies.value = panelSelectedStudies.value.map((st) => ({
    ...st,
    price: getStudyTypePrice(st.id, payerId),
  }));
});

const addPanelStudy = (st) => {
  if (!panelForm.value.study_type_ids.includes(st.id)) {
    panelForm.value.study_type_ids.push(st.id);
    panelSelectedStudies.value.push({ id: st.id, name: st.name, price: st.price ?? getStudyTypePrice(st.id, panelForm.value.payer_id) });
  }
  panelStudyQuery.value = '';
  panelStudyResults.value = [];
};

const removePanelStudy = (id) => {
  panelForm.value.study_type_ids = panelForm.value.study_type_ids.filter((x) => x !== id);
  panelSelectedStudies.value = panelSelectedStudies.value.filter((x) => x.id !== id);
};

const selectStudy = async (study) => {
  selectedStudy.value = study;
  panelTab.value = 'info';
  panelDraft.stop();
  panelForm.value = {
    study_id: study.id,
    patient_id: study.patient_id,
    payer_id: study.payer_id,
    doctor_id: study.doctor_id,
    technician_id: study.technician_id,
    radiologist_id: study.radiologist_id,
    study_date: toLocalInput(study.study_date),
    study_type_ids: study.study_types.map((s) => s.id),
    notes: study.notes || '',
  };
  // Chips desde los costos reales del estudio (nombre + precio cobrado).
  panelSelectedStudies.value = study.costs.map((c) => ({
    id: c.study_type.id,
    name: c.study_type.name,
    price: parseFloat(c.price),
  }));
  panelStudyQuery.value = '';
  panelStudyResults.value = [];
  await panelDraft.check((p) => p.study_id === study.id);
  panelDraft.start();
};

const closePanel = () => {
  panelDraft.stop();
  selectedStudy.value = null;
};

const panelSubtotal = computed(() =>
  panelSelectedStudies.value.reduce((sum, st) => sum + (Number(st.price) || 0), 0),
);

const savePanel = () => {
  panelSaving.value = true;
  router.put(`/studies/${panelForm.value.study_id}`, panelForm.value, {
    preserveScroll: true,
    onSuccess: () => {
      panelDraft.clear();
      closePanel();
      successMessage.value = term('worklist.guardado_ok', 'Estudio guardado correctamente.');
      setTimeout(() => { successMessage.value = null; }, 5000);
    },
    onFinish: () => { panelSaving.value = false; },
  });
};

// ----------------------------------------------------
// ENTREGA DE RESULTADOS (3 → 4 con "a quién")
// ----------------------------------------------------
const deliverDialog = ref(false);
const deliverStudyObj = ref(null);
const deliverForm = ref({ delivered_to: '', notify_doctor: false });
const delivering = ref(false);

const openDeliver = (study) => {
  deliverStudyObj.value = study;
  deliverForm.value = { delivered_to: '', notify_doctor: false };
  deliverDialog.value = true;
};

// Entrega en persona (canal por defecto).
// `deliveredTo` es el «a quién» por omisión del canal; no se escribe en el formulario para que,
// si el servidor rechaza (p. ej. paciente sin correo), el campo siga como lo dejó Recepción (BX-15).
const submitDeliver = (channel = 'persona', recipients = {}, deliveredTo = '') => {
  delivering.value = true;
  router.post(`/studies/${deliverStudyObj.value.id}/deliver`,
    {
      delivered_to: deliverForm.value.delivered_to || deliveredTo,
      channel,
      notify_patient: recipients.patient ?? true,
      notify_doctor: recipients.doctor ?? !!deliverForm.value.notify_doctor,
    }, {
    preserveScroll: true,
    onSuccess: () => {
      deliverDialog.value = false;
      successMessage.value = 'Entrega registrada correctamente.';
      setTimeout(() => { successMessage.value = null; }, 5000);
    },
    onFinish: () => { delivering.value = false; },
  });
};

// Entrega por CORREO: envía el PDF tokenizado al paciente y marca entregado.
const deliverByEmail = () => {
  submitDeliver('email', {}, 'Correo del paciente');
};

// Entrega por WhatsApp: abre wa.me con el enlace tokenizado y marca entregado.
const deliverByWhatsApp = async () => {
  delivering.value = true;
  try {
    const res = await fetch(`/studies/${deliverStudyObj.value.id}/result-link`, {
      headers: { Accept: 'application/json' }, credentials: 'same-origin',
    });
    const data = await res.json();
    if (!res.ok) { alertDialog(data.error || 'No se pudo generar el enlace.'); delivering.value = false; return; }
    // BX-24: el mismo diálogo que «Compartir WhatsApp»: muestra el celular registrado y deja corregirlo.
    const digits = await askWhatsAppDigits((data.patient_phone || '').trim());
    if (digits === null) { delivering.value = false; return; }
    const msg = `Resultados de su estudio (${brand.value.clinic_name}): ${data.url}`;
    window.open(`https://wa.me/${digits}?text=${encodeURIComponent(msg)}`, '_blank', 'noopener');
    submitDeliver('whatsapp', {}, 'WhatsApp');
  } catch {
    alertDialog('Error de red al generar el enlace.');
    delivering.value = false;
  }
};

// Envío de la interpretación firmada DESDE el panel/drawer (recepción manda manual por correo/WhatsApp).
// Reusa el flujo de entrega sobre el estudio seleccionado.
// PA-08: solo al médico que envía (la «carta al médico», sin el enlace del paciente).
const sendSelectedToDoctor = () => {
  deliverStudyObj.value = selectedStudy.value;
  deliverForm.value.delivered_to = 'Correo del médico que envía';
  submitDeliver('email', { patient: false, doctor: true });
};
const sendSelectedByEmail = () => {
  deliverStudyObj.value = selectedStudy.value;
  deliverForm.value.delivered_to = 'Correo del paciente';
  deliverForm.value.notify_doctor = false;
  deliverByEmail();
};
const sendSelectedByWhatsApp = () => {
  deliverStudyObj.value = selectedStudy.value;
  deliverForm.value.delivered_to = 'WhatsApp';
  deliverByWhatsApp();
};

const formatDate = (dateStr) => {
  if (!dateStr) return '';
  const d = new Date(dateStr);
  return d.toLocaleString('es-MX', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit'
  });
};

const calculateAge = (birthDateStr) => {
  if (!birthDateStr) return '';
  const birth = new Date(birthDateStr);
  const today = new Date();
  let age = today.getFullYear() - birth.getFullYear();
  const m = today.getMonth() - birth.getMonth();
  if (m < 0 || (m === 0 && today.getDate() < birth.getDate())) {
    age--;
  }
  return age;
};

// KPIs (presentación reskin; cifras desde props.kpis, sin cambiar el shape).
const kpiCards = computed(() => (props.showMoney ? allKpiCards.value : allKpiCards.value.slice(0, 1)));
const allKpiCards = computed(() => [
  {
    label: term('worklist.estudios_hoy', 'Estudios hoy'),
    value: String(props.kpis?.today_count ?? 0),
    hint: 'Registrados en la fecha actual',
    tone: 'text-foreground',
    icon: ClipboardList,
    iconWrap: 'bg-sky-50 text-sky-600',
  },
  {
    label: 'Recaudación hoy',
    value: '$' + formatPrice(props.kpis?.today_collection),
    hint: 'Dinero ingresado hoy (c/IVA)',
    tone: 'text-primary',
    icon: CashRegister,
    iconWrap: 'bg-teal-50 text-primary',
  },
  {
    label: term('worklist.pendientes', 'Estudios pendientes'),
    value: String(props.kpis?.pending_count ?? 0),
    hint: 'Pacientes en lista sin saldar pago',
    tone: 'text-amber-600',
    icon: AlertTriangle,
    iconWrap: 'bg-amber-50 text-amber-600',
  },
  {
    label: 'Por cobrar',
    value: '$' + formatPrice(props.kpis?.pending_total),
    hint: 'Monto pendiente de cobro s/descuento',
    tone: 'text-rose-600',
    icon: DollarSign,
    iconWrap: 'bg-rose-50 text-rose-600',
  },
]);

// ----------------------------------------------------
// ALTA DE ESTUDIOS (DRAWER FLOW)
// ----------------------------------------------------
const createDrawer = ref(false);
const patientSearchMode = ref(true);
// Urgencias: paciente no identificado (cédula 100).
const anonMode = ref(false);
const savingStudy = ref(false);

const createStudyForm = ref({
  patient_id: null,
  // New Patient info
  first_name: '',
  paternal_last_name: '',
  maternal_last_name: '',
  gender: 'M',
  birth_date: '',
  phone_primary: '',
  phone_secondary: '',
  email: '',
  address: '',
  state: brand.value.default_state,
  municipality: brand.value.default_municipality,
  civil_status: 'Soltero/a',
  occupation: '',

  // Study Parameters
  branch_id: router.page?.props?.auth?.user?.branch_id || 1,
  payer_id: 1, // Default "Público en General"
  doctor_id: null,
  doctor_name: '',
  study_type_ids: [],
  placeholder_reason: '',
  notes: '',
});

// Patient Autocomplete Search
const patientSearchQuery = ref('');
const patientAutocompleteList = ref([]);
const selectedPatientObj = ref(null);
const patientListOpen = ref(false); // UI-only: visibilidad del dropdown del autocomplete

watch(patientSearchQuery, async (val) => {
  if (val && val.length >= 2) {
    try {
      const response = await fetch(`/patients/autocomplete?q=${encodeURIComponent(val)}`);
      patientAutocompleteList.value = await response.json();
    } catch (e) {
      console.error(e);
    }
  } else {
    patientAutocompleteList.value = [];
  }
});

const onPatientSelected = (patient) => {
  if (patient) {
    createStudyForm.value.patient_id = patient.id;
  } else {
    createStudyForm.value.patient_id = null;
  }
};

// UI-only: seleccionar un paciente de la lista del autocomplete (mantiene el wiring original).
const selectPatientFromList = (patient) => {
  selectedPatientObj.value = patient;
  patientSearchQuery.value = patient.label;
  patientListOpen.value = false;
  onPatientSelected(patient);
};

// Doctor Autocomplete Search
const doctorSearchQuery = ref('');
const doctorAutocompleteList = ref([]);
const selectedDoctorObj = ref(null);
const doctorListOpen = ref(false); // UI-only: visibilidad del dropdown del autocomplete

watch(doctorSearchQuery, async (val) => {
  if (val && val.length >= 2) {
    try {
      const response = await fetch(`/doctors/autocomplete?q=${encodeURIComponent(val)}`);
      doctorAutocompleteList.value = await response.json();
    } catch (e) {
      console.error(e);
    }
  } else {
    doctorAutocompleteList.value = [];
  }
});

const onDoctorSelected = (doc) => {
  if (doc) {
    createStudyForm.value.doctor_id = doc.id;
    createStudyForm.value.doctor_name = doc.name;
  } else {
    createStudyForm.value.doctor_id = null;
  }
};

// UI-only: seleccionar un médico de la lista del autocomplete (mantiene el wiring original).
const selectDoctorFromList = (doc) => {
  selectedDoctorObj.value = doc;
  doctorSearchQuery.value = doc.name ?? doc.label;
  doctorListOpen.value = false;
  onDoctorSelected(doc);
};

// Trigger pricing changes reactively in the UI
const getStudyTypePrice = (studyTypeId, payerId) => {
  const row = lookups.value.pricingMatrix[studyTypeId];
  if (row && row[payerId] !== undefined) {
    return parseFloat(row[payerId]);
  }
  return 0.00;
};

// UI-only: convenio cambió (recalcula precios; el server es la fuente de verdad).
const onPayerChanged = () => {};

// Buscador de estudios del drawer de Nuevo Registro (misma UX que agenda/panel).
const createStudyQuery = ref('');
const createStudyResults = ref([]);
let createStudyTimer = null;

watch(createStudyQuery, (val) => {
  clearTimeout(createStudyTimer);
  if (!val || val.length < 2) { createStudyResults.value = []; return; }
  createStudyTimer = setTimeout(async () => {
    try {
      const payer = createStudyForm.value.payer_id ?? '';
      const res = await fetch(`/agenda/study-types?q=${encodeURIComponent(val)}&payer_id=${payer}`);
      createStudyResults.value = await res.json();
    } catch { createStudyResults.value = []; }
  }, 250);
});

const addCreateStudy = (st) => {
  if (!createStudyForm.value.study_type_ids.includes(st.id)) {
    createStudyForm.value.study_type_ids.push(st.id);
  }
  createStudyQuery.value = '';
  createStudyResults.value = [];
};

// UI-only: nombre de un tipo de estudio por id (para los chips de seleccionados).
const studyTypeName = (id) => lookups.value.studyTypes.find(st => st.id === id)?.name ?? id;
const removeStudyType = (id) => {
  createStudyForm.value.study_type_ids = createStudyForm.value.study_type_ids.filter(x => x !== id);
};

const computedClientSubtotal = computed(() => {
  const payerId = createStudyForm.value.payer_id;
  return createStudyForm.value.study_type_ids.reduce((sum, typeId) => {
    return sum + getStudyTypePrice(typeId, payerId);
  }, 0);
});

const openCreateDrawer = () => {
  // Reset form
  createStudyForm.value = {
    patient_id: null,
    first_name: '',
    paternal_last_name: '',
    maternal_last_name: '',
    gender: 'M',
    birth_date: '',
    phone_primary: '',
    phone_secondary: '',
    email: '',
    address: '',
    state: brand.value.default_state,
    municipality: brand.value.default_municipality,
    civil_status: 'Soltero/a',
    occupation: '',
    branch_id: router.page?.props?.auth?.user?.branch_id || props.catalogs.branches[0]?.id,
    payer_id: props.catalogs.payers[0]?.id || 1,
    doctor_id: null,
    doctor_name: '',
    study_type_ids: [],
    placeholder_reason: '',
    notes: '',
    estimated_age: '',
    urgent: false,
  };
  anonMode.value = false;
  selectedPatientObj.value = null;
  selectedDoctorObj.value = null;
  patientSearchQuery.value = '';
  doctorSearchQuery.value = '';
  createStudyQuery.value = '';
  createStudyResults.value = [];
  patientSearchMode.value = true;
  createDrawer.value = true;
};

// Etiqueta de forma de pago desde el catálogo del backend (PaymentMethod).
const methodLabel = (value) =>
  props.catalogs.paymentMethods?.find((m) => m.value === value)?.label ?? value;

// ----------------------------------------------------
// CAPTURA POR FOTO DE IDENTIFICACIÓN (IA)
// ----------------------------------------------------
const idFileInput = ref(null);
const scanState = ref({ loading: false, error: null, result: null });

const triggerIdScan = () => {
  scanState.value.error = null;
  idFileInput.value?.click();
};

const onIdFileSelected = async (e) => {
  const file = e.target.files?.[0];
  if (!file) return;
  scanState.value = { loading: true, error: null, result: null };
  try {
    const fd = new FormData();
    fd.append('image', file);
    const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');
    const res = await fetch('/patients/scan-id', {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': xsrf, Accept: 'application/json' },
      body: fd,
      credentials: 'same-origin',
    });
    const data = await res.json();
    if (!res.ok) {
      scanState.value.error = data.error || 'No se pudo leer la identificación.';
      return;
    }
    // Prellenar solo los campos detectados; recepción revisa y corrige antes de guardar.
    const f = data.fields || {};
    ['first_name', 'paternal_last_name', 'maternal_last_name', 'gender', 'birth_date', 'state', 'municipality', 'address']
      .forEach((k) => { if (f[k]) createStudyForm.value[k] = f[k]; });
    scanState.value.result = data;
  } catch (err) {
    scanState.value.error = 'Error de red al escanear la identificación.';
  } finally {
    scanState.value.loading = false;
    e.target.value = '';
  }
};

const submitCreateStudy = () => {
  savingStudy.value = true;
  const { urgent, ...form } = createStudyForm.value;
  const payload = anonMode.value
    ? { ...form, patient_id: null, unidentified: true, priority: 'urgente' }
    : { ...form, unidentified: false, estimated_age: null, priority: urgent ? 'urgente' : 'normal' };
  router.post('/studies', payload, {
    preserveState: false,
    preserveScroll: true,
    onSuccess: () => {
      createDrawer.value = false;
      successMessage.value = term('worklist.registrado_ok', 'Estudio y paciente registrados exitosamente.');
      setTimeout(() => { successMessage.value = null; }, 5000);
    },
    onFinish: () => {
      savingStudy.value = false;
    }
  });
};

// ----------------------------------------------------
// ORDEN DE SOLICITUD ADJUNTA (tab Solicitud): queda en el expediente (kind solicitud)
// ----------------------------------------------------
const requestFile = ref(null);
const requestFileInput = ref(null);
const uploadingRequestFile = ref(false);

// Tras subir/borrar, el panel sigue abierto con el estudio refrescado del servidor.
function refreshSelectedStudy(id) {
  selectedStudy.value = props.studies.find((s) => s.id === id) ?? selectedStudy.value;
}
function uploadRequestFile() {
  if (!selectedStudy.value || !requestFile.value) return;
  const id = selectedStudy.value.id;
  uploadingRequestFile.value = true;
  router.post(`/studies/${id}/request-files`, { file: requestFile.value }, {
    forceFormData: true,
    preserveState: true,
    preserveScroll: true,
    onSuccess: () => {
      requestFile.value = null;
      if (requestFileInput.value) requestFileInput.value.value = '';
      refreshSelectedStudy(id);
    },
    onFinish: () => { uploadingRequestFile.value = false; },
  });
}
async function deleteRequestFile(f) {
  if (!selectedStudy.value || !(await confirmDialog({
    title: 'Eliminar adjunto', message: `¿Eliminar el adjunto "${f.title}"? La bitácora conserva el registro.`,
    confirmText: 'Eliminar', tone: 'destructive',
  }))) return;
  const id = selectedStudy.value.id;
  router.delete(`/request-files/${f.id}`, {
    preserveState: true,
    preserveScroll: true,
    onSuccess: () => refreshSelectedStudy(id),
  });
}

// ----------------------------------------------------
// COBRO POS (CHECKOUT MODAL FLOW)
// ----------------------------------------------------
const checkoutDialog = ref(false);
const checkoutStudy = ref(null);
const payingPOS = ref(false);

const checkoutForm = ref({
  study_ids: [],
  discount_type: 'pesos',
  discount_amount: 0,
  discount_reason_id: null,
  // Formas de pago (split): una o varias. Cada una {method, amount, card…, reference, covers}.
  tenders: [{ method: 'efectivo', amount: null, card_last4: '', card_bank: '', reference: '', covers: [] }],
  discount_approver_pin: '',
  invoice_intent: '', // '' = sin factura (el servidor lo guarda como NULL)
  is_drill: false,
  billing_folio: '',
  notes: '',
});

// Formas elegibles a mano en el POS (catálogo: visibles y no-puntos).
const selectableMethods = computed(() => (props.catalogs.paymentMethods || []).filter((m) => m.selectable));
// ¿La forma MUESTRA campos de tarjeta / referencia? Son opcionales; vienen del enum.
function tenderCapturesCard(method) {
  return props.catalogs.paymentMethods?.find((m) => m.value === method)?.capturesCard ?? false;
}
function tenderCapturesReference(method) {
  return props.catalogs.paymentMethods?.find((m) => m.value === method)?.capturesReference ?? false;
}
function newTender(amount = null, covers = []) {
  return { method: 'efectivo', amount, card_last4: '', card_bank: '', reference: '', covers };
}

// Servicios del cobro ("estudio:servicio") para el "qué ampara" de un mixto.
const checkoutLines = computed(() => {
  const st = checkoutStudy.value;
  if (!st) return [];
  return (st.costs || []).map((c) => ({ key: `${st.id}:${c.study_type_id}`, label: c.study_type?.name ?? 'Servicio' }));
});

const openCheckoutModal = (study) => {
  checkoutStudy.value = study;
  // Total inicial (sin descuento) para prellenar la primera forma de pago.
  const total = Math.round(study.costs.reduce((s, c) => s + parseFloat(c.price), 0) * 1.16 * 100) / 100;
  pointsToApply.value = 0;
  checkoutForm.value = {
    study_ids: [study.id],
    discount_type: 'pesos',
    discount_amount: 0,
    discount_reason_id: null,
    tenders: [newTender(total)],
    discount_approver_pin: '',
    invoice_intent: '',
    is_drill: false,
    billing_folio: '',
    notes: '',
  };
  checkoutDialog.value = true;
};

// Agregar / quitar formas de pago.
const addTender = () => {
  const remaining = fromCents(Math.max(0, checkoutTotalCents.value - tendersCents.value));
  // Al volverse mixto, cada forma arranca amparando todos los servicios; la caja desmarca lo que no.
  const all = checkoutLines.value.map((l) => l.key);
  checkoutForm.value.tenders.forEach((t) => { if (!t.covers.length) t.covers = [...all]; });
  checkoutForm.value.tenders.push(newTender(remaining || null, [...all]));
};
const removeTender = (i) => {
  if (checkoutForm.value.tenders.length > 1) checkoutForm.value.tenders.splice(i, 1);
};

// Abre la nota de venta imprimible en pestaña nueva (vista blade con window.print,
// mismo patrón que el PDF de interpretaciones).
const openReceipt = (paymentId) => {
  window.open(`/payments/${paymentId}/receipt`, '_blank');
};

// Recalculates dynamically in frontend matching strict server formulas
const checkoutCalculatedMath = computed(() => {
  if (!checkoutStudy.value) return { subtotal: 0, discountReal: 0, netSubtotal: 0, tax: 0, total: 0 };

  const subtotal = checkoutStudy.value.costs.reduce((sum, cost) => sum + parseFloat(cost.price), 0);
  const discAmount = parseFloat(checkoutForm.value.discount_amount) || 0;

  let discountReal = 0;
  if (checkoutForm.value.discount_type === 'percentage') {
    discountReal = subtotal * (discAmount / 100);
  } else {
    discountReal = discAmount;
  }

  if (discountReal > subtotal) {
    discountReal = subtotal;
  }

  const netSubtotal = subtotal - discountReal;
  const tax = netSubtotal * 0.16;
  const total = netSubtotal * 1.16;

  return {
    subtotal,
    discountReal,
    netSubtotal,
    tax,
    total,
  };
});

// Si hay descuento aplicado, el motivo es obligatorio (paridad con el backend).
const discountReasonMissing = computed(() =>
  checkoutCalculatedMath.value.discountReal > 0 && !checkoutForm.value.discount_reason_id,
);

// Comparaciones en centavos enteros (BM-02): el total con IVA se redondea al centavo, como en el servidor;
// en float 3,710.0048 contra 3,710.00 daba «Faltan $0.00» con el importe exacto.
const checkoutTotalCents = computed(() => toCents(checkoutCalculatedMath.value.total));
// Suma de las formas de pago capturadas.
const tendersCents = computed(() => sumCents(checkoutForm.value.tenders));
const tendersSum = computed(() => fromCents(tendersCents.value));
// Cambio = suma de formas − total (la sobra, normalmente el efectivo). Nunca negativo.
const checkoutChange = computed(() => fromCents(Math.max(0, tendersCents.value - checkoutTotalCents.value)));
// Faltante: si las formas no cubren el total.
const checkoutShort = computed(() => fromCents(Math.max(0, checkoutTotalCents.value - tendersCents.value)));

// Espejo de las reglas del servidor (la autoridad es PaymentController::store).
const checkoutDiscountPercent = computed(() => {
  const m = checkoutCalculatedMath.value;
  return m.subtotal > 0 ? (m.discountReal / m.subtotal) * 100 : 0;
});
const inertiaPage = usePage();
const discountNeedsApproval = computed(() =>
  checkoutDiscountPercent.value > 10.0001 && !(inertiaPage.props.auth?.can?.es_admin),
);
const nonCashExceeds = computed(() =>
  sumCents(checkoutForm.value.tenders, (t) => t.method !== 'efectivo') > checkoutTotalCents.value,
);
const coversMissing = computed(() => {
  const tenders = checkoutForm.value.tenders || [];
  if (tenders.length < 2) return false;
  const covered = new Set(tenders.flatMap((t) => t.covers || []));
  return tenders.some((t) => !(t.covers || []).length) || checkoutLines.value.some((l) => !covered.has(l.key));
});
// ── Tarjeta de cliente frecuente (espejo de LoyaltyService; la autoridad es el servidor) ──
const pointsToApply = ref(0);
const loyaltyEligible = computed(() =>
  !!checkoutStudy.value
  && props.loyalty?.public_payer_id != null
  && checkoutStudy.value.payer_id === props.loyalty.public_payer_id
  && !checkoutForm.value.is_drill,
);
const loyaltyBalance = computed(() =>
  checkoutStudy.value ? Number(props.loyalty?.balances?.[checkoutStudy.value.patient_id] ?? 0) : 0,
);
const pointsApplied = computed(() =>
  (checkoutForm.value.tenders || []).filter((t) => t.method === 'puntos').reduce((s, t) => s + (parseFloat(t.amount) || 0), 0),
);
const maxRedeemable = computed(() =>
  Math.max(0, Math.floor(Math.min(loyaltyBalance.value, checkoutCalculatedMath.value.total) * 100 + 1e-6) / 100),
);
// Puntos a ganar: % de cada servicio sobre lo realmente cobrado con IVA (sin puntos ni cortesía).
const pointsToEarn = computed(() => {
  const st = checkoutStudy.value;
  const m = checkoutCalculatedMath.value;
  if (!st || m.subtotal <= 0) return 0;
  const factor = (m.subtotal - m.discountReal) / m.subtotal;
  const notPaid = (checkoutForm.value.tenders || []).filter((t) => ['cortesia', 'puntos'].includes(t.method)).reduce((s, t) => s + (parseFloat(t.amount) || 0), 0);
  const paid = m.total > 0 ? Math.max(0, (m.total - notPaid) / m.total) : 0;
  const pts = (st.costs || []).reduce((s, c) => {
    const pct = c.study_type?.points_percent ?? 2;
    return s + parseFloat(c.price) * factor * 1.16 * paid * (pct / 100);
  }, 0);
  return Math.round(pts * 100) / 100;
});
function applyPoints() {
  const pts = Math.min(Math.max(0, Number(pointsToApply.value) || 0), maxRedeemable.value);
  if (pts <= 0) return;
  const all = checkoutLines.value.map((l) => l.key);
  const tenders = checkoutForm.value.tenders;
  tenders.forEach((t) => { if (!t.covers.length) t.covers = [...all]; });
  // Lo que se paga con puntos se descuenta de la primera forma (normalmente el efectivo prellenado).
  const first = tenders.find((t) => t.method !== 'puntos');
  if (first) first.amount = Math.max(0, Math.round(((parseFloat(first.amount) || 0) - pts) * 100) / 100);
  tenders.push({ ...newTender(pts, [...all]), method: 'puntos' });
  pointsToApply.value = pts;
}
function removePoints() {
  const tenders = checkoutForm.value.tenders;
  const pts = pointsApplied.value;
  checkoutForm.value.tenders = tenders.filter((t) => t.method !== 'puntos');
  const first = checkoutForm.value.tenders[0];
  if (first) first.amount = Math.round(((parseFloat(first.amount) || 0) + pts) * 100) / 100;
  if (checkoutForm.value.tenders.length === 1) checkoutForm.value.tenders[0].covers = [];
  pointsToApply.value = 0;
}

// Primer motivo que impide cobrar (texto del botón), o null.
const checkoutBlocker = computed(() => {
  if (checkoutShort.value > 0) return `Faltan $${formatPrice(checkoutShort.value)}`;
  if (discountReasonMissing.value) return 'Falta motivo de descuento';
  if (discountNeedsApproval.value && !checkoutForm.value.discount_approver_pin) return 'Falta PIN del Administrador';
  if (coversMissing.value) return 'Falta indicar qué ampara';
  if (nonCashExceeds.value) return 'Solo el efectivo da cambio';
  return null;
});

const submitPOSPayment = async () => {
  // Aviso antes de cerrar la venta de un cliente frecuente: nombre, saldo y puntos a ganar.
  if (loyaltyEligible.value) {
    const p = checkoutStudy.value.patient;
    const canje = pointsApplied.value > 0 ? `\nCanje: ${formatPrice(pointsApplied.value)} pts` : '';
    const ok = await confirmDialog({
      title: 'Cliente frecuente',
      message: `${p.first_name} ${p.paternal_last_name}\nSaldo: ${formatPrice(loyaltyBalance.value)} pts${canje}\nCon este cobro gana ≈ ${formatPrice(pointsToEarn.value)} pts.\n\n¿Confirmar el cobro?`,
      confirmText: 'Confirmar cobro',
    });
    if (!ok) return;
  }
  payingPOS.value = true;
  // Una forma en $0 (p. ej. el efectivo cuando los puntos cubren todo) no es renglón de pago.
  const payload = {
    ...checkoutForm.value,
    tenders: (checkoutForm.value.tenders || []).filter((t) => (parseFloat(t.amount) || 0) > 0),
  };
  router.post('/payments', payload, {
    // Si el servidor rechaza (PIN, qué ampara…), el POS sigue abierto con el motivo a la vista.
    preserveState: 'errors',
    preserveScroll: true,
    onSuccess: () => {
      checkoutDialog.value = false;
      // El pago NO cambia el estado clínico (regla del ciclo RIS); solo el cobro.
      successMessage.value = 'Pago registrado correctamente.';
      setTimeout(() => { successMessage.value = null; }, 5000);
    },
    onFinish: () => {
      payingPOS.value = false;
    }
  });
};

</script>
