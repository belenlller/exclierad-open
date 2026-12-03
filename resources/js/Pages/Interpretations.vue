<template>
  <AppLayout>
    <!-- Aviso flotante: análisis IA (MedGemma) listo. Visible aunque el médico esté en otro estudio. -->
    <div v-if="aiAlert" class="fixed right-4 top-4 z-50 w-[22rem] max-w-[90vw] rounded-lg border border-emerald-300 bg-white shadow-lg dark:border-emerald-800 dark:bg-zinc-900">
      <div class="flex items-start gap-3 p-4">
        <div class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-emerald-600 dark:bg-emerald-900/50 dark:text-emerald-300">
          <CheckCircle2 class="h-5 w-5" />
        </div>
        <div class="min-w-0 flex-1">
          <p class="text-sm font-semibold text-foreground">Interpretación IA lista</p>
          <p class="mt-0.5 text-xs text-muted-foreground">MedGemma terminó el análisis de <strong>{{ aiAlert.patient }}</strong>.</p>
          <div class="mt-2 flex gap-2">
            <Button type="button" size="sm" variant="primary" @click="insertAnalysisText(aiAlert.text)">
              <FileEdit class="h-3.5 w-3.5" /> Insertar
            </Button>
            <Button type="button" size="sm" variant="secondary" @click="aiAlert = null">Cerrar</Button>
          </div>
        </div>
      </div>
    </div>

    <!-- Sesiones de colaboración en tiempo real a las que me invitaron (docs/COLABORACION.md). -->
    <CollabInvitations class="mb-4" />

    <!-- Mensajes de éxito / error (flash de sesión: envío de correo, aprobaciones, etc.) -->
    <div
      v-if="successMessage"
      class="mb-4 flex items-start gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700"
      role="status"
    >
      <CheckCircle2 class="mt-0.5 h-4 w-4 shrink-0" />
      <span>{{ successMessage }}</span>
    </div>
    <div
      v-if="errorMessage"
      class="mb-4 flex items-start gap-2 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700"
      role="alert"
    >
      <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
      <span>{{ errorMessage }}</span>
    </div>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-12">
      <!-- Columna izquierda: Bandeja de estudios (lista densa seleccionable) -->
      <Card class="lg:col-span-4">
        <CardHeader class="border-b border-border pb-4">
          <CardTitle class="flex items-center gap-2 text-base">
            <FolderOpen class="h-[18px] w-[18px] text-primary" />
            Bandeja de Estudios
          </CardTitle>
        </CardHeader>

        <CardContent class="space-y-4">
          <!-- Filtros -->
          <form @submit.prevent="applyFilters" class="space-y-3">
            <div class="relative">
              <Search class="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
              <Input
                v-model="filterForm.search"
                placeholder="Buscar paciente (nombre o apellidos, en cualquier orden)…"
                class="pl-8 pr-8"
                autocomplete="off"
                @input="onPatientInput"
                @focus="patientResults.length && (patientDropdownOpen = true)"
                @blur="closePatientDropdownSoon"
              />
              <button v-if="filterForm.search" type="button" class="absolute right-2 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground" @click="clearPatient">
                <X class="h-4 w-4" />
              </button>

              <!-- Lista de posibles pacientes (Meilisearch) -->
              <div v-if="patientDropdownOpen && (patientResults.length || patientLoading)"
                   class="absolute z-30 mt-1 max-h-72 w-full overflow-y-auto rounded-md border border-border bg-card shadow-lg">
                <div v-if="patientLoading && !patientResults.length" class="px-3 py-2 text-xs text-muted-foreground">Buscando…</div>
                <button v-for="p in patientResults" :key="p.id" type="button"
                        class="flex w-full flex-col items-start gap-0.5 border-b border-border/50 px-3 py-2 text-left last:border-0 hover:bg-muted"
                        @click="selectPatient(p)">
                  <span class="text-sm font-medium text-foreground">{{ lastFirst(p) }}</span>
                  <span class="text-[11px] text-muted-foreground">
                    {{ p.age != null ? p.age + ' años' : 's/edad' }} · {{ p.gender === 'F' ? 'Femenino' : (p.gender === 'M' ? 'Masculino' : '—') }}
                    · {{ p.studies_count }} {{ p.studies_count === 1 ? 'estudio' : 'estudios' }}
                  </span>
                </button>
                <div v-if="!patientLoading && !patientResults.length" class="px-3 py-2 text-xs text-muted-foreground">Sin coincidencias.</div>
              </div>
            </div>

            <!-- Chip del paciente seleccionado (muestra TODOS sus estudios, sin filtro de fecha) -->
            <div v-if="filterForm.patient_id" class="flex items-center justify-between gap-2 rounded-md border border-primary/30 bg-primary/5 px-3 py-1.5 text-xs text-primary">
              <span class="flex items-center gap-1.5 truncate"><User class="h-3.5 w-3.5 shrink-0" /> Paciente: <strong class="truncate">{{ selectedPatientLabel }}</strong> · todos sus estudios</span>
              <button type="button" class="shrink-0 hover:underline" @click="clearPatient">Quitar</button>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1">
                <label class="text-xs font-medium text-muted-foreground">Desde</label>
                <Input v-model="filterForm.start_date" type="date" />
              </div>
              <div class="space-y-1">
                <label class="text-xs font-medium text-muted-foreground">Hasta</label>
                <Input v-model="filterForm.end_date" type="date" />
              </div>
            </div>
            <div class="grid grid-cols-2 gap-3">
              <div class="space-y-1">
                <label class="text-xs font-medium text-muted-foreground">Médico que interpreta</label>
                <Select v-model="filterForm.medico_id">
                  <option :value="null">Todos</option>
                  <option value="sin-asignar">Sin asignar</option>
                  <option v-for="r in radiologists" :key="r.id" :value="r.id">{{ r.name }}</option>
                </Select>
              </div>
              <div class="space-y-1">
                <label class="text-xs font-medium text-muted-foreground">Estado</label>
                <Select v-model="filterForm.status">
                  <option :value="null">Todos</option>
                  <option v-for="s in statuses" :key="s.value" :value="s.value">{{ s.label }}</option>
                </Select>
              </div>
            </div>
            <!-- Cédula 114: listas de trabajo personalizables por el radiólogo (filtros guardados, campos y orden). -->
            <div class="space-y-1">
              <label for="i-saved" class="text-xs font-medium text-muted-foreground">Mis listas</label>
              <div class="flex gap-1">
                <Select id="i-saved" v-model="savedFilterName" class="min-w-0" @update:model-value="applySavedFilter">
                  <option :value="null">Elegir…</option>
                  <option v-for="f in listPrefsState.saved_filters" :key="f.name" :value="f.name">{{ f.name }}</option>
                </Select>
                <Button type="button" variant="secondary" size="icon" title="Guardar estos filtros como lista" aria-label="Guardar filtros" @click="saveCurrentFilter"><Bookmark class="h-4 w-4" /></Button>
                <Button v-if="savedFilterName" type="button" variant="secondary" size="icon" title="Borrar esta lista guardada" aria-label="Borrar lista guardada" @click="deleteSavedFilter"><Trash2 class="h-4 w-4" /></Button>
                <Button type="button" variant="secondary" size="icon" title="Datos de cada estudio y su orden" aria-label="Datos y orden de la bandeja" @click="openColumnsDialog"><Columns3 class="h-4 w-4" /></Button>
              </div>
            </div>
            <div class="flex gap-2">
              <Button type="submit" size="default" class="flex-1">
                <Search class="h-4 w-4" />
                Buscar Estudios
              </Button>
              <Button type="button" variant="secondary" title="Limpiar fechas (buscar en todo el histórico)" @click="clearDates">
                <FilterX class="h-4 w-4" />
              </Button>
            </div>
          </form>

          <div class="h-px bg-border"></div>
          <ListAutoRefresh :state="autoRefresh" />

          <!-- Lista de estudios -->
          <div v-if="studies.length > 0" class="max-h-[480px] space-y-1.5 overflow-y-auto pr-1">
            <button
              v-for="std in studies"
              :key="std.id"
              type="button"
              @click="selectStudy(std)"
              :class="cn(
                'w-full rounded-md border px-3 py-2.5 text-left transition-colors duration-150 ease-out',
                'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-1',
                selectedStudy?.id === std.id
                  ? 'border-primary bg-teal-50/60'
                  : 'border-border bg-card hover:bg-muted',
              )"
            >
              <div class="mb-1 flex items-center justify-between gap-2">
                <span class="truncate text-sm font-medium text-foreground">
                  {{ std.patient?.paternal_last_name }}, {{ std.patient?.first_name }}
                </span>
                <Badge :tone="statusTone(live.statuses.value[std.id]?.status ?? std.status)" class="shrink-0">
                  {{ statusLabel(live.statuses.value[std.id]?.status ?? std.status) }}
                </Badge>
              </div>
              <!-- Datos que eligió el radiólogo, en su orden (cédula 114). -->
              <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-muted-foreground">
                <template v-for="f in visibleColumns" :key="f.key">
                  <span v-if="f.key === 'servicios'" class="min-w-0 max-w-full truncate">{{ servicesLabel(std) }}</span>
                  <span v-else-if="f.key === 'avance' && (std.report_services?.length ?? 0) > 1" class="font-mono tabular-nums" :title="`${approvedCount(std)} de ${std.report_services.length} reportes aprobados`">
                    {{ approvedCount(std) }}/{{ std.report_services.length }}
                  </span>
                  <span v-else-if="f.key === 'folio'" class="font-mono tabular-nums text-[var(--text-subtle)]">Folio #{{ std.id }}</span>
                  <span v-else-if="f.key === 'fecha'" class="font-mono tabular-nums text-[var(--text-subtle)]">{{ formatDate(std.study_date) }}</span>
                  <Badge v-else-if="f.key === 'prioridad' && std.priority === 'urgente'" tone="rose" class="px-1.5 py-0 text-[10px]">Urgente</Badge>
                  <span v-else-if="f.key === 'unidad' && std.branch?.name" class="truncate">{{ std.branch.name }}</span>
                  <span v-else-if="f.key === 'referente' && std.doctor?.name" class="truncate">Envía: {{ std.doctor.name }}</span>
                </template>
                <!-- MF-02: hay texto preliminar del técnico o Recepción (no cambia el estado) -->
                <Badge v-if="std.preliminaries?.length" tone="sky" class="px-1.5 py-0 text-[10px]" title="Tiene texto preliminar del técnico o Recepción">Preliminar</Badge>
                <!-- Cédula 68: notas nuevas del equipo desde que se abrió la bandeja -->
                <Badge v-if="live.newNotes.value[std.id]" tone="sky" class="px-1.5 py-0 text-[10px]" title="Hay notas nuevas del equipo">Nota nueva</Badge>
              </div>
            </button>
          </div>
          <div v-else class="py-12 text-center text-sm text-[var(--text-subtle)]">
            No se encontraron estudios en este rango.
          </div>

          <!-- Datos de cada estudio en la bandeja y su orden (cédula 114): de cada radiólogo -->
          <Dialog v-model:open="columnsDialog" variant="modal" title="Datos de la bandeja" content-class="max-w-md">
            <div class="flex min-h-0 flex-col">
              <div class="shrink-0 border-b border-border px-5 py-4 pr-12">
                <h2 class="text-base font-semibold text-foreground">Datos y orden de la bandeja</h2>
                <p class="text-xs text-muted-foreground">Solo cambia tu bandeja. El paciente y el estado se muestran siempre.</p>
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
        </CardContent>
      </Card>

      <!-- Columna derecha: Panel de interpretación -->
      <Card v-if="selectedStudy" class="lg:col-span-8">
        <CardContent class="space-y-6">
          <!-- Cabecera del paciente/estudio activo -->
          <div class="flex items-start justify-between gap-4">
            <div class="min-w-0">
              <h1 class="truncate text-xl font-semibold text-foreground">
                {{ lastFirst(selectedStudy.patient) }}
              </h1>
              <p class="mt-1 text-sm text-muted-foreground">
                {{ servicesLabel(selectedStudy) }}
                <span class="text-[var(--text-subtle)]">•</span>
                <span class="font-mono tabular-nums">Folio #{{ selectedStudy.id }}</span>
              </p>
            </div>
            <div class="shrink-0 text-right">
              <Badge tone="teal">{{ selectedStudy.branch?.name }}</Badge>
              <p class="mt-2 text-xs text-[var(--text-subtle)]">
                Registrado: <span class="font-mono tabular-nums">{{ formatDate(selectedStudy.study_date) }}</span>
              </p>
            </div>
          </div>

          <!-- Médico referente (numerales 14 y 66): imágenes del estudio que envió, con su permiso propio. -->
          <ReferrerImagingActions v-if="isReferrer" :study-id="selectedStudy.id" />
          <!-- Matriz 2, renglón 12: aviso si otra persona tiene abierto este estudio (no bloquea). -->
          <StudyPresenceAlert v-if="!isReferrer" :key="`presencia-${selectedStudy.id}`" :study-id="selectedStudy.id" context="interpretacion" class="mt-2" />
          <!-- Matriz 2, renglón 15: accesos temporales al estudio (solo quien concede lo ve). -->
          <StudyAccessGrants v-if="!isReferrer" :key="`accesos-${selectedStudy.id}`" :study-id="selectedStudy.id" class="mt-2" />

          <!-- Pestañas con flechas que DESPLAZAN la tira (la barra puede desbordarse); no cambian la
               pestaña activa. Se atenúan cuando ya no hay más hacia ese lado. El perfil
               (Configuración → App Procedimientos) decide qué tabs se muestran. -->
          <Tabs v-model="activeTab">
            <div class="flex items-center gap-1 border-b border-border">
              <button type="button" @click="scrollTabs(-1)" title="Anterior" aria-label="Ver pestañas anteriores"
                :disabled="!tabCanPrev" :aria-controls="tabScrollerId"
                class="flex h-8 w-7 shrink-0 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-30">
                <ChevronLeft class="h-4 w-4" />
              </button>
              <div :id="tabScrollerId" ref="tabScroller" class="flex-1 overflow-x-auto [&::-webkit-scrollbar]:hidden" style="scrollbar-width:none"
                @scroll.passive="updateTabArrows">
                <TabsList class="w-max flex-nowrap border-b-0">
                  <TabsTrigger v-if="isTab('interpretacion')" value="interpretacion">
                    <FileEdit class="h-4 w-4" />
                    Interpretación
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('residente')" value="residente">
                    <Bot class="h-4 w-4" />
                    Residente IA
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('imagenes')" value="imagenes">
                    <ImageIcon class="h-4 w-4" />
                    Imágenes
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('materiales')" value="materiales">
                    <Stethoscope class="h-4 w-4" />
                    Insumos Consumidos
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('solicitud')" value="solicitud">
                    <ClipboardList class="h-4 w-4" />
                    Datos de Solicitud
                  </TabsTrigger>
                  <!-- Ilustración para paciente: solo estudios de mastografía (MG), con bandera y permiso. -->
                  <TabsTrigger v-if="isTab('ilustracion') && isMammoStudy" value="ilustracion">
                    <ScanSearch class="h-4 w-4" />
                    Ilustración para paciente
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('anestesia')" value="anestesia">
                    <Syringe class="h-4 w-4" />
                    Anestesia
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('checklist')" value="checklist">
                    <ShieldCheck class="h-4 w-4" />
                    Cirugía segura
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('consentimientos')" value="consentimientos">
                    <FileSignature class="h-4 w-4" />
                    Consentimientos
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('notasqx')" value="notasqx">
                    <Scissors class="h-4 w-4" />
                    Notas Qx
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('enfermeria')" value="enfermeria">
                    <HeartPulse class="h-4 w-4" />
                    Enfermería
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('ingreso')" value="ingreso">
                    <LogIn class="h-4 w-4" />
                    Nota de ingreso
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('preoperatoria')" value="preoperatoria">
                    <ClipboardList class="h-4 w-4" />
                    Preoperatoria
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('evoluciones')" value="evoluciones">
                    <Activity class="h-4 w-4" />
                    Evoluciones
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('kardex')" value="kardex">
                    <ClipboardList class="h-4 w-4" />
                    Kárdex
                  </TabsTrigger>
                  <TabsTrigger v-if="isTab('recetas')" value="recetas">
                    <Pill class="h-4 w-4" />
                    Recetas
                  </TabsTrigger>
                </TabsList>
              </div>
              <button type="button" @click="scrollTabs(1)" title="Siguiente" aria-label="Ver pestañas siguientes"
                :disabled="!tabCanNext" :aria-controls="tabScrollerId"
                class="flex h-8 w-7 shrink-0 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-30">
                <ChevronRight class="h-4 w-4" />
              </button>
            </div>

            <!-- Pestaña: Interpretación -->
            <TabsContent value="interpretacion">
              <!-- Un reporte por servicio (como el sistema anterior): cada uno se redacta, guarda,
                   aprueba e imprime por separado; el PDF combinado junta los del estudio. -->
              <div v-if="reportServices.length > 1" class="mb-4 space-y-2">
                <div class="flex items-center justify-between gap-2">
                  <span class="text-xs font-medium text-muted-foreground">
                    Servicios del estudio ·
                    <span class="font-mono tabular-nums">{{ approvedCount(selectedStudy) }}/{{ reportServices.length }}</span> aprobados
                  </span>
                  <Button v-if="studyReportsCount > 1" type="button" variant="ghost" size="sm" @click="viewStudyPdf">
                    <FileText class="h-3.5 w-3.5" /> PDF combinado
                  </Button>
                </div>
                <div class="flex flex-wrap gap-2" role="tablist" aria-label="Servicios del estudio">
                  <button
                    v-for="s in reportServices"
                    :key="s.id"
                    type="button"
                    role="tab"
                    :aria-selected="Number(s.id) === Number(selectedTypeId)"
                    :class="cn(
                      'flex items-center gap-2 rounded-md border px-3 py-1.5 text-left text-sm transition-colors duration-150 ease-out',
                      'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-1',
                      Number(s.id) === Number(selectedTypeId)
                        ? 'border-primary bg-teal-50/60 text-foreground'
                        : 'border-border bg-card text-muted-foreground hover:bg-muted',
                    )"
                    @click="selectService(s.id)"
                  >
                    <span class="font-medium">{{ s.name }}</span>
                    <Badge :tone="serviceState(selectedStudy, s.id).tone">{{ serviceState(selectedStudy, s.id).label }}</Badge>
                  </button>
                </div>
              </div>

              <!-- NOM-004: el reporte aprobado se lee, no se edita; «Corregir» abre una versión nueva. -->
              <div v-if="isApproved && !isResident" class="mb-4 rounded-lg border border-border">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-border bg-muted/40 px-4 py-2.5">
                  <span class="flex items-center gap-2 text-sm font-medium text-foreground">
                    <Lock class="h-4 w-4 text-[var(--success)]" />
                    Reporte aprobado · versión <span class="font-mono tabular-nums">{{ selectedStudyInterpretation.version }}</span>
                  </span>
                  <span class="text-xs text-muted-foreground">
                    Firmado por {{ selectedStudyInterpretation.approver?.name || selectedStudyInterpretation.user?.name || '—' }}
                    <template v-if="selectedStudyInterpretation.approved_at">
                      · <span class="font-mono tabular-nums">{{ formatDate(selectedStudyInterpretation.approved_at) }}</span>
                    </template>
                  </span>
                </div>
                <div class="max-h-[420px] overflow-y-auto px-4 py-3">
                  <ReportBody :interpretation="selectedStudyInterpretation" />
                </div>
                <div v-if="!correcting && canWriteReport" class="flex justify-end border-t border-border px-4 py-2">
                  <Button type="button" size="sm" variant="secondary" @click="correcting = true">
                    <FileEdit class="h-3.5 w-3.5" /> Corregir (versión nueva)
                  </Button>
                </div>
              </div>

              <!-- Quien solo consulta (Recepción, Dependencia): lo no aprobado no se muestra ni se imprime. -->
              <div v-if="!canEditReport && !isApproved" class="mb-4 rounded-md border border-border bg-muted/30 px-4 py-3 text-sm text-muted-foreground">
                El reporte de este servicio todavía no está aprobado. Podrás consultarlo e imprimirlo cuando el radiólogo lo firme.
              </div>

              <!-- PA-14: texto preliminar del técnico o Recepción («Revisado» del viejo). No se aprueba ni sale en PDF. -->
              <div
                v-if="!isApproved && (canWritePreliminary || (canWriteReport && selectedPreliminary))"
                class="mb-4 space-y-2 rounded-md border border-sky-200 bg-sky-50/50 p-3"
              >
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <span class="text-xs font-semibold text-sky-800">Texto preliminar · no se aprueba ni sale en el PDF</span>
                  <span v-if="selectedPreliminary" class="text-[11px] text-sky-700/80">
                    {{ selectedPreliminary.user?.name || '—' }} · <span class="font-mono tabular-nums">{{ formatDate(selectedPreliminary.updated_at) }}</span>
                  </span>
                </div>
                <template v-if="canWritePreliminary">
                  <Textarea v-model="preliminaryText" rows="5" placeholder="Hallazgos preliminares para el radiólogo…" class="text-sm" />
                  <div class="flex justify-end">
                    <Button type="button" size="sm" :disabled="preliminarySaving || !preliminaryText.trim()" @click="savePreliminary">
                      {{ preliminarySaving ? 'Guardando…' : 'Guardar preliminar' }}
                    </Button>
                  </div>
                </template>
                <template v-else>
                  <p class="whitespace-pre-wrap text-sm text-foreground">{{ selectedPreliminary.text }}</p>
                  <div v-if="showEditor" class="flex justify-end">
                    <Button type="button" size="sm" variant="secondary" @click="usePreliminary">Usar como base del reporte</Button>
                  </div>
                </template>
              </div>

              <!-- Matriz 2, renglones 14 y 25: estudios combinados bajo un mismo informe -->
              <ReportCombinePanel
                v-if="selectedTypeId && canWriteReport && !isResident"
                class="mb-4"
                :study-id="selectedStudy.id"
                :study-type-id="selectedTypeId"
                :approved="isApproved"
              />

              <!-- Matriz 2, renglones 24, 61 y 62: documentos del paciente (CDA, PDF, imágenes, HTML, XML, TXT, DOC, RTF) -->
              <PatientDocumentsPanel
                v-if="selectedStudy?.patient_id"
                class="mb-4"
                :patient-id="selectedStudy.patient_id"
                :study-id="selectedStudy.id"
                :can-upload="!!authCan.editar"
                :can-link="canWriteReport && !isResident"
              />

              <!-- Cédula PACS/RIS: previos, plantillas en árbol, doble lectura, formularios, notas y PACS, sin salir del examen -->
              <ReportWorkspacePanel
                v-if="selectedTypeId"
                class="mb-4"
                :study="selectedStudy"
                :study-type-id="selectedTypeId"
                :interpretation="selectedStudyInterpretation"
                :can-write="canWriteReport && !isApproved"
                :can-approve="canApproveRole && !isResident"
                :new-notes="live.newNotes.value[selectedStudy.id] || 0"
                @apply-template="applyTemplateFromTree"
                @insert-phrase="insertPhrase"
                @insert-text="insertReportText"
                @notes-seen="live.clearNotes(selectedStudy.id)"
              />

              <form @submit.prevent="saveDraft" class="space-y-4">
                <!-- Borrador recuperable (autoguardado): el médico no pierde texto -->
                <div
                  v-if="editorDraft.restoreAvailable.value"
                  class="flex items-center justify-between gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-700"
                >
                  <span class="flex items-center gap-1.5">
                    <History class="h-3.5 w-3.5" /> Hay una interpretación sin guardar de una sesión anterior.
                  </span>
                  <span class="flex gap-2">
                    <button type="button" class="font-medium underline" @click="restoreEditorDraft">Recuperar</button>
                    <button type="button" class="text-amber-600/80" @click="editorDraft.discard()">Descartar</button>
                  </span>
                </div>

                <div v-if="correcting && isApproved" class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                  Corrección del reporte aprobado: al guardar nace la versión
                  <span class="font-mono tabular-nums">{{ selectedStudyInterpretation.version + 1 }}</span> en borrador y la aprobada se conserva
                  en el historial. El paciente no verá este servicio hasta que se apruebe la versión nueva.
                  <button type="button" class="ml-1 font-medium underline" @click="cancelCorrection">Cancelar corrección</button>
                </div>
                <div v-else-if="showEditor && !isResident && selectedStudyInterpretation?.text_html" class="rounded-md border border-sky-200 bg-sky-50 px-3 py-2 text-xs text-sky-800">
                  Reporte con formato del sistema anterior: el editor conserva su formato. Al guardar nace la versión
                  <span class="font-mono tabular-nums">{{ selectedStudyInterpretation.version + 1 }}</span> y la original se conserva.
                  <details class="mt-1.5">
                    <summary class="cursor-pointer font-medium">Ver con su formato original</summary>
                    <div class="mt-2 max-h-80 overflow-y-auto rounded-md border border-border bg-card p-3">
                      <ReportBody :interpretation="selectedStudyInterpretation" />
                    </div>
                  </details>
                </div>

                <template v-if="showEditor">
                <!-- Hospital Escuela: barra de modo práctica (residente) + cronómetro no invasivo -->
                <div v-if="isResident" class="flex items-center justify-between gap-2 rounded-md border border-sky-200 bg-sky-50 px-3 py-2 text-xs text-sky-700">
                  <span class="flex items-center gap-1.5">
                    <GraduationCap class="h-3.5 w-3.5" /> Modo práctica: tu interpretación se enviará a tu maestro para calificación (no es el reporte oficial).
                  </span>
                  <span class="flex items-center gap-1 font-mono text-sky-600/80" title="Tiempo de redacción (no afecta tu calificación)">
                    <Clock class="h-3.5 w-3.5" /> {{ fmtTimer }}
                  </span>
                </div>

                <!-- Plantillas (global + personal) -->
                <div v-if="canWriteReport" class="flex flex-wrap items-center gap-2 rounded-md border border-border bg-muted/20 p-2">
                  <span class="text-xs font-medium text-muted-foreground">Plantilla:</span>
                  <Select v-model="selectedTemplateId" class="h-8 w-64 text-xs">
                    <option value="">Elegir plantilla</option>
                    <optgroup label="Institucionales">
                      <option v-for="t in reportTemplates.filter(x => x.scope === 'global')" :key="t.id" :value="t.id">{{ t.name }}</option>
                    </optgroup>
                    <optgroup label="Mis plantillas">
                      <option v-for="t in reportTemplates.filter(x => x.scope === 'personal')" :key="t.id" :value="t.id">{{ t.name }}</option>
                    </optgroup>
                  </Select>
                  <Button type="button" variant="secondary" size="sm" :disabled="!selectedTemplateId" @click="applyTemplate">Cargar</Button>
                  <!-- Matriz 2, renglón 63: informe no patológico con su plantilla, en un clic -->
                  <Button v-if="normalTemplate" type="button" size="sm" :title="`Aplicar «${normalTemplate.name}»`" @click="applyTemplateFromTree(normalTemplate)">
                    <CheckCircle2 class="h-3.5 w-3.5" /> Informe normal
                  </Button>
                  <Button type="button" variant="ghost" size="sm" class="ml-auto" @click="saveTplModal = true"><Save class="h-3.5 w-3.5" /> Guardar como plantilla</Button>
                </div>

                <!-- Técnica -->
                <div class="space-y-1.5">
                  <label class="text-sm font-medium text-muted-foreground">Técnica / Procedimiento</label>
                  <Textarea v-model="editorForm.tecnica" rows="2" placeholder="Técnica del estudio, proyecciones, contraste…" class="text-sm" />
                </div>

                <div class="space-y-1.5">
                  <div class="flex items-center justify-between">
                    <label class="text-sm font-medium text-muted-foreground">
                      Hallazgos (escriba o dicte aquí)
                    </label>
                    <div class="flex items-center gap-2">
                      <span v-if="editorDraft.lastSavedAt.value" class="text-[11px] text-muted-foreground">
                        Autoguardado {{ editorDraft.lastSavedAt.value.toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' }) }}
                      </span>
                      <!-- Dictado por voz: local en vivo (whisper.cpp en el servidor) o en la nube (IA) -->
                      <template v-if="canDictate">
                      <Button
                        v-if="dictationLocal"
                        type="button"
                        size="sm"
                        :variant="liveStatus === 'recording' ? 'destructive' : 'secondary'"
                        :disabled="liveStatus === 'requesting' || liveStatus === 'finishing'"
                        :title="liveStatus === 'recording' ? 'Detener el dictado' : 'Dictar la interpretación por voz'"
                        @click="toggleLiveDictation"
                      >
                        <Loader2 v-if="liveStatus === 'requesting' || liveStatus === 'finishing'" class="h-3.5 w-3.5 animate-spin" />
                        <Square v-else-if="liveStatus === 'recording'" class="h-3.5 w-3.5" />
                        <Mic v-else class="h-3.5 w-3.5" />
                        {{ liveButtonLabel }}
                      </Button>
                      <Button
                        v-else
                        type="button"
                        size="sm"
                        :variant="dictating ? 'destructive' : 'secondary'"
                        :disabled="transcribing"
                        :title="dictating ? 'Detener y transcribir' : 'Dictar la interpretación por voz'"
                        @click="toggleDictation"
                      >
                        <Loader2 v-if="transcribing" class="h-3.5 w-3.5 animate-spin" />
                        <Square v-else-if="dictating" class="h-3.5 w-3.5" />
                        <Mic v-else class="h-3.5 w-3.5" />
                        {{ transcribing ? 'Procesando…' : (dictating ? `Detener (${dictationSeconds}s)` : 'Dictar') }}
                      </Button>
                      </template>
                    </div>
                  </div>

                  <!-- Aviso de grabación en curso -->
                  <div v-if="dictating" class="flex items-center gap-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
                    <span class="relative flex h-2.5 w-2.5"><span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-rose-400 opacity-75"></span><span class="relative inline-flex h-2.5 w-2.5 rounded-full bg-rose-500"></span></span>
                    Grabando… dicta Técnica, Hallazgos, Impresión y diagnósticos. Pulsa <strong>Detener</strong> al terminar. ({{ dictationSeconds }}s)
                  </div>

                  <!-- Dictado local en vivo: estado (grabando / transcribiendo / error) y texto mientras se dicta -->
                  <template v-if="dictationLocal">
                    <div v-if="liveStatus === 'recording'" class="space-y-1.5 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
                      <div class="flex flex-wrap items-center gap-2">
                        <span class="relative flex h-2.5 w-2.5"><span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-rose-400 opacity-75"></span><span class="relative inline-flex h-2.5 w-2.5 rounded-full bg-rose-500"></span></span>
                        <span class="font-medium">Grabando {{ liveElapsed }}</span>
                        <span class="h-1.5 w-24 overflow-hidden rounded-full bg-rose-100" aria-hidden="true">
                          <span class="block h-full rounded-full bg-rose-500 transition-[width] duration-100" :style="{ width: `${Math.round(liveLevel * 100)}%` }"></span>
                        </span>
                        <span v-if="livePending" class="ml-auto inline-flex items-center gap-1">
                          <Loader2 class="h-3 w-3 animate-spin" /> Transcribiendo {{ livePending }} {{ livePending === 1 ? 'fragmento' : 'fragmentos' }}…
                        </span>
                      </div>
                      <p>Di «técnica», «hallazgos» o «impresión diagnóstica» para separar las secciones, y «punto y aparte» o «nueva línea» para dar formato. Pulsa <strong>Detener</strong> al terminar.</p>
                    </div>
                    <div v-else-if="liveStatus === 'finishing'" class="flex items-center gap-2 rounded-md border border-sky-200 bg-sky-50 px-3 py-2 text-xs text-sky-800">
                      <Loader2 class="h-3.5 w-3.5 animate-spin text-sky-600" />
                      Terminando la transcripción<template v-if="livePending"> ({{ livePending }} {{ livePending === 1 ? 'fragmento pendiente' : 'fragmentos pendientes' }})</template>… El audio no sale del servidor.
                    </div>
                    <div v-if="liveTranscript && liveStatus !== 'idle'" class="rounded-md border border-border bg-muted/20 px-3 py-2">
                      <p class="text-[11px] font-semibold uppercase tracking-wide text-muted-foreground">Transcripción en vivo</p>
                      <p class="mt-1 max-h-40 overflow-y-auto whitespace-pre-wrap text-sm text-foreground">{{ liveTranscript }}</p>
                      <p v-if="liveSkipped" class="mt-1 text-[11px] text-amber-700">
                        {{ liveSkipped === 1 ? 'Un fragmento no se pudo leer y se omitió.' : `${liveSkipped} fragmentos no se pudieron leer y se omitieron.` }}
                      </p>
                    </div>
                    <div v-if="liveError" role="alert" class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2.5 text-sm text-amber-800">
                      <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
                      <div class="min-w-0 flex-1 space-y-1">
                        <p class="font-medium">{{ liveError.title }}</p>
                        <p class="text-xs">{{ liveError.message }}</p>
                        <ul v-if="liveError.help.length" class="list-disc space-y-0.5 pl-4 text-xs">
                          <li v-for="(line, i) in liveError.help" :key="i">{{ line }}</li>
                        </ul>
                        <div class="flex flex-wrap gap-2 pt-1">
                          <Button v-if="liveTranscript" size="sm" variant="secondary" @click="salvageLiveDictation">Usar lo transcrito</Button>
                          <Button size="sm" variant="ghost" @click="dismissLiveError">Cerrar</Button>
                        </div>
                      </div>
                    </div>
                  </template>

                  <!-- Aviso de PROCESAMIENTO con IA (transcripción + separación en secciones) -->
                  <div v-if="transcribing" class="flex items-start gap-3 rounded-md border border-sky-200 bg-sky-50 px-3 py-2.5 text-sm text-sky-800">
                    <Loader2 class="mt-0.5 h-5 w-5 shrink-0 animate-spin text-sky-600" />
                    <div>
                      <p class="font-medium">Procesando tu dictado con IA… <span class="font-mono">{{ processMMSS }}</span></p>
                      <p class="text-xs text-sky-700/80">
                        Estamos transcribiendo y separándolo en Técnica / Hallazgos / Impresión / Diagnósticos.
                        Puede tardar según la <strong>duración del dictado</strong> y tu <strong>conexión a internet</strong>.
                        No cierres ni recargues la página.
                      </p>
                    </div>
                  </div>

                  <!-- Matriz 2, renglón 60: editor profesional (formato, tablas, encabezados e imágenes clave). -->
                  <RichReportEditor
                    ref="richEditor"
                    v-model="editorForm.text"
                    :study-id="selectedStudy?.id ?? null"
                    placeholder="Hallazgos del estudio…"
                  />
                </div>

                <!-- Impresión diagnóstica -->
                <div class="space-y-1.5">
                  <label class="text-sm font-medium text-muted-foreground">Impresión diagnóstica</label>
                  <Textarea v-model="editorForm.impresion" rows="3" placeholder="Conclusión / impresión diagnóstica…" class="text-sm" />
                </div>

                <!-- Diagnósticos CIE-10 / CIE-11 (ilimitados) -->
                <div v-if="canWriteReport" class="space-y-1.5">
                  <!-- El buscador solo consulta CIE-10, CIE-11 y personales (MedicalCatalogController::search); BI-RADS no
                       está en ese catálogo, así que el rótulo no lo promete (inventario 2026-11-23). -->
                  <label class="text-sm font-medium text-muted-foreground">Diagnósticos (CIE-10, CIE-11)</label>
                  <DiagnosisManager v-model="editorForm.diagnoses" />
                </div>
                </template>

                <!-- Hospital Escuela: prácticas de residentes para calificar (maestro) -->
                <div v-if="isTeacher && practiceInterps.length" class="space-y-2 rounded-md border border-sky-200 bg-sky-50/50 p-3">
                  <p class="flex items-center gap-1.5 text-sm font-medium text-sky-800">
                    <GraduationCap class="h-4 w-4" /> Prácticas de residentes ({{ practiceInterps.length }})
                  </p>
                  <div v-for="p in practiceInterps" :key="p.id"
                       class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-border bg-card px-3 py-2 text-sm">
                    <div>
                      <span class="font-medium text-foreground">{{ p.user?.name || 'Residente' }}</span>
                      <span class="ml-2 text-xs text-muted-foreground">v{{ p.version }}</span>
                      <span v-if="p.draft_seconds" class="ml-2 inline-flex items-center gap-0.5 text-xs text-muted-foreground">
                        <Clock class="h-3 w-3" />{{ Math.floor(p.draft_seconds / 60) }}m
                      </span>
                    </div>
                    <div class="flex items-center gap-2">
                      <span v-if="p.grade !== null && p.grade !== undefined"
                            :class="['inline-flex items-center gap-1 rounded-md px-2 py-0.5 text-xs font-semibold',
                                     p.grade >= 90 ? 'bg-emerald-100 text-emerald-700' : p.grade >= 60 ? 'bg-amber-100 text-amber-700' : 'bg-rose-100 text-rose-700']">
                        <Star class="h-3 w-3" /> {{ p.grade }}/100
                      </span>
                      <span v-else class="text-xs text-muted-foreground">Sin calificar</span>
                      <Badge v-if="p.transcription_signed_at" tone="sky" title="El residente firmó su transcripción (nivel 1)">Firmada, por validar</Badge>
                      <Button type="button" size="sm" variant="default" @click="adoptPractice(p)" title="Cargar esta interpretación al editor oficial para editarla y finalizarla">
                        <FileEdit class="h-3.5 w-3.5" /> Adoptar
                      </Button>
                      <Button type="button" size="sm" variant="outline" @click="openGrade(p)">
                        {{ p.grade !== null && p.grade !== undefined ? 'Recalificar' : 'Calificar' }}
                      </Button>
                    </div>
                  </div>
                </div>

                <!-- Aviso: el maestro adoptó la práctica del residente como base de la oficial -->
                <div v-if="adoptedPractice" class="flex items-center justify-between gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-700">
                  <span class="flex items-center gap-1.5">
                    <GraduationCap class="h-3.5 w-3.5" /> Interpretación del residente adoptada: ajusta los valores y finaliza el reporte oficial.
                  </span>
                  <button type="button" class="text-emerald-600/70 hover:text-emerald-800 underline" @click="adoptedPractice = null; editorForm.practice_source_id = null">Descartar</button>
                </div>

                <!-- Matriz 2, renglón 60: firmas que pide el servicio (elaboración, revisión y aprobación) -->
                <ReportSignaturesBar
                  v-if="selectedStudyInterpretation?.id && !isResident"
                  :interpretation-id="selectedStudyInterpretation.id"
                  :approved="isApproved"
                  :dirty="editorDirty"
                />

                <!-- Acciones -->
                <div class="flex flex-wrap gap-3">
                  <Button v-if="adoptedPractice" type="button" :disabled="editorSaving" @click="finalizeAndGrade">
                    <CheckCircle2 class="h-4 w-4" />
                    {{ editorSaving ? 'Guardando…' : 'Finalizar y calificar' }}
                  </Button>
                  <Button v-if="showEditor" type="submit" :disabled="editorSaving" :variant="adoptedPractice ? 'secondary' : 'default'">
                    <Save class="h-4 w-4" />
                    {{ editorSaving ? 'Guardando…' : (isResident ? 'Guardar Práctica' : 'Guardar Borrador') }}
                  </Button>
                  <!-- Cédula 119 y 126, nivel 1: el residente firma su transcripción y la deja por validar -->
                  <Button v-if="isResident && ownUnsignedPractice" type="button" variant="secondary" :disabled="editorSaving" @click="signTranscription"
                          title="Firma tu transcripción (nivel 1). La valida y firma tu maestro (nivel 2).">
                    <FileSignature class="h-4 w-4" /> Firmar transcripción
                  </Button>
                  <span v-if="isResident && ownSignedPractice && !ownUnsignedPractice" class="inline-flex items-center gap-1.5 text-xs text-sky-700">
                    <FileSignature class="h-3.5 w-3.5" /> Transcripción firmada, por validar por tu maestro
                  </span>

                  <Button
                    v-if="selectedStudyInterpretation && !isApproved && !isResident && canApproveRole"
                    type="button"
                    variant="secondary"
                    :disabled="!canApproveSelected"
                    :title="canApproveSelected ? 'Aprobar y firmar este reporte' : (selectedStudyInterpretation?.practice_source_id ? 'Lo transcribió un residente: lo valida y firma un radiólogo maestro' : 'Solo el radiólogo asignado al estudio o un supervisor puede aprobar este reporte')"
                    @click="openApprove"
                  >
                    <CheckCircle2 class="h-4 w-4 text-[var(--success)]" />
                    Aprobar Reporte
                  </Button>

                  <Button
                    v-if="selectedStudyInterpretation?.id"
                    type="button"
                    variant="secondary"
                    @click="viewPdf"
                  >
                    <FileText class="h-4 w-4" />
                    {{ reportServices.length > 1 ? 'PDF de este servicio' : 'Ver PDF de Reporte' }}
                  </Button>
                  <!-- Matriz 2, renglón 60: el mismo informe en Word, con el membrete -->
                  <a
                    v-if="selectedStudyInterpretation?.id"
                    :href="`/interpretations/${selectedStudyInterpretation.id}/docx`"
                    class="inline-flex h-9 items-center gap-2 rounded-md border border-border bg-card px-3 text-sm font-medium text-foreground transition-colors duration-150 ease-out hover:bg-muted"
                  >
                    <FileText class="h-4 w-4" /> Word (.docx)
                  </a>

                  <!-- Carta al médico que envía («Dr(a). … Presente.-»), con todos los reportes del estudio -->
                  <Button
                    v-if="selectedStudyInterpretation?.id && !isResident"
                    type="button"
                    variant="secondary"
                    :title="selectedStudy.doctor?.name
                      ? `PDF dirigido a ${selectedStudy.doctor.name}`
                      : 'El estudio no tiene médico que envía: sale «A quien corresponda»'"
                    @click="viewDoctorLetter"
                  >
                    <FileSignature class="h-4 w-4" />
                    Carta al médico
                  </Button>

                  <!-- Entrega de resultados al paciente (solo reportes aprobados; no las cuentas externas, MF-04) -->
                  <Button
                    v-if="isApproved && !isExternalAccount"
                    type="button"
                    variant="secondary"
                    :disabled="emailSending || !selectedStudy.patient?.email"
                    :title="selectedStudy.patient?.email
                      ? `Enviar a ${selectedStudy.patient.email} el PDF con los reportes aprobados del estudio`
                      : 'El paciente no tiene correo electrónico registrado'"
                    @click="sendEmail"
                  >
                    <Mail class="h-4 w-4" />
                    {{ emailSending ? 'Enviando…' : 'Enviar por correo' }}
                  </Button>

                  <Button
                    v-if="isApproved && !isExternalAccount"
                    type="button"
                    variant="secondary"
                    :disabled="whatsappSending"
                    title="Compartir enlace tokenizado de resultados por WhatsApp"
                    @click="shareWhatsApp"
                  >
                    <MessageCircle class="h-4 w-4" />
                    Compartir WhatsApp
                  </Button>

                  <!-- Cancelar estudio: solo el Administrador (gate cancelar-estudio), como en el viejo -->
                  <Button
                    v-if="canCancel && selectedStudy && ![4, 6].includes(selectedStudy.status)"
                    type="button"
                    variant="ghost"
                    class="ml-auto text-rose-600 hover:bg-rose-50 hover:text-rose-700"
                    title="Cancelar el estudio con un motivo"
                    @click="openCancel"
                  >
                    <Ban class="h-4 w-4" />
                    Cancelar estudio
                  </Button>
                </div>
              </form>
            </TabsContent>

            <!-- Pestaña: Residente (asistente clínico que revisa el histórico del paciente) -->
            <TabsContent value="residente">
              <div class="flex h-[560px] flex-col overflow-hidden rounded-lg border border-border">
                <div class="flex items-center gap-2 border-b border-border bg-muted/40 px-4 py-2.5">
                  <Bot class="h-4 w-4 text-primary" />
                  <span class="text-sm font-semibold text-foreground">El Residente</span>
                  <span class="text-xs text-muted-foreground">· revisa el histórico de este paciente</span>
                </div>
                <div ref="residentScroll" class="flex-1 space-y-3 overflow-y-auto p-4">
                  <div v-if="!residentMessages.length" class="space-y-2 text-sm text-muted-foreground">
                    <p>Pregúntame sobre el histórico de este paciente: estudios previos, comparativos, antecedentes relevantes.</p>
                    <div class="flex flex-wrap gap-1.5 pt-1">
                      <button
                        v-for="q in residentSuggestions" :key="q" type="button"
                        class="rounded-full border border-border px-3 py-1 text-xs text-foreground transition-colors hover:bg-muted"
                        @click="residentInput = q; sendResident()"
                      >{{ q }}</button>
                    </div>
                  </div>
                  <div v-for="(m, i) in residentMessages" :key="i" :class="m.role === 'user' ? 'flex justify-end' : 'flex justify-start'">
                    <div :class="['max-w-[85%] whitespace-pre-wrap rounded-lg px-3 py-2 text-sm', m.role === 'user' ? 'bg-primary text-primary-foreground' : 'bg-muted text-foreground']">{{ m.text }}</div>
                  </div>
                  <div v-if="residentSending" class="flex items-center gap-2 text-xs text-muted-foreground">
                    <Loader2 class="h-3.5 w-3.5 animate-spin" /> El Residente está revisando…
                  </div>
                </div>
                <div class="flex items-center gap-2 border-t border-border p-3">
                  <Input
                    v-model="residentInput" placeholder="Escríbele al Residente…"
                    :disabled="residentSending" @keyup.enter="sendResident"
                  />
                  <Button type="button" :disabled="residentSending || !residentInput.trim()" @click="sendResident">
                    <Send class="h-4 w-4" />
                  </Button>
                </div>
              </div>
            </TabsContent>

            <!-- Pestaña: Imágenes DICOM + Apoyo IA (MedGemma) -->
            <TabsContent value="imagenes">
              <div class="space-y-4">
                <div class="flex items-center justify-between">
                  <h3 class="text-sm font-semibold text-foreground">Imágenes DICOM</h3>
                  <div class="flex items-center gap-2">
                    <input ref="dicomInput" type="file" accept=".zip,application/zip" class="hidden" @change="uploadDicom" />
                    <Button type="button" size="sm" variant="secondary" :disabled="dicomUploading" @click="$refs.dicomInput.click()">
                      <Loader2 v-if="dicomUploading" class="h-3.5 w-3.5 animate-spin" />
                      <Upload v-else class="h-3.5 w-3.5" />
                      {{ dicomProcessing ? 'Procesando…' : (dicomUploading ? `Subiendo ${dicomProgress}%` : 'Subir DICOM (.zip)') }}
                    </Button>
                  </div>
                </div>

                <!-- Aviso de arranque del modelo IA: pone la expectativa de tiempo ANTES de pedir el
                     análisis, para que el médico no espere a ciegas (el endpoint escala desde cero).
                     Si el servidor dice que no está disponible, deja de esperar y lo dice. -->
                <div
                  v-if="hasLocalDicom && medgemmaUnavailable"
                  role="alert"
                  class="flex items-start gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-200"
                >
                  <AlertTriangle class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                  <span>{{ medgemmaUnavailable }}</span>
                </div>
                <div
                  v-else-if="hasLocalDicom"
                  class="flex items-start gap-2 rounded-md border px-3 py-2 text-xs"
                  :class="medgemmaWarm
                    ? 'border-emerald-300 bg-emerald-50 text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/30 dark:text-emerald-200'
                    : 'border-sky-300 bg-sky-50 text-sky-800 dark:border-sky-900 dark:bg-sky-950/30 dark:text-sky-200'"
                >
                  <CheckCircle2 v-if="medgemmaWarm" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                  <Clock v-else-if="medgemmaWarmGaveUp" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                  <Loader2 v-else class="mt-0.5 h-3.5 w-3.5 shrink-0 animate-spin" />
                  <span v-if="medgemmaWarm"><strong>Apoyo IA listo.</strong> El modelo está despierto: tu análisis responderá en segundos.</span>
                  <span v-else-if="medgemmaWarmGaveUp"><strong>El Apoyo IA sigue encendiéndose.</strong> Puedes pedir el análisis: tardará unos minutos más y te avisamos al terminar.</span>
                  <span v-else><strong>Preparando el Apoyo IA…</strong> El modelo se enciende solo al usarse (para ahorrar costo), así que el <strong>primer análisis tras un rato sin uso puede tardar 2–3 min</strong>. Puedes pedirlo y seguir trabajando: te avisamos al terminar.</span>
                </div>

                <!-- Importar desde un PACS externo en línea: guarda el enlace al visor externo -->
                <div class="rounded-lg border border-border bg-muted/30 p-3">
                  <Label class="text-xs font-medium text-foreground">Importar desde un PACS externo en línea</Label>
                  <div class="mt-2 flex flex-col gap-2 sm:flex-row">
                    <Input
                      v-model="pacsUrl"
                      type="url"
                      placeholder="https://pacs.ejemplo.com/visor/..."
                      class="flex-1"
                      @keyup.enter="importPacs"
                    />
                    <Button type="button" size="sm" variant="secondary" :disabled="pacsImporting || !pacsUrl" @click="importPacs">
                      <Loader2 v-if="pacsImporting" class="h-3.5 w-3.5 animate-spin" />
                      <LinkIcon v-else class="h-3.5 w-3.5" />
                      Importar enlace
                    </Button>
                  </div>
                  <p class="mt-1.5 text-[11px] text-muted-foreground">Vincula el enlace del visor PACS a este estudio. Se abre en pestaña nueva (no descarga el estudio).</p>
                </div>

                <!-- Visor DICOM (PACS del sitio, Orthanc) — OHIF embebido, reemplaza OsiriX. Las ligas las
                     hace `rad:pacs-ligar`; con varios estudios del paciente, expediente radiológico. -->
                <div class="rounded-lg border border-teal-200 bg-teal-50/60 p-3 dark:border-teal-900 dark:bg-teal-950/20">
                  <Label class="text-xs font-medium text-teal-800 dark:text-teal-200">Visor DICOM (PACS)</Label>
                  <div class="mt-2 flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">
                    <template v-if="hasPacsImages">
                      <Button v-if="canViewImages" type="button" size="sm" @click="openPacsViewer">
                        <ImageIcon class="h-3.5 w-3.5" /> Ver imágenes
                      </Button>
                      <CollabButton v-if="canViewImages" :study-id="selectedStudy.id" :study-instance-uid="selectedStudy.pacs_study_uid || pacsInfo?.uids?.[0] || null" />
                      <Button v-if="canViewImages && pacsInfo?.expediente_url" type="button" size="sm" variant="secondary" @click="openPacsExpediente">
                        <ImageIcon class="h-3.5 w-3.5" /> Expediente radiológico ({{ pacsInfo.patient_pacs_count }})
                      </Button>
                      <Button type="button" size="sm" variant="secondary" :disabled="pacsPreparing" @click="preparePacsAi">
                        <Loader2 v-if="pacsPreparing" class="h-3.5 w-3.5 animate-spin" />
                        <Sparkles v-else class="h-3.5 w-3.5" />
                        {{ pacsPreparing ? 'Preparando…' : 'Preparar para Apoyo IA' }}
                      </Button>
                    </template>
                    <template v-else>
                      <Input v-model="pacsUid" placeholder="StudyInstanceUID del PACS (1.2.840…)" class="flex-1 font-mono" @keyup.enter="linkPacsUid" />
                      <Button type="button" size="sm" variant="secondary" :disabled="pacsUidLinking || !pacsUid" @click="linkPacsUid">
                        <Loader2 v-if="pacsUidLinking" class="h-3.5 w-3.5 animate-spin" />
                        <LinkIcon v-else class="h-3.5 w-3.5" /> Vincular estudio
                      </Button>
                    </template>
                  </div>
                  <p v-if="pacsInfo?.matched_by_name" class="mt-1.5 text-[11px] font-medium text-amber-700 dark:text-amber-300">
                    Las imágenes se ligaron por nombre y fecha de nacimiento: el número de expediente que tecleó la modalidad no coincide. Verifica que sea el paciente.
                  </p>
                  <p class="mt-1.5 text-[11px] text-muted-foreground">
                    {{ hasPacsImages ? 'Abre el estudio del PACS en el visor, dentro del sistema (sin programas externos ni credenciales expuestas).' : 'Aún no hay imágenes ligadas a este estudio: llegan solas desde el PACS en unos minutos, o vincúlalo a mano.' }}
                  </p>
                </div>

                <!-- Con el estudio ligado al PACS no se dice «no hay imágenes»: las hay, en el visor (inventario 2026-11-23). -->
                <p v-if="!studyImages.length && !dicomUploading && hasPacsImages" class="rounded-md border border-dashed border-border px-4 py-6 text-center text-sm text-muted-foreground">
                  Las imágenes de este estudio están en el PACS<template v-if="canViewImages">: ábrelas con «Ver imágenes»</template>. Para el Apoyo IA, usa «Preparar para Apoyo IA».
                </p>
                <p v-else-if="!studyImages.length && !dicomUploading" class="rounded-md border border-dashed border-border px-4 py-10 text-center text-sm text-muted-foreground">
                  No hay imágenes DICOM para este estudio. Sube un ZIP DICOM o importa un enlace PACS para verlas aquí y usar el Apoyo IA.
                </p>

                <div v-for="img in studyImages" :key="img.id" class="space-y-2 rounded-lg border border-border p-3">
                  <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                    <span>{{ img.modality || 'DICOM' }}<span v-if="img.image_count"> · {{ img.image_count }} corte(s) preview</span></span>
                    <!-- Enlace PACS externo: abrir en pestaña nueva -->
                    <span v-if="img.pacs_url" class="flex items-center gap-2">
                      <Button type="button" size="sm" variant="primary" as="a" :href="img.pacs_url" target="_blank" rel="noopener noreferrer">
                        <ExternalLink class="h-3.5 w-3.5" /> Abrir enlace
                      </Button>
                      <Button v-if="isAdmin" type="button" size="sm" variant="destructive" :disabled="deletingImage === img.id" @click="deleteStudyImage(img)">
                        <Loader2 v-if="deletingImage === img.id" class="h-3.5 w-3.5 animate-spin" />
                        <Trash2 v-else class="h-3.5 w-3.5" />
                        Eliminar
                      </Button>
                    </span>
                    <!-- Estudio DICOM cargado: visor OHIF + Apoyo IA -->
                    <span v-else class="flex items-center gap-2">
                      <Button type="button" size="sm" variant="primary" @click="openViewer(img)">
                        <ImageIcon class="h-3.5 w-3.5" /> Ver en visor
                      </Button>
                      <CollabButton :study-id="selectedStudy.id" :study-image-id="img.id" />
                      <Button type="button" size="sm" variant="secondary" :disabled="medgemmaLoading === img.id || !!statusAnalysisFor(img.id)" @click="runMedgemma(img)">
                        <Loader2 v-if="medgemmaLoading === img.id || statusAnalysisFor(img.id)" class="h-3.5 w-3.5 animate-spin" />
                        <Sparkles v-else class="h-3.5 w-3.5" />
                        {{ statusAnalysisFor(img.id) ? 'En análisis…' : (medgemmaLoading === img.id ? 'Iniciando…' : (readyAnalysisFor(img.id) ? 'Reanalizar' : 'Apoyo IA')) }}
                      </Button>
                      <Button v-if="isAdmin" type="button" size="sm" variant="destructive" :disabled="deletingImage === img.id" @click="deleteStudyImage(img)">
                        <Loader2 v-if="deletingImage === img.id" class="h-3.5 w-3.5 animate-spin" />
                        <Trash2 v-else class="h-3.5 w-3.5" />
                        Eliminar
                      </Button>
                    </span>
                  </div>
                  <p v-if="img.pacs_url" class="break-all text-xs text-muted-foreground">
                    <strong>Enlace PACS:</strong> {{ img.pacs_url }}
                  </p>
                  <div v-else-if="img.urls?.length" class="grid grid-cols-3 gap-2 sm:grid-cols-4 md:grid-cols-6">
                    <a v-for="(u, i) in img.urls" :key="i" :href="u" target="_blank" class="block overflow-hidden rounded border border-border bg-black">
                      <img :src="u" class="h-24 w-full object-contain" loading="lazy" alt="Corte DICOM" />
                    </a>
                  </div>
                  <p v-else class="text-xs text-muted-foreground">
                    Estudio DICOM cargado. Ábrelo con <strong>"Ver en visor"</strong> (OHIF).
                  </p>

                  <!-- Estado del Apoyo IA por imagen (no bloqueante, persistido) -->
                  <template v-if="!img.pacs_url">
                    <div v-if="statusAnalysisFor(img.id)" class="flex items-start gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
                      <Loader2 class="mt-0.5 h-3.5 w-3.5 shrink-0 animate-spin" />
                      <span><strong>Análisis IA en proceso.</strong> Puedes seguir trabajando o cerrar esta pestaña; el análisis continúa y te avisaremos al terminar. MedGemma puede tardar <strong>2–5 min</strong> en arrancar (escala desde cero).</span>
                    </div>
                    <div v-else-if="readyAnalysisFor(img.id)" class="space-y-2 rounded-md border border-emerald-300 bg-emerald-50 px-3 py-2 dark:border-emerald-900 dark:bg-emerald-950/30">
                      <div class="flex items-center justify-between gap-2">
                        <span class="flex items-center gap-1.5 text-xs font-semibold text-emerald-700 dark:text-emerald-300">
                          <CheckCircle2 class="h-3.5 w-3.5" /> Interpretación IA lista (borrador)
                        </span>
                        <Button type="button" size="sm" variant="primary" @click="insertAnalysisText(readyAnalysisFor(img.id).result_text)">
                          <FileEdit class="h-3.5 w-3.5" /> Insertar en interpretación
                        </Button>
                      </div>
                      <p class="max-h-48 overflow-auto whitespace-pre-wrap text-xs text-foreground">{{ readyAnalysisFor(img.id).result_text }}</p>
                    </div>
                    <!-- El último intento falló: se dice con el mensaje llano del servidor (sin detalles internos). -->
                    <div v-if="!statusAnalysisFor(img.id) && failedAnalysisFor(img.id)" role="alert" class="flex items-start gap-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700 dark:border-rose-900 dark:bg-rose-950/30 dark:text-rose-200">
                      <AlertTriangle class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                      <span><strong>El análisis IA no se completó.</strong> {{ failedAnalysisFor(img.id).error_message || MEDGEMMA_UNAVAILABLE }}</span>
                    </div>
                  </template>
                </div>
              </div>
            </TabsContent>

            <!-- Pestaña: Ilustración para paciente (mastografía). Se monta solo al abrirla: no consulta
                 el PACS ni el servidor por cada estudio que se selecciona. -->
            <TabsContent value="ilustracion">
              <MammographyIllustrationTab
                v-if="activeTab === 'ilustracion' && isMammoStudy"
                :study="selectedStudy"
                :format-date="formatDate"
                :csrf-token="csrfToken"
              />
            </TabsContent>

            <!-- Pestaña: Insumos consumidos -->
            <TabsContent value="materiales">
              <h3 class="mb-4 text-sm font-semibold text-foreground">Insumos y Consumibles Utilizados</h3>

              <div class="mb-6 grid grid-cols-1 gap-3 sm:grid-cols-12">
                <div class="space-y-1.5 sm:col-span-6">
                  <label class="text-xs font-medium text-muted-foreground">Insumo / Material</label>
                  <Select v-model="materialForm.material_id">
                    <option value="">Seleccione un insumo</option>
                    <option v-for="mat in materials" :key="mat.id" :value="mat.id">
                      {{ mat.name }}
                    </option>
                  </Select>
                </div>
                <div class="space-y-1.5 sm:col-span-3">
                  <label class="text-xs font-medium text-muted-foreground">Cantidad</label>
                  <Input v-model.number="materialForm.quantity" type="number" class="font-mono tabular-nums" />
                </div>
                <div class="flex items-end sm:col-span-3">
                  <Button type="button" variant="secondary" class="w-full" @click="addMaterial">
                    <Plus class="h-4 w-4" />
                    Agregar
                  </Button>
                </div>
              </div>

              <!-- Tabla de insumos seleccionados -->
              <div class="overflow-hidden rounded-md border border-border">
                <table class="w-full">
                  <thead>
                    <tr class="border-b border-border bg-muted/50">
                      <th class="px-3 py-2 text-left text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]">Insumo</th>
                      <th class="px-3 py-2 text-center text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]">Cantidad</th>
                      <th class="px-3 py-2 text-right text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]">Acción</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr
                      v-for="(mat, idx) in selectedMaterials"
                      :key="idx"
                      class="border-b border-border last:border-0"
                    >
                      <td class="px-3 py-2 text-sm text-foreground">{{ mat.name }}</td>
                      <td class="px-3 py-2 text-center font-mono text-sm tabular-nums text-foreground">{{ mat.quantity }}</td>
                      <td class="px-3 py-2 text-right">
                        <Button type="button" variant="ghost" size="icon" class="ml-auto" @click="removeMaterial(idx)">
                          <Trash2 class="h-4 w-4 text-[var(--danger)]" />
                        </Button>
                      </td>
                    </tr>
                    <tr v-if="selectedMaterials.length === 0">
                      <td colspan="3" class="px-3 py-6 text-center text-sm text-[var(--text-subtle)]">
                        No se han cargado insumos a este estudio.
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
              <div class="mt-3 flex items-center justify-between">
                <p class="text-xs text-muted-foreground">Al guardar se descuenta el stock de la unidad (queda en bitácora de inventario).</p>
                <Button type="button" :disabled="materialsSaving" @click="saveMaterials">
                  <Save class="h-4 w-4" /> {{ materialsSaving ? 'Guardando…' : 'Guardar consumo' }}
                </Button>
              </div>
            </TabsContent>

            <!-- Pestaña: Datos de solicitud -->
            <TabsContent value="solicitud">
              <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div class="rounded-lg border border-border p-4">
                  <h4 class="mb-3 text-sm font-semibold text-foreground">Expediente del Paciente</h4>
                  <dl class="space-y-2 text-sm">
                    <div class="flex gap-2">
                      <dt class="font-medium text-muted-foreground">Edad:</dt>
                      <dd class="text-foreground">{{ selectedStudy.patient?.age }} años</dd>
                    </div>
                    <div class="flex gap-2">
                      <dt class="font-medium text-muted-foreground">Sexo:</dt>
                      <dd class="text-foreground">{{ selectedStudy.patient?.sex === 'M' ? 'Masculino' : 'Femenino' }}</dd>
                    </div>
                    <div class="flex gap-2">
                      <dt class="font-medium text-muted-foreground">Fecha de Nacimiento:</dt>
                      <dd class="text-foreground">{{ selectedStudy.patient?.birth_date }}</dd>
                    </div>
                    <div class="flex gap-2">
                      <dt class="font-medium text-muted-foreground">Correo:</dt>
                      <dd class="text-foreground">{{ selectedStudy.patient?.email || 'N/A' }}</dd>
                    </div>
                    <div class="flex gap-2">
                      <dt class="font-medium text-muted-foreground">Teléfono:</dt>
                      <dd class="text-foreground">{{ registeredPhone(selectedStudy.patient) || 'N/A' }}</dd>
                    </div>
                  </dl>
                </div>

                <div class="rounded-lg border border-border p-4">
                  <h4 class="mb-3 text-sm font-semibold text-foreground">Información Médica</h4>
                  <dl class="space-y-2 text-sm">
                    <div class="flex gap-2">
                      <dt class="font-medium text-muted-foreground">Médico que envía:</dt>
                      <dd class="text-foreground">{{ selectedStudy.doctor?.name || 'A QUIEN CORRESPONDA' }}</dd>
                    </div>
                    <div class="flex gap-2">
                      <dt class="font-medium text-muted-foreground">Indicaciones / Notas:</dt>
                      <dd class="text-foreground">{{ selectedStudy.notes || 'Ninguna' }}</dd>
                    </div>
                    <div class="flex gap-2">
                      <dt class="font-medium text-muted-foreground">Motivo omitido (si aplica):</dt>
                      <dd class="text-foreground">{{ selectedStudy.placeholder_reason || 'N/A' }}</dd>
                    </div>
                  </dl>
                </div>
              </div>
            </TabsContent>

            <!-- Pestaña: Anestesia (NOM-006: pre / trans / post + Aldrete) -->
            <TabsContent value="anestesia">
              <div v-if="anesthesiaFinalized" class="mb-3 flex items-center gap-2 rounded-md border border-border bg-muted/40 px-3 py-2 text-xs text-muted-foreground">
                <Lock class="h-3.5 w-3.5" /> Registro finalizado: inmutable (NOM-006/NOM-004).
              </div>
              <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
                <!-- Valoración pre-anestésica -->
                <div class="space-y-3 rounded-md border border-border p-4">
                  <h4 class="text-sm font-semibold text-foreground">Valoración pre-anestésica</h4>
                  <div class="grid grid-cols-3 gap-3">
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">ASA</label>
                      <Select v-model="anesthesiaForm.asa" :disabled="anesthesiaFinalized">
                        <option value="">—</option>
                        <option v-for="v in ['I','II','III','IV','V','VI']" :key="v" :value="v">{{ v }}</option>
                      </Select>
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Mallampati</label>
                      <Select v-model="anesthesiaForm.mallampati" :disabled="anesthesiaFinalized">
                        <option value="">—</option>
                        <option v-for="v in ['I','II','III','IV']" :key="v" :value="v">{{ v }}</option>
                      </Select>
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Ayuno (hrs)</label>
                      <Input v-model.number="anesthesiaForm.fasting_hours" type="number" step="0.5" min="0" :disabled="anesthesiaFinalized" class="font-mono tabular-nums" />
                    </div>
                  </div>
                  <div class="space-y-1">
                    <label class="text-xs font-medium text-muted-foreground">Riesgos y plan anestésico</label>
                    <Textarea v-model="anesthesiaForm.pre_assessment" rows="4" :disabled="anesthesiaFinalized" />
                  </div>
                  <div class="space-y-1">
                    <label class="text-xs font-medium text-muted-foreground">Notas post-anestésicas</label>
                    <Textarea v-model="anesthesiaForm.post_notes" rows="3" :disabled="anesthesiaFinalized" />
                  </div>
                </div>

                <!-- Recuperación: escala de Aldrete -->
                <div class="space-y-3 rounded-md border border-border p-4">
                  <h4 class="text-sm font-semibold text-foreground">Recuperación · Escala de Aldrete</h4>
                  <div v-for="(label, key) in aldreteRubros" :key="key" class="flex items-center justify-between gap-3">
                    <span class="text-sm text-foreground">{{ label }}</span>
                    <Select v-model.number="anesthesiaForm.aldrete[key]" class="w-20" :disabled="anesthesiaFinalized">
                      <option :value="null">—</option>
                      <option :value="0">0</option>
                      <option :value="1">1</option>
                      <option :value="2">2</option>
                    </Select>
                  </div>
                  <div class="flex items-center justify-between border-t border-border pt-3">
                    <span class="text-sm font-semibold text-foreground">Total</span>
                    <span class="flex items-center gap-2">
                      <span class="font-mono text-2xl font-semibold tabular-nums" :class="aldreteTotal >= 9 ? 'text-emerald-600' : 'text-amber-600'">{{ aldreteTotal ?? '—' }}</span>
                      <Badge v-if="aldreteTotal !== null" :tone="aldreteTotal >= 9 ? 'emerald' : 'amber'">
                        {{ aldreteTotal >= 9 ? 'Apto para egreso' : 'En recuperación' }}
                      </Badge>
                    </span>
                  </div>
                  <p class="text-xs text-muted-foreground">Criterio de alta ambulatoria: Aldrete ≥ 9. El total lo recalcula el servidor.</p>
                </div>

                <!-- Registro transanestésico -->
                <div class="space-y-2 rounded-md border border-border p-4 lg:col-span-2">
                  <h4 class="text-sm font-semibold text-foreground">Registro transanestésico</h4>
                  <div v-if="!anesthesiaFinalized" class="grid grid-cols-2 gap-2 sm:grid-cols-8">
                    <Input v-model="transDraft.t" placeholder="Hora *" class="font-mono tabular-nums" />
                    <Input v-model="transDraft.ta" placeholder="TA" class="font-mono tabular-nums" />
                    <Input v-model.number="transDraft.fc" type="number" placeholder="FC" class="font-mono tabular-nums" />
                    <Input v-model.number="transDraft.spo2" type="number" placeholder="SpO₂" class="font-mono tabular-nums" />
                    <Input v-model="transDraft.farmaco" placeholder="Fármaco" class="sm:col-span-2" />
                    <Input v-model="transDraft.dosis" placeholder="Dosis" />
                    <Button type="button" variant="secondary" @click="addTransEvent">+</Button>
                  </div>
                  <table v-if="anesthesiaForm.trans_events?.length" class="w-full text-sm">
                    <thead><tr class="border-b border-border text-left text-xs uppercase text-muted-foreground">
                      <th class="py-1">Hora</th><th>TA</th><th>FC</th><th>SpO₂</th><th>Fármaco</th><th>Dosis</th><th></th>
                    </tr></thead>
                    <tbody>
                      <tr v-for="(ev, i) in anesthesiaForm.trans_events" :key="i" class="border-b border-border/60">
                        <td class="py-1 font-mono tabular-nums">{{ ev.t }}</td>
                        <td class="font-mono tabular-nums">{{ ev.ta }}</td>
                        <td class="font-mono tabular-nums">{{ ev.fc }}</td>
                        <td class="font-mono tabular-nums">{{ ev.spo2 }}</td>
                        <td>{{ ev.farmaco }}</td>
                        <td>{{ ev.dosis }}</td>
                        <td class="text-right">
                          <button v-if="!anesthesiaFinalized" type="button" class="text-muted-foreground hover:text-rose-600" @click="removeTransEvent(i)">✕</button>
                        </td>
                      </tr>
                    </tbody>
                  </table>
                  <p v-else class="text-xs text-muted-foreground">Sin eventos registrados. Se guardan junto con el registro de anestesia.</p>
                </div>
              </div>

              <div v-if="!anesthesiaFinalized" class="mt-4 flex gap-3">
                <Button type="button" :disabled="anesthesiaSaving" @click="saveAnesthesia(false)">
                  <Save class="h-4 w-4" /> {{ anesthesiaSaving ? 'Guardando…' : 'Guardar registro' }}
                </Button>
                <Button type="button" variant="secondary" :disabled="anesthesiaSaving" @click="saveAnesthesia(true)">
                  <Lock class="h-4 w-4" /> Guardar y finalizar
                </Button>
              </div>
            </TabsContent>

            <!-- Pestaña: Checklist de cirugía segura (OMS / AESP) -->
            <TabsContent value="checklist">
              <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div v-for="(phase, phaseKey) in checklistPhases" :key="phaseKey" class="rounded-md border border-border p-4">
                  <h4 class="mb-3 text-sm font-semibold text-foreground">{{ phase.title }}</h4>
                  <label
                    v-for="(label, itemKey) in checklistItems[phaseKey]"
                    :key="itemKey"
                    class="mb-2 flex items-start gap-2 text-sm text-foreground"
                  >
                    <input
                      type="checkbox"
                      class="mt-0.5 h-4 w-4 rounded border-border accent-[var(--primary)]"
                      :checked="isChecked(phaseKey, itemKey)"
                      @change="toggleChecklist(phaseKey, itemKey, $event.target.checked)"
                    />
                    <span>
                      {{ label }}
                      <span v-if="checkMeta(phaseKey, itemKey)" class="block text-[11px] text-muted-foreground">
                        ✓ {{ checkMeta(phaseKey, itemKey).by }} · {{ new Date(checkMeta(phaseKey, itemKey).at).toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' }) }}
                      </span>
                    </span>
                  </label>
                </div>
              </div>
              <!-- HARD-STOP NOM-004/OMS: alarma de oblitos si el conteo (Fase 3) no cuadra -->
              <div v-if="selectedStudy.surgery?.incision_at && !isChecked('sign_out', 'conteo')" class="mt-3 flex items-center gap-2 rounded-md border-2 border-rose-300 bg-rose-50 px-3 py-2 text-sm font-medium text-rose-700">
                <AlertTriangle class="h-4 w-4" /> ALARMA: el conteo de gasas, compresas e instrumental NO está validado. No concluir la cirugía hasta que cuadre (prevención de oblitos).
              </div>
              <div v-if="selectedStudy.surgical_checklist?.completed_at" class="mt-3 flex items-center gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-700">
                <CheckCircle2 class="h-4 w-4" /> Checklist completo ·
                <span class="font-mono tabular-nums">{{ formatDate(selectedStudy.surgical_checklist.completed_at) }}</span>
              </div>
            </TabsContent>

            <!-- Pestaña: Consentimientos informados (NOM-004 §10) -->
            <TabsContent value="consentimientos">
              <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
                <div class="space-y-2">
                  <h4 class="text-sm font-semibold text-foreground">Consentimientos del procedimiento</h4>
                  <div
                    v-for="c in selectedStudy.consent_forms"
                    :key="c.id"
                    class="rounded-md border border-border bg-card p-3"
                  >
                    <div class="flex items-center justify-between gap-2">
                      <span class="text-sm font-medium text-foreground">{{ consentTypeLabels[c.type] ?? consentTypes[c.type] ?? c.type }}</span>
                      <Badge v-if="c.signed_at" tone="emerald" class="gap-1"><CheckCircle2 class="h-3 w-3" /> Firmado</Badge>
                      <Badge v-else tone="amber">Pendiente de firma</Badge>
                    </div>
                    <p class="mt-1 text-xs text-muted-foreground" style="max-height: 3rem; overflow: hidden;">{{ c.content }}</p>
                    <div class="mt-2 flex items-center justify-between border-t border-border/60 pt-2 text-xs text-muted-foreground">
                      <span v-if="c.signed_at" class="font-mono tabular-nums">
                        {{ formatDate(c.signed_at) }}<span v-if="c.witness"> · testigo: {{ c.witness }}</span>
                      </span>
                      <span v-else></span>
                      <button v-if="!c.signed_at && consentPermissions[c.type]?.sign" type="button" class="font-medium text-primary hover:underline" @click="signConsent(c)">
                        Marcar firmado
                      </button>
                      <span v-else-if="!c.signed_at && consentTypeLabels[c.type] && !consentTypes[c.type]" class="text-[var(--text-subtle)]">
                        Se firma en su propia pestaña
                      </span>
                    </div>
                  </div>
                  <p v-if="!selectedStudy.consent_forms?.length" class="py-4 text-center text-xs text-muted-foreground">
                    Sin consentimientos generados para este procedimiento.
                  </p>
                </div>

                <div class="space-y-3 rounded-md border border-border p-4">
                  <h4 class="text-sm font-semibold text-foreground">Generar consentimiento</h4>
                  <Select v-model="consentForm.type">
                    <option v-for="(label, type) in creatableConsentTypes" :key="type" :value="type">{{ label }}</option>
                  </Select>
                  <Textarea v-model="consentForm.content" rows="8" placeholder="Texto del consentimiento informado (riesgos específicos del procedimiento, alternativas, autorización)…" />
                  <Button type="button" :disabled="!consentForm.content || consentSaving" @click="saveConsent">
                    <FileSignature class="h-4 w-4" /> {{ consentSaving ? 'Generando…' : 'Generar (pendiente de firma)' }}
                  </Button>
                  <p class="text-xs text-muted-foreground">
                    En fotografía clínica: el consentimiento de uso en expediente es distinto al de uso publicitario.
                  </p>
                </div>
              </div>
            </TabsContent>

            <!-- Pestaña: Nota quirúrgica ESTRUCTURADA (NOM-004 §8.8) -->
            <TabsContent value="notasqx">
              <div v-if="!canWriteNotes" class="rounded-md border border-border p-6 text-center text-sm text-muted-foreground">
                La nota quirúrgica solo puede ser escrita por el personal médico.
              </div>
              <div v-else class="space-y-4">
                <div class="flex items-center justify-between">
                  <div v-if="surgicalFinalized" class="flex items-center gap-2 rounded-md border border-border bg-muted/40 px-3 py-2 text-xs text-muted-foreground">
                    <Lock class="h-3.5 w-3.5" /> Nota finalizada: inmutable (NOM-004).
                    <span v-if="selectedStudy.surgical_note?.author">· {{ selectedStudy.surgical_note.author.name }}</span>
                  </div>
                  <span v-else></span>
                  <span v-if="qxDraft.lastSavedAt.value" class="text-[11px] text-muted-foreground">
                    Autoguardado {{ qxDraft.lastSavedAt.value.toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' }) }}
                  </span>
                </div>

                <div
                  v-if="qxDraft.restoreAvailable.value"
                  class="flex items-center justify-between gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-700"
                >
                  <span class="flex items-center gap-1.5"><History class="h-3.5 w-3.5" /> Hay una nota quirúrgica sin guardar.</span>
                  <span class="flex gap-2">
                    <button type="button" class="font-medium underline" @click="qxDraft.restore()">Recuperar</button>
                    <button type="button" class="text-amber-600/80" @click="qxDraft.discard()">Descartar</button>
                  </span>
                </div>

                <!-- Equipo quirúrgico (catálogos; hereda de la programación de AgendaQX) -->
                <div class="rounded-md border border-border p-4">
                  <div class="mb-3 flex items-center justify-between">
                    <h4 class="text-sm font-semibold text-foreground">Equipo Quirúrgico</h4>
                    <span class="text-[11px] text-muted-foreground">Heredado de AgendaQX · editable si cambió</span>
                  </div>
                  <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Cirujano *</label>
                      <Select v-model="surgicalForm.surgeon_id" :disabled="surgicalFinalized">
                        <option :value="null">—</option>
                        <option v-for="s in surgeonsCat" :key="s.id" :value="s.id">{{ s.name }}</option>
                      </Select>
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Cirujano ayudante</label>
                      <Select v-model="surgicalForm.assistant_surgeon_id" :disabled="surgicalFinalized">
                        <option :value="null">—</option>
                        <option v-for="s in surgeonsCat" :key="s.id" :value="s.id">{{ s.name }}</option>
                      </Select>
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Anestesiólogo</label>
                      <Select v-model="surgicalForm.anesthesiologist_id" :disabled="surgicalFinalized">
                        <option :value="null">—</option>
                        <option v-for="a in anesthesiologistsCat" :key="a.id" :value="a.id">{{ a.name }}</option>
                      </Select>
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Instrumentista</label>
                      <Select v-model="surgicalForm.instrumentista_id" :disabled="surgicalFinalized">
                        <option :value="null">—</option>
                        <option v-for="n in nursesCat" :key="n.id" :value="n.id">{{ n.name }}</option>
                      </Select>
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Circulante</label>
                      <Select v-model="surgicalForm.circulante_id" :disabled="surgicalFinalized">
                        <option :value="null">—</option>
                        <option v-for="n in nursesCat" :key="n.id" :value="n.id">{{ n.name }}</option>
                      </Select>
                    </div>
                  </div>
                </div>

                <!-- Diagnósticos + operación -->
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                  <div class="space-y-1">
                    <label class="text-xs font-medium text-muted-foreground">Diagnóstico Preoperatorio</label>
                    <Input v-model="surgicalForm.diagnosis_pre_op" :disabled="surgicalFinalized" />
                  </div>
                  <div class="space-y-1">
                    <label class="text-xs font-medium text-muted-foreground">Diagnóstico Postoperatorio</label>
                    <Input v-model="surgicalForm.diagnosis_post_op" :disabled="surgicalFinalized" />
                  </div>
                  <div class="space-y-1">
                    <label class="text-xs font-medium text-muted-foreground">Operación planeada</label>
                    <Input v-model="surgicalForm.operacion_planeada" :disabled="surgicalFinalized" />
                  </div>
                  <div class="space-y-1">
                    <label class="text-xs font-medium text-muted-foreground">Operación realizada</label>
                    <Input v-model="surgicalForm.operacion_realizada" :disabled="surgicalFinalized" />
                  </div>
                </div>

                <!-- Tiempo quirúrgico DERIVADO (incisión → cierre); override solo justificado -->
                <div class="flex flex-wrap items-center gap-3 rounded-md border border-border bg-muted/20 px-4 py-3 text-sm">
                  <span class="text-muted-foreground">Tiempo quirúrgico:</span>
                  <span v-if="derivedSurgeryMinutes !== null" class="font-mono font-semibold tabular-nums text-foreground">{{ derivedSurgeryMinutes }} min</span>
                  <span v-else class="text-xs text-muted-foreground">Se calcula de incisión → cierre del control transoperatorio (faltan timestamps).</span>
                  <span class="ml-auto flex items-center gap-1.5">
                    <label class="text-xs text-muted-foreground">Override (min):</label>
                    <Input v-model.number="surgicalForm.surgery_time" type="number" min="0" :disabled="surgicalFinalized" class="w-24 font-mono tabular-nums" placeholder="—" />
                  </span>
                </div>

                <!-- Diagnósticos codificados CIE (catálogo buscable; texto libre permitido) -->
                <div class="rounded-md border border-border p-4">
                  <h4 class="mb-3 text-sm font-semibold text-foreground">Diagnósticos codificados (CIE)</h4>
                  <div class="flex flex-wrap gap-2">
                    <Select v-model="cieKind" class="w-40">
                      <option v-for="(label, k) in diagnosisKinds" :key="k" :value="k">{{ label }}</option>
                    </Select>
                    <div class="relative min-w-64 flex-1">
                      <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                      <Input v-model="cieQuery" class="pl-9" placeholder="Buscar código o nombre (ej. ptosis)…" />
                      <div v-if="cieResults.length" class="absolute z-20 mt-1 w-full overflow-hidden rounded-md border border-border bg-card shadow-[0_8px_24px_rgba(15,23,42,0.12)]">
                        <button
                          v-for="c in cieResults" :key="c.code" type="button"
                          class="flex w-full items-center justify-between px-3 py-1.5 text-left text-sm hover:bg-muted"
                          @click="addDiagnosis(c)"
                        >
                          <span class="text-foreground">{{ c.title }}</span>
                          <span class="font-mono text-xs tabular-nums text-muted-foreground">{{ c.code }}</span>
                        </button>
                      </div>
                    </div>
                    <Button type="button" variant="secondary" :disabled="cieQuery.length < 3" title="Agregar como texto libre (sin código)" @click="addFreeDiagnosis">+ libre</Button>
                  </div>
                  <div v-if="selectedStudy.diagnoses?.length" class="mt-3 flex flex-wrap gap-1.5">
                    <span
                      v-for="d in selectedStudy.diagnoses" :key="d.id"
                      class="inline-flex items-center gap-1.5 rounded-md border border-teal-100 bg-teal-50/60 px-2 py-1 text-xs text-teal-800"
                    >
                      <span v-if="d.cie_code" class="font-mono font-semibold tabular-nums">{{ d.cie_code }}</span>
                      {{ d.cie_title }}
                      <span class="text-teal-600/70">· {{ diagnosisKinds[d.kind] ?? d.kind }}</span>
                      <button type="button" class="text-teal-600 hover:text-rose-600" @click="removeDiagnosis(d)">✕</button>
                    </span>
                  </div>
                  <p v-else class="mt-2 text-xs text-muted-foreground">Sin diagnósticos codificados.</p>
                </div>

                <!-- Hallazgos y descripción -->
                <div class="space-y-1">
                  <label class="text-xs font-medium text-muted-foreground">Hallazgos Quirúrgicos</label>
                  <Textarea v-model="surgicalForm.findings" rows="4" :disabled="surgicalFinalized" />
                </div>
                <div class="space-y-1">
                  <label class="text-xs font-medium text-muted-foreground">Descripción del Procedimiento (técnica)</label>
                  <Textarea v-model="surgicalForm.procedure_description" rows="5" :disabled="surgicalFinalized" />
                </div>

                <!-- Extras NOM-004 §8.4/§8.8 -->
                <div class="rounded-md border border-border p-4">
                  <h4 class="mb-3 text-sm font-semibold text-foreground">Seguridad y patología (NOM-004)</h4>
                  <div class="grid grid-cols-1 gap-3 sm:grid-cols-4">
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Conteo de gasas e instrumental</label>
                      <div class="flex h-9 items-center rounded-md border border-border bg-muted/40 px-3 text-sm">
                        <span v-if="checklistConteoOk" class="flex items-center gap-1.5 font-medium text-emerald-600"><CheckCircle2 class="h-3.5 w-3.5" /> Correcto</span>
                        <span v-else class="flex items-center gap-1.5 font-medium text-rose-600"><AlertTriangle class="h-3.5 w-3.5" /> Pendiente / no cuadra</span>
                      </div>
                      <p class="text-[11px] text-muted-foreground">Se toma del checklist (Fase 3 / salida).</p>
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Sangrado estimado (ml)</label>
                      <Input v-model.number="surgicalForm.bleeding_ml" type="number" min="0" :disabled="surgicalFinalized" class="font-mono tabular-nums" />
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Piezas a patología</label>
                      <Input v-model="surgicalForm.pathology_specimens" :disabled="surgicalFinalized" />
                    </div>
                    <div class="space-y-1">
                      <label class="text-xs font-medium text-muted-foreground">Incidentes / accidentes</label>
                      <Input v-model="surgicalForm.incidents" :disabled="surgicalFinalized" />
                    </div>
                  </div>
                  <p v-if="!checklistConteoOk" class="mt-2 flex items-center gap-1 text-xs font-medium text-rose-600">
                    <AlertTriangle class="h-3.5 w-3.5" /> El conteo de gasas/instrumental no está validado en el checklist de cirugía segura (Fase 3).
                  </p>
                </div>

                <!-- Plan postoperatorio y pronóstico (§8.4) -->
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                  <div class="space-y-1 sm:col-span-2">
                    <label class="text-xs font-medium text-muted-foreground">Plan de manejo postoperatorio</label>
                    <Textarea v-model="surgicalForm.plan_postoperatorio" rows="2" :disabled="surgicalFinalized" />
                  </div>
                  <div class="space-y-1">
                    <label class="text-xs font-medium text-muted-foreground">Pronóstico</label>
                    <Input v-model="surgicalForm.pronostico" :disabled="surgicalFinalized" />
                  </div>
                </div>

                <div v-if="!surgicalFinalized" class="flex gap-3">
                  <Button type="button" :disabled="surgicalSaving" @click="saveSurgicalNote(false)">
                    <Save class="h-4 w-4" /> {{ surgicalSaving ? 'Guardando…' : 'Guardar nota' }}
                  </Button>
                  <Button type="button" variant="secondary" :disabled="surgicalSaving || !surgicalForm.surgeon_id" @click="saveSurgicalNote(true)">
                    <Lock class="h-4 w-4" /> Guardar y finalizar
                  </Button>
                </div>
              </div>
            </TabsContent>

            <!-- Pestaña: Enfermería (hoja por turno: signos, MAR, balance, escalas) -->
            <TabsContent value="enfermeria">
              <!-- Cama del paciente (recuperación / observación) -->
              <div class="mb-4 flex flex-wrap items-center gap-3 rounded-md border border-border bg-muted/40 px-4 py-3">
                <BedDouble class="h-4 w-4 text-primary" />
                <template v-if="selectedStudy.current_bed_assignment">
                  <span class="text-sm text-foreground">
                    Cama: <strong>{{ selectedStudy.current_bed_assignment.bed?.name }}</strong>
                    <span class="text-xs text-muted-foreground">({{ selectedStudy.current_bed_assignment.bed?.area }})</span>
                  </span>
                  <Button variant="secondary" size="sm" @click="releaseBed">Liberar cama (alta)</Button>
                </template>
                <template v-else>
                  <span class="text-sm text-muted-foreground">Sin cama asignada.</span>
                  <Select v-model="bedDraft" class="w-56">
                    <option :value="null">Seleccione cama disponible…</option>
                    <option v-for="b in availableBeds" :key="b.id" :value="b.id">{{ b.branch?.name }} · {{ b.name }} ({{ b.area }})</option>
                  </Select>
                  <Button variant="primary" size="sm" :disabled="!bedDraft" @click="assignBed">Asignar</Button>
                </template>
              </div>
              <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
                <div class="space-y-3 rounded-md border border-border p-4">
                  <div class="flex items-center justify-between">
                    <h4 class="text-sm font-semibold text-foreground">Nueva hoja de enfermería</h4>
                    <Select v-model="nursingForm.shift" class="w-36">
                      <option value="matutino">Matutino</option>
                      <option value="vespertino">Vespertino</option>
                      <option value="nocturno">Nocturno</option>
                    </Select>
                  </div>
                  <div>
                    <p class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Signos vitales</p>
                    <div class="grid grid-cols-5 gap-2">
                      <Input v-model="nursingForm.vitals.ta" placeholder="TA" class="font-mono tabular-nums" />
                      <Input v-model.number="nursingForm.vitals.fc" type="number" placeholder="FC" class="font-mono tabular-nums" />
                      <Input v-model.number="nursingForm.vitals.fr" type="number" placeholder="FR" class="font-mono tabular-nums" />
                      <Input v-model.number="nursingForm.vitals.temp" type="number" step="0.1" placeholder="T°" class="font-mono tabular-nums" />
                      <Input v-model.number="nursingForm.vitals.spo2" type="number" placeholder="SpO₂" class="font-mono tabular-nums" />
                    </div>
                  </div>
                  <div>
                    <p class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Medicamentos administrados (MAR)</p>
                    <div class="grid grid-cols-2 gap-2 sm:grid-cols-5">
                      <Input v-model="medDraft.farmaco" placeholder="Fármaco *" class="sm:col-span-2" />
                      <Input v-model="medDraft.dosis" placeholder="Dosis" />
                      <Input v-model="medDraft.via" placeholder="Vía" />
                      <div class="flex gap-1">
                        <Input v-model="medDraft.hora" placeholder="Hora" class="font-mono tabular-nums" />
                        <Button type="button" variant="secondary" @click="addMed">+</Button>
                      </div>
                    </div>
                    <div v-for="(m, i) in nursingForm.meds_administered" :key="i" class="mt-1 flex items-center justify-between rounded-md border border-border bg-muted/40 px-2 py-1 text-xs">
                      <span>{{ m.farmaco }} {{ m.dosis }} {{ m.via }} <span class="font-mono tabular-nums">{{ m.hora }}</span></span>
                      <button type="button" class="text-muted-foreground hover:text-rose-600" @click="nursingForm.meds_administered.splice(i, 1)">✕</button>
                    </div>
                  </div>
                  <div class="grid grid-cols-2 gap-2 sm:grid-cols-5">
                    <div><p class="mb-1 text-xs text-muted-foreground">Ingresos ml</p><Input v-model.number="nursingForm.liquids.ingresos" type="number" class="font-mono tabular-nums" /></div>
                    <div><p class="mb-1 text-xs text-muted-foreground">Egresos ml</p><Input v-model.number="nursingForm.liquids.egresos" type="number" class="font-mono tabular-nums" /></div>
                    <div><p class="mb-1 text-xs text-muted-foreground">EVA (0-10)</p><Input v-model.number="nursingForm.scales.eva" type="number" min="0" max="10" class="font-mono tabular-nums" /></div>
                    <div><p class="mb-1 text-xs text-muted-foreground">Caprini</p><Input v-model.number="nursingForm.scales.caprini" type="number" min="0" class="font-mono tabular-nums" /></div>
                    <div>
                      <p class="mb-1 text-xs text-muted-foreground">Riesgo caídas</p>
                      <Select v-model="nursingForm.scales.caidas">
                        <option value="">—</option><option value="bajo">Bajo</option><option value="medio">Medio</option><option value="alto">Alto</option>
                      </Select>
                    </div>
                  </div>
                  <Textarea v-model="nursingForm.observations" rows="2" placeholder="Observaciones de enfermería…" />
                  <Button type="button" :disabled="nursingSaving" @click="saveNursing">
                    <Save class="h-4 w-4" /> {{ nursingSaving ? 'Guardando…' : 'Registrar hoja' }}
                  </Button>
                </div>

                <div class="space-y-2">
                  <h4 class="text-sm font-semibold text-foreground">Hojas registradas</h4>
                  <div v-for="rec in selectedStudy.nursing_records" :key="rec.id" class="rounded-md border border-border bg-card p-3 text-sm">
                    <div class="flex items-center justify-between">
                      <Badge tone="teal">{{ rec.shift ?? 'turno' }}</Badge>
                      <span class="text-xs text-muted-foreground">{{ rec.nurse?.name ?? '—' }} · <span class="font-mono tabular-nums">{{ formatDate(rec.created_at) }}</span></span>
                    </div>
                    <p v-if="rec.vitals" class="mt-1 font-mono text-xs tabular-nums text-muted-foreground">
                      TA {{ rec.vitals.ta || '—' }} · FC {{ rec.vitals.fc ?? '—' }} · FR {{ rec.vitals.fr ?? '—' }} · T° {{ rec.vitals.temp ?? '—' }} · SpO₂ {{ rec.vitals.spo2 ?? '—' }}
                    </p>
                    <p v-if="rec.meds_administered?.length" class="mt-1 text-xs text-foreground">
                      MAR: {{ rec.meds_administered.map(m => `${m.farmaco} ${m.dosis ?? ''} ${m.hora ?? ''}`).join(' · ') }}
                    </p>
                    <p v-if="rec.observations" class="mt-1 text-xs italic text-muted-foreground">"{{ rec.observations }}"</p>
                  </div>
                  <p v-if="!selectedStudy.nursing_records?.length" class="py-4 text-center text-xs text-muted-foreground">Sin hojas de enfermería.</p>
                </div>
              </div>
            </TabsContent>

            <!-- Expediente Quirúrgico: notas únicas estructuradas NOM-004 (ingreso / preop / postop) -->
            <TabsContent v-for="t in SINGLE_NOTE_TABS" :key="t.key" :value="t.key">
              <div class="space-y-3 py-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <h3 class="text-sm font-semibold text-foreground">{{ t.label }}</h3>
                  <Badge v-if="noteForms[t.key].finalized_at" tone="emerald">
                    <Lock class="h-3 w-3" /> Finalizada · v{{ noteForms[t.key].version }}
                  </Badge>
                </div>

                <div class="space-y-3" :class="noteForms[t.key].finalized_at ? 'opacity-90' : ''">
                  <template v-for="field in (noteSchemas[t.type] || [])" :key="field.key">
                    <!-- Signos vitales: cuadrícula de campos cortos -->
                    <div v-if="field.type === 'vitals'" class="space-y-1.5">
                      <Label class="text-xs">{{ field.label }}</Label>
                      <div class="grid grid-cols-3 gap-2 sm:grid-cols-7">
                        <div v-for="(vlabel, vkey) in vitalsFields" :key="vkey">
                          <Input v-model="noteForms[t.key].structured[field.key][vkey]" :placeholder="vlabel" class="font-mono text-xs tabular-nums" />
                        </div>
                      </div>
                    </div>
                    <!-- Campo de texto largo -->
                    <div v-else-if="field.type === 'textarea'" class="space-y-1.5">
                      <Label class="text-xs">{{ field.label }}</Label>
                      <Textarea v-model="noteForms[t.key].structured[field.key]" rows="3" :placeholder="field.label" />
                    </div>
                    <!-- Campo de texto corto -->
                    <div v-else class="space-y-1.5">
                      <Label class="text-xs">{{ field.label }}</Label>
                      <Input v-model="noteForms[t.key].structured[field.key]" :placeholder="field.label" />
                    </div>
                  </template>
                  <p v-if="t.type === 'post_operatoria'" class="text-[11px] text-muted-foreground">
                    La descripción técnica detallada (equipo, conteo de gasas, etc.) también puede capturarse en la pestaña <strong>Notas Qx</strong>.
                  </p>
                </div>

                <div class="flex flex-wrap items-center gap-2 border-t border-border pt-3">
                  <Button type="button" :disabled="!canWriteNotes || !noteFilled(t.key)" @click="saveClinicalNote(t.key)">
                    <Save class="h-4 w-4" /> Guardar
                  </Button>
                  <Button v-if="noteForms[t.key].note_id && !noteForms[t.key].finalized_at" type="button" variant="primary" @click="finalizeClinicalNote(noteForms[t.key].note_id)">
                    <ShieldCheck class="h-4 w-4" /> Finalizar (inmutable)
                  </Button>
                  <span v-if="noteForms[t.key].finalized_at" class="text-xs text-muted-foreground">
                    Nota finalizada (NOM-004): al guardar se crea una nueva versión.
                  </span>
                  <span v-else-if="!canWriteNotes" class="text-xs text-muted-foreground">Solo lectura (sin permiso para escribir notas).</span>
                </div>
              </div>
            </TabsContent>

            <!-- Expediente Quirúrgico: Evoluciones médicas (NOM-004 §7.2) -->
            <TabsContent value="evoluciones">
              <div class="space-y-4 py-4">
                <div v-if="canWriteNotes" class="space-y-3 rounded-md border border-border bg-muted/20 p-3">
                  <h4 class="text-sm font-semibold text-foreground">Nueva nota de evolución</h4>
                  <template v-for="field in (noteSchemas['evolucion'] || [])" :key="field.key">
                    <div v-if="field.type === 'vitals'" class="space-y-1.5">
                      <Label class="text-xs">{{ field.label }}</Label>
                      <div class="grid grid-cols-3 gap-2 sm:grid-cols-7">
                        <div v-for="(vlabel, vkey) in vitalsFields" :key="vkey">
                          <Input v-model="evolucionDraft[field.key][vkey]" :placeholder="vlabel" class="font-mono text-xs tabular-nums" />
                        </div>
                      </div>
                    </div>
                    <div v-else-if="field.type === 'textarea'" class="space-y-1.5">
                      <Label class="text-xs">{{ field.label }}</Label>
                      <Textarea v-model="evolucionDraft[field.key]" rows="3" :placeholder="field.label" />
                    </div>
                    <div v-else class="space-y-1.5">
                      <Label class="text-xs">{{ field.label }}</Label>
                      <Input v-model="evolucionDraft[field.key]" :placeholder="field.label" />
                    </div>
                  </template>
                  <Button type="button" :disabled="!evolucionFilled" @click="addEvolucion">
                    <Plus class="h-4 w-4" /> Agregar evolución
                  </Button>
                </div>
                <div class="space-y-2">
                  <h4 class="text-sm font-semibold text-foreground">Evoluciones registradas</h4>
                  <div v-for="n in evoluciones" :key="n.id" class="rounded-md border border-border bg-card p-3 text-sm">
                    <div class="flex items-center justify-between gap-2">
                      <span class="text-xs text-muted-foreground">{{ n.author?.name ?? '—' }} · <span class="font-mono tabular-nums">{{ formatDate(n.created_at) }}</span></span>
                      <Badge v-if="n.finalized_at" tone="emerald"><Lock class="h-3 w-3" /> Finalizada · v{{ n.version }}</Badge>
                      <Badge v-else tone="amber">Borrador</Badge>
                    </div>
                    <p class="mt-1 whitespace-pre-wrap text-foreground">{{ n.content }}</p>
                    <Button v-if="!n.finalized_at && canWriteNotes" type="button" variant="primary" size="sm" class="mt-2" @click="finalizeClinicalNote(n.id)">
                      <ShieldCheck class="h-3.5 w-3.5" /> Finalizar
                    </Button>
                  </div>
                  <p v-if="!evoluciones.length" class="py-4 text-center text-xs text-muted-foreground">Sin evoluciones.</p>
                </div>
              </div>
            </TabsContent>

            <!-- Expediente Quirúrgico: Kárdex de Enfermería (MAR, formato ISEM) -->
            <TabsContent value="kardex">
              <div class="space-y-4 py-4">
                <!-- Encabezado: derivado del expediente + dieta/fórmula editables -->
                <div class="grid gap-2 rounded-md border border-border bg-muted/20 p-3 text-sm sm:grid-cols-3">
                  <div><span class="text-muted-foreground">Paciente:</span> <span class="font-medium">{{ selectedStudy.patient?.paternal_last_name }} {{ selectedStudy.patient?.maternal_last_name }} {{ selectedStudy.patient?.first_name }}</span></div>
                  <div><span class="text-muted-foreground">Edad:</span> {{ selectedStudy.patient?.age ?? '—' }} · {{ selectedStudy.patient?.gender ?? '—' }}</div>
                  <div><span class="text-muted-foreground">Servicio:</span> {{ servicesLabel(selectedStudy) }}</div>
                  <div><span class="text-muted-foreground">Cama:</span> {{ selectedStudy.current_bed_assignment?.bed?.name ?? '—' }}</div>
                  <div class="sm:col-span-2"><span class="text-muted-foreground">Diagnóstico:</span> {{ (selectedStudy.diagnoses || []).map(d => d.cie_title).join(', ') || '—' }}</div>
                  <div class="sm:col-span-3">
                    <span class="text-muted-foreground">Alergias:</span>
                    <span :class="(selectedStudy.patient?.allergies || []).length ? 'font-medium text-rose-600' : ''">
                      {{ (selectedStudy.patient?.allergies || []).map(a => a.substance).join(', ') || 'Negadas / sin registro' }}
                    </span>
                  </div>
                </div>

                <div class="grid gap-3 sm:grid-cols-3">
                  <div class="space-y-1.5"><Label class="text-xs">Dieta</Label><Input v-model="kardexHeader.diet" placeholder="Ej. blanda, líquidos, ayuno…" /></div>
                  <div class="space-y-1.5"><Label class="text-xs">Fórmula</Label><Input v-model="kardexHeader.formula" placeholder="Ej. soluciones / fórmula" /></div>
                  <div class="flex items-end">
                    <Button type="button" variant="secondary" :disabled="!canWriteNotes" @click="saveKardexHeader"><Save class="h-4 w-4" /> Guardar encabezado</Button>
                  </div>
                </div>

                <!-- Alta de medicamento -->
                <div v-if="canWriteNotes" class="space-y-2 rounded-md border border-border p-3">
                  <h4 class="text-sm font-semibold text-foreground">Agregar medicamento</h4>
                  <div class="grid grid-cols-2 gap-2 sm:grid-cols-7">
                    <Input v-model="kardexMedDraft.administered_on" type="date" class="text-xs" />
                    <Input v-model="kardexMedDraft.medication" placeholder="Medicamento" class="sm:col-span-2" />
                    <Input v-model="kardexMedDraft.dose" placeholder="Dosis" />
                    <Input v-model="kardexMedDraft.frequency" placeholder="Frecuencia (c/8h)" />
                    <Select v-model="kardexMedDraft.route">
                      <option value="">Vía…</option>
                      <option v-for="r in kardexRoutes" :key="r" :value="r">{{ r }}</option>
                    </Select>
                    <Input v-model="kardexMedDraft.schedule" placeholder="Horario" />
                  </div>
                  <div class="flex flex-wrap items-center gap-3">
                    <span class="text-xs text-muted-foreground">Ministración por turno:</span>
                    <label class="flex items-center gap-1.5 text-xs"><input v-model="kardexMedDraft.shift_morning" type="checkbox" class="h-3.5 w-3.5 accent-emerald-600" /> Matutino</label>
                    <label class="flex items-center gap-1.5 text-xs"><input v-model="kardexMedDraft.shift_evening" type="checkbox" class="h-3.5 w-3.5 accent-emerald-600" /> Vespertino</label>
                    <label class="flex items-center gap-1.5 text-xs"><input v-model="kardexMedDraft.shift_night" type="checkbox" class="h-3.5 w-3.5 accent-emerald-600" /> Nocturno</label>
                  </div>
                  <div class="flex items-center gap-2">
                    <Input v-model="kardexMedDraft.observations" placeholder="Observaciones" class="flex-1" />
                    <Button type="button" :disabled="!kardexMedDraft.medication.trim()" @click="addKardexMed"><Plus class="h-4 w-4" /> Agregar</Button>
                  </div>
                </div>

                <!-- Tabla del kárdex -->
                <div class="overflow-x-auto rounded-md border border-border">
                  <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-xs text-muted-foreground">
                      <tr>
                        <th class="px-3 py-2 text-left font-medium">Fecha</th>
                        <th class="px-3 py-2 text-left font-medium">Medicamento</th>
                        <th class="px-3 py-2 text-left font-medium">Dosis</th>
                        <th class="px-3 py-2 text-left font-medium">Frecuencia</th>
                        <th class="px-3 py-2 text-left font-medium">Vía</th>
                        <th class="px-3 py-2 text-left font-medium">Horario</th>
                        <th class="px-3 py-2 text-center font-medium">Turnos (M/V/N)</th>
                        <th class="px-3 py-2 text-left font-medium">Observaciones</th>
                        <th class="px-3 py-2"></th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="m in kardexMeds" :key="m.id" class="border-t border-border" :class="m.suspended ? 'text-muted-foreground line-through opacity-60' : ''">
                        <td class="px-3 py-2 font-mono text-xs tabular-nums">{{ m.administered_on ?? '—' }}</td>
                        <td class="px-3 py-2 font-medium">{{ m.medication }}</td>
                        <td class="px-3 py-2">{{ m.dose || '—' }}</td>
                        <td class="px-3 py-2">{{ m.frequency || '—' }}</td>
                        <td class="px-3 py-2">{{ m.route || '—' }}</td>
                        <td class="px-3 py-2">{{ m.schedule || '—' }}</td>
                        <td class="px-3 py-2 text-center font-mono text-xs">
                          <span :class="m.shift_morning ? 'text-emerald-600 font-semibold' : 'text-muted-foreground/40'">M</span>
                          <span :class="m.shift_evening ? 'text-emerald-600 font-semibold' : 'text-muted-foreground/40'"> V</span>
                          <span :class="m.shift_night ? 'text-emerald-600 font-semibold' : 'text-muted-foreground/40'"> N</span>
                        </td>
                        <td class="px-3 py-2">{{ m.observations || '—' }}</td>
                        <td class="px-3 py-2">
                          <div v-if="canWriteNotes" class="flex items-center justify-end gap-1">
                            <button type="button" class="text-xs text-muted-foreground hover:text-amber-600" :title="m.suspended ? 'Reactivar' : 'Suspender'" @click="toggleKardexMed(m)">{{ m.suspended ? 'Reactivar' : 'Suspender' }}</button>
                            <button type="button" class="text-muted-foreground hover:text-rose-600" title="Eliminar" @click="removeKardexMed(m)"><Trash2 class="h-3.5 w-3.5" /></button>
                          </div>
                        </td>
                      </tr>
                      <tr v-if="!kardexMeds.length"><td colspan="9" class="px-3 py-4 text-center text-xs text-muted-foreground">Sin medicamentos en el kárdex.</td></tr>
                    </tbody>
                  </table>
                </div>
              </div>
            </TabsContent>

            <!-- Expediente Quirúrgico: Recetas médicas -->
            <TabsContent value="recetas">
              <div class="grid gap-5 py-4 lg:grid-cols-2">
                <!-- Constructor de receta -->
                <div v-if="canWriteNotes" class="space-y-3">
                  <h3 class="text-sm font-semibold text-foreground">{{ prescriptionForm.prescription_id ? 'Editar receta' : 'Nueva receta' }}</h3>
                  <div>
                    <Label class="text-xs">Diagnóstico</Label>
                    <Input v-model="prescriptionForm.diagnosis" placeholder="Diagnóstico" />
                  </div>
                  <div class="space-y-2">
                    <Label class="text-xs">Medicamentos</Label>
                    <div v-for="(it, i) in prescriptionForm.items" :key="i" class="space-y-1 rounded-md border border-border bg-muted/30 p-2">
                      <div class="flex items-center justify-between">
                        <span class="text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Renglón {{ i + 1 }}</span>
                        <button v-if="prescriptionForm.items.length > 1" type="button" class="text-muted-foreground hover:text-rose-600" @click="prescriptionForm.items.splice(i, 1)"><Trash2 class="h-3.5 w-3.5" /></button>
                      </div>
                      <Input v-model="it.medication" placeholder="Medicamento (DCI / nombre)" />
                      <div class="grid grid-cols-2 gap-1">
                        <Input v-model="it.presentation" placeholder="Presentación" />
                        <Input v-model="it.dose" placeholder="Dosis" />
                        <Input v-model="it.route" placeholder="Vía" />
                        <Input v-model="it.frequency" placeholder="Frecuencia" />
                        <Input v-model="it.duration" placeholder="Duración" />
                        <Input v-model="it.quantity" placeholder="Cantidad" />
                      </div>
                      <Input v-model="it.instructions" placeholder="Indicaciones del renglón" />
                    </div>
                    <Button type="button" variant="secondary" size="sm" @click="prescriptionForm.items.push(emptyRxItem())">
                      <Plus class="h-3.5 w-3.5" /> Agregar medicamento
                    </Button>
                  </div>
                  <div>
                    <Label class="text-xs">Indicaciones generales</Label>
                    <Textarea v-model="prescriptionForm.indications" rows="3" placeholder="Recomendaciones, cuidados, signos de alarma…" />
                  </div>
                  <div class="flex flex-wrap gap-2">
                    <Button type="button" :disabled="rxSaving || !rxValid" @click="savePrescription(false)"><Save class="h-4 w-4" /> Guardar</Button>
                    <Button type="button" variant="primary" :disabled="rxSaving || !rxValid" @click="savePrescription(true)"><ShieldCheck class="h-4 w-4" /> Finalizar</Button>
                    <Button v-if="prescriptionForm.prescription_id" type="button" variant="ghost" @click="resetPrescription">Nueva receta</Button>
                  </div>
                </div>

                <!-- Recetas del estudio -->
                <div class="space-y-2">
                  <h3 class="text-sm font-semibold text-foreground">Recetas del estudio</h3>
                  <div v-for="rx in (selectedStudy.prescriptions || [])" :key="rx.id" class="rounded-md border border-border bg-card p-3 text-sm">
                    <div class="flex items-center justify-between gap-2">
                      <span class="text-xs text-muted-foreground">{{ rx.prescriber?.name ?? '—' }} · <span class="font-mono tabular-nums">{{ formatDate(rx.created_at) }}</span></span>
                      <Badge v-if="rx.finalized_at" tone="emerald"><Lock class="h-3 w-3" /> Finalizada · v{{ rx.version }}</Badge>
                      <Badge v-else tone="amber">Borrador</Badge>
                    </div>
                    <p v-if="rx.diagnosis" class="mt-1 text-xs text-muted-foreground">Dx: {{ rx.diagnosis }}</p>
                    <ul class="mt-1 space-y-0.5">
                      <li v-for="(it, i) in rx.items" :key="i" class="text-foreground">
                        • <span class="font-medium">{{ it.medication }}</span>
                        <span class="text-muted-foreground">{{ [it.presentation, it.dose, it.route, it.frequency, it.duration].filter(Boolean).join(' · ') }}</span>
                      </li>
                    </ul>
                    <p v-if="rx.indications" class="mt-1 text-xs italic text-muted-foreground">{{ rx.indications }}</p>
                    <Button v-if="canWriteNotes" type="button" variant="ghost" size="sm" class="mt-2" @click="loadPrescriptionInto(rx)">
                      <FileEdit class="h-3.5 w-3.5" /> {{ rx.finalized_at ? 'Nueva versión' : 'Editar' }}
                    </Button>
                  </div>
                  <p v-if="!selectedStudy.prescriptions?.length" class="py-4 text-center text-xs text-muted-foreground">Sin recetas.</p>
                </div>
              </div>
            </TabsContent>
          </Tabs>
        </CardContent>
      </Card>

      <!-- Estado vacío -->
      <Card v-else class="lg:col-span-8">
        <CardContent class="flex min-h-[480px] flex-col items-center justify-center p-12 text-center">
          <div class="mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-muted">
            <ClipboardCheck class="h-8 w-8 text-[var(--text-subtle)]" />
          </div>
          <h2 class="mb-2 text-lg font-semibold text-foreground">Estación de Trabajo Médica</h2>
          <p class="max-w-md text-sm text-muted-foreground">
            Seleccione un estudio de la bandeja izquierda para ver los antecedentes clínicos, capturar la
            interpretación del reporte o registrar insumos.
          </p>
        </CardContent>
      </Card>
    </div>

    <!-- Modal: guardar plantilla -->
    <div v-if="saveTplModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @click.self="saveTplModal = false">
      <div class="w-full max-w-md rounded-lg border border-border bg-card shadow-xl">
        <div class="border-b border-border px-5 py-3"><h3 class="text-sm font-semibold text-foreground">Guardar como plantilla</h3></div>
        <div class="space-y-3 px-5 py-4">
          <p class="text-xs text-muted-foreground">Se guarda el contenido actual (técnica, hallazgos e impresión) como tu plantilla personal. Tip: generaliza valores específicos (ej. "XX ml").</p>
          <div class="space-y-1.5">
            <label class="text-xs font-medium text-muted-foreground">Nombre de la plantilla</label>
            <Input v-model="newTplName" placeholder="Ej. Tórax normal, mi versión" />
          </div>
        </div>
        <div class="flex justify-end gap-2 border-t border-border px-5 py-3">
          <Button variant="secondary" size="sm" @click="saveTplModal = false">Cancelar</Button>
          <Button size="sm" :disabled="!newTplName.trim()" @click="saveAsTemplate"><Save class="h-4 w-4" /> Guardar</Button>
        </div>
      </div>
    </div>

    <!-- Hospital Escuela: modal de calificación de práctica (maestro) -->
    <div v-if="gradeModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @click.self="gradeModal = false">
      <div class="w-full max-w-2xl rounded-lg border border-border bg-card shadow-xl">
        <div class="border-b border-border px-5 py-3">
          <h3 class="text-sm font-semibold text-foreground">Calificar práctica: {{ gradeTarget?.user?.name }}</h3>
        </div>
        <div class="max-h-[70vh] space-y-4 overflow-y-auto px-5 py-4">
          <!-- Práctica del residente (lectura) -->
          <div class="rounded-md border border-border bg-muted/20 p-3">
            <p class="mb-1 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Interpretación del residente</p>
            <p v-if="gradeTarget?.tecnica" class="text-xs"><span class="font-medium">Técnica:</span> {{ gradeTarget.tecnica }}</p>
            <p class="mt-1 whitespace-pre-wrap text-sm text-foreground">{{ gradeTarget?.text_plain ?? gradeTarget?.text }}</p>
            <p v-if="gradeTarget?.impresion" class="mt-1 text-sm"><span class="font-medium">Impresión:</span> {{ gradeTarget.impresion }}</p>
          </div>

          <!-- Aviso cuando se llega desde "Finalizar": la oficial ya se guardó -->
          <div v-if="gradeFromFinalize" class="rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-700">
            Reporte oficial guardado. Calificación <strong>sugerida por concordancia</strong> con lo que escribió el residente; ajústala si quieres.
          </div>

          <!-- Calificación -->
          <div>
            <label class="text-sm font-medium text-muted-foreground">Calificación: <span class="font-bold text-primary">{{ gradeForm.grade }}/100</span>
              <span v-if="gradeFromFinalize" class="ml-1 text-xs font-normal text-muted-foreground">(sugerida)</span>
            </label>
            <input v-model.number="gradeForm.grade" type="range" min="0" max="100" class="mt-1 w-full accent-[var(--primary)]" />
          </div>
          <div class="space-y-1.5">
            <label class="text-sm font-medium text-muted-foreground">Retroalimentación / nota correctiva</label>
            <Textarea v-model="gradeForm.corrective_note" rows="3" placeholder="Qué hizo bien, qué corregir…" class="text-sm" />
          </div>
          <!-- La "versión oficial corregida" solo aplica cuando NO se finalizó desde el editor -->
          <details v-if="!gradeFromFinalize">
            <summary class="cursor-pointer text-xs font-medium text-muted-foreground">Escribir versión oficial corregida (opcional: doble interpretación)</summary>
            <div class="mt-2 space-y-2">
              <Textarea v-model="gradeForm.corrected_text" rows="6" placeholder="Texto del reporte oficial corregido (se firma aparte)…" class="text-sm" />
              <p class="text-xs text-muted-foreground">Si lo dejas vacío, solo se registra la calificación; la práctica del residente se conserva intacta.</p>
            </div>
          </details>
        </div>
        <div class="flex justify-end gap-2 border-t border-border px-5 py-3">
          <Button variant="secondary" size="sm" @click="gradeModal = false">Cancelar</Button>
          <Button size="sm" :disabled="gradeSaving" @click="submitGrade"><Star class="h-4 w-4" /> {{ gradeSaving ? 'Guardando…' : 'Calificar' }}</Button>
        </div>
      </div>
    </div>

    <!-- Dictado estructurado (Opus): preview para revisar y aplicar a los campos -->
    <div v-if="dictationPreview" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @click.self="dictationPreview = null">
      <div class="flex max-h-[85vh] w-full max-w-2xl flex-col rounded-lg border border-border bg-card shadow-xl">
        <div class="flex items-center gap-2 border-b border-border px-5 py-3">
          <Mic class="h-4 w-4 text-primary" />
          <h3 class="text-sm font-semibold text-foreground">Dictado separado en secciones</h3>
          <span class="ml-auto text-[11px] text-muted-foreground">Revisa y aplica</span>
        </div>
        <div class="space-y-3 overflow-y-auto px-5 py-4">
          <!-- El servidor quitó texto que la IA agregó y no estaba en el dictado: se dice y se deja ver lo dictado. -->
          <div v-if="dictationPreview.omitted" role="status" class="space-y-1 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-200">
            <p class="flex items-start gap-1.5"><AlertTriangle class="mt-0.5 h-3.5 w-3.5 shrink-0" /> Se quitó texto que no estaba en tu dictado. Revisa las secciones contra la transcripción.</p>
            <details v-if="dictationPreview._raw">
              <summary class="cursor-pointer font-medium">Ver la transcripción completa</summary>
              <p class="mt-1 whitespace-pre-wrap text-foreground">{{ dictationPreview._raw }}</p>
            </details>
          </div>
          <div>
            <div class="flex items-center gap-2"><span class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Técnica / Procedimiento</span>
              <span v-if="dictationPreview.tecnica_sugerida" class="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium text-amber-700">sugerido por IA</span>
            </div>
            <p class="mt-1 whitespace-pre-wrap rounded-md border border-border bg-muted/20 px-3 py-2 text-sm">{{ dictationPreview.tecnica || '—' }}</p>
          </div>
          <div>
            <span class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Hallazgos</span>
            <p class="mt-1 whitespace-pre-wrap rounded-md border border-border bg-muted/20 px-3 py-2 text-sm">{{ dictationPreview.hallazgos || '—' }}</p>
          </div>
          <div>
            <div class="flex items-center gap-2"><span class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Impresión diagnóstica</span>
              <span v-if="dictationPreview.impresion_sugerida" class="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-medium text-amber-700">sugerido por IA</span>
            </div>
            <p class="mt-1 whitespace-pre-wrap rounded-md border border-border bg-muted/20 px-3 py-2 text-sm">{{ dictationPreview.impresion || '—' }}</p>
          </div>
          <div v-if="(dictationPreview.diagnoses || []).length">
            <span class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Diagnósticos (CIE-10 / CIE-11)</span>
            <div class="mt-1 flex flex-wrap gap-1.5">
              <span v-for="(d, i) in dictationPreview.diagnoses" :key="i"
                    class="inline-flex items-center gap-1 rounded-md border px-2 py-1 text-xs"
                    :class="d.unmatched ? 'border-amber-200 bg-amber-50 text-amber-700' : 'border-sky-200 bg-sky-50 text-sky-700'">
                <span class="font-mono font-semibold">{{ d.code }}</span>
                <span class="max-w-[16rem] truncate">{{ d.description }}</span>
                <span v-if="d.ai_suggested" class="text-[10px] opacity-70">· IA</span>
                <span v-if="d.unmatched" class="text-[10px]">· sin match</span>
              </span>
            </div>
          </div>
        </div>
        <div class="flex flex-wrap justify-end gap-2 border-t border-border px-5 py-3">
          <Button variant="ghost" size="sm" @click="dictationPreview = null">Descartar</Button>
          <Button variant="secondary" size="sm" @click="applyDictation({ append: true })">Agregar a lo existente</Button>
          <Button size="sm" @click="applyDictation()"><CheckCircle2 class="h-4 w-4" /> Aplicar</Button>
        </div>
      </div>
    </div>

    <!-- Cancelar estudio: motivo obligatorio -->
    <div v-if="cancelModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @click.self="cancelModal = false">
      <div class="w-full max-w-md rounded-lg border border-border bg-card shadow-xl">
        <div class="border-b border-border px-5 py-3"><h3 class="text-sm font-semibold text-rose-700">Cancelar estudio</h3></div>
        <div class="space-y-3 px-5 py-4">
          <p class="text-xs text-muted-foreground">El estudio quedará <strong>cancelado</strong>. Indica el motivo (p. ej. el paciente no toleró el estudio). El cobro se conserva en el registro.</p>
          <div class="space-y-1.5">
            <label class="text-xs font-medium text-muted-foreground">Motivo de cancelación</label>
            <Textarea v-model="cancelReason" rows="3" placeholder="Motivo…" class="text-sm" />
          </div>
        </div>
        <div class="flex justify-end gap-2 border-t border-border px-5 py-3">
          <Button variant="secondary" size="sm" @click="cancelModal = false">Cerrar</Button>
          <Button size="sm" variant="destructive" :disabled="cancelSaving || !cancelReason.trim()" @click="submitCancel">
            <Ban class="h-4 w-4" /> {{ cancelSaving ? 'Cancelando…' : 'Cancelar estudio' }}
          </Button>
        </div>
      </div>
    </div>

    <!-- Aprobar y firmar (paridad con el confirm del sistema anterior: la firma queda impresa) -->
    <div v-if="approveModal && selectedStudyInterpretation" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @click.self="approveModal = false">
      <div class="w-full max-w-md rounded-lg border border-border bg-card shadow-[0_8px_24px_rgba(15,23,42,0.12)]" role="dialog" aria-modal="true" aria-labelledby="approve-title">
        <div class="border-b border-border px-5 py-3"><h3 id="approve-title" class="text-sm font-semibold text-foreground">Aprobar y firmar el reporte</h3></div>
        <div class="space-y-3 px-5 py-4 text-sm">
          <p>
            Vas a aprobar el reporte de <strong>{{ selectedService?.name }}</strong>
            (versión <span class="font-mono tabular-nums">{{ selectedStudyInterpretation.version }}</span>).
          </p>
          <ul class="list-disc space-y-1 pl-5 text-xs text-muted-foreground">
            <li>Tu <strong>firma digitalizada, tu nombre y tu cédula</strong> quedarán impresos en el PDF que recibe el paciente.</li>
            <li>El reporte queda sellado: ya no se edita. Una corrección será una versión nueva.</li>
          </ul>
          <p v-if="editorDirty" class="flex items-start gap-1.5 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
            <AlertTriangle class="mt-0.5 h-3.5 w-3.5 shrink-0" />
            Tienes cambios sin guardar en el editor: se aprueba la versión guardada. Guarda primero si quieres aprobar los cambios.
          </p>
          <p v-if="!approval.has_signature" class="flex items-start gap-1.5 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
            <AlertTriangle class="mt-0.5 h-3.5 w-3.5 shrink-0" />
            No tienes firma digitalizada registrada: el PDF saldrá con el espacio de la firma en blanco.
          </p>
        </div>
        <div class="flex justify-end gap-2 border-t border-border px-5 py-3">
          <Button variant="secondary" size="sm" @click="approveModal = false">Cancelar</Button>
          <Button size="sm" :disabled="approving" @click="confirmApprove">
            <CheckCircle2 class="h-4 w-4" /> {{ approving ? 'Aprobando…' : 'Aprobar y firmar' }}
          </Button>
        </div>
      </div>
    </div>

    <!-- Hospital Escuela: tarjeta de logro desbloqueado (con confeti) -->
    <transition name="achv-pop">
      <div v-if="achievementToast.length" class="pointer-events-none fixed inset-x-0 top-20 z-[60] flex flex-col items-center gap-2 px-4">
        <div v-for="(a, i) in achievementToast" :key="i"
             class="pointer-events-auto flex items-center gap-3 rounded-xl border border-amber-300 bg-card px-5 py-3 shadow-2xl ring-1 ring-amber-200">
          <div class="flex h-11 w-11 items-center justify-center rounded-full bg-gradient-to-br from-amber-400 to-amber-600 text-white">
            <Trophy class="h-6 w-6" />
          </div>
          <div>
            <p class="text-[11px] font-semibold uppercase tracking-wider text-amber-600">¡Logro desbloqueado!</p>
            <p class="text-sm font-semibold text-foreground">{{ a.name }}</p>
            <p v-if="a.points" class="text-xs text-muted-foreground">+{{ a.points }} XP</p>
          </div>
        </div>
      </div>
    </transition>
  </AppLayout>
</template>

<script setup>
import { useForm, router, usePage } from '@inertiajs/vue3';
import { ref, computed, watch, nextTick, onBeforeUnmount, onMounted } from 'vue';
import { confettiBurst } from '@/lib/confetti';
import AppLayout from '@/Layouts/AppLayout.vue';
import DiagnosisManager from '@/Components/DiagnosisManager.vue';
import ReportBody from '@/Components/ReportBody.vue';
import ReportWorkspacePanel from '@/Components/Informes/ReportWorkspacePanel.vue';
import RichReportEditor from '@/Components/Informes/RichReportEditor.vue';
import ReportSignaturesBar from '@/Components/Informes/ReportSignaturesBar.vue';
import ReportCombinePanel from '@/Components/Informes/ReportCombinePanel.vue';
import PatientDocumentsPanel from '@/Components/Informes/PatientDocumentsPanel.vue';
import { appendPlain, htmlToPlain } from '@/lib/reportText';
import { useLiveStudies } from '@/composables/useLiveStudies';
import MammographyIllustrationTab from '@/Components/Ilustracion/MammographyIllustrationTab.vue';
import { useAutosave } from '@/composables/useAutosave';
import { useBrand } from '@/composables/useBrand';
import { useLocalDictation } from '@/composables/useLocalDictation';
import { cn } from '@/lib/utils';
import { lastFirst } from '@/lib/patientName';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';
import { Tabs, TabsList, TabsTrigger, TabsContent } from '@/Components/ui/tabs';
import ReferrerImagingActions from '@/Components/Referente/ReferrerImagingActions.vue';
import CollabButton from '@/Components/Colaboracion/CollabButton.vue';
import CollabInvitations from '@/Components/Colaboracion/CollabInvitations.vue';
import StudyPresenceAlert from '@/Components/Matriz2/StudyPresenceAlert.vue';
import StudyAccessGrants from '@/Components/Matriz2/StudyAccessGrants.vue';
import { Select } from '@/Components/ui/select';
import {
  FolderOpen, Search, FileEdit, Stethoscope, ClipboardList, ClipboardCheck,
  Save, CheckCircle2, FileText, Plus, Trash2, Mail, MessageCircle, AlertTriangle,
  History, FilterX, Syringe, ShieldCheck, FileSignature, Lock, HeartPulse, Scissors, BedDouble,
  Mic, Square, Loader2, Bot, Send, Image as ImageIcon, Upload, Sparkles,
  Link as LinkIcon, ExternalLink, ChevronLeft, ChevronRight,
  LogIn, FileCheck, Activity, Pill, GraduationCap, Clock, Star, Trophy, Ban, X, User,
  Bookmark, Columns3, ArrowUp, ArrowDown,
  ScanSearch,
} from 'lucide-vue-next';
import { Dialog } from '@/Components/ui/dialog';
import { requestJson } from '@/lib/http';
import { useWorklistColumns, INTERPRETATION_FIELDS, rangeDates } from '@/composables/useWorklistColumns';
import { promptDialog, alertDialog, confirmDialog } from '@/composables/useDialogs';
import { askWhatsAppDigits, registeredPhone } from '@/composables/useWhatsApp';
// Segunda matriz (renglones 10 y 19): bandeja que se actualiza sola y visor en el monitor elegido.
import { useListAutoRefresh, inertiaReload } from '@/composables/useListAutoRefresh';
import ListAutoRefresh from '@/Components/ListAutoRefresh.vue';
import { openViewer as openViewerWindow, preloadViewerPrefs } from '@/lib/viewerWindow';

// Marca: nombre del centro en el mensaje de entrega de resultados.
const brand = useBrand();

const props = defineProps({
  studies: Array,
  materials: Array,
  radiologists: { type: Array, default: () => [] },
  statuses: { type: Array, default: () => [] },
  checklistItems: { type: Object, default: () => ({}) },
  consentTypes: { type: Object, default: () => ({}) },
  consentTypeLabels: { type: Object, default: () => ({}) },
  consentPermissions: { type: Object, default: () => ({}) },
  surgicalNoteTypes: { type: Object, default: () => ({}) },
  expedienteNoteTypes: { type: Object, default: () => ({}) },
  expedienteNoteSchemas: { type: Object, default: () => ({}) },
  vitalsFields: { type: Object, default: () => ({}) },
  kardexRoutes: { type: Array, default: () => [] },
  surgeonsCat: { type: Array, default: () => [] },
  anesthesiologistsCat: { type: Array, default: () => [] },
  nursesCat: { type: Array, default: () => [] },
  canWriteNotes: { type: Boolean, default: false },
  diagnosisKinds: { type: Object, default: () => ({}) },
  availableBeds: { type: Array, default: () => [] },
  filters: Object,
  successMessage: String,
  errorMessage: String,
  unlockedAchievements: { type: Array, default: () => [] },
  canCancel: { type: Boolean, default: false },
  // Aprobación: ¿supervisor? y ¿tiene firma digitalizada? (la regla real vive en InterpretationPolicy).
  approval: { type: Object, default: () => ({ supervisor: false, has_signature: true }) },
  // Dictado local (whisper.cpp en el servidor, sin nube): secciones por comandos de voz.
  dictationLocal: { type: Boolean, default: false },
  listPrefs: { type: Object, default: () => ({ columns: null, saved_filters: [] }) },
});

const filterForm = useForm({
  search: props.filters.search || '',
  start_date: props.filters.start_date || '',
  end_date: props.filters.end_date || '',
  medico_id: props.filters.medico_id || null,
  status: props.filters.status || null,
  patient_id: props.filters.patient_id || null,
});

// ── Autocomplete de pacientes (Meilisearch): lista de posibles + click = todos sus estudios ──
const patientResults = ref([]);
const patientDropdownOpen = ref(false);
const patientLoading = ref(false);
const selectedPatientLabel = ref(props.filters.patient_label || '');
let patientTimer = null;

function onPatientInput() {
  // Si el usuario edita el texto, deja de estar "fijado" a un paciente.
  if (filterForm.patient_id) { filterForm.patient_id = null; selectedPatientLabel.value = ''; }
  clearTimeout(patientTimer);
  const q = (filterForm.search || '').trim();
  if (q.length < 2) { patientResults.value = []; patientDropdownOpen.value = false; return; }
  patientLoading.value = true;
  patientTimer = setTimeout(async () => {
    try {
      const res = await fetch(`/interpretations/patients/search?q=${encodeURIComponent(q)}`, {
        headers: { Accept: 'application/json' }, credentials: 'same-origin',
      });
      patientResults.value = await res.json();
      patientDropdownOpen.value = true;
    } catch { patientResults.value = []; } finally { patientLoading.value = false; }
  }, 280);
}

function selectPatient(p) {
  filterForm.patient_id = p.id;
  filterForm.search = p.full_name;
  selectedPatientLabel.value = p.full_name;
  filterForm.start_date = ''; // un paciente tiene estudios de varias fechas → sin filtro de fecha
  filterForm.end_date = '';
  patientDropdownOpen.value = false;
  applyFilters();
}

function clearPatient() {
  filterForm.patient_id = null;
  filterForm.search = '';
  selectedPatientLabel.value = '';
  patientResults.value = [];
  applyFilters();
}
function closePatientDropdownSoon() {
  setTimeout(() => { patientDropdownOpen.value = false; }, 200);
}

// "Limpiar fechas" (paridad v1): manda fechas vacías explícitas → histórico completo.
const clearDates = () => {
  filterForm.start_date = '';
  filterForm.end_date = '';
  applyFilters();
};

const selectedStudy = ref(null);
const activeTab = ref('interpretacion');
const selectedMaterials = ref([]);

// --- Pestañas visibles: control por usuario/rol (registro de vistas proc.*) ---
// El resolver del backend ya incorpora el flag global (ej. Expediente Quirúrgico) y el rol;
// aquí cada pestaña se muestra si su llave proc.<tab> está activa para el usuario.
const userViews = computed(() => usePage().props.auth?.views ?? {});
const ALL_PROC_TABS = [
  'interpretacion', 'residente', 'imagenes', 'materiales', 'solicitud', 'ilustracion', 'anestesia',
  'checklist', 'consentimientos', 'notasqx', 'enfermeria',
  'ingreso', 'preoperatoria', 'evoluciones', 'kardex', 'recetas',
];
// Ilustración para paciente: solo en estudios con un servicio de mastografía (modalidad MG). El
// servidor lo vuelve a comprobar; esto solo decide si se enseña la pestaña.
const isMammoStudy = computed(() =>
  (selectedStudy.value?.study_types ?? []).some((t) => t.modality?.code === 'MG'));
const visibleTabs = computed(() => ALL_PROC_TABS.filter((t) => userViews.value[`proc.${t}`] === true
  && (t !== 'ilustracion' || isMammoStudy.value)));
const isTab = (v) => visibleTabs.value.includes(v);

// Tira de pestañas (puede desbordarse). Las flechas DESPLAZAN la tira unos cuatro quintos de su
// ancho visible, con desplazamiento suave, sin cambiar la pestaña activa (decisión de producto, 2026-11-20: antes
// cambiaban de pestaña). Se atenúan cuando ya no hay más hacia ese lado. Al elegir una pestaña con
// clic (o desde el código), la activa se trae a la vista moviendo solo la tira, no la página.
const tabScroller = ref(null);
const tabScrollerId = 'proc-tabs-strip';
const tabCanPrev = ref(false);
const tabCanNext = ref(false);
function updateTabArrows() {
  const el = tabScroller.value;
  if (!el) { tabCanPrev.value = false; tabCanNext.value = false; return; }
  // 1 px de holgura: con zoom del navegador scrollLeft puede quedar en fracciones.
  tabCanPrev.value = el.scrollLeft > 1;
  tabCanNext.value = el.scrollLeft + el.clientWidth < el.scrollWidth - 1;
}
function scrollTabs(dir) {
  const el = tabScroller.value;
  if (!el) return;
  el.scrollBy({ left: dir * Math.max(120, Math.round(el.clientWidth * 0.8)), behavior: 'smooth' });
}
function scrollActiveIntoView() {
  nextTick(() => {
    const strip = tabScroller.value;
    const tab = strip?.querySelector('[data-state="active"]');
    if (!strip || !tab) return;
    // Cuenta propia en vez de scrollIntoView: aquel también desplaza la página en vertical.
    const s = strip.getBoundingClientRect();
    const t = tab.getBoundingClientRect();
    const margin = 24; // deja ver un poco de la pestaña vecina
    if (t.left < s.left) strip.scrollBy({ left: t.left - s.left - margin, behavior: 'smooth' });
    else if (t.right > s.right) strip.scrollBy({ left: t.right - s.right + margin, behavior: 'smooth' });
    updateTabArrows();
  });
}
watch(activeTab, scrollActiveIntoView);
// Las flechas se recalculan si cambia el ancho de la tira (ventana, panel) o su contenido (perfil,
// estudio con o sin mastografía).
let tabResize = null;
watch(tabScroller, (el) => {
  tabResize?.disconnect();
  tabResize = null;
  if (el && typeof ResizeObserver !== 'undefined') {
    tabResize = new ResizeObserver(updateTabArrows);
    tabResize.observe(el);
    if (el.firstElementChild) tabResize.observe(el.firstElementChild);
  }
  nextTick(updateTabArrows);
});
watch(visibleTabs, () => nextTick(updateTabArrows));
onBeforeUnmount(() => tabResize?.disconnect());
// Si el tab activo deja de estar visible (cambió el perfil), volver al primero visible.
watch(visibleTabs, (tabs) => {
  if (!tabs.includes(activeTab.value)) activeTab.value = tabs[0] ?? 'interpretacion';
}, { immediate: true });

const materialForm = ref({
  material_id: '',
  quantity: 1,
});

// Editor con AUTOGUARDADO (healthcare: el médico no debe perder texto por cierre
// de ventana o logout). Doble respaldo server (form_drafts) + localStorage.
// NOM-004: el borrador SOLO rellena el editor; al guardar, el server versiona y
// jamás pisa una interpretación aprobada.
const editorForm = ref({
  study_id: '',
  study_type_id: '',
  text: '',
  tecnica: '',
  impresion: '',
  diagnoses: [],
  draft_seconds: 0,
  used_template: false,
  practice_source_id: null,
});
const editorSaving = ref(false);
// Práctica del residente adoptada por el maestro (base + texto original para la concordancia).
const adoptedPractice = ref(null);
const editorDraft = useAutosave('interpretacion', editorForm);

// ── Hospital Escuela (Fase 2): rol docente + cronómetro NO invasivo ──────────
const authUser = computed(() => usePage().props.auth?.user ?? {});
// role enum: 10 = Radiólogo Maestro, 11 = Radiólogo Residente.
const isResident = computed(() => authUser.value.role === 11);
const isTeacher = computed(() => authUser.value.role === 10 || !!usePage().props.auth?.can?.es_admin);
// Redacción del reporte (la regla real vive en el servidor): el médico redacta, usa plantillas y corrige
// lo aprobado; quien solo consulta (Recepción, Dependencia) lee lo aprobado y lo imprime.
const authCan = computed(() => usePage().props.auth?.can ?? {});
const canWriteReport = computed(() => !!authCan.value.escribir_interpretacion);
const canEditReport = computed(() => canWriteReport.value);
const canDictate = computed(() => !!authCan.value.apoyo_radiologia);
// Cronómetro discreto: cuenta segundos mientras el editor está activo en un estudio.
const draftSeconds = ref(0);
let draftTimer = null;
const startDraftTimer = () => {
  clearInterval(draftTimer);
  draftSeconds.value = 0;
  draftTimer = setInterval(() => { draftSeconds.value += 1; }, 1000);
};
const stopDraftTimer = () => { clearInterval(draftTimer); draftTimer = null; };
onBeforeUnmount(stopDraftTimer);
const fmtTimer = computed(() => {
  const s = draftSeconds.value; const m = Math.floor(s / 60);
  return `${String(m).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
});

// Celebración de logros: confeti + tarjeta animada al desbloquear (Hospital Escuela).
const achievementToast = ref([]);
function celebrate(list) {
  if (!Array.isArray(list) || !list.length) return;
  achievementToast.value = list;
  confettiBurst();
  setTimeout(() => { achievementToast.value = []; }, 6500);
}
onMounted(() => celebrate(props.unlockedAchievements));
watch(() => props.unlockedAchievements, (v) => celebrate(v));

// ── Plantillas de reporte (global + personal) ────────────────────────────────
const reportTemplates = ref([]);
const selectedTemplateId = ref('');
const saveTplModal = ref(false);
const newTplName = ref('');
async function loadTemplates(studyTypeId) {
  if (!canWriteReport.value) { reportTemplates.value = []; return; }
  try {
    const res = await fetch(`/report-templates?study_type_id=${studyTypeId ?? ''}`);
    const data = await res.json();
    reportTemplates.value = data.templates ?? [];
  } catch { reportTemplates.value = []; }
}
// Matriz 2, renglón 63: la plantilla «normal» del servicio (la propia gana a la institucional).
const normalTemplate = computed(() => {
  const typeId = Number(editorForm.value.study_type_id);
  const list = reportTemplates.value.filter((t) => t.is_normal && t.kind !== 'frase' && (!t.study_type_id || Number(t.study_type_id) === typeId));
  return list.find((t) => t.mine && Number(t.study_type_id) === typeId) || list.find((t) => Number(t.study_type_id) === typeId)
    || list.find((t) => t.mine) || list[0] || null;
});
async function applyTemplate() {
  // El <option> entrega el id como string; comparar laxo para no fallar el match.
  const t = reportTemplates.value.find((x) => String(x.id) === String(selectedTemplateId.value));
  if (!t) return;
  // Sustituye (con confirmación implícita: solo si hay texto previo preguntamos).
  const hasContent = (editorForm.value.text || editorForm.value.tecnica || editorForm.value.impresion);
  if (hasContent && !(await confirmDialog({ title: 'Aplicar plantilla', message: '¿Reemplazar el contenido actual con la plantilla?', confirmText: 'Reemplazar' }))) return;
  editorForm.value.tecnica = t.tecnica || editorForm.value.tecnica || '';
  editorForm.value.text = t.body || '';
  editorForm.value.impresion = t.impresion || editorForm.value.impresion || '';
  editorForm.value.used_template = true; // para los logros de eficiencia por plantilla
}
function saveAsTemplate() {
  router.post('/report-templates', {
    name: newTplName.value,
    study_type_id: editorForm.value.study_type_id || null,
    tecnica: editorForm.value.tecnica, body: editorForm.value.text, impresion: editorForm.value.impresion,
  }, {
    preserveScroll: true,
    onSuccess: () => { saveTplModal.value = false; newTplName.value = ''; loadTemplates(editorForm.value.study_type_id); },
  });
}

// ── Cédula PACS/RIS: plantillas en árbol, frases y códigos (117, 124, 125) ───
// Los códigos de la plantilla o frase (BI-RADS, CIE-10, ACR) se suman a los diagnósticos del reporte.
function mergeTemplateCodes(codes) {
  const cur = [...(editorForm.value.diagnoses || [])];
  const sys = { CIE10: 'icd10', CIE11: 'icd11', BIRADS: 'birads', ACR: 'acr' };
  for (const c of codes || []) {
    if (cur.some((d) => d.code === c.code && (d.type === c.system || d.code_system === sys[c.system]))) continue;
    cur.push({ medical_catalog_id: null, code: c.code, description: c.description || '', code_system: sys[c.system] || 'custom', type: c.system, is_primary: cur.length === 0 });
  }
  editorForm.value.diagnoses = cur;
}
async function applyTemplateFromTree(t) {
  const hasContent = (editorForm.value.text || editorForm.value.tecnica || editorForm.value.impresion);
  if (hasContent && !(await confirmDialog({ title: 'Aplicar plantilla', message: `¿Reemplazar el contenido actual con «${t.name}»?`, confirmText: 'Reemplazar' }))) return;
  editorForm.value.tecnica = t.tecnica || editorForm.value.tecnica || '';
  editorForm.value.text = t.body || '';
  editorForm.value.impresion = t.impresion || editorForm.value.impresion || '';
  editorForm.value.used_template = true;
  mergeTemplateCodes(t.codes);
}
// Matriz 2, renglón 60: frases y textos entran en el cursor del editor enriquecido.
const richEditor = ref(null);
function insertReportText(text) {
  if (!text) return;
  if (richEditor.value) { richEditor.value.insertPlain(text); return; }
  editorForm.value.text = appendPlain(editorForm.value.text, text, '\n');
}
function insertPhrase(t) {
  insertReportText(t.body || '');
  mergeTemplateCodes(t.codes);
}
// Cédula 119 y 126: la transcripción del residente (nivel 1) que aún no firma, y la ya firmada.
const myPractices = computed(() => (selectedStudy.value?.interpretations || []).filter((i) => i.kind === 'practica'
  && Number(i.study_type_id) === Number(selectedTypeId.value) && Number(i.user_id) === Number(authUser.value.id) && !i.reviewed_at));
const ownUnsignedPractice = computed(() => myPractices.value.find((i) => !i.transcription_signed_at) || null);
const ownSignedPractice = computed(() => myPractices.value.find((i) => i.transcription_signed_at) || null);
async function signTranscription() {
  const p = ownUnsignedPractice.value;
  if (!p) return;
  if (!(await confirmDialog({ title: 'Firmar transcripción', message: 'Tu transcripción queda firmada y por validar. Para cambiarla después nace una versión nueva.', confirmText: 'Firmar' }))) return;
  router.post(`/interpretations/${p.id}/firmar-transcripcion`, {}, { preserveScroll: true, onSuccess: () => refreshSelected() });
}

// Cédula 68: estado de los estudios de la bandeja en línea (sin recargar) y aviso de notas nuevas.
const live = useLiveStudies(() => (props.studies || []).map((s) => s.id));
// Segunda matriz, renglón 10: además del estado en línea, la bandeja trae los estudios nuevos sola y con F5.
const autoRefresh = useListAutoRefresh(() => inertiaReload(router, ['studies']), { storageKey: 'exclie-bandeja-auto' });
preloadViewerPrefs();

// ── Dictado por voz (IA) ─────────────────────────────────────────────────────
// Graba audio con MediaRecorder, lo manda a /interpretations/dictate (Gemini lo transcribe) y el
// médico revisa, edita y guarda. Con el dictado local se usa useLocalDictation (más abajo).
const dictating = ref(false);
const transcribing = ref(false);
const dictationSeconds = ref(0);
let mediaRecorder = null;
let audioChunks = [];
let dictationStream = null;
let dictationTimer = null;
// Cronómetro de PROCESAMIENTO (transcripción + estructura) para dar feedback de actividad al médico.
const processSeconds = ref(0);
let processTimer = null;
function startProcessTimer() {
  clearInterval(processTimer);
  processSeconds.value = 0;
  processTimer = setInterval(() => { processSeconds.value += 1; }, 1000);
}
function stopProcessTimer() { clearInterval(processTimer); processTimer = null; }
onBeforeUnmount(stopProcessTimer);
const processMMSS = computed(() => {
  const s = processSeconds.value; const m = Math.floor(s / 60);
  return `${String(m).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
});

function csrfToken() {
  return decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');
}

async function toggleDictation() {
  if (dictating.value) {
    // Detener: dispara onstop → transcribe.
    if (mediaRecorder && mediaRecorder.state !== 'inactive') mediaRecorder.stop();
    return;
  }
  try {
    dictationStream = await navigator.mediaDevices.getUserMedia({ audio: true });
  } catch {
    alertDialog('No se pudo acceder al micrófono. Revisa los permisos del navegador.');
    return;
  }
  audioChunks = [];
  const mime = MediaRecorder.isTypeSupported('audio/webm') ? 'audio/webm' : '';
  mediaRecorder = new MediaRecorder(dictationStream, mime ? { mimeType: mime } : undefined);
  mediaRecorder.ondataavailable = (e) => { if (e.data.size > 0) audioChunks.push(e.data); };
  mediaRecorder.onstop = async () => {
    clearInterval(dictationTimer);
    dictating.value = false;
    if (dictationStream) { dictationStream.getTracks().forEach((t) => t.stop()); dictationStream = null; }
    const blob = new Blob(audioChunks, { type: mediaRecorder.mimeType || 'audio/webm' });
    if (blob.size < 1000) return; // grabación vacía
    await sendDictation(blob);
  };
  mediaRecorder.start();
  dictating.value = true;
  dictationSeconds.value = 0;
  dictationTimer = setInterval(() => { dictationSeconds.value += 1; }, 1000);
}

async function sendDictation(blob) {
  transcribing.value = true;
  startProcessTimer();
  try {
    const fd = new FormData();
    fd.append('audio', blob, 'dictado.webm');
    // El tipo de estudio lo toma el servidor del estudio abierto; el modelo no lo elige.
    if (editorForm.value.study_id) fd.append('study_id', editorForm.value.study_id);
    if (editorForm.value.study_type_id) fd.append('study_type_id', editorForm.value.study_type_id);
    const res = await fetch('/interpretations/dictate', {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
      body: fd,
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      alertDialog(data.error || 'No se pudo transcribir el dictado.');
      return;
    }
    // Si Opus separó el dictado en secciones → preview para aplicar; si no, vuelca el texto crudo.
    if (data.structured) {
      dictationPreview.value = { ...data.structured, _raw: (data.text || '').trim() };
    } else {
      const t = (data.text || '').trim();
      if (t) {
        editorForm.value.text = appendPlain(editorForm.value.text, t, ' ');
      }
      if (data.structure_error) alertDialog(data.structure_error);
    }
  } catch {
    alertDialog('Error de red al transcribir el dictado.');
  } finally {
    transcribing.value = false;
    stopProcessTimer();
  }
}

// ── Preview del dictado estructurado (Opus): el médico revisa y aplica a los campos ──
const dictationPreview = ref(null);

// Dictado local en vivo (whisper.cpp en el servidor, sin nube): sube fragmentos en las pausas, muestra
// el texto mientras se dicta y al detener abre la misma vista previa con las secciones separadas.
const {
  status: liveStatus, transcript: liveTranscript, pending: livePending, elapsedLabel: liveElapsed,
  level: liveLevel, skipped: liveSkipped, error: liveError,
  toggle: toggleLiveDictation, salvage: salvageLiveDictation, dismissError: dismissLiveError,
} = useLocalDictation({
  csrfToken,
  onFinished: ({ structured, text }) => { dictationPreview.value = { ...structured, _raw: text }; },
});
const liveButtonLabel = computed(() => ({
  requesting: 'Micrófono…',
  finishing: 'Transcribiendo…',
  recording: `Detener (${liveElapsed.value})`,
})[liveStatus.value] || 'Dictar');
function applyDictation({ append = false } = {}) {
  const p = dictationPreview.value;
  if (!p) return;
  const put = (cur, val) => append && cur ? `${cur.replace(/\s*$/, '')} ${val}` : val;
  if (p.tecnica) editorForm.value.tecnica = put(editorForm.value.tecnica, p.tecnica);
  if (p.hallazgos) editorForm.value.text = append ? appendPlain(editorForm.value.text, p.hallazgos, ' ') : p.hallazgos;
  if (p.impresion) editorForm.value.impresion = put(editorForm.value.impresion, p.impresion);
  // Diagnósticos CIE: agrega los que no estén ya.
  const cur = editorForm.value.diagnoses || [];
  (p.diagnoses || []).forEach((d) => {
    const dup = cur.some((x) => (d.medical_catalog_id && x.medical_catalog_id === d.medical_catalog_id)
      || (x.code && d.code && x.code === d.code));
    if (!dup) cur.push({ ...d, is_primary: d.is_primary && !cur.some((x) => x.is_primary) });
  });
  editorForm.value.diagnoses = [...cur];
  dictationPreview.value = null;
}

// ── Residente (asistente clínico / chatbot) ──────────────────────────────────
const residentMessages = ref([]); // {role:'user'|'assistant', text}
const residentInput = ref('');
const residentSending = ref(false);
const residentScroll = ref(null);
const residentSuggestions = [
  '¿Tiene estudios previos comparables?',
  'Resume los antecedentes del paciente',
  '¿Hay cambios respecto al estudio anterior?',
];

function scrollResident() {
  if (residentScroll.value) residentScroll.value.scrollTop = residentScroll.value.scrollHeight;
}

async function sendResident() {
  const msg = residentInput.value.trim();
  if (!msg || !selectedStudy.value || residentSending.value) return;
  residentMessages.value.push({ role: 'user', text: msg });
  residentInput.value = '';
  residentSending.value = true;
  await nextTick(); scrollResident();
  try {
    const res = await fetch('/interpretations/resident-chat', {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), 'Content-Type': 'application/json', Accept: 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({
        study_id: selectedStudy.value.id,
        message: msg,
        history: residentMessages.value.slice(0, -1).map((m) => ({ role: m.role, text: m.text })),
      }),
    });
    const data = await res.json().catch(() => ({}));
    residentMessages.value.push({
      role: 'assistant',
      text: res.ok ? (data.reply || '(sin respuesta)') : (data.error || 'No pude responder.'),
    });
  } catch {
    residentMessages.value.push({ role: 'assistant', text: 'Error de red al consultar al Residente.' });
  } finally {
    residentSending.value = false;
    await nextTick(); scrollResident();
  }
}

// ── Imágenes DICOM + Apoyo IA (MedGemma) ─────────────────────────────────────
const studyImages = ref([]);
const dicomUploading = ref(false);
const dicomProcessing = ref(false);
const dicomProgress = ref(0);
const medgemmaLoading = ref(null); // id de la carga DICOM en análisis
const aiAnalyses = ref([]);        // análisis IA del estudio (persistidos)
const aiAlert = ref(null);         // aviso visual cuando un análisis queda listo {id,text,patient}
const aiPollTimers = {};           // timers de polling por análisis

// Pre-calentamiento de MedGemma: el endpoint escala a cero para ahorrar GPU, así que el primer
// análisis tras inactividad arranca en frío (~2-3 min). Al abrir Imágenes disparamos un ping para
// que despierte ANTES de que el médico pida el análisis, y reflejamos el estado en un aviso.
const medgemmaWarm = ref(null);    // null=desconocido · true=caliente · false=encendiéndose
const medgemmaWarmGaveUp = ref(false);   // se acabaron los sondeos sin que despertara: sin spinner
const medgemmaUnavailable = ref(null);   // mensaje llano si el servidor dice que no se puede usar
const MEDGEMMA_UNAVAILABLE = 'El Apoyo IA no está disponible en este momento. Puedes escribir la interpretación sin él; si el problema sigue, avisa a sistemas.';
const MEDGEMMA_WARM_MAX_TRIES = 6;
let medgemmaWarmTimer = null;
let medgemmaWarmTries = 0;

const aiProcessing = computed(() => aiAnalyses.value.filter((a) => a.status === 'processing'));

// Hay al menos una carga DICOM local (no enlace PACS externo) sobre la que aplica el Apoyo IA.
const hasLocalDicom = computed(() => studyImages.value.some((img) => !img.pacs_url));

async function warmMedgemma(initial = false) {
  if (initial) {
    medgemmaWarmTries = 0;
    medgemmaWarmGaveUp.value = false;
    medgemmaUnavailable.value = null;
    if (medgemmaWarm.value === null) medgemmaWarm.value = false;
  }
  clearTimeout(medgemmaWarmTimer);
  let d = null;
  try {
    const res = await fetch('/interpretations/ai-warmup', {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
    });
    d = res.ok ? await res.json().catch(() => null) : null;
  } catch { d = null; }

  // Sin respuesta útil (error del servidor, sesión vencida, red) o el servidor dice que no se puede
  // usar: se deja de esperar y se avisa. El detalle técnico se queda en el log del servidor.
  if (!d || d.available === false) {
    medgemmaWarm.value = false;
    medgemmaUnavailable.value = d?.message || MEDGEMMA_UNAVAILABLE;
    return;
  }
  medgemmaWarm.value = !!d.warm;
  // Sigue sondeando ~3 min para avisar cuándo queda listo; luego para (no mantenemos la GPU viva
  // a propósito — eso reactivaría el costo que el escalado a cero busca evitar) y quita el spinner.
  if (!d.warm) {
    if (medgemmaWarmTries < MEDGEMMA_WARM_MAX_TRIES) {
      medgemmaWarmTries++;
      medgemmaWarmTimer = setTimeout(() => warmMedgemma(false), 30000);
    } else {
      medgemmaWarmGaveUp.value = true;
    }
  }
}
function stopWarmMedgemma() { clearTimeout(medgemmaWarmTimer); medgemmaWarmTimer = null; }

// Al entrar a la pestaña Imágenes con DICOM local, despierta el modelo (una vez por apertura).
watch([activeTab, hasLocalDicom], ([tab, hasDicom]) => {
  if (tab === 'imagenes' && hasDicom) warmMedgemma(true);
  else if (tab !== 'imagenes') stopWarmMedgemma();
});
onBeforeUnmount(stopWarmMedgemma);

function readyAnalysisFor(imgId) {
  return aiAnalyses.value.find((a) => a.study_image_id === imgId && a.status === 'ready');
}
function statusAnalysisFor(imgId) {
  return aiAnalyses.value.find((a) => a.study_image_id === imgId && a.status === 'processing');
}
// El intento más reciente de esa imagen terminó en error (la lista viene del más nuevo al más viejo).
function failedAnalysisFor(imgId) {
  const latest = aiAnalyses.value.find((a) => a.study_image_id === imgId);
  return latest?.status === 'error' ? latest : null;
}
const DICOM_CHUNK_SIZE = 8 * 1024 * 1024; // 8 MB (bajo el tope de 32 MB de Cloud Run)
const pacsUrl = ref('');
const pacsImporting = ref(false);
const deletingImage = ref(null); // id de la carga en borrado
const isAdmin = computed(() => !!usePage().props.auth?.can?.es_admin);

// Eliminar una carga DICOM / enlace PACS (solo admin). Borra registro + archivos.
async function deleteStudyImage(img) {
  if (!selectedStudy.value) return;
  if (!(await confirmDialog({ title: 'Eliminar carga DICOM', message: '¿Eliminar esta carga DICOM/enlace? Esta acción no se puede deshacer.', confirmText: 'Eliminar', tone: 'destructive' }))) return;
  deletingImage.value = img.id;
  try {
    const res = await fetch(`/studies/${selectedStudy.value.id}/dicom/${img.id}`, {
      method: 'DELETE',
      headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
    });
    if (!res.ok) {
      const d = await res.json().catch(() => ({}));
      alertDialog(d.message || d.error || 'No se pudo eliminar.');
      return;
    }
    studyImages.value = studyImages.value.filter((x) => x.id !== img.id);
  } catch {
    alertDialog('Error de red al eliminar.');
  } finally {
    deletingImage.value = null;
  }
}

// Importar desde un PACS externo en línea: solo guarda el enlace al visor externo.
async function importPacs() {
  const url = pacsUrl.value.trim();
  if (!url || !selectedStudy.value) return;
  pacsImporting.value = true;
  try {
    const res = await fetch(`/studies/${selectedStudy.value.id}/dicom/pacs`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), 'Content-Type': 'application/json', Accept: 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({ pacs_url: url }),
    });
    const d = await res.json().catch(() => ({}));
    if (!res.ok) { alertDialog(d.message || d.error || 'No se pudo importar el enlace PACS.'); return; }
    if (d.image) studyImages.value.unshift(d.image);
    pacsUrl.value = '';
  } catch {
    alertDialog('Error de red al importar el enlace PACS.');
  } finally {
    pacsImporting.value = false;
  }
}

// ── Visor DICOM (PACS del sitio, Orthanc) ──
const pacsUid = ref('');
const pacsUidLinking = ref(false);
const pacsPreparing = ref(false);

// Materializa cortes PNG del PACS para el Apoyo IA (MedGemma) — crea un StudyImage servible.
async function preparePacsAi() {
  if (!selectedStudy.value?.pacs_study_uid) return;
  pacsPreparing.value = true;
  try {
    const res = await fetch(`/studies/${selectedStudy.value.id}/dicom/pacs-prepare`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
    });
    const d = await res.json().catch(() => ({}));
    if (!res.ok) { alertDialog(d.message || d.error || 'No se pudieron preparar las imágenes del PACS.'); return; }
    if (d.image) studyImages.value.unshift(d.image);
  } catch {
    alertDialog('Error de red al preparar las imágenes del PACS.');
  } finally {
    pacsPreparing.value = false;
  }
}

// PACS: ligas y expediente radiológico del estudio seleccionado (GET /imagenes/estudios/{id}).
const canViewImages = computed(() => !!usePage().props.auth?.can?.ver_imagenes);
const pacsInfo = ref(null);
const hasPacsImages = computed(() => !!selectedStudy.value?.pacs_study_uid || (pacsInfo.value?.uids?.length ?? 0) > 0);

async function loadPacsInfo(studyId) {
  pacsInfo.value = null;
  if (!canViewImages.value) return;
  try {
    const res = await fetch(`/imagenes/estudios/${studyId}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (res.ok && selectedStudy.value?.id === studyId) pacsInfo.value = await res.json();
  } catch (_) { /* sin PACS no se bloquea la estación */ }
}

// Cada apertura pasa por el servidor (bitácora) y abre todos los StudyInstanceUID del estudio.
function openPacsViewer() {
  if (selectedStudy.value) openViewerWindow(`/imagenes/estudios/${selectedStudy.value.id}/ver`);
}

function openPacsExpediente() {
  if (pacsInfo.value?.expediente_url) window.open(pacsInfo.value.expediente_url, '_blank', 'noopener');
}

async function linkPacsUid() {
  const uid = pacsUid.value.trim();
  if (!uid || !selectedStudy.value) return;
  pacsUidLinking.value = true;
  try {
    const res = await fetch(`/studies/${selectedStudy.value.id}/dicom/pacs-uid`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), 'Content-Type': 'application/json', Accept: 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({ pacs_study_uid: uid }),
    });
    const d = await res.json().catch(() => ({}));
    if (!res.ok) { alertDialog(d.message || d.error || 'No se pudo vincular el estudio.'); return; }
    selectedStudy.value.pacs_study_uid = d.pacs_study_uid;
    loadPacsInfo(selectedStudy.value.id);
    pacsUid.value = '';
  } catch {
    alertDialog('Error de red al vincular el estudio.');
  } finally {
    pacsUidLinking.value = false;
  }
}

async function loadStudyImages(studyId) {
  try {
    const res = await fetch(`/studies/${studyId}/dicom`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (res.ok) { const d = await res.json(); studyImages.value = d.images || []; }
  } catch { /* silencioso */ }
}

// Subida por partes: el ZIP se parte en chunks (Cloud Run topa en ~32 MB/petición),
// se sube cada uno y el servidor los ensambla en GCS. Soporta hasta 2 GB.
async function uploadDicom(e) {
  const file = e.target.files?.[0];
  e.target.value = '';
  if (!file || !selectedStudy.value) return;
  if (file.size > 2 * 1024 * 1024 * 1024) { alertDialog('El archivo supera el límite de 2 GB.'); return; }

  const sid = selectedStudy.value.id;
  dicomUploading.value = true;
  dicomProcessing.value = false;
  dicomProgress.value = 0;
  try {
    const total = Math.ceil(file.size / DICOM_CHUNK_SIZE);
    // 1. init
    const initRes = await fetch(`/studies/${sid}/dicom/init`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), 'Content-Type': 'application/json', Accept: 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({ file_name: file.name, size_bytes: file.size, total_chunks: total }),
    });
    const initData = await initRes.json().catch(() => ({}));
    if (!initRes.ok) { alertDialog(initData.error || 'No se pudo iniciar la subida.'); return; }
    const uuid = initData.upload_uuid;
    const chunkSize = initData.chunk_size || DICOM_CHUNK_SIZE;
    const chunks = Math.ceil(file.size / chunkSize);

    // 2. chunks (secuencial, con progreso)
    for (let i = 0; i < chunks; i++) {
      const fd = new FormData();
      fd.append('upload_uuid', uuid);
      fd.append('chunk_index', i);
      fd.append('chunk', file.slice(i * chunkSize, (i + 1) * chunkSize), 'chunk');
      const cRes = await fetch(`/studies/${sid}/dicom/chunk`, {
        method: 'POST',
        headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' },
        credentials: 'same-origin',
        body: fd,
      });
      if (!cRes.ok) {
        const d = await cRes.json().catch(() => ({}));
        alertDialog(d.error || `Falló la subida en la parte ${i + 1}.`);
        return;
      }
      dicomProgress.value = Math.round(((i + 1) / chunks) * 100);
    }

    // 3. complete (ensambla + procesa)
    dicomProcessing.value = true;
    const compRes = await fetch(`/studies/${sid}/dicom/complete`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), 'Content-Type': 'application/json', Accept: 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({ upload_uuid: uuid }),
    });
    const compData = await compRes.json().catch(() => ({}));
    if (!compRes.ok) { alertDialog(compData.error || 'No se pudo procesar el DICOM.'); return; }
    if (compData.image) studyImages.value.unshift(compData.image);
  } catch (err) {
    alertDialog('Error al subir el DICOM. ' + (err?.message || ''));
  } finally {
    dicomUploading.value = false;
    dicomProcessing.value = false;
    dicomProgress.value = 0;
  }
}

// Abre el estudio en el visor OHIF: resuelve el StudyInstanceUID real (launch) y
// abre /ohif/viewer. La ventana se abre ANTES del await para no toparse con el popup-blocker.
async function openViewer(img) {
  const w = window.open('about:blank', '_blank');
  if (w) {
    w.document.write('<html><head><meta charset="utf-8"><title>Visor DICOM</title></head><body style="margin:0;background:#0b0b0b;color:#cbd5e1;font-family:system-ui,sans-serif;display:flex;align-items:center;justify-content:center;height:100vh">Cargando visor DICOM…</body></html>');
    w.document.close();
  }
  try {
    const res = await fetch(`/api/dicomweb/launch/${img.id}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    const d = await res.json().catch(() => ({}));
    if (!res.ok) { if (w && !w.closed) w.close(); alertDialog(d.error || 'No se pudo abrir el visor.'); return; }
    const url = d.viewer_url || `/ohif/viewer?StudyInstanceUIDs=${encodeURIComponent(d.study_instance_uid || '')}`;
    if (w && !w.closed) w.location.href = url; else window.location.href = url;
  } catch {
    if (w && !w.closed) w.close();
    alertDialog('Error de red al abrir el visor.');
  }
}

// Carga los análisis IA persistidos del estudio (al seleccionar y para reflejar estado).
async function loadAiAnalyses(studyId) {
  try {
    const res = await fetch(`/interpretations/${studyId}/ai-analyses`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    if (res.ok) {
      const d = await res.json();
      aiAnalyses.value = d.analyses || [];
      // Reanudar polling de los que sigan en proceso (ej. tras recargar la página).
      aiAnalyses.value.filter((a) => a.status === 'processing').forEach((a) => pollAiAnalysis(studyId, a.id));
    }
  } catch { /* silencioso */ }
}

function upsertAnalysis(a) {
  const i = aiAnalyses.value.findIndex((x) => x.id === a.id);
  if (i >= 0) aiAnalyses.value.splice(i, 1, a);
  else aiAnalyses.value.unshift(a);
}

// Avisa al médico que un análisis quedó listo: banner + toast + notificación + bip.
function notifyAiReady(a) {
  const patient = selectedStudy.value?.patient_name || selectedStudy.value?.patient?.name || 'el estudio';
  aiAlert.value = { id: a.id, text: a.result_text || '', patient };
  try {
    if ('Notification' in window && Notification.permission === 'granted') {
      new Notification('Interpretación IA lista', { body: `MedGemma terminó el análisis de ${patient}.` });
    }
  } catch { /* noop */ }
  try {
    const ctx = new (window.AudioContext || window.webkitAudioContext)();
    const o = ctx.createOscillator(); const g = ctx.createGain();
    o.connect(g); g.connect(ctx.destination); o.type = 'sine'; o.frequency.value = 880;
    g.gain.setValueAtTime(0.001, ctx.currentTime);
    g.gain.exponentialRampToValueAtTime(0.2, ctx.currentTime + 0.05);
    g.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.5);
    o.start(); o.stop(ctx.currentTime + 0.5);
  } catch { /* noop */ }
}

// Polling de estado de un análisis hasta que quede 'ready' o 'error'.
function pollAiAnalysis(studyId, analysisId) {
  if (aiPollTimers[analysisId]) return; // ya hay un timer
  let tries = 0;
  aiPollTimers[analysisId] = setInterval(async () => {
    tries++;
    if (tries > 60) { clearInterval(aiPollTimers[analysisId]); delete aiPollTimers[analysisId]; return; } // ~8 min tope
    try {
      const res = await fetch(`/interpretations/${studyId}/ai-analyses`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
      if (!res.ok) return;
      const d = await res.json();
      const fresh = (d.analyses || []).find((x) => x.id === analysisId);
      if (!fresh) return;
      upsertAnalysis(fresh);
      if (fresh.status === 'ready' || fresh.status === 'error') {
        clearInterval(aiPollTimers[analysisId]); delete aiPollTimers[analysisId];
        if (fresh.status === 'ready') notifyAiReady(fresh);
      }
    } catch { /* reintenta en el próximo tick */ }
  }, 8000);
}

// Lanza el Apoyo IA: encola (no bloquea), dispara el runner y arranca el polling.
async function runMedgemma(img) {
  if (!selectedStudy.value) return;
  const sid = selectedStudy.value.id;
  medgemmaLoading.value = img.id;
  try {
    if ('Notification' in window && Notification.permission === 'default') {
      try { await Notification.requestPermission(); } catch { /* noop */ }
    }
    // 1) Encolar el análisis.
    const res = await fetch(`/interpretations/${sid}/ai-assist`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), 'Content-Type': 'application/json', Accept: 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({ study_image_id: img.id }),
    });
    const d = await res.json().catch(() => ({}));
    if (!res.ok) { alertDialog(d.error || d.message || 'No se pudo iniciar el análisis IA.'); return; }
    const analysis = d.analysis;
    upsertAnalysis(analysis);
    // 2) Disparar el runner SIN esperar (el servidor termina aunque cierres la pestaña).
    fetch(`/interpretations/${sid}/ai-assist/${analysis.id}/run`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' },
      credentials: 'same-origin',
    }).then(async (r) => {
      const rd = await r.json().catch(() => ({}));
      if (rd.analysis) {
        upsertAnalysis(rd.analysis);
        if (rd.analysis.status === 'ready') notifyAiReady(rd.analysis);
      }
    }).catch(() => { /* el polling lo recoge */ });
    // 3) Polling de respaldo.
    pollAiAnalysis(sid, analysis.id);
  } catch {
    alertDialog('Error de red al iniciar el análisis IA.');
  } finally {
    medgemmaLoading.value = null;
  }
}

// Inserta el texto de un análisis en el editor de interpretación.
function insertAnalysisText(text) {
  const draft = (text || '').trim();
  if (!draft) return;
  const tag = '\n\n--- BORRADOR IA (MedGemma) · revisar y editar ---\n';
  editorForm.value.text = appendPlain(editorForm.value.text, tag.trim() + '\n' + draft, '\n\n');
  activeTab.value = 'interpretacion';
  aiAlert.value = null;
}

// Máquina de estados: cuando un MÉDICO abre un estudio AGENDADO/EN_ESPERA → EN_PROCESO (silencioso).
const DOCTOR_ROLES = [3, 10, 11]; // MEDICO, MAESTRO, RESIDENTE (el Doctor referente solo consulta)
// Cuentas externas (MF-04): solo consultan sus resultados; no entregan ni comparten.
const isExternalAccount = computed(() => [4, 9].includes(Number(authUser.value?.role)));
// Médico referente (rol 4): sus botones de imágenes viven en un componente propio.
const isReferrer = computed(() => Number(authUser.value?.role) === 4);
function maybeMarkOpened(study) {
  if (!DOCTOR_ROLES.includes(authUser.value.role)) return;
  if (![7, 8].includes(study.status)) return; // EN_ESPERA(7) / AGENDADO(8)
  fetch(`/studies/${study.id}/open`, {
    method: 'POST',
    headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' },
    credentials: 'same-origin',
  }).then(() => { study.status = 1; }).catch(() => { /* no bloquea */ });
}

const selectStudy = async (study, typeId = null) => {
  selectedStudy.value = study;
  maybeMarkOpened(study);
  // Nuevo paciente → reiniciar el chat del Residente y cargar sus imágenes DICOM.
  residentMessages.value = [];
  residentInput.value = '';
  studyImages.value = [];
  aiAnalyses.value = [];
  aiAlert.value = null;
  loadStudyImages(study.id);
  loadAiAnalyses(study.id);
  loadPacsInfo(study.id);
  // Consumo persistido si existe; si no, pre-llenar con el BOM del servicio
  // (paridad con el sistema anterior: material necesario por estudio).
  if (study.material_consumptions?.length) {
    selectedMaterials.value = study.material_consumptions.map((c) => ({
      material_id: c.material_id,
      name: c.material?.name ?? `Insumo #${c.material_id}`,
      quantity: parseFloat(c.quantity),
    }));
  } else {
    const bom = (study.study_types ?? []).flatMap((st) =>
      (st.materials ?? []).map((m) => ({
        material_id: m.id,
        name: m.name,
        quantity: parseFloat(m.pivot?.quantity ?? 1),
      })),
    );
    const merged = new Map();
    bom.forEach((i) => {
      const prev = merged.get(i.material_id);
      merged.set(i.material_id, prev ? { ...i, quantity: prev.quantity + i.quantity } : i);
    });
    selectedMaterials.value = [...merged.values()];
  }
  editorDraft.stop();
  loadService(pickService(study, typeId));
  loadAnesthesia(study);
  loadExpediente(study);
  // Nota quirúrgica estructurada + recuperación de borrador propio.
  qxDraft.stop();
  loadSurgicalNote(study);
  await qxDraft.check((p) => p.study_id === study.id
    && (p.findings || p.procedure_description || p.diagnosis_pre_op || '').length > 0);
  qxDraft.start();
  await checkEditorDraft();
};

// ── Un reporte por servicio (sistema anterior: una interpretación por servicio del estudio) ──
const selectedTypeId = ref(null);
const reportServices = computed(() => selectedStudy.value?.report_services ?? []);
const selectedService = computed(() =>
  reportServices.value.find((s) => Number(s.id) === Number(selectedTypeId.value)) ?? null);
// Interpretación oficial vigente de un servicio (las prácticas nunca son vigentes: is_current NULL).
const currentOf = (study, typeId) => (study?.interpretations ?? [])
  .find((i) => i.is_current && Number(i.study_type_id) === Number(typeId)) ?? null;
const serviceState = (study, typeId) => {
  const i = currentOf(study, typeId);
  if (!i) return { label: 'Sin reporte', tone: 'neutral' };
  return Number(i.status) === 11
    ? { label: `Aprobado v${i.version}`, tone: 'emerald' }
    : { label: `Borrador v${i.version}`, tone: 'amber' };
};
const approvedCount = (study) => (study?.report_services ?? [])
  .filter((s) => Number(currentOf(study, s.id)?.status) === 11).length;
const servicesLabel = (study) => (study?.report_services ?? []).map((s) => s.name).join(' + ') || 'Estudio clínico';
const studyReportsCount = computed(() => (selectedStudy.value?.interpretations ?? []).filter((i) => i.is_current).length);
// Al abrir un estudio: el servicio pedido; si no, el primero sin aprobar; si no, el primero.
const pickService = (study, typeId) => {
  const services = study.report_services ?? [];
  if (typeId && services.some((s) => Number(s.id) === Number(typeId))) return typeId;
  return (services.find((s) => Number(currentOf(study, s.id)?.status) !== 11) ?? services[0])?.id ?? null;
};
// Texto editable: el editor enriquecido (matriz 2, renglón 60) carga el HTML saneado con su formato;
// el texto llano de antes entra como párrafos.
const editableText = (i) => i?.text_html ?? i?.text ?? '';

const selectedStudyInterpretation = computed(() => currentOf(selectedStudy.value, selectedTypeId.value));

// Carga en el editor el reporte del servicio. El residente edita su PROPIA práctica (no la oficial).
function loadService(typeId) {
  const study = selectedStudy.value;
  selectedTypeId.value = typeId;
  correcting.value = false;
  const own = isResident.value
    ? study.interpretations?.find((i) => i.kind === 'practica' && Number(i.study_type_id) === Number(typeId)
      && Number(i.user_id) === Number(authUser.value.id) && !i.reviewed_at && !i.transcription_signed_at)
    : currentOf(study, typeId);
  editorForm.value = {
    study_id: study.id,
    study_type_id: typeId ?? '',
    text: editableText(own),
    tecnica: own?.tecnica || '',
    impresion: own?.impresion || '',
    diagnoses: own?.diagnoses ? [...own.diagnoses] : [],
    draft_seconds: 0,
    used_template: !!own?.used_template,
    practice_source_id: null,
  };
  adoptedPractice.value = null;
  startDraftTimer();
  selectedTemplateId.value = '';
  loadTemplates(typeId);
}

// Ofrecer recuperación solo si el borrador es de ESTE estudio y servicio, y trae texto.
async function checkEditorDraft() {
  const { study_id: studyId, study_type_id: typeId } = editorForm.value;
  await editorDraft.check((p) => p.study_id === studyId
    && String(p.study_type_id) === String(typeId) && (p.text || '').length > 0);
  editorDraft.start();
}

async function selectService(typeId) {
  if (!selectedStudy.value || Number(typeId) === Number(selectedTypeId.value)) return;
  editorDraft.stop();
  loadService(typeId);
  await checkEditorDraft();
}

// Recuperar el borrador autoguardado de un reporte ya aprobado es corregirlo (versión nueva).
function restoreEditorDraft() {
  editorDraft.restore();
  if (isApproved.value) correcting.value = true;
}

const saveDraft = () => {
  editorSaving.value = true;
  editorForm.value.draft_seconds = draftSeconds.value;
  const keepStudyId = selectedStudy.value?.id;
  const keepTypeId = selectedTypeId.value;
  // preserveState para NO perder el estudio seleccionado (antes la recarga lo deseleccionaba).
  // Los props (studies + unlockedAchievements) sí se refrescan del servidor.
  router.post('/interpretations', editorForm.value, {
    preserveState: true,
    preserveScroll: true,
    onSuccess: () => {
      editorDraft.clear();
      const updatedStudy = props.studies.find(s => s.id === keepStudyId);
      if (updatedStudy) selectStudy(updatedStudy, keepTypeId);
    },
    onFinish: () => { editorSaving.value = false; },
  });
};

// ── PA-14: texto preliminar (técnico / Recepción), como el «Revisado» del sistema anterior ──
const canWritePreliminary = computed(() => !!authCan.value.escribir_preliminar);
const selectedPreliminary = computed(() => (selectedStudy.value?.preliminaries || [])
  .find((p) => Number(p.study_type_id) === Number(selectedTypeId.value)) ?? null);
const preliminaryText = ref('');
const preliminarySaving = ref(false);
watch(selectedPreliminary, (p) => { preliminaryText.value = p?.text ?? ''; }, { immediate: true });
const savePreliminary = () => {
  preliminarySaving.value = true;
  const keepStudyId = selectedStudy.value?.id;
  const keepTypeId = selectedTypeId.value;
  router.post('/interpretations/preliminar', {
    study_id: keepStudyId, study_type_id: keepTypeId, text: preliminaryText.value,
  }, {
    preserveState: true,
    preserveScroll: true,
    onSuccess: () => {
      const updatedStudy = props.studies.find(s => s.id === keepStudyId);
      if (updatedStudy) selectStudy(updatedStudy, keepTypeId);
    },
    onFinish: () => { preliminarySaving.value = false; },
  });
};
// El radiólogo parte del preliminar: se agrega al texto del editor (no reemplaza lo que ya escribió).
const usePreliminary = () => {
  const base = selectedPreliminary.value?.text ?? '';
  editorForm.value.text = appendPlain(editorForm.value.text, base, '\n\n');
};

// ── Hospital Escuela (Fase 2): calificación de prácticas (doble interpretación) ──
const practiceInterps = computed(() => (selectedStudy.value?.interpretations || [])
  .filter(i => i.kind === 'practica' && Number(i.study_type_id) === Number(selectedTypeId.value)));
const gradeModal = ref(false);
const gradeTarget = ref(null);
const gradeFromFinalize = ref(false); // abierto desde "Finalizar" → la oficial ya se guardó aparte
const gradeForm = ref({ grade: 90, corrective_note: '', corrected_text: '', corrected_tecnica: '', corrected_impresion: '' });
const openGrade = (interp) => {
  gradeTarget.value = interp;
  gradeFromFinalize.value = false;
  gradeForm.value = {
    grade: interp.grade ?? 90,
    corrective_note: interp.corrective_note ?? '',
    corrected_text: '', corrected_tecnica: '', corrected_impresion: '',
  };
  gradeModal.value = true;
};
const gradeSaving = ref(false);
const submitGrade = () => {
  gradeSaving.value = true;
  router.post(`/interpretations/${gradeTarget.value.id}/grade`, gradeForm.value, {
    preserveScroll: true,
    preserveState: false,
    onSuccess: () => {
      gradeModal.value = false;
      const u = props.studies.find(s => s.id === selectedStudy.value?.id);
      if (u) selectStudy(u, selectedTypeId.value);
    },
    onFinish: () => { gradeSaving.value = false; },
  });
};

// ── Cancelar estudio con motivo (solo el Administrador, gate cancelar-estudio) ──
const cancelModal = ref(false);
const cancelReason = ref('');
const cancelSaving = ref(false);
const openCancel = () => { cancelReason.value = ''; cancelModal.value = true; };
const submitCancel = () => {
  if (!cancelReason.value.trim() || !selectedStudy.value) return;
  cancelSaving.value = true;
  router.post(`/studies/${selectedStudy.value.id}/cancel`, { cancel_reason: cancelReason.value.trim() }, {
    preserveScroll: true,
    preserveState: false,
    onSuccess: () => { cancelModal.value = false; selectedStudy.value = null; },
    onFinish: () => { cancelSaving.value = false; },
  });
};

// ── Adoptar la práctica del residente como base de la interpretación oficial (maestro) ──
const combinedText = (o) => [o?.tecnica, o?.text_plain ?? htmlToPlain(o?.text ?? ''), o?.impresion].filter(Boolean).join('\n');
// Concordancia (Jaccard de palabras) entre el texto del residente y el final del maestro → 0..1.
function concordance(a, b) {
  const norm = (s) => (s || '').toLowerCase()
    .normalize('NFD').replace(/[̀-ͯ]/g, '')
    .replace(/[^a-z0-9\s]/g, ' ').split(/\s+/).filter((w) => w.length > 2);
  const A = new Set(norm(a)); const B = new Set(norm(b));
  if (!A.size && !B.size) return 1;
  let inter = 0; A.forEach((w) => B.has(w) && inter++);
  const union = new Set([...A, ...B]).size;
  return union ? inter / union : 1;
}
function adoptPractice(p) {
  // Carga la interpretación del residente al editor oficial; el maestro ajusta valores.
  if (isApproved.value) correcting.value = true;
  editorForm.value = {
    study_id: selectedStudy.value.id,
    study_type_id: p.study_type_id ?? editorForm.value.study_type_id,
    text: p.text || '',
    tecnica: p.tecnica || '',
    impresion: p.impresion || '',
    diagnoses: p.diagnoses ? [...p.diagnoses] : [],
    draft_seconds: 0,
    used_template: false,
    practice_source_id: p.id,
  };
  adoptedPractice.value = { id: p.id, baseText: combinedText(p) };
  // Llevar al editor al inicio para editar.
  nextTick(() => window.scrollTo({ top: 0, behavior: 'smooth' }));
}
// Finalizar: guarda la oficial (ligada a la práctica) y abre la calificación con sugerencia.
const finalizeAndGrade = () => {
  editorSaving.value = true;
  editorForm.value.draft_seconds = draftSeconds.value;
  const keepStudyId = selectedStudy.value?.id;
  const keepTypeId = selectedTypeId.value;
  const sourceId = editorForm.value.practice_source_id;
  router.post('/interpretations', editorForm.value, {
    preserveState: true,
    preserveScroll: true,
    onSuccess: () => {
      editorDraft.clear();
      // Capturar ANTES de selectStudy (que resetea editorForm + adoptedPractice).
      const finalText = combinedText(editorForm.value);
      const baseText = adoptedPractice.value?.baseText;
      const u = props.studies.find(s => s.id === keepStudyId);
      if (u) {
        selectStudy(u, keepTypeId);
        // Abrir calificación de la práctica adoptada con calificación SUGERIDA por concordancia.
        const practice = (u.interpretations || []).find(i => i.id === sourceId);
        if (practice && sourceId) {
          const sim = concordance(baseText, finalText);
          gradeTarget.value = practice;
          gradeFromFinalize.value = true;
          gradeForm.value = {
            grade: Math.round(sim * 100),
            corrective_note: '',
            corrected_text: '', corrected_tecnica: '', corrected_impresion: '',
          };
          gradeModal.value = true;
        }
      }
    },
    onFinish: () => { editorSaving.value = false; },
  });
};

// ── Anestesia (NOM-006): form upsert con Aldrete calculado ───────────────────
const aldreteRubros = {
  actividad: 'Actividad motora',
  respiracion: 'Respiración',
  circulacion: 'Circulación (TA)',
  conciencia: 'Estado de conciencia',
  saturacion: 'Saturación O₂',
};
const emptyAnesthesia = () => ({
  asa: '', mallampati: '', fasting_hours: null, pre_assessment: '', post_notes: '',
  trans_events: [],
  aldrete: { actividad: null, respiracion: null, circulacion: null, conciencia: null, saturacion: null },
});
const anesthesiaForm = ref(emptyAnesthesia());
const anesthesiaSaving = ref(false);
const anesthesiaFinalized = computed(() => !!selectedStudy.value?.anesthesia_record?.finalized_at);
const aldreteTotal = computed(() => {
  const a = anesthesiaForm.value.aldrete || {};
  const vals = Object.values(a).filter((v) => v !== null && v !== '' && v !== undefined);
  if (!vals.length) return null;
  return vals.reduce((s, v) => s + Math.max(0, Math.min(2, Number(v))), 0);
});
const loadAnesthesia = (study) => {
  const r = study?.anesthesia_record;
  anesthesiaForm.value = r ? {
    asa: r.asa ?? '', mallampati: r.mallampati ?? '',
    fasting_hours: r.fasting_hours != null ? parseFloat(r.fasting_hours) : null,
    pre_assessment: r.pre_assessment ?? '', post_notes: r.post_notes ?? '',
    trans_events: r.trans_events ?? [],
    aldrete: { ...emptyAnesthesia().aldrete, ...(r.aldrete || {}) },
  } : emptyAnesthesia();
};
const saveAnesthesia = (finalize = false) => {
  anesthesiaSaving.value = true;
  router.put(`/studies/${selectedStudy.value.id}/anesthesia`, {
    ...anesthesiaForm.value, finalize,
  }, {
    preserveScroll: true,
    onSuccess: () => refreshSelected(),
    onFinish: () => { anesthesiaSaving.value = false; },
  });
};

// ── Checklist de cirugía segura ──────────────────────────────────────────────
const checklistPhases = {
  sign_in: { title: 'Entrada (antes de la anestesia)' },
  time_out: { title: 'Tiempo fuera (antes de la incisión)' },
  sign_out: { title: 'Salida (antes de salir de quirófano)' },
};
const isChecked = (phase, key) => !!selectedStudy.value?.surgical_checklist?.[phase]?.[key]?.done;
const checkMeta = (phase, key) => selectedStudy.value?.surgical_checklist?.[phase]?.[key] ?? null;
const toggleChecklist = (phase, key, checked) => {
  const items = {};
  Object.keys(props.checklistItems[phase] || {}).forEach((k) => {
    items[k] = k === key ? checked : isChecked(phase, k);
  });
  router.put(`/studies/${selectedStudy.value.id}/checklist`, { phase, items }, {
    preserveScroll: true,
    onSuccess: () => refreshSelected(),
  });
};

// ── Consentimientos ──────────────────────────────────────────────────────────
const consentForm = ref({ type: 'procedimiento', content: '' });
// Solo los tipos que este perfil puede generar aquí (p. ej. biopsia pide el permiso de su módulo).
const creatableConsentTypes = computed(() => Object.fromEntries(
  Object.entries(props.consentTypes).filter(([type]) => props.consentPermissions[type]?.create !== false),
));
const consentSaving = ref(false);
const saveConsent = () => {
  consentSaving.value = true;
  router.post(`/studies/${selectedStudy.value.id}/consents`, consentForm.value, {
    preserveScroll: true,
    onSuccess: () => { consentForm.value.content = ''; refreshSelected(); },
    onFinish: () => { consentSaving.value = false; },
  });
};
const signConsent = async (c) => {
  const witness = await promptDialog({ title: 'Firmar consentimiento', label: 'Testigo (opcional)', confirmText: 'Firmar' });
  if (witness === null) return;
  router.post(`/consents/${c.id}/sign`, { witness: witness || null }, {
    preserveScroll: true,
    onSuccess: () => refreshSelected(),
  });
};

// ── Nota quirúrgica ESTRUCTURADA — fuente única del acto quirúrgico (NOM-004 §8.8) ──
const emptySurgicalNote = () => ({
  // Equipo por catálogo (FK), hereda de la cirugía de AgendaQX.
  surgeon_id: null, assistant_surgeon_id: null, anesthesiologist_id: null,
  instrumentista_id: null, circulante_id: null,
  diagnosis_pre_op: '', diagnosis_post_op: '', operacion_planeada: '', operacion_realizada: '',
  surgery_time: null, findings: '', procedure_description: '',
  bleeding_ml: null, pathology_specimens: '', incidents: '',
  plan_postoperatorio: '', pronostico: '',
  study_id: null,
});
const surgicalForm = ref(emptySurgicalNote());
const surgicalSaving = ref(false);
const surgicalFinalized = computed(() => !!selectedStudy.value?.surgical_note?.finalized_at);
const qxDraft = useAutosave('procedimiento.notaqx', surgicalForm);

// Tiempo Qx DERIVADO de los timestamps del control transoperatorio (incisión → cierre).
const derivedSurgeryMinutes = computed(() => {
  const s = selectedStudy.value?.surgery;
  if (!s?.incision_at || !s?.closure_at) return null;
  return Math.max(0, Math.round((new Date(s.closure_at) - new Date(s.incision_at)) / 60000));
});
// Conteo de gasas/instrumental DERIVADO del checklist (Fase 3 / salida) — fuente única.
const checklistConteoOk = computed(() => {
  const so = selectedStudy.value?.surgical_checklist?.sign_out ?? {};
  return Object.prototype.hasOwnProperty.call(so, 'conteo');
});

const loadSurgicalNote = (study) => {
  const n = study?.surgical_note;
  const sx = study?.surgery; // equipo asignado en la programación
  surgicalForm.value = n ? {
    surgeon_id: n.surgeon_id ?? sx?.surgeon_id ?? null,
    assistant_surgeon_id: n.assistant_surgeon_id ?? sx?.assistant_surgeon_id ?? null,
    anesthesiologist_id: n.anesthesiologist_id ?? sx?.anesthesiologist_id ?? null,
    instrumentista_id: n.instrumentista_id ?? sx?.instrumentista_id ?? null,
    circulante_id: n.circulante_id ?? sx?.circulante_id ?? null,
    diagnosis_pre_op: n.diagnosis_pre_op ?? '', diagnosis_post_op: n.diagnosis_post_op ?? '',
    operacion_planeada: n.operacion_planeada ?? sx?.procedure_planned ?? '',
    operacion_realizada: n.operacion_realizada ?? '',
    surgery_time: n.surgery_time, findings: n.findings ?? '',
    procedure_description: n.procedure_description ?? '',
    bleeding_ml: n.bleeding_ml, pathology_specimens: n.pathology_specimens ?? '', incidents: n.incidents ?? '',
    plan_postoperatorio: n.plan_postoperatorio ?? '', pronostico: n.pronostico ?? '',
    study_id: study.id,
  } : {
    // Sin nota aún: prellenar equipo + operación planeada desde la cirugía.
    ...emptySurgicalNote(),
    surgeon_id: sx?.surgeon_id ?? null, assistant_surgeon_id: sx?.assistant_surgeon_id ?? null,
    anesthesiologist_id: sx?.anesthesiologist_id ?? null, instrumentista_id: sx?.instrumentista_id ?? null,
    circulante_id: sx?.circulante_id ?? null, operacion_planeada: sx?.procedure_planned ?? '',
    study_id: study?.id ?? null,
  };
};
const saveSurgicalNote = (finalize = false) => {
  surgicalSaving.value = true;
  router.put(`/studies/${selectedStudy.value.id}/surgical-note`, {
    ...surgicalForm.value, finalize,
  }, {
    preserveScroll: true,
    onSuccess: () => { qxDraft.clear(); refreshSelected(); },
    onFinish: () => { surgicalSaving.value = false; },
  });
};

// ── Diagnósticos CIE (buscar → código+título) ─────────────────────────────────
const cieQuery = ref('');
const cieResults = ref([]);
const cieKind = ref('preoperatorio');
let cieTimer = null;
watch(cieQuery, (val) => {
  clearTimeout(cieTimer);
  if (!val || val.length < 2) { cieResults.value = []; return; }
  cieTimer = setTimeout(async () => {
    try {
      const res = await fetch(`/cie/search?q=${encodeURIComponent(val)}`);
      cieResults.value = await res.json();
    } catch { cieResults.value = []; }
  }, 250);
});
const addDiagnosis = (c) => {
  router.post(`/studies/${selectedStudy.value.id}/diagnoses`, {
    cie_code: c.code ?? null,
    cie_title: c.title,
    kind: cieKind.value,
  }, { preserveScroll: true, onSuccess: () => { cieQuery.value = ''; cieResults.value = []; refreshSelected(); } });
};
const addFreeDiagnosis = () => {
  if (cieQuery.value.length < 3) return;
  addDiagnosis({ code: null, title: cieQuery.value });
};
const removeDiagnosis = (d) => router.delete(`/diagnoses/${d.id}`, { preserveScroll: true, onSuccess: () => refreshSelected() });

// ── Cama del paciente (recuperación/observación) ─────────────────────────────
const bedDraft = ref(null);
const assignBed = () => {
  if (!bedDraft.value) return;
  router.post(`/studies/${selectedStudy.value.id}/bed`, { bed_id: bedDraft.value }, {
    preserveScroll: true, onSuccess: () => { bedDraft.value = null; refreshSelected(); },
  });
};
const releaseBed = () => router.delete(`/studies/${selectedStudy.value.id}/bed`, {
  preserveScroll: true, onSuccess: () => refreshSelected(),
});

// Tras cada guardado, re-apuntar selectedStudy a la versión fresca de props.
const refreshSelected = () => {
  const updated = props.studies.find((s) => s.id === selectedStudy.value?.id);
  if (updated) {
    selectedStudy.value = updated;
    loadAnesthesia(updated);
    loadSurgicalNote(updated);
    loadExpediente(updated);
  }
};

// El reporte vigente está aprobado (StudyStatus::APROBADO = 11): ya es entregable al paciente.
const isApproved = computed(() => Number(selectedStudyInterpretation.value?.status) === 11);

// NOM-004: el reporte aprobado se lee; «Corregir» abre el editor para guardar una versión nueva.
const correcting = ref(false);
const showEditor = computed(() => canEditReport.value && (isResident.value || !isApproved.value || correcting.value));
function cancelCorrection() {
  correcting.value = false;
  editorDraft.stop();
  loadService(selectedTypeId.value);
}

// ── Aprobar y firmar: el radiólogo asignado o un supervisor, con confirmación de la firma ──
const canApproveRole = computed(() => !!usePage().props.auth?.can?.aprobar_interpretacion);
const canApproveSelected = computed(() => {
  const i = selectedStudyInterpretation.value;
  if (!i || isApproved.value || isResident.value || !canApproveRole.value) return false;
  if (props.approval.supervisor) return true;
  // Igual que la policy (cédula 119): lo que transcribió un residente lo valida y firma un supervisor.
  if (i.practice_source_id) return false;
  // Igual que InterpretationPolicy::approve: el radiólogo asignado o, sin asignado, el autor.
  const responsible = selectedStudy.value?.radiologist_id ?? i.user_id;
  return Number(responsible) === Number(authUser.value.id);
});
// ¿Lo que hay en el editor difiere de lo guardado? (se aprueba lo guardado)
const editorDirty = computed(() => {
  const i = selectedStudyInterpretation.value;
  if (!i) return false;
  const f = editorForm.value;
  return (f.text || '') !== editableText(i) || (f.tecnica || '') !== (i.tecnica || '') || (f.impresion || '') !== (i.impresion || '');
});
const approveModal = ref(false);
const approving = ref(false);
const openApprove = () => { if (canApproveSelected.value) approveModal.value = true; };
const confirmApprove = () => {
  const id = selectedStudyInterpretation.value?.id;
  if (!id || approving.value) return;
  approving.value = true;
  const keepStudyId = selectedStudy.value?.id;
  const keepTypeId = selectedTypeId.value;
  router.post(`/interpretations/${id}/approve`, { signature_ack: true }, {
    preserveState: true,
    preserveScroll: true,
    onSuccess: () => {
      approveModal.value = false;
      const u = props.studies.find((s) => s.id === keepStudyId);
      if (u) selectStudy(u, keepTypeId);
      else selectedStudy.value = null;
    },
    onFinish: () => { approving.value = false; },
  });
};

const viewPdf = () => {
  if (!selectedStudyInterpretation.value?.id) return;
  window.open(`/interpretations/${selectedStudyInterpretation.value.id}/pdf`, '_blank');
};

// Todos los reportes vigentes del estudio en un PDF (uno por servicio, cada uno con su firma).
const viewStudyPdf = () => {
  if (!selectedStudy.value?.id) return;
  window.open(`/studies/${selectedStudy.value.id}/interpretations/pdf`, '_blank');
};

// Variante «carta al médico» del mismo PDF.
const viewDoctorLetter = () => {
  if (!selectedStudy.value?.id) return;
  window.open(`/studies/${selectedStudy.value.id}/interpretations/pdf?carta=medico`, '_blank');
};

// --- Entrega de resultados: correo con PDF adjunto + enlace tokenizado ---
const emailSending = ref(false);

const sendEmail = () => {
  if (!selectedStudyInterpretation.value?.id || emailSending.value) return;
  emailSending.value = true;
  router.post(`/interpretations/${selectedStudyInterpretation.value.id}/email`, {}, {
    preserveScroll: true,
    onFinish: () => { emailSending.value = false; },
  });
};

// --- Compartir por WhatsApp: enlace tokenizado de result_tokens (sin usuario ni contraseña) ---
const whatsappSending = ref(false);

const shareWhatsApp = async () => {
  if (!selectedStudy.value?.id || whatsappSending.value) return;

  // BX-14/BX-24: diálogo propio con el celular registrado precargado (phone_primary; antes leía un `phone`
  // que el paciente no tiene y salía «+52») y validación.
  const digits = await askWhatsAppDigits(registeredPhone(selectedStudy.value.patient));
  if (digits === null) return;

  whatsappSending.value = true;
  try {
    // El backend reutiliza el token vigente o emite uno nuevo (result_tokens, 72 h).
    const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');
    const res = await fetch(`/studies/${selectedStudy.value.id}/token`, {
      method: 'POST',
      headers: { 'X-XSRF-TOKEN': xsrf, Accept: 'application/json' },
      credentials: 'same-origin',
    });
    const data = await res.json();
    if (!res.ok || !data.url) {
      alertDialog('No se pudo generar el enlace temporal de resultados.');
      return;
    }

    const patientName = `${selectedStudy.value.patient?.first_name || ''} ${selectedStudy.value.patient?.paternal_last_name || ''}`.trim();
    const expira = new Date(data.expires_at).toLocaleString('es-MX', { dateStyle: 'long', timeStyle: 'short' });
    const clinic = brand.value.clinic_name || '';
    const message = `${clinic.toUpperCase()}\n` +
      `${patientName}, es un gusto saludarle.\n\n` +
      `Dé clic en la siguiente liga para consultar y descargar sus resultados de forma segura; le pediremos su fecha de nacimiento para abrirlo:\n` +
      `${data.url}\n\n` +
      `Este enlace es personal y vence el ${expira.replace(/\.+$/, '')}.\n\n` +
      `Toda su información se maneja con estricta confidencialidad. Compartir este enlace es responsabilidad exclusiva del paciente o su tutor.\n\n` +
      `¡Saludos cordiales!\nEquipo de ${clinic}`;

    const waUrl = `https://wa.me/${digits}?text=${encodeURIComponent(message)}`;
    window.open(waUrl, '_blank', 'noopener');
  } catch (e) {
    alertDialog('No se pudo generar el enlace temporal de resultados.');
  } finally {
    whatsappSending.value = false;
  }
};

const addMaterial = () => {
  if (!materialForm.value.material_id) return;
  const matObj = props.materials.find(m => String(m.id) === String(materialForm.value.material_id));
  if (!matObj) return;

  selectedMaterials.value.push({
    material_id: matObj.id,
    name: matObj.name,
    quantity: materialForm.value.quantity,
  });

  materialForm.value.material_id = '';
  materialForm.value.quantity = 1;
};

const removeMaterial = (index) => {
  selectedMaterials.value.splice(index, 1);
};

// Persistir el consumo real (descuenta stock de la unidad por delta).
const materialsSaving = ref(false);
const saveMaterials = () => {
  materialsSaving.value = true;
  router.put(`/studies/${selectedStudy.value.id}/materials`, {
    items: selectedMaterials.value.map((m) => ({ material_id: m.material_id, quantity: m.quantity })),
  }, {
    preserveScroll: true,
    onSuccess: () => refreshSelected(),
    onFinish: () => { materialsSaving.value = false; },
  });
};

// ── Enfermería: hoja por turno (signos, MAR, balance, escalas) ───────────────
const emptyNursing = () => ({
  shift: 'matutino',
  vitals: { ta: '', fc: null, fr: null, temp: null, spo2: null },
  meds_administered: [],
  liquids: { ingresos: null, egresos: null },
  scales: { eva: null, caprini: null, caidas: '' },
  observations: '',
});
const nursingForm = ref(emptyNursing());
const nursingSaving = ref(false);
const medDraft = ref({ farmaco: '', dosis: '', via: '', hora: '' });
const addMed = () => {
  if (!medDraft.value.farmaco) return;
  nursingForm.value.meds_administered.push({ ...medDraft.value });
  medDraft.value = { farmaco: '', dosis: '', via: '', hora: '' };
};
const saveNursing = () => {
  nursingSaving.value = true;
  router.post(`/studies/${selectedStudy.value.id}/nursing`, nursingForm.value, {
    preserveScroll: true,
    onSuccess: () => { nursingForm.value = emptyNursing(); refreshSelected(); },
    onFinish: () => { nursingSaving.value = false; },
  });
};

// ── Expediente Quirúrgico: notas NOM-004 (ingreso/preop/postop/evolución) + recetas ──
const SINGLE_NOTE_TABS = [
  { key: 'ingreso', type: 'ingreso', label: 'Nota de ingreso' },
  { key: 'preoperatoria', type: 'pre_operatoria', label: 'Nota preoperatoria' },
  // La nota postoperatoria canónica vive en "Notas Qx" (surgical_notes), no aquí.
];
const noteSchemas = computed(() => props.expedienteNoteSchemas ?? {});
const vitalsFields = computed(() => props.vitalsFields ?? {});
function emptyStructured(type) {
  const out = {};
  (noteSchemas.value[type] ?? []).forEach((f) => { out[f.key] = f.type === 'vitals' ? {} : ''; });
  return out;
}
const emptyNoteForm = (type) => ({ structured: emptyStructured(type), note_id: null, finalized_at: null, version: 1 });
const noteForms = ref(Object.fromEntries(SINGLE_NOTE_TABS.map((t) => [t.key, emptyNoteForm(t.type)])));
function noteFilled(key) {
  const s = noteForms.value[key]?.structured ?? {};
  return Object.values(s).some((v) =>
    (v && typeof v === 'object') ? Object.values(v).some((x) => `${x ?? ''}`.trim()) : `${v ?? ''}`.trim());
}
const evolucionDraft = ref(emptyStructured('evolucion'));
const evolucionFilled = computed(() => {
  const s = evolucionDraft.value ?? {};
  return Object.values(s).some((v) =>
    (v && typeof v === 'object') ? Object.values(v).some((x) => `${x ?? ''}`.trim()) : `${v ?? ''}`.trim());
});
const evoluciones = computed(() =>
  (selectedStudy.value?.clinical_notes ?? []).filter((n) => n.type === 'evolucion'));

const loadExpediente = (study) => {
  const notes = study?.clinical_notes ?? [];
  SINGLE_NOTE_TABS.forEach((t) => {
    const n = notes.find((x) => x.type === t.type);
    noteForms.value[t.key] = n
      ? { structured: { ...emptyStructured(t.type), ...(n.structured ?? {}) }, note_id: n.id, finalized_at: n.finalized_at, version: n.version }
      : emptyNoteForm(t.type);
  });
  evolucionDraft.value = emptyStructured('evolucion');
  // Kárdex de Enfermería: encabezado editable (dieta/fórmula); el resto se deriva del expediente.
  const k = study?.kardex;
  kardexHeader.value = { diet: k?.diet ?? '', formula: k?.formula ?? '', notes: k?.notes ?? '' };
  kardexMedDraft.value = emptyKardexMed();
  // Receta: si hay borrador vigente (no finalizado) lo carga para edición; si no, formulario vacío.
  const draftRx = (study?.prescriptions ?? []).find((r) => !r.finalized_at);
  if (draftRx) loadPrescriptionInto(draftRx);
  else resetPrescription();
};

const saveClinicalNote = (key) => {
  const t = SINGLE_NOTE_TABS.find((x) => x.key === key);
  const f = noteForms.value[key];
  if (!noteFilled(key)) return;
  router.post(`/studies/${selectedStudy.value.id}/clinical-note`, {
    type: t.type, structured: f.structured, note_id: f.note_id,
  }, { preserveScroll: true, onSuccess: () => refreshSelected() });
};
const finalizeClinicalNote = (noteId) => {
  if (!noteId) return;
  router.post(`/clinical-notes/${noteId}/finalize`, {}, {
    preserveScroll: true, onSuccess: () => refreshSelected(),
  });
};
const addEvolucion = () => {
  if (!evolucionFilled.value) return;
  router.post(`/studies/${selectedStudy.value.id}/clinical-note`, {
    type: 'evolucion', structured: evolucionDraft.value, note_id: null,
  }, { preserveScroll: true, onSuccess: () => { evolucionDraft.value = emptyStructured('evolucion'); refreshSelected(); } });
};

// Kárdex de Enfermería (MAR)
const kardexHeader = ref({ diet: '', formula: '', notes: '' });
const emptyKardexMed = () => ({
  administered_on: new Date().toISOString().substring(0, 10),
  medication: '', dose: '', frequency: '', route: '', schedule: '',
  shift_morning: false, shift_evening: false, shift_night: false, observations: '',
});
const kardexMedDraft = ref(emptyKardexMed());
const kardexMeds = computed(() => selectedStudy.value?.kardex?.meds ?? []);
const saveKardexHeader = () => {
  router.put(`/studies/${selectedStudy.value.id}/kardex`, kardexHeader.value, {
    preserveScroll: true, onSuccess: () => refreshSelected(),
  });
};
const addKardexMed = () => {
  if (!kardexMedDraft.value.medication.trim()) return;
  router.post(`/studies/${selectedStudy.value.id}/kardex/med`, kardexMedDraft.value, {
    preserveScroll: true, onSuccess: () => { kardexMedDraft.value = emptyKardexMed(); refreshSelected(); },
  });
};
const toggleKardexMed = (med) => router.post(`/kardex-meds/${med.id}/toggle`, {}, {
  preserveScroll: true, onSuccess: () => refreshSelected(),
});
const removeKardexMed = (med) => router.delete(`/kardex-meds/${med.id}`, {
  preserveScroll: true, onSuccess: () => refreshSelected(),
});

// Recetas médicas
const emptyRxItem = () => ({
  medication: '', presentation: '', dose: '', route: '', frequency: '', duration: '', quantity: '', instructions: '',
});
const emptyPrescription = () => ({
  prescription_id: null, diagnosis: '', indications: '', items: [emptyRxItem()],
});
const prescriptionForm = ref(emptyPrescription());
const rxSaving = ref(false);
const rxValid = computed(() => prescriptionForm.value.items.some((i) => i.medication.trim()));
const resetPrescription = () => { prescriptionForm.value = emptyPrescription(); };
const loadPrescriptionInto = (rx) => {
  prescriptionForm.value = {
    prescription_id: rx.id,
    diagnosis: rx.diagnosis ?? '',
    indications: rx.indications ?? '',
    items: (rx.items ?? []).length ? rx.items.map((i) => ({ ...emptyRxItem(), ...i })) : [emptyRxItem()],
  };
};
const savePrescription = (finalize) => {
  if (!rxValid.value) return;
  rxSaving.value = true;
  router.put(`/studies/${selectedStudy.value.id}/prescription`, {
    ...prescriptionForm.value,
    items: prescriptionForm.value.items.filter((i) => i.medication.trim()),
    finalize,
  }, {
    preserveScroll: true,
    onSuccess: () => refreshSelected(),
    onFinish: () => { rxSaving.value = false; },
  });
};

// ── Eventos transanestésicos (tabla add-row) ─────────────────────────────────
const transDraft = ref({ t: '', ta: '', fc: null, spo2: null, farmaco: '', dosis: '', nota: '' });
const addTransEvent = () => {
  if (!transDraft.value.t) return;
  (anesthesiaForm.value.trans_events ||= []).push({ ...transDraft.value });
  transDraft.value = { t: '', ta: '', fc: null, spo2: null, farmaco: '', dosis: '', nota: '' };
};
const removeTransEvent = (i) => anesthesiaForm.value.trans_events.splice(i, 1);

const applyFilters = () => {
  filterForm.get('/interpretations', {
    preserveState: true,
  });
};

// Cédula 114: bandeja personalizable por el radiólogo. Las preferencias viven en el servidor
// (ListPreferenceController, lista `interpretaciones`) y solo cambian lo que ve quien las guarda.
const {
  listPrefsState, visibleColumns, columnsDialog, columnsDraft, openColumnsDialog, moveColumn, saveColumns, resetColumns,
  savedFilterName,
} = useWorklistColumns(props, { list: 'interpretaciones', columns: INTERPRETATION_FIELDS });

const todayIso = () => rangeDates('hoy').start_date;

// Una lista guardada con rango «hoy» abre siempre en el día; con fechas fijas, en esas fechas; sin fechas, en
// todo el histórico.
function applySavedFilter(name) {
  const saved = listPrefsState.value.saved_filters.find((f) => f.name === name);
  if (!saved) return;
  const f = saved.filters || {};
  const dates = f.range ? rangeDates(f.range) : { start_date: f.start_date ?? '', end_date: f.end_date ?? '' };
  filterForm.patient_id = null;
  selectedPatientLabel.value = '';
  filterForm.search = f.search ?? '';
  filterForm.medico_id = f.medico_id ?? null;
  filterForm.status = f.status ?? null;
  filterForm.start_date = dates.start_date;
  filterForm.end_date = dates.end_date;
  applyFilters();
}
async function saveCurrentFilter() {
  const name = await promptDialog({ title: 'Guardar lista', message: 'Guarda médico, estado, búsqueda y fechas. Si las fechas son las de hoy, la lista abre siempre en el día.', label: 'Nombre', required: true, value: savedFilterName.value || '' });
  if (!name) return;
  const isToday = filterForm.start_date === todayIso() && filterForm.end_date === todayIso();
  const filters = {
    search: filterForm.patient_id ? '' : filterForm.search,
    medico_id: filterForm.medico_id,
    status: filterForm.status,
    ...(isToday ? { range: 'hoy' } : { start_date: filterForm.start_date || null, end_date: filterForm.end_date || null }),
  };
  const res = await requestJson('/listas/interpretaciones/filtros', { method: 'POST', body: { name, filters } });
  if (res.ok) { listPrefsState.value = res.data; savedFilterName.value = name.trim(); }
  else alertDialog(res.message);
}
async function deleteSavedFilter() {
  if (!(await confirmDialog({ title: 'Borrar lista guardada', message: `¿Borrar «${savedFilterName.value}»?`, tone: 'destructive', confirmText: 'Borrar' }))) return;
  const res = await requestJson('/listas/interpretaciones/filtros', { method: 'DELETE', body: { name: savedFilterName.value } });
  if (res.ok) { listPrefsState.value = res.data; savedFilterName.value = null; }
}



const formatDate = (dateString) => {
  if (!dateString) return '';
  const date = new Date(dateString);
  return date.toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric' });
};

const userRoleLabel = (role) => {
  const roles = {
    1: 'Administrador',
    2: 'Médico',
    3: 'Técnico',
    4: 'Recepcionista',
    5: 'Secretaria',
    6: 'Capturista',
  };
  return roles[role] || 'Personal';
};

// Etiquetas de estado desde el backend (StudyStatus es la única fuente de verdad;
// los mapas locales previos tenían nombres inexistentes tipo "Registrado").
const statusLabel = (status) => props.statuses.find((s) => s.value === status)?.label ?? `Estado ${status}`;

// Tono de badge por estado (mismo mapa que Worklist, DESIGN-SYSTEM §7).
const statusTone = (status) => ({
  1: 'sky',     // En proceso
  2: 'sky',     // Generado
  3: 'amber',   // Para entrega
  4: 'emerald', // Entregado
  5: 'rose',    // Retraso
  6: 'rose',    // Cancelado
  7: 'amber',   // En espera
  8: 'slate',   // Agendado
  9: 'amber',   // En revisión
  10: 'sky',    // Revisado
  11: 'emerald',// Aprobado
}[status] ?? 'neutral');
</script>

<style scoped>
/* Animación de la tarjeta de logro (Hospital Escuela) */
.achv-pop-enter-active { transition: all .45s cubic-bezier(.18,.89,.32,1.28); }
.achv-pop-leave-active { transition: all .3s ease; }
.achv-pop-enter-from { opacity: 0; transform: translateY(-24px) scale(.85); }
.achv-pop-leave-to { opacity: 0; transform: translateY(-12px) scale(.95); }
</style>
