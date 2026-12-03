/*
 * Visor de ExclieRAD, segunda matriz de licitación (renglones 19, 28, 29, 30, 31, 34, 35, 37 y 38).
 *
 * Se carga después de visor-exclie.js y de m2-calculos.js (public/ohif/index.html) y se monta sobre lo que esa
 * extensión ya hace, sin cambiarla: envuelve otra vez el modo «viewer», agrega una extensión con sus propios
 * paneles y comandos, y usa las utilidades que visor-exclie.js publica en window.__exclieVisor.lib.
 * Documentación: docs/VISOR_MATRIZ2.md. Cálculos puros y sus pruebas: m2-calculos.js y tests/js/.
 */
(function () {
  'use strict';

  const cfg = window.config;
  const C = window.ExclieM2Calc;
  const V = window.__exclieVisor;
  if (!cfg || !C || !V || !V.lib) {
    return;
  }
  const L = V.lib;
  const { h, api, notify, libs, activeViewport, isStackViewport, waitFor, renderAll } = L;
  const EXT_ID = '@exclie/extension-visor-m2';

  // Estado de esta extensión. Expuesto para pruebas en navegador y soporte (solo lo que la sesión ya tiene).
  const M = {
    settings: null,
    unit: 'mm',
    spine: { template: 'lumbar', kind: null, direction: 'desc', index: 0, active: false, proposed: null },
    triangulate: false,
    tomoSync: true,
    timeline: null,
    studyLoaded: null,
    appliedPref: false,
    lastLayoutKey: null,
    keyImagesShown: false,
    lossyImages: 0,
    lastGA: null,
    suv: null,
  };
  window.__exclieVisorM2 = M;

  function S() {
    return V.services;
  }

  function study() {
    return L.currentStudyUIDs()[0];
  }

  function refresh() {
    V.refreshPanels();
  }

  // ── Metadatos de la imagen ──────────────────────────────────────────────────────────────────────────

  function instanceOfImageId(imageId) {
    const { cornerstone } = libs();
    return cornerstone.metaData.get('instance', imageId) || {};
  }

  function currentImageId(vp) {
    if (!vp) {
      return null;
    }
    if (isStackViewport(vp)) {
      return vp.getCurrentImageId();
    }
    try {
      return vp.getCurrentImageId ? vp.getCurrentImageId() : null;
    } catch (e) {
      return null;
    }
  }

  function modalitiesOfStudy() {
    const mods = new Set();
    S().displaySetService.getActiveDisplaySets().forEach((ds) => ds.Modality && mods.add(ds.Modality));
    return [...mods];
  }

  function mainModality() {
    return C.mainModality(modalitiesOfStudy());
  }

  // ── Anotaciones de texto (etiquetas de columna y edad gestacional) ─────────────────────────────────

  function planeVectors(imageId) {
    const pl = L.imagePlane(imageId);
    const r = pl.rowCosines || [1, 0, 0];
    const c = pl.columnCosines || [0, 1, 0];
    const normal = [r[1] * c[2] - r[2] * c[1], r[2] * c[0] - r[0] * c[2], r[0] * c[1] - r[1] * c[0]];
    return { pl, r, c, normal };
  }

  // Una etiqueta con flecha corta: la punta en `world` y el texto a `offsetMm` hacia un lado de la pantalla.
  function addTextAnnotation(vp, world, text, extra, offsetMm, upward) {
    const { cornerstone, cornerstoneTools } = libs();
    const imageId = currentImageId(vp);
    if (!imageId) {
      return null;
    }
    const { pl, normal } = planeVectors(imageId);
    const cam = vp.getCamera();
    const right = cam.viewUp ? [
      cam.viewUp[1] * cam.viewPlaneNormal[2] - cam.viewUp[2] * cam.viewPlaneNormal[1],
      cam.viewUp[2] * cam.viewPlaneNormal[0] - cam.viewUp[0] * cam.viewPlaneNormal[2],
      cam.viewUp[0] * cam.viewPlaneNormal[1] - cam.viewUp[1] * cam.viewPlaneNormal[0],
    ] : [1, 0, 0];
    const d = offsetMm === undefined ? 18 : offsetMm;
    // En pantalla, «arriba» es viewUp; sin PixelSpacing (ultrasonido) el mundo está en pixeles y el desplazamiento
    // se da en pixeles de imagen.
    const dir = upward && cam.viewUp ? cam.viewUp : right;
    const end = [world[0] + dir[0] * d, world[1] + dir[1] * d, world[2] + dir[2] * d];
    const ann = {
      annotationUID: cornerstone.utilities.uuidv4(),
      highlighted: false,
      invalidated: true,
      isLocked: false,
      isVisible: true,
      metadata: {
        toolName: 'ArrowAnnotate',
        referencedImageId: imageId,
        FrameOfReferenceUID: pl.frameOfReferenceUID,
        viewPlaneNormal: cam.viewPlaneNormal || normal,
        viewUp: cam.viewUp,
      },
      data: Object.assign({ label: text, text, cachedStats: {}, handles: { points: [world, end], activeHandleIndex: null, textBox: { hasMoved: false, worldPosition: [0, 0, 0], worldBoundingBox: { topLeft: [0, 0, 0], topRight: [0, 0, 0], bottomLeft: [0, 0, 0], bottomRight: [0, 0, 0] } } } }, extra || {}),
    };
    cornerstoneTools.annotation.state.addAnnotation(ann, pl.frameOfReferenceUID || vp.element);
    L.setAnnotationStyle(ann, { color: '#ffd400', fontSize: 15 });
    renderAll();
    return ann;
  }

  // OHIF pregunta si se da seguimiento a las medidas de la serie la primera vez que aparece una anotación y
  // cambia al panel de mediciones. Las etiquetas las pidió el usuario: se acepta el seguimiento (quedan también
  // en la lista de mediciones) y se vuelve al panel desde donde se trabajaba.
  async function acceptTracking(panelName) {
    const btn = await waitFor(() => document.querySelector('[data-cy="prompt-begin-tracking-yes-btn"]'), 2500);
    if (btn) {
      btn.click();
      if (panelName) {
        setTimeout(() => S().panelService.activatePanel(EXT_ID + '.panelModule.' + panelName, true), 400);
      }
    }
  }

  function removeAnnotation(ann) {
    const { cornerstoneTools } = libs();
    cornerstoneTools.annotation.state.removeAnnotation(ann.annotationUID);
    renderAll();
  }

  // OHIF prende su aviso «Loading...» con el evento de desplazamiento de la pila y lo apaga con el de imagen
  // nueva. Un salto hecho por código puede dejarlo prendido sobre una imagen ya pintada: si la imagen ya está,
  // se repite el aviso de imagen nueva.
  function settle(vp) {
    [1200, 3000].forEach((ms) => setTimeout(() => {
      try {
        const { cornerstone } = libs();
        // La vista pudo haberse recreado (index.html repara vistas negras): se toma la vigente con el mismo id.
        const re = S().cornerstoneViewportService.getRenderingEngine();
        vp = (re && re.getViewport(vp.id)) || vp;
        const id = isStackViewport(vp) && vp.getCurrentImageId();
        M.settled = (M.settled || 0) + 1;
        if (id && cornerstone.cache.getImage(id)) {
          vp.element.dispatchEvent(new CustomEvent(cornerstone.Enums.Events.STACK_NEW_IMAGE, {
            detail: { image: cornerstone.cache.getImage(id), imageId: id, imageIdIndex: vp.getCurrentImageIdIndex(), viewportId: vp.id, renderingEngineId: vp.renderingEngineId, exclieSettle: true },
          }));
        }
      } catch (e) {
        // Solo cosmético.
      }
    }, ms));
  }

  // ── Renglón 38: etiquetado de columna con plantillas ────────────────────────────────────────────────

  function spinePlaneOfActive() {
    const { vp } = activeViewport();
    const imageId = currentImageId(vp);
    if (!imageId) {
      return null;
    }
    const pl = L.imagePlane(imageId);
    if (pl.rowCosines && pl.columnCosines) {
      return C.planeOf([...pl.rowCosines, ...pl.columnCosines]);
    }
    return C.planeFromPatientOrientation(instanceOfImageId(imageId).PatientOrientation);
  }

  function spineLabels() {
    return C.spineLabels(M.spine.template, M.spine.kind || 'vertebras', M.spine.direction);
  }

  function spineAnnotations() {
    return L.allAnnotations().filter((a) => a.data && a.data.exclieSpine);
  }

  // Número de corte de la etiqueta en la vista activa (o «otra serie»).
  function sliceLabel(ann) {
    const { vp } = activeViewport();
    const i = isStackViewport(vp) ? vp.getImageIds().indexOf(ann.metadata.referencedImageId) : -1;
    return i >= 0 ? String(i + 1) : 'otra serie';
  }

  function onSpineClick(ev) {
    if (!M.spine.active || ev.button !== 0) {
      return;
    }
    const { vp } = activeViewport();
    if (!vp || !vp.element.contains(ev.target)) {
      return;
    }
    // El clic es de la etiqueta: que no lo tome también la herramienta activa del visor.
    ev.stopImmediatePropagation();
    ev.preventDefault();
    const rect = vp.canvas.getBoundingClientRect();
    let world;
    try {
      world = vp.canvasToWorld([ev.clientX - rect.left, ev.clientY - rect.top]);
    } catch (e) {
      notify('La imagen todavía no termina de cargar; vuelve a hacer clic.', 'warning');
      return;
    }
    const labels = spineLabels();
    if (M.spine.index >= labels.length) {
      notify('La plantilla ya terminó. Elige otra o empieza de nuevo.', 'warning');
      return;
    }
    addTextAnnotation(vp, world, labels[M.spine.index], { exclieSpine: { template: M.spine.template, kind: M.spine.kind, plane: M.spine.proposed } });
    M.spine.index += 1;
    acceptTracking('m2spine');
    refresh();
  }

  function startSpine() {
    const plane = spinePlaneOfActive();
    M.spine.proposed = plane;
    if (!M.spine.kind) {
      M.spine.kind = C.proposeSpineKind(plane);
    }
    M.spine.active = true;
    notify('Etiquetado de columna: un clic por nivel. Siguiente: ' + spineLabels()[M.spine.index]);
    refresh();
  }

  function stopSpine() {
    M.spine.active = false;
    refresh();
  }

  // ── Renglón 31: unidades, SUV, edad gestacional, referencia cruzada y triangulación ────────────────

  function lengthTextLines(data, targetId) {
    const st = (data.cachedStats || {})[targetId] || {};
    if (st.length === undefined || st.length === null) {
      return [];
    }
    const unit = String(st.unit || 'mm');
    // Ultrasonido calibrado por región: Cornerstone da cm; se lleva a la unidad elegida.
    if (/^cm/.test(unit)) {
      return [C.formatLength(Number(st.length) * 10, M.unit) + (unit.includes('Region') ? ' (región US)' : '')];
    }
    if (unit !== 'mm') {
      return [Number(st.length).toFixed(2) + ' ' + unit];
    }
    return [C.formatLength(st.length, M.unit)];
  }

  function bidirectionalTextLines(data, targetId) {
    const st = (data.cachedStats || {})[targetId] || {};
    if (st.length === undefined) {
      return [];
    }
    return ['L: ' + C.formatLength(st.length, M.unit), 'W: ' + C.formatLength(st.width, M.unit)];
  }

  function applyUnits(unit) {
    M.unit = unit === 'cm' ? 'cm' : 'mm';
    try {
      localStorage.setItem('exclie-visor-unidad', M.unit);
    } catch (e) {
      // Sin almacenamiento local: solo dura esta sesión.
    }
    const tg = S().toolGroupService.getToolGroup('default');
    if (tg) {
      ['Length'].forEach((t) => tg.hasTool && tg.hasTool(t) && tg.setToolConfiguration(t, { getTextLines: lengthTextLines }));
      ['Bidirectional'].forEach((t) => tg.hasTool && tg.hasTool(t) && tg.setToolConfiguration(t, { getTextLines: bidirectionalTextLines }));
    }
    L.allAnnotations().forEach((a) => {
      a.invalidated = true;
    });
    renderAll();
    refresh();
  }

  // Medida de una anotación en mm: longitud de la línea o perímetro de la elipse (Ramanujan).
  // Si Cornerstone ya calculó la medida (con PixelSpacing o con las regiones de ultrasonido), se usa la suya con
  // su unidad; sin calibración la unidad no es mm y no se calcula edad gestacional.
  function measureOf(ann) {
    const tool = ann.metadata.toolName;
    const pts = (ann.data.handles && ann.data.handles.points) || [];
    const dist = (a, b) => Math.hypot(a[0] - b[0], a[1] - b[1], a[2] - b[2]);
    const cached = Object.values(ann.data.cachedStats || {})[0] || {};
    const unit = String(cached.unit || cached.lengthUnits || '');
    // Con PixelSpacing el mundo está en mm. Sin él (ultrasonido), el mundo está en pixeles: solo vale la medida
    // que Cornerstone convierte con la región de ultrasonido (unidad «cm US Region»).
    const hasSpacing = !!(ann.metadata.referencedImageId && L.imagePlane(ann.metadata.referencedImageId).rowPixelSpacing);
    if (tool === 'Length' && pts.length >= 2) {
      if (/^cm/.test(unit) && cached.length !== undefined) {
        return { kind: 'longitud', mm: Number(cached.length) * 10, calibrated: true, unit };
      }
      return { kind: 'longitud', mm: dist(pts[0], pts[1]), calibrated: hasSpacing, unit: hasSpacing ? 'mm' : 'pixeles' };
    }
    if (tool === 'EllipticalROI' && pts.length >= 4) {
      const a = dist(pts[0], pts[1]) / 2;
      const b = dist(pts[2], pts[3]) / 2;
      // En ultrasonido sin PixelSpacing se escala con la región (PhysicalDeltaX en cm por pixel).
      const reg = hasSpacing ? null : usRegionScaleMm(ann.metadata.referencedImageId);
      const k = hasSpacing ? 1 : reg || 0;
      return { kind: 'perímetro', mm: C.ellipsePerimeter(a, b) * (k || 1), axes: [a * 2 * (k || 1), b * 2 * (k || 1)], calibrated: !!k, unit: k ? 'mm' : 'pixeles' };
    }
    if (tool === 'Bidirectional' && pts.length >= 4) {
      return { kind: 'eje mayor', mm: dist(pts[0], pts[1]), minor: dist(pts[2], pts[3]) };
    }
    return null;
  }

  // mm por pixel de la primera región de ultrasonido con unidades en cm (PhysicalUnitsXDirection = 3) e
  // isotrópica; null si no hay.
  function usRegionScaleMm(imageId) {
    const reg = ((instanceOfImageId(imageId).SequenceOfUltrasoundRegions) || []).find((r) => Number(r.PhysicalUnitsXDirection) === 3 && Number(r.PhysicalUnitsYDirection) === 3);
    if (!reg || !(Number(reg.PhysicalDeltaX) > 0) || Math.abs(Number(reg.PhysicalDeltaX) - Number(reg.PhysicalDeltaY)) > 1e-6) {
      return null;
    }
    return Number(reg.PhysicalDeltaX) * 10;
  }

  function gaFromSelected(param) {
    const ann = L.selectedAnnotation();
    if (!ann) {
      notify('Selecciona una medida: línea para LCC, DBP y LF, elipse para CC y CA.', 'warning');
      return null;
    }
    const m = measureOf(ann);
    const want = C.GA_PARAMS[param].tool;
    if (!m || (want === 'EllipticalROI' && ann.metadata.toolName !== 'EllipticalROI') || (want === 'Length' && ann.metadata.toolName !== 'Length')) {
      notify(param + ' se mide con ' + (want === 'Length' ? 'la regla (línea)' : 'la elipse') + '.', 'warning');
      return null;
    }
    if (m.calibrated === false) {
      notify('La imagen no trae calibración en mm (unidad: ' + m.unit + '); no se calcula la edad gestacional.', 'warning');
      return null;
    }
    const ga = C.gestationalAge(param, m.mm);
    M.lastGA = Object.assign({ annotationUID: ann.annotationUID }, ga);
    refresh();
    return ga;
  }

  function writeGA() {
    const ga = M.lastGA;
    if (!ga) {
      return;
    }
    const { cornerstoneTools } = libs();
    const ann = cornerstoneTools.annotation.state.getAnnotation(ga.annotationUID);
    const { vp } = activeViewport();
    if (!ann || !vp) {
      return;
    }
    const p = ann.data.handles.points[0];
    const label = ga.param.replace('CRL', 'LCC').replace('BPD', 'DBP').replace('HC', 'CC').replace('AC', 'CA').replace('FL', 'LF') + ' ' + C.formatLength(ga.mm, M.unit) + ' = ' + ga.short;
    addTextAnnotation(vp, p, label, { exclieGA: { param: ga.param, mm: ga.mm, days: ga.totalDays } }, 40, true);
    acceptTracking('m2measures');
  }

  // SUV calculado aquí con la cabecera, para comparar con el factor con que Cornerstone escala el PT.
  function suvOfActive() {
    const { vp } = activeViewport();
    const imageId = currentImageId(vp);
    if (!imageId) {
      return null;
    }
    const { cornerstone } = libs();
    const inst = instanceOfImageId(imageId);
    if (inst.Modality !== 'PT') {
      return { modality: inst.Modality };
    }
    const rp = (inst.RadiopharmaceuticalInformationSequence || [])[0] || {};
    const meta = {
      units: inst.Units,
      decayCorrection: inst.DecayCorrection,
      weightKg: inst.PatientWeight,
      totalDoseBq: rp.RadionuclideTotalDose,
      halfLifeS: rp.RadionuclideHalfLife,
      injectionDateTime: rp.RadiopharmaceuticalStartDateTime,
      injectionTime: rp.RadiopharmaceuticalStartTime,
      seriesDate: inst.SeriesDate,
      seriesTime: inst.SeriesTime,
      acquisitionDate: inst.AcquisitionDate,
      acquisitionTime: inst.AcquisitionTime,
    };
    const r = C.suvFactor(meta);
    const scaling = cornerstone.metaData.get('scalingModule', imageId) || {};
    return Object.assign({ modality: 'PT', meta, cornerstoneFactor: scaling.suvbw || null }, r);
  }

  function toggleReferenceLines() {
    const cm = V.commandsManager;
    try {
      cm.runCommand('setToolEnabled', { toolName: 'ReferenceLines', toggle: true });
    } catch (e) {
      notify('No se pudieron activar las líneas de referencia: ' + e.message, 'error');
    }
  }

  // Triangulación: un clic en una vista lleva a las demás pilas al corte más cercano a ese punto y lo marca.
  const markers = new Map();

  function drawMarker(vp, world) {
    let el = markers.get(vp.id);
    if (!el || !el.isConnected) {
      el = h('div', { class: 'exv-m2-marker' });
      vp.element.appendChild(el);
      markers.set(vp.id, el);
    }
    const p = vp.worldToCanvas(world);
    el.style.left = p[0] - 9 + 'px';
    el.style.top = p[1] - 9 + 'px';
    el.style.display = 'block';
  }

  function clearMarkers() {
    markers.forEach((el) => el.remove());
    markers.clear();
  }

  async function triangulateTo(sourceVp, world) {
    const re = S().cornerstoneViewportService.getRenderingEngine();
    const others = re.getViewports().filter((v) => v.id !== sourceVp.id && isStackViewport(v));
    drawMarker(sourceVp, world);
    let moved = 0;
    for (const vp of others) {
      const ids = vp.getImageIds();
      const planes = ids.map((id) => {
        const pl = L.imagePlane(id);
        if (!pl.imagePositionPatient || !pl.rowCosines) {
          return null;
        }
        const { normal } = planeVectors(id);
        return { ipp: pl.imagePositionPatient, normal };
      });
      const best = C.nearestSlice(world, planes);
      // Solo si el punto cae dentro de la pila (a menos de dos cortes) y comparten marco de referencia.
      const srcFor = L.imagePlane(currentImageId(sourceVp)).frameOfReferenceUID;
      const dstFor = L.imagePlane(ids[0]).frameOfReferenceUID;
      if (best.index < 0 || (srcFor && dstFor && srcFor !== dstFor)) {
        continue;
      }
      const spacing = planes.length > 1 && planes[0] && planes[1] ? Math.abs(C.nearestSlice(planes[1].ipp, [planes[0]]).distance) || 5 : 5;
      if (best.distance > Math.max(2 * spacing, 5)) {
        continue;
      }
      await vp.setImageIdIndex(best.index);
      vp.render();
      settle(vp);
      drawMarker(vp, world);
      moved++;
    }
    return moved;
  }

  function onTriangulateClick(ev) {
    if (!M.triangulate || ev.button !== 0 || M.spine.active) {
      return;
    }
    const re = S().cornerstoneViewportService.getRenderingEngine();
    const vp = re && re.getViewports().find((v) => v.element.contains(ev.target));
    if (!vp) {
      return;
    }
    ev.stopImmediatePropagation();
    ev.preventDefault();
    const rect = vp.canvas.getBoundingClientRect();
    const world = vp.canvasToWorld([ev.clientX - rect.left, ev.clientY - rect.top]);
    triangulateTo(vp, world).then((n) => notify(n ? 'Triangulación: ' + n + ' vista(s) movidas al punto.' : 'Ninguna otra vista contiene ese punto.'));
  }

  // ── Renglón 35: mastografía ─────────────────────────────────────────────────────────────────────────

  // Lateralidad, proyección y orientación de una imagen de mastografía o de tomosíntesis. En tomosíntesis
  // (multicuadro) vienen en los grupos funcionales: FrameAnatomySequence y PlaneOrientationSequence.
  function mammoMetaOfDisplaySet(ds) {
    const i = ((ds && (ds.images || ds.instances)) || [])[0] || {};
    const groups = [((i.SharedFunctionalGroupsSequence || [])[0]) || {}, ((i.PerFrameFunctionalGroupsSequence || [])[0]) || {}];
    const pick = (seq, key) => groups.map((g) => ((g[seq] || [])[0] || {})[key]).find((v) => v !== undefined && v !== null && v !== '');
    const vc = (i.ViewCodeSequence || [])[0] || {};
    const iop = i.ImageOrientationPatient || pick('PlaneOrientationSequence', 'ImageOrientationPatient');
    return {
      laterality: i.ImageLaterality || pick('FrameAnatomySequence', 'FrameLaterality') || i.Laterality,
      patientOrientation: i.PatientOrientation || C.patientOrientationFromIop(iop),
      viewPosition: i.ViewPosition,
      viewCode: vc.CodeValue ? (vc.CodingSchemeDesignator || 'SCT') + ':' + vc.CodeValue : '',
    };
  }

  function mammoSlotAttr(ds) {
    if (!ds || ds.Modality !== 'MG') {
      return '';
    }
    const v = C.mammoView(mammoMetaOfDisplaySet(ds));
    return v.side && v.view ? v.side + ':' + (v.view === 'ML' ? 'MLO' : v.view) : '';
  }

  function mammoSelector(slot, priorIdx) {
    const rules = [
      { attribute: 'numImageFrames', constraint: { greaterThan: { value: 0 } } },
      { attribute: 'exclieMammoSlot', weight: 50, required: true, constraint: { equals: slot } },
    ];
    const sel = { seriesMatchingRules: rules };
    if (priorIdx !== undefined) {
      sel.studyMatchingRules = L.priorRule(priorIdx);
    }
    return sel;
  }

  function mammoViewport(id, side) {
    return {
      viewportOptions: {
        viewportType: 'stack',
        toolGroupId: 'default',
        allowUnmatchedView: true,
        syncGroups: [{ type: 'voi', id: 'exclie-mama-voi', source: true, target: true }],
      },
      displaySets: [{ id }],
      exclieSide: side,
    };
  }

  const M2_PROTOCOLS = [
    {
      id: 'exclie.mammo',
      name: 'Mastografía: 4 proyecciones alineadas al tórax',
      locked: true,
      numberOfPriorsReferenced: 0,
      protocolMatchingRules: [{ attribute: 'ModalitiesInStudy', weight: 40, required: true, constraint: { contains: ['MG'] } }],
      toolGroupIds: ['default'],
      displaySetSelectors: { RCC: mammoSelector('R:CC'), LCC: mammoSelector('L:CC'), RMLO: mammoSelector('R:MLO'), LMLO: mammoSelector('L:MLO') },
      defaultViewport: { viewportOptions: { viewportType: 'stack', toolGroupId: 'default', allowUnmatchedView: true }, displaySets: [{ id: 'RCC', matchedDisplaySetsIndex: -1 }] },
      stages: [{ name: 'CC y MLO', viewportStructure: { layoutType: 'grid', properties: { rows: 2, columns: 2 } }, viewports: [mammoViewport('RCC', 'R'), mammoViewport('LCC', 'L'), mammoViewport('RMLO', 'R'), mammoViewport('LMLO', 'L')] }],
    },
    {
      id: 'exclie.mammoPrior',
      name: 'Mastografía con estudio previo',
      locked: true,
      numberOfPriorsReferenced: 1,
      protocolMatchingRules: [
        { attribute: 'ModalitiesInStudy', weight: 40, required: true, constraint: { contains: ['MG'] } },
        { id: 'previo', weight: 1000, attribute: 'StudyInstanceUID', from: 'prior', required: true, constraint: { notNull: true } },
      ],
      toolGroupIds: ['default'],
      displaySetSelectors: {
        RCC: mammoSelector('R:CC', 0), LCC: mammoSelector('L:CC', 0), RMLO: mammoSelector('R:MLO', 0), LMLO: mammoSelector('L:MLO', 0),
        pRCC: mammoSelector('R:CC', 1), pLCC: mammoSelector('L:CC', 1), pRMLO: mammoSelector('R:MLO', 1), pLMLO: mammoSelector('L:MLO', 1),
      },
      defaultViewport: { viewportOptions: { viewportType: 'stack', toolGroupId: 'default', allowUnmatchedView: true }, displaySets: [{ id: 'RCC', matchedDisplaySetsIndex: -1 }] },
      stages: [{
        name: 'Actual y previo',
        viewportStructure: { layoutType: 'grid', properties: { rows: 2, columns: 4 } },
        viewports: [mammoViewport('RCC', 'R'), mammoViewport('LCC', 'L'), mammoViewport('pRCC', 'R'), mammoViewport('pLCC', 'L'),
          mammoViewport('RMLO', 'R'), mammoViewport('LMLO', 'L'), mammoViewport('pRMLO', 'R'), mammoViewport('pLMLO', 'L')],
      }],
    },
    {
      id: 'exclie.petct',
      name: 'PET-CT: TC, PET en SUV y fusión',
      locked: true,
      numberOfPriorsReferenced: 0,
      protocolMatchingRules: [
        { attribute: 'ModalitiesInStudy', weight: 30, required: true, constraint: { contains: ['PT'] } },
        { attribute: 'ModalitiesInStudy', weight: 5, required: true, constraint: { contains: ['CT'] } },
      ],
      toolGroupIds: ['default'],
      displaySetSelectors: {
        ct: { seriesMatchingRules: [{ attribute: 'Modality', required: true, constraint: { equals: 'CT' } }, { attribute: 'numImageFrames', weight: 10, constraint: { greaterThan: { value: 20 } } }] },
        pt: { seriesMatchingRules: [{ attribute: 'Modality', required: true, constraint: { equals: 'PT' } }, { attribute: 'numImageFrames', weight: 10, constraint: { greaterThan: { value: 20 } } }] },
      },
      defaultViewport: { viewportOptions: { viewportType: 'stack', toolGroupId: 'default', allowUnmatchedView: true }, displaySets: [{ id: 'ct', matchedDisplaySetsIndex: -1 }] },
      stages: [{
        name: 'TC, PET y fusión',
        viewportStructure: { layoutType: 'grid', properties: { rows: 1, columns: 3 } },
        viewports: [
          { viewportOptions: { viewportId: 'exclie-ct', viewportType: 'volume', orientation: 'axial', toolGroupId: 'mpr', initialImageOptions: { preset: 'middle' }, syncGroups: [{ type: 'cameraPosition', id: 'exclie-petct-cam', source: true, target: true }] }, displaySets: [{ id: 'ct' }] },
          // PET en escala invertida: el fondo del visor va en blanco, como el del volumen, para que no se vea un cuadro
          // blanco sobre negro (así lo hace el modo tmtv de OHIF con su MIP de PET).
          { viewportOptions: { viewportId: 'exclie-pt', viewportType: 'volume', orientation: 'axial', toolGroupId: 'mpr', background: [1, 1, 1], initialImageOptions: { preset: 'middle' }, syncGroups: [{ type: 'cameraPosition', id: 'exclie-petct-cam', source: true, target: true }] }, displaySets: [{ id: 'pt', options: { voi: { windowWidth: 5, windowCenter: 2.5 }, voiInverted: true } }] },
          {
            viewportOptions: { viewportId: 'exclie-fusion', viewportType: 'volume', orientation: 'axial', toolGroupId: 'mpr', initialImageOptions: { preset: 'middle' }, syncGroups: [{ type: 'cameraPosition', id: 'exclie-petct-cam', source: true, target: true }] },
            displaySets: [{ id: 'ct' }, { id: 'pt', options: { colormap: { name: 'hsv', opacity: [{ value: 0, opacity: 0 }, { value: 0.1, opacity: 0.8 }, { value: 1, opacity: 0.9 }] }, voi: { windowWidth: 5, windowCenter: 2.5 } } }],
          },
        ],
      }],
    },
  ];

  function isMammoProtocol() {
    return ['exclie.mammo', 'exclie.mammoPrior'].includes(L.protocolId());
  }

  // Volteo y alineación: el borde torácico de cada imagen queda contra la línea media de la pantalla.
  function alignMammo() {
    const { viewportGridService, displaySetService, cornerstoneViewportService } = S();
    const { cornerstone } = libs();
    const state = viewportGridService.getState();
    const out = [];
    const cols = (state.layout && state.layout.numCols) || 2;
    let idx = 0;
    state.viewports.forEach((vpState, viewportId) => {
      const pos = idx++;
      const dsUid = (vpState.displaySetInstanceUIDs || [])[0];
      const ds = dsUid && displaySetService.getDisplaySetByUID(dsUid);
      const vp = cornerstoneViewportService.getCornerstoneViewport(viewportId);
      if (!ds || ds.Modality !== 'MG' || !isStackViewport(vp)) {
        return;
      }
      const view = C.mammoView(mammoMetaOfDisplaySet(ds));
      const imageId = vp.getCurrentImageId();
      const img = imageId && cornerstone.cache.getImage(imageId);
      if (!img) {
        return;
      }
      vp.resetCamera();
      if (view.flipH) {
        vp.setCamera({ flipHorizontal: true });
      }
      // Columna de la imagen donde está el tórax: con la fila hacia P (posterior) es la última columna.
      const meta = mammoMetaOfDisplaySet(ds);
      const po = Array.isArray(meta.patientOrientation) ? meta.patientOrientation : String(meta.patientOrientation || '').split('\\');
      const rowToP = String(po[0] || '').startsWith('P');
      const chestCol = rowToP ? img.columns - 1 : 0;
      const chestWorld = cornerstone.utilities.imageToWorldCoords(imageId, [chestCol, img.rows / 2]);
      const canvas = vp.canvas;
      const w = canvas.clientWidth;
      const hgt = canvas.clientHeight;
      // Derecha de la paciente en la columna izquierda de la pantalla con el tórax a la derecha de su vista.
      const side = view.side || (pos % cols < cols / 2 ? 'R' : 'L');
      const targetX = side === 'R' ? w - 2 : 2;
      const now = vp.worldToCanvas(chestWorld);
      const target = vp.canvasToWorld([targetX, now[1]]);
      const cam = vp.getCamera();
      const delta = [chestWorld[0] - target[0], chestWorld[1] - target[1], chestWorld[2] - target[2]];
      vp.setCamera({
        focalPoint: [cam.focalPoint[0] + delta[0], cam.focalPoint[1] + delta[1], cam.focalPoint[2] + delta[2]],
        position: [cam.position[0] + delta[0], cam.position[1] + delta[1], cam.position[2] + delta[2]],
      });
      vp.render();
      void hgt;
      out.push({ viewportId, side: view.side, view: view.view, flipped: view.flipH, frames: vp.getImageIds().length });
    });
    M.mammo = out;
    return out;
  }

  // Alinea cuando todas las vistas de mastografía ya tienen su imagen (la tomosíntesis tarda en llegar) y una
  // vez más poco después, porque la primera carga de cada pila restablece la cámara.
  async function alignWhenReady() {
    const { cornerstone } = libs();
    const ready = () => {
      const re = S().cornerstoneViewportService.getRenderingEngine();
      const vps = re ? re.getViewports().filter((v) => isStackViewport(v)) : [];
      return vps.length && vps.every((v) => {
        const id = v.getCurrentImageId();
        return id && cornerstone.cache.getImage(id) && v.canvas.clientWidth > 0;
      });
    };
    await waitFor(ready, 60000);
    alignMammo();
    await new Promise((r) => setTimeout(r, 1500));
    alignMammo();
    refresh();
  }

  // Tomosíntesis: al recorrer los cortes de una proyección, las demás van al mismo nivel relativo.
  let syncing = false;

  function onStackNewImage(ev) {
    if (!M.tomoSync || syncing || !isMammoProtocol() || (ev.detail && ev.detail.exclieSettle)) {
      return;
    }
    const re = S().cornerstoneViewportService.getRenderingEngine();
    const src = re && re.getViewports().find((v) => v.element === ev.target || v.element.contains(ev.target));
    if (!src || !isStackViewport(src) || src.getImageIds().length < 2) {
      return;
    }
    const frac = src.getCurrentImageIdIndex() / Math.max(1, src.getImageIds().length - 1);
    syncing = true;
    Promise.all(re.getViewports().filter((v) => v !== src && isStackViewport(v) && v.getImageIds().length > 1).map((v) =>
      v.setImageIdIndex(Math.round(frac * (v.getImageIds().length - 1))).then(() => settle(v)))).finally(() => {
      syncing = false;
    });
  }

  // ── Renglones 19 y 34: disposición aprendida por modalidad y monitor ───────────────────────────────

  function layoutNow() {
    const { hangingProtocolService, viewportGridService } = S();
    const active = hangingProtocolService.getActiveProtocol() || {};
    const st = viewportGridService.getState();
    return {
      protocol_id: active.protocol ? active.protocol.id : null,
      stage: active.stageIndex || 0,
      rows: (st.layout && st.layout.numRows) || 1,
      columns: (st.layout && st.layout.numCols) || 1,
    };
  }

  function prefFor(scope) {
    const p = (M.settings && M.settings.preferences) || {};
    return p[scope] || null;
  }

  async function savePref(scope, patch) {
    const res = await api('PUT', '/api/viewer/preferences/' + encodeURIComponent(scope), patch);
    M.settings = M.settings || { preferences: {} };
    M.settings.preferences = Object.assign({}, M.settings.preferences, { [scope]: { layout: res.layout, screen: res.screen, learn: res.learn } });
    refresh();
    return res;
  }

  async function forgetPref(scope) {
    await api('DELETE', '/api/viewer/preferences/' + encodeURIComponent(scope));
    if (M.settings && M.settings.preferences) {
      delete M.settings.preferences[scope];
    }
    refresh();
  }

  // Colaboración en tiempo real (colaboracion.js, URL con `collab=`): en una sesión manda la disposición que se
  // comparte. No se aplica la recordada al abrir (pelearía con la del anfitrión) ni se aprende de lo que llega de
  // otros: sin esto, un 3D del anfitrión quedaba como disposición recordada de cada invitado.
  function inCollabSession() {
    return new URLSearchParams(window.location.search).has('collab');
  }

  // ── Visores de volumen (MPR, 3D, PET-CT): siempre sobre una serie de imagen volumétrica ─────────────────
  //
  // Los protocolos de OHIF que reconstruyen (MPR, 3D, MPR + 3D, 4 arriba…) toman la serie del visor activo
  // (`activeDisplaySet`) y aceptan cualquier serie que OHIF marque como reconstruible. OHIF marca así también a las
  // segmentaciones (SEG): si en el visor activo quedó una segmentación, una estructura RT o un SR (pasa en los estudios
  // que traen objetos de lectura junto a la TC, y con dos estudios en la URL), los tres planos se arman sobre ella y
  // quedan negros («No actor found for the given volumeId: undefined») hasta que alguien hace doble clic en la
  // miniatura de la TC. Aquí: la disposición recordada solo se aplica sobre una serie de imagen volumétrica, y si un
  // visor de volumen quedó con algo que no es imagen se le pone la serie correcta, lo mismo que hace el doble clic.

  const NOT_IMAGE = ['SEG', 'SR', 'PR', 'KO', 'DOC', 'RTSTRUCT', 'RTPLAN', 'RTDOSE', 'RTRECORD', 'REG', 'RWV', 'PLAN', 'ECG', 'AU'];
  const VOLUME_MODALITIES = ['CT', 'MR', 'PT', 'NM'];

  function isVolumeImageSet(ds) {
    return !!ds && !ds.unsupported && !NOT_IMAGE.includes(ds.Modality) && VOLUME_MODALITIES.includes(ds.Modality)
      && !!ds.isReconstructable && (ds.numImageFrames || 0) > 1;
  }

  function displaySetsOf(viewport) {
    const { displaySetService } = S();
    return ((viewport && viewport.displaySetInstanceUIDs) || []).map((u) => displaySetService.getDisplaySetByUID(u)).filter(Boolean);
  }

  /** La mejor serie volumétrica: la que ya se ve en algún visor; si no, la de más cortes del estudio abierto. */
  function bestVolumeSet() {
    const { viewportGridService, displaySetService } = S();
    const g = viewportGridService.getState();
    const ids = [g.activeViewportId, ...g.viewports.keys()];
    for (const id of ids) {
      const ds = displaySetsOf(g.viewports.get(id)).find(isVolumeImageSet);
      if (ds) {
        return { ds, viewportId: id };
      }
    }
    const all = displaySetService.getActiveDisplaySets().filter(isVolumeImageSet).sort((a, b) => (b.numImageFrames || 0) - (a.numImageFrames || 0));
    const own = all.find((d) => d.StudyInstanceUID === study());
    return own || all[0] ? { ds: own || all[0], viewportId: null } : null;
  }

  /** ¿El protocolo arma visores de volumen? (los de OHIF con `activeDisplaySet` y los propios con viewportType volume) */
  function isVolumeProtocol(proto) {
    if (!proto) {
      return false;
    }
    if (proto.displaySetSelectors && proto.displaySetSelectors.activeDisplaySet) {
      return true;
    }
    return (proto.stages || []).some((st) => (st.viewports || []).some((v) => /^volume/.test((v.viewportOptions || {}).viewportType || '')));
  }

  /**
   * Antes de un protocolo de volumen: el visor activo debe mostrar una serie de imagen volumétrica. Si otro visor ya la
   * muestra, ese pasa a ser el activo; si no, se pone en el activo. false si el estudio no tiene ninguna.
   */
  async function ensureActiveVolume() {
    const { viewportGridService } = S();
    const g = viewportGridService.getState();
    const active = g.viewports.get(g.activeViewportId);
    if (displaySetsOf(active).slice(0, 1).some(isVolumeImageSet)) {
      return true;
    }
    const best = bestVolumeSet();
    if (!best) {
      return false;
    }
    if (best.viewportId && best.viewportId !== g.activeViewportId) {
      viewportGridService.setActiveViewportId(best.viewportId);
    } else {
      viewportGridService.setDisplaySetsForViewport({ viewportId: g.activeViewportId, displaySetInstanceUIDs: [best.ds.displaySetInstanceUID] });
    }
    await waitFor(() => {
      const st = viewportGridService.getState();
      return displaySetsOf(st.viewports.get(st.activeViewportId)).slice(0, 1).some(isVolumeImageSet);
    }, 5000);
    return true;
  }

  /**
   * Red de seguridad después de cada cambio de protocolo: un visor de volumen cuya serie principal no es una imagen
   * volumétrica (una SEG, un SR) recibe la mejor serie volumétrica. Devuelve cuántos visores corrigió.
   */
  function fixVolumeViewports() {
    const { hangingProtocolService, viewportGridService } = S();
    const active = hangingProtocolService.getActiveProtocol() || {};
    if (!isVolumeProtocol(active.protocol)) {
      return 0;
    }
    const g = viewportGridService.getState();
    const broken = [...g.viewports.values()].filter((v) => /^volume/.test((v.viewportOptions || {}).viewportType || '')
      && !displaySetsOf(v).slice(0, 1).some(isVolumeImageSet));
    if (!broken.length) {
      return 0;
    }
    const best = bestVolumeSet();
    if (!best) {
      return 0;
    }
    viewportGridService.setDisplaySetsForViewports(broken.map((v) => ({ viewportId: v.viewportId, displaySetInstanceUIDs: [best.ds.displaySetInstanceUID] })));
    M.volumeFixes = (M.volumeFixes || 0) + broken.length;
    return broken.length;
  }

  function retryLayoutPrefWhenVolumeArrives() {
    if (M.prefRetry) {
      return;
    }
    const { displaySetService } = S();
    const t0 = Date.now();
    M.prefRetry = displaySetService.subscribe(displaySetService.EVENTS.DISPLAY_SETS_ADDED, () => {
      const expired = Date.now() - t0 > 30000;
      if (expired || displaySetService.getActiveDisplaySets().some(isVolumeImageSet)) {
        M.prefRetry.unsubscribe();
        M.prefRetry = null;
        if (!expired && !M.userLayoutAt) {
          applyLayoutPref();
        }
      }
    });
  }

  // ── Volúmenes: aviso de carga y que cada visor pinte al terminar ────────────────────────────────────────
  //
  // Un volumen de TC tarda decenas de segundos en llegar por la red: mientras, los planos del MPR o del PET-CT se ven
  // grises o negros y parecen rotos. Cada visor de volumen muestra «Cargando volumen: N %» hasta que su volumen está
  // completo. Cada volumen que se completa pinta otra vez todos los visores que lo usan, y al completarse todos se pinta
  // una vez más (en el sitio vivo el PET-CT quedó intermitente con los visores sueltos negros y la fusión pintada).

  function volumeViewports() {
    try {
      const re = S().cornerstoneViewportService.getRenderingEngine();
      return re ? re.getViewports().filter((vp) => vp.type === 'orthographic' || vp.type === 'volume3d') : [];
    } catch (e) {
      return [];
    }
  }

  function volumeProgress(vp) {
    const { cornerstone } = libs();
    let done = 0;
    let total = 0;
    let loaded = true;
    (vp.getActors ? vp.getActors() : []).forEach((a) => {
      const vol = a.referencedId ? cornerstone.cache.getVolume(a.referencedId) : null;
      if (!vol) {
        return;
      }
      const n = vol.numFrames || vol.totalNumFrames || (vol.imageIds || []).length || 0;
      total += n;
      done += Math.min(n, vol.framesProcessed || vol.framesLoaded || 0);
      loaded = loaded && !!(vol.loadStatus && vol.loadStatus.loaded);
    });
    return { loaded: total > 0 && loaded, pct: total ? Math.floor((100 * done) / total) : 0, hasVolume: total > 0 };
  }

  /** ¿El lienzo del visor es de un solo color? (nada a la vista) */
  function isUniform(vp) {
    try {
      const c = vp.getCanvas();
      const d = c.getContext('2d').getImageData(0, 0, c.width, c.height).data;
      for (let i = 4; i < d.length; i += 4 * 7) {
        if (Math.abs(d[i] - d[0]) + Math.abs(d[i + 1] - d[1]) + Math.abs(d[i + 2] - d[2]) > 24) {
          return false;
        }
      }
      return true;
    } catch (e) {
      return false;
    }
  }

  function setBadge(vp, text) {
    const host = vp.element;
    if (!host) {
      return;
    }
    let el = host.querySelector(':scope > .exv-m2-cargando');
    if (!text) {
      if (el) {
        el.remove();
      }
      return;
    }
    if (!el) {
      el = h('div', { class: 'exv-m2-cargando', role: 'status' });
      host.appendChild(el);
    }
    el.textContent = text;
  }

  /**
   * Pinta otra vez los visores que usan un volumen recién completado. Cornerstone pinta mientras el volumen llega, pero
   * un visor que se creó o cambió de cámara a media carga puede quedarse con el último cuadro a medias. Solo pinta: no
   * mueve la cámara ni cambia la serie. Anota cuántos quedaron en un solo color (diagnóstico en __exclieVisorM2).
   */
  function renderVolumeViewports(volumeId) {
    let re = null;
    try {
      re = S().cornerstoneViewportService.getRenderingEngine();
    } catch (e) {
      return 0;
    }
    if (!re) {
      return 0;
    }
    const ids = volumeViewports().filter((vp) => !volumeId || (vp.getActors ? vp.getActors() : []).some((a) => a.referencedId === volumeId)).map((vp) => vp.id);
    if (ids.length) {
      re.renderViewports(ids);
      M.volumeRenders = (M.volumeRenders || 0) + 1;
      setTimeout(() => {
        M.emptyAfterLoad = volumeViewports().filter((vp) => vp.type === 'orthographic' && ids.includes(vp.id) && isUniform(vp)).map((vp) => vp.id);
      }, 400);
    }
    return ids.length;
  }

  /** Vigila los visores de volumen hasta que todos tengan su volumen completo (máximo 3 minutos). */
  function watchVolumes() {
    clearInterval(M.volumeWatch);
    const t0 = Date.now();
    M.volumeWatch = setInterval(() => {
      const vps = volumeViewports();
      let pending = 0;
      vps.forEach((vp) => {
        const p = volumeProgress(vp);
        if (!p.hasVolume) {
          setBadge(vp, vp.type === 'orthographic' && Date.now() - t0 > 1500 ? 'Cargando volumen…' : null);
          pending++;
          return;
        }
        if (!p.loaded) {
          setBadge(vp, 'Cargando volumen: ' + p.pct + ' %');
          pending++;
          return;
        }
        setBadge(vp, null);
      });
      if ((vps.length && !pending) || Date.now() - t0 > 180000) {
        clearInterval(M.volumeWatch);
        vps.forEach((vp) => setBadge(vp, null));
        // Todos completos: una pasada de pintado de todos los visores de volumen.
        if (vps.length && !pending) {
          setTimeout(() => renderVolumeViewports(null), 300);
        }
      }
    }, 500);
  }

  async function applyLayoutPref() {
    if (inCollabSession()) {
      return false;
    }
    const scope = mainModality();
    const pref = prefFor(scope);
    if (!pref || !pref.layout || !pref.layout.protocol_id) {
      return false;
    }
    const now = layoutNow();
    if (now.protocol_id === pref.layout.protocol_id && now.stage === (pref.layout.stage || 0)) {
      return false;
    }
    // Un protocolo con previo solo aplica si se abrió con un previo.
    const proto = S().hangingProtocolService.getProtocolById && S().hangingProtocolService.getProtocolById(pref.layout.protocol_id);
    if (!proto || ((proto.numberOfPriorsReferenced || 0) > 0 && L.currentStudyUIDs().length < 2)) {
      return false;
    }
    // Un protocolo de volumen (MPR, 3D) se arma sobre la serie del visor activo: que sea una imagen volumétrica. Si
    // todavía no llega ninguna (con dos estudios, los metadatos de la TC pueden llegar después), se reintenta cuando
    // llegue, hasta 30 segundos; mientras, queda la disposición del protocolo.
    if (isVolumeProtocol(proto) && !(await ensureActiveVolume())) {
      retryLayoutPrefWhenVolumeArrives();
      return false;
    }
    M.internalLayout = true;
    try {
      V.commandsManager.runCommand('setHangingProtocol', { protocolId: pref.layout.protocol_id, stageIndex: pref.layout.stage || 0 });
      notify('Disposición recordada para ' + scope + ': ' + (proto.name || pref.layout.protocol_id));
      return true;
    } catch (e) {
      return false;
    } finally {
      M.internalLayout = false;
    }
  }

  // Aprender: solo si el usuario cambió de protocolo, etapa o rejilla (no lo que eligió solo el visor al abrir) y
  // tiene el aprendizaje encendido. Los comandos del usuario se marcan al pasar por runCommand.
  const USER_LAYOUT_COMMANDS = ['setHangingProtocol', 'setViewportGridLayout', 'nextStage', 'previousStage', 'toggleHangingProtocol'];

  function watchUserLayoutCommands() {
    const cm = V.commandsManager;
    if (!cm || cm.__exclieM2) {
      return;
    }
    cm.__exclieM2 = true;
    const original = cm.runCommand.bind(cm);
    cm.runCommand = function (name, ...rest) {
      if (USER_LAYOUT_COMMANDS.includes(name) && !M.internalLayout) {
        M.userLayoutAt = Date.now();
      }
      return original(name, ...rest);
    };
  }

  function maybeLearn() {
    if (inCollabSession() || !M.appliedPref || !M.userLayoutAt || Date.now() - M.userLayoutAt > 5000) {
      return;
    }
    const scope = mainModality();
    const pref = prefFor(scope);
    if (pref && pref.learn === false) {
      return;
    }
    const now = layoutNow();
    const key = scope + '|' + now.protocol_id + '|' + now.stage + '|' + now.rows + 'x' + now.columns;
    if (key === M.lastLayoutKey || !now.protocol_id) {
      return;
    }
    M.lastLayoutKey = key;
    savePref(scope, { layout: now }).catch(() => {});
  }

  async function screens() {
    if (!('getScreenDetails' in window)) {
      return { supported: false, screens: [] };
    }
    const d = await window.getScreenDetails();
    return {
      supported: true,
      current: d.currentScreen ? d.currentScreen.label : null,
      screens: d.screens.map((s, i) => ({ label: s.label || 'Monitor ' + (i + 1), left: s.availLeft, top: s.availTop, width: s.availWidth, height: s.availHeight, primary: s.isPrimary, current: s === d.currentScreen })),
    };
  }

  // La ventana se puede mover sola solo si la abrió la lista como ventana emergente (window.open con medidas).
  function moveToPreferredScreen() {
    const pref = prefFor(mainModality()) || prefFor('*');
    if (!pref || !pref.screen) {
      return false;
    }
    const s = pref.screen;
    const inside = window.screenX >= s.left && window.screenX < s.left + s.width && window.screenY >= s.top && window.screenY < s.top + s.height;
    if (inside) {
      return false;
    }
    try {
      window.moveTo(s.left, s.top);
      window.resizeTo(s.width, s.height);
    } catch (e) {
      return false;
    }
    return window.screenX >= s.left && window.screenX < s.left + s.width;
  }

  // ── Renglón 37: series sincronizadas en vistas propias ──────────────────────────────────────────────

  async function syncSeries(rows, cols) {
    const { viewportGridService, displaySetService } = S();
    const all = displaySetService.getActiveDisplaySets().filter((d) => d.numImageFrames > 1 && !d.unsupported && ['CT', 'MR', 'PT', 'NM'].includes(d.Modality));
    // Primero las series del plano con más series (axiales con axiales): esas se sincronizan corte a corte.
    const planeOfSet = (d) => {
      const i = ((d.images || d.instances) || [])[0] || {};
      return C.planeOf(i.ImageOrientationPatient) || 'otro';
    };
    const groups = {};
    all.forEach((d) => {
      (groups[planeOfSet(d)] = groups[planeOfSet(d)] || []).push(d);
    });
    const best = Object.values(groups).sort((a, b) => b.length - a.length)[0] || [];
    const sets = [...best, ...all.filter((d) => !best.includes(d))];
    if (sets.length < 2) {
      notify('Se necesitan al menos dos series con cortes.', 'warning');
      return 0;
    }
    V.commandsManager.runCommand('setViewportGridLayout', { numRows: rows, numCols: cols });
    await waitFor(() => viewportGridService.getState().viewports.size === rows * cols, 8000);
    const ids = [...viewportGridService.getState().viewports.keys()];
    const n = Math.min(ids.length, sets.length);
    viewportGridService.setDisplaySetsForViewports(ids.slice(0, n).map((viewportId, i) => ({ viewportId, displaySetInstanceUIDs: [sets[i].displaySetInstanceUID] })));
    await new Promise((r) => setTimeout(r, 1500));
    enableSliceSync(ids.slice(0, n));
    return n;
  }

  // Sincronía por posición (mismo plano y marco de referencia), con las líneas de referencia para los planos cruzados.
  function enableSliceSync(viewportIds) {
    const { syncGroupService } = S();
    const re = S().cornerstoneViewportService.getRenderingEngine();
    viewportIds.forEach((viewportId) => {
      try {
        syncGroupService.addViewportToSyncGroup(viewportId, re.id, { type: 'imageSlice', id: 'exclie-series-sync', source: true, target: true });
      } catch (e) {
        console.warn('[visor m2] sincronía', e);
      }
    });
    M.seriesSync = viewportIds.length;
    const tg = S().toolGroupService.getToolGroup('default');
    if (tg && tg.hasTool && tg.hasTool('ReferenceLines') && tg.getToolOptions('ReferenceLines') && tg.getToolOptions('ReferenceLines').mode !== 'Enabled') {
      tg.setToolEnabled('ReferenceLines');
    }
    renderAll();
    refresh();
  }

  // ── Renglón 29: línea de tiempo de estudios del paciente, automática al abrir ──────────────────────

  async function loadTimeline() {
    try {
      M.timeline = await api('GET', '/api/viewer/timeline?study=' + encodeURIComponent(study()));
    } catch (e) {
      M.timeline = { entries: [], error: e.message };
    }
    renderTimelineBar();
    refresh();
  }

  function openStudies(uids, protocol) {
    const url = new URL(location.href);
    url.searchParams.set('StudyInstanceUIDs', uids.join(','));
    if (protocol) {
      url.searchParams.set('hangingprotocolId', protocol);
    } else {
      url.searchParams.delete('hangingprotocolId');
    }
    location.href = url.toString();
  }

  function compareWith(uid) {
    const mods = modalitiesOfStudy();
    const proto = mods.includes('MG') ? 'exclie.mammoPrior' : mods.includes('CT') ? 'exclie.ctPrior' : 'exclie.anyPrior';
    openStudies([study(), uid], proto);
  }

  function renderTimelineBar() {
    let bar = document.getElementById('exclie-m2-timeline');
    const entries = (M.timeline && M.timeline.entries) || [];
    if (entries.length < 2) {
      if (bar) {
        bar.remove();
      }
      return;
    }
    if (!bar) {
      bar = h('div', { id: 'exclie-m2-timeline', class: 'exv exv-m2-timeline' });
      document.body.appendChild(bar);
    }
    const collapsed = bar.classList.contains('exv-m2-collapsed');
    bar.replaceChildren(
      h('button', { class: 'exv-m2-tl-toggle', title: collapsed ? 'Mostrar línea de tiempo' : 'Ocultar', onclick: () => { bar.classList.toggle('exv-m2-collapsed'); renderTimelineBar(); } }, collapsed ? 'Previos (' + (entries.length - 1) + ')' : 'Línea de tiempo'),
      collapsed ? null : h('div', { class: 'exv-m2-tl-track' },
        h('div', { class: 'exv-m2-tl-line' }),
        // Espaciado parejo en orden cronológico: con fechas muy juntas, una escala lineal encima los puntos.
        entries.map((e, i) => {
          const pct = entries.length === 1 ? 50 : 4 + (i / (entries.length - 1)) * 92;
          return h('button', {
            class: 'exv-m2-tl-dot' + (e.current ? ' exv-m2-current' : ''),
            style: { left: pct + '%' },
            title: (e.date || 's/f') + ' · ' + (e.modalities || []).join('/') + ' · ' + (e.description || '') + (e.signed_report ? ' · informe firmado' : '') + (e.current ? ' (abierto)' : ' · clic para comparar'),
            onclick: () => !e.current && compareWith(e.study_uid),
          }, h('span', { class: 'exv-m2-tl-label' }, (e.date || 's/f') + ' ' + (e.modalities || []).join('/')));
        })));
  }

  // ── Renglón 30: imágenes clave primero ──────────────────────────────────────────────────────────────

  async function keyImagesFirst() {
    if (M.keyImagesShown) {
      return;
    }
    M.keyImagesShown = true;
    let res;
    try {
      res = await L.listObjects();
    } catch (e) {
      return;
    }
    // Un KO con título «Manifest» (DCM 113030 y 113031) es el índice de exportación del estudio entero, no una
    // selección de imágenes clave; esos no cuentan. El más reciente primero.
    const kos = ((res && res.objects) || []).filter((o) => o.type === 'KO' && (o.images || []).length && !/manifest/i.test(String(o.title || o.label || '')));
    if (!kos.length) {
      return;
    }
    const ko = kos[0];
    ko.images.forEach((r) => V.keyImages.set(r.sop + (r.frame ? ':' + r.frame : ''), Object.assign({ study: ko.study }, r)));
    M.keyImages = { title: ko.title || ko.label || 'Imágenes clave', count: ko.images.length };
    // La pila de la vista termina de cargar después del protocolo y vuelve a su primera imagen: se espera a
    // que tenga imagen, se salta y se comprueba una vez más.
    const target = L.imageIdForSop(ko.images[0].sop, ko.images[0].frame);
    const { cornerstone } = libs();
    await waitFor(() => {
      const { vp } = activeViewport();
      const id = isStackViewport(vp) && vp.getCurrentImageId();
      return id && cornerstone.cache.getImage(id);
    }, 20000);
    let ok = await L.jumpToImage(ko.images[0].sop, ko.images[0].frame);
    await new Promise((r) => setTimeout(r, 1500));
    const { vp } = activeViewport();
    if (ok && target && isStackViewport(vp) && vp.getCurrentImageId() !== target.imageId) {
      ok = await L.jumpToImage(ko.images[0].sop, ko.images[0].frame);
    }
    settle(activeViewport().vp);
    if (ok) {
      notify('Imágenes clave primero: ' + ko.images.length + ' marcadas. Recórrelas desde el panel «GSPS e imágenes clave».');
    }
    refresh();
  }

  // ── Renglón 28: indicador de compresión ────────────────────────────────────────────────────────────

  function checkLossy() {
    let lossy = 0;
    S().displaySetService.getActiveDisplaySets().forEach((ds) => {
      const i = ((ds.images || ds.instances) || [])[0] || {};
      if (String(i.LossyImageCompression || '') === '01') {
        lossy++;
      }
    });
    M.lossyImages = lossy;
    renderBadge();
  }

  function renderBadge() {
    let b = document.getElementById('exclie-m2-badge');
    const on = M.settings && M.settings.lossless_only;
    if (!on && !M.lossyImages) {
      if (b) {
        b.remove();
      }
      return;
    }
    if (!b) {
      b = h('div', { id: 'exclie-m2-badge', class: 'exv-m2-badge' });
      document.body.appendChild(b);
    }
    b.className = 'exv-m2-badge' + (M.lossyImages ? ' exv-m2-warn' : '');
    b.textContent = M.lossyImages
      ? M.lossyImages + ' serie(s) llegaron del equipo con compresión con pérdida'
      : 'Sin compresión con pérdida';
    b.title = 'El administrador fijó que el sistema no comprima con pérdida (Configuración › Sistema › Visor).';
  }

  // ── Paneles ─────────────────────────────────────────────────────────────────────────────────────────

  const CSS = `
  .exv-m2-marker{position:absolute;width:18px;height:18px;border:2px solid #ffd400;border-radius:50%;pointer-events:none;z-index:5;display:none;box-shadow:0 0 0 1px #000}
  .exv-m2-marker::before,.exv-m2-marker::after{content:'';position:absolute;background:#ffd400}
  .exv-m2-marker::before{left:7px;top:-6px;width:2px;height:28px}.exv-m2-marker::after{top:7px;left:-6px;height:2px;width:28px}
  .exv-m2-timeline{position:fixed;left:50%;transform:translateX(-50%);bottom:6px;width:min(720px,60vw);z-index:40;background:rgba(4,18,31,.92);border:1px solid #2b5a8a;border-radius:8px;padding:4px 10px 4px 8px;display:flex;align-items:center;gap:10px}
  .exv-m2-timeline.exv-m2-collapsed{width:auto}
  .exv-m2-tl-toggle{white-space:nowrap}
  .exv-m2-tl-track{position:relative;flex:1;height:34px}
  .exv-m2-tl-line{position:absolute;left:0;right:0;top:10px;height:2px;background:#2b5a8a}
  .exv .exv-m2-tl-dot{position:absolute;top:4px;width:14px;height:14px;padding:0;border-radius:50%;background:#7fb2e5;border:2px solid #04121f;transform:translateX(-7px)}
  .exv .exv-m2-tl-dot.exv-m2-current{background:#ffd400;cursor:default}
  .exv-m2-tl-label{position:absolute;top:15px;left:50%;transform:translateX(-50%);font-size:10px;color:#a9bdd3;white-space:nowrap}
  .exv-m2-badge{position:fixed;left:296px;bottom:8px;z-index:40;background:#0b3b1f;color:#c9f7d8;border:1px solid #2f8a55;border-radius:6px;padding:2px 8px;font:11px Inter,system-ui,sans-serif}
  .exv-m2-badge.exv-m2-warn{background:#4a2a00;color:#ffe2b0;border-color:#b07a1a}
  .exv .exv-m2-big{font-size:18px;font-weight:600;color:#ffd400;margin:4px 0}
  .exv .exv-m2-ok{color:#8fe3a8}.exv .exv-m2-bad{color:#ffb4a8}
  .exv-m2-cargando{position:absolute;left:50%;top:50%;transform:translate(-50%,-50%);z-index:5;pointer-events:none;
    background:rgba(9,20,40,.85);color:#dbe7ff;border:1px solid #2b4a7a;border-radius:6px;padding:6px 12px;
    font:12px Inter,system-ui,sans-serif;white-space:nowrap}
  `;

  function injectCss() {
    L.injectCss();
    if (!document.getElementById('exclie-visor-m2-css')) {
      document.head.appendChild(h('style', { id: 'exclie-visor-m2-css' }, CSS));
    }
  }

  const R = L.PANEL_RENDERERS;

  R.m2measures = function (el) {
    injectCss();
    const sel = L.selectedAnnotation();
    const m = sel ? measureOf(sel) : null;
    const suv = suvOfActive();
    M.suv = suv;
    const paramSel = h('select', {}, Object.entries(C.GA_PARAMS).map(([k, p]) => h('option', { value: k, selected: M.lastGA && M.lastGA.param === k }, p.label)));
    const ga = M.lastGA;
    replaceChildrenSafe(el,
      h('h3', {}, 'Unidades'),
      h('div', { class: 'exv-row' }, ['mm', 'cm'].map((u) => h('button', { class: M.unit === u ? 'exv-on' : '', onclick: () => applyUnits(u) }, u === 'mm' ? 'Milímetros' : 'Centímetros'))),
      m ? h('p', {}, 'Seleccionada (' + sel.metadata.toolName + '): ' + m.kind + ' ' + C.formatLength(m.mm, 'mm') + ' = ' + C.formatLength(m.mm, 'cm')) : h('p', { class: 'exv-muted' }, 'Selecciona una medida para verla en mm y cm.'),
      h('p', { class: 'exv-muted' }, 'En TC la sonda y la estadística de las ROI dan unidades Hounsfield (UH).'),
      h('div', { class: 'exv-row' }, h('button', { onclick: () => V.commandsManager.runCommand('setToolActiveToolbar', { toolName: 'Probe', toolGroupIds: ['default'] }) }, 'Sonda (UH o SUV)')),
      h('h3', {}, 'PET: SUV por peso'),
      suv && suv.modality === 'PT'
        ? h('div', {},
          suv.error ? h('p', { class: 'exv-m2-bad' }, suv.error) : h('dl', { class: 'exv-dl' },
            h('dt', {}, 'Peso'), h('dd', {}, L.fmt(suv.meta.weightKg, 1) + ' kg'),
            h('dt', {}, 'Dosis'), h('dd', {}, L.fmt(suv.meta.totalDoseBq / 1e6, 1) + ' MBq'),
            h('dt', {}, 'Vida media'), h('dd', {}, L.fmt(suv.meta.halfLifeS / 60, 1) + ' min'),
            h('dt', {}, 'Inyección a serie'), h('dd', {}, L.fmt(suv.elapsedS / 60, 1) + ' min'),
            h('dt', {}, 'Dosis corregida'), h('dd', {}, L.fmt(suv.decayedDoseBq / 1e6, 1) + ' MBq'),
            h('dt', {}, 'Factor'), h('dd', {}, Number(suv.factor).toExponential(4))),
          suv.cornerstoneFactor ? h('p', { class: Math.abs(suv.cornerstoneFactor / suv.factor - 1) < 0.001 ? 'exv-m2-ok' : 'exv-m2-bad' },
            'Cornerstone escala el PT con ' + Number(suv.cornerstoneFactor).toExponential(4) + ' (diferencia ' + L.fmt(Math.abs(suv.cornerstoneFactor / suv.factor - 1) * 100, 3) + ' %). Los valores de la sonda y de las ROI del PT ya están en SUVbw.') : h('p', { class: 'exv-muted' }, 'Cornerstone no trae factor SUV para esta serie.'))
        : h('p', { class: 'exv-muted' }, 'Activa una vista de PET para ver el SUV y sus datos de cabecera (peso, dosis, hora de inyección, vida media).'),
      h('h3', {}, 'Edad gestacional (ultrasonido obstétrico)'),
      h('div', { class: 'exv-row' }, paramSel, h('button', { onclick: () => gaFromSelected(paramSel.value) }, 'Calcular')),
      h('p', { class: 'exv-muted' }, 'LCC, DBP y LF con la regla; CC y CA con la elipse. Selecciona la medida y pulsa Calcular.'),
      ga ? h('div', {}, h('div', { class: 'exv-m2-big' }, ga.text), h('p', { class: 'exv-muted' }, ga.label + ' ' + C.formatLength(ga.mm, M.unit) + '. Fórmula: ' + ga.source + '.' + (ga.inRange ? '' : ' Fuera del rango en que se validó la fórmula.')),
        h('div', { class: 'exv-row' }, h('button', { onclick: writeGA }, 'Escribir en la imagen'))) : null,
      h('h3', {}, 'Referencia cruzada y triangulación'),
      h('div', { class: 'exv-row' }, h('button', { onclick: toggleReferenceLines }, 'Líneas de referencia'),
        h('button', { class: M.triangulate ? 'exv-on' : '', onclick: () => { M.triangulate = !M.triangulate; if (!M.triangulate) { clearMarkers(); } refresh(); } }, M.triangulate ? 'Triangulación: activa' : 'Triangulación')),
      h('p', { class: 'exv-muted' }, 'Con la triangulación activa, un clic en una vista lleva las demás al corte que contiene ese punto y lo marca.'));
  };

  R.m2spine = function (el) {
    injectCss();
    const plane = spinePlaneOfActive();
    const proposed = C.proposeSpineKind(plane);
    const labels = spineLabels();
    const anns = spineAnnotations();
    replaceChildrenSafe(el,
      h('h3', {}, 'Etiquetado de columna'),
      h('p', {}, 'Vista activa: ', h('strong', {}, plane || 'sin orientación'), '. Propuesta: ', h('strong', {}, proposed === 'espacios' ? 'espacios intervertebrales' : 'vértebras'), '.'),
      h('div', { class: 'exv-row' }, h('label', {}, 'Plantilla'), h('select', { onchange: (e) => { M.spine.template = e.target.value; M.spine.index = 0; refresh(); } },
        Object.entries(C.SPINE_TEMPLATES).map(([k, t]) => h('option', { value: k, selected: k === M.spine.template }, t.label)))),
      h('div', { class: 'exv-row' }, h('label', {}, 'Etiquetas'),
        ['vertebras', 'espacios'].map((k) => h('button', { class: (M.spine.kind || proposed) === k ? 'exv-on' : '', onclick: () => { M.spine.kind = k; M.spine.index = 0; refresh(); } }, k === 'vertebras' ? 'Vértebras' : 'Espacios'))),
      h('div', { class: 'exv-row' }, h('label', {}, 'Orden'),
        [['desc', 'De arriba abajo'], ['asc', 'De abajo arriba']].map(([k, t]) => h('button', { class: M.spine.direction === k ? 'exv-on' : '', onclick: () => { M.spine.direction = k; M.spine.index = 0; refresh(); } }, t))),
      h('div', { class: 'exv-row' }, h('label', {}, 'Siguiente'),
        h('select', { onchange: (e) => { M.spine.index = Number(e.target.value); refresh(); } }, labels.map((l, i) => h('option', { value: i, selected: i === M.spine.index }, l)))),
      h('div', { class: 'exv-row' },
        M.spine.active ? h('button', { class: 'exv-on', onclick: stopSpine }, 'Terminar') : h('button', { onclick: () => { if (!M.spine.kind) { M.spine.kind = proposed; } startSpine(); } }, 'Etiquetar con clics'),
        h('button', { disabled: !anns.length, onclick: () => { const a = anns[anns.length - 1]; removeAnnotation(a); M.spine.index = Math.max(0, M.spine.index - 1); refresh(); } }, 'Deshacer última')),
      h('p', { class: 'exv-muted' }, 'Un clic por nivel sobre la imagen; la etiqueta avanza sola. Las etiquetas se pueden arrastrar y su texto se cambia aquí.'),
      anns.length ? h('table', {}, h('tr', {}, h('th', {}, 'Etiqueta'), h('th', {}, 'Corte'), h('th', {}, '')),
        anns.map((a) => h('tr', {},
          h('td', {}, h('input', { type: 'text', value: a.data.text, maxlength: 16, style: { width: '80px' }, onchange: (e) => { a.data.text = e.target.value; a.data.label = e.target.value; a.invalidated = true; renderAll(); } })),
          h('td', {}, sliceLabel(a)),
          h('td', {}, h('button', { onclick: () => { removeAnnotation(a); refresh(); } }, 'Quitar'))))) : null,
      h('div', { class: 'exv-row' }, h('button', { disabled: !anns.length, onclick: () => L.savePresentationState('COLUMNA').catch((e) => notify(e.message, 'error')) }, 'Guardar en el PACS (GSPS)')),
      h('p', { class: 'exv-muted' }, 'Sin detección automática: el radiólogo coloca cada nivel. La orientación de la cabecera DICOM solo propone el tipo de etiqueta.'));
  };

  R.m2mammo = function (el) {
    injectCss();
    const isMG = modalitiesOfStudy().includes('MG');
    const rows = M.mammo || [];
    replaceChildrenSafe(el,
      h('h3', {}, 'Mastografía'),
      isMG ? null : h('p', { class: 'exv-muted' }, 'El estudio abierto no es de mastografía.'),
      h('div', { class: 'exv-row' },
        h('button', { onclick: () => L.setProtocol('exclie.mammo') }, '4 proyecciones'),
        h('button', { onclick: () => alignWhenReady() }, 'Alinear al borde torácico')),
      rows.length ? h('table', {}, h('tr', {}, h('th', {}, 'Vista'), h('th', {}, 'Volteada'), h('th', {}, 'Cortes')),
        rows.map((r) => h('tr', {}, h('td', {}, (r.side === 'R' ? 'Derecha ' : r.side === 'L' ? 'Izquierda ' : '') + (r.view || '')), h('td', {}, r.flipped ? 'Sí' : 'No'), h('td', {}, String(r.frames))))) : null,
      h('div', { class: 'exv-row' }, h('label', {}, h('input', { type: 'checkbox', checked: M.tomoSync, onchange: (e) => { M.tomoSync = e.target.checked; } }), ' Recorrer los cortes de tomosíntesis juntos')),
      h('p', { class: 'exv-muted' }, 'Ventana sincronizada en las cuatro vistas. En tomosíntesis cada vista se recorre corte por corte con la rueda o las flechas.'),
      h('h3', {}, 'Previo'),
      h('div', { class: 'exv-row' }, h('button', {
        onclick: () => api('GET', '/api/viewer/priors?study=' + encodeURIComponent(study()) + '&same_modality=1&max=1').then((r) => {
          const p = (r && r.priors) || [];
          if (!p.length) {
            notify('Sin mastografía previa de esta paciente.', 'warning');
            return;
          }
          openStudies([study(), p[0].study_uid], 'exclie.mammoPrior');
        }).catch((e) => notify(e.message, 'error')),
      }, 'Abrir con la mastografía previa')));
  };

  R.m2layout = function (el) {
    injectCss();
    const scope = mainModality();
    const pref = prefFor(scope) || {};
    const now = layoutNow();
    const screensBox = h('div', {});
    const entries = (M.timeline && M.timeline.entries) || [];
    replaceChildrenSafe(el,
      h('h3', {}, 'Disposición por modalidad (' + scope + ')'),
      h('p', {}, 'Ahora: ' + (now.protocol_id || 'sin protocolo') + ', ' + now.rows + ' x ' + now.columns + '.'),
      pref.layout ? h('p', { class: 'exv-muted' }, 'Recordada: ' + pref.layout.protocol_id + ' (' + (pref.layout.rows || '?') + ' x ' + (pref.layout.columns || '?') + ').') : h('p', { class: 'exv-muted' }, 'Sin disposición recordada para ' + scope + '.'),
      h('div', { class: 'exv-row' },
        h('button', { onclick: () => savePref(scope, { layout: now }).then(() => notify('Disposición guardada para ' + scope)) }, 'Recordar esta'),
        h('button', { disabled: !pref.layout && !pref.screen, onclick: () => forgetPref(scope) }, 'Olvidar')),
      h('div', { class: 'exv-row' }, h('label', {}, h('input', { type: 'checkbox', checked: pref.learn !== false, onchange: (e) => savePref(scope, { learn: e.target.checked }) }), ' Aprender de lo que cambio')),
      h('p', { class: 'exv-muted' }, 'Con «Aprender» encendido, el último protocolo que uses para ' + scope + ' se aplica solo al abrir el siguiente estudio de esa modalidad.'),
      h('h3', {}, 'Monitor para ' + scope),
      pref.screen ? h('p', {}, 'Elegido: ' + (pref.screen.label || 'monitor') + ' (' + pref.screen.width + ' x ' + pref.screen.height + ' en ' + pref.screen.left + ', ' + pref.screen.top + ').') : h('p', { class: 'exv-muted' }, 'Sin monitor elegido.'),
      h('div', { class: 'exv-row' }, h('button', {
        onclick: () => screens().then((r) => {
          if (!r.supported) {
            replaceChildrenSafe(screensBox, h('p', { class: 'exv-m2-bad' }, 'Este navegador no permite elegir monitor (solo Chrome y Edge, con permiso de «administración de ventanas»).'));
            return;
          }
          replaceChildrenSafe(screensBox, r.screens.map((s) => h('div', { class: 'exv-row' }, h('span', {}, s.label + (s.current ? ' (aquí)' : '') + (s.primary ? ' · principal' : '')),
            h('button', { onclick: () => savePref(scope, { screen: { label: s.label, left: s.left, top: s.top, width: s.width, height: s.height } }).then(() => notify('Los estudios ' + scope + ' se abrirán en ' + s.label)) }, 'Usar para ' + scope))));
        }).catch((e) => replaceChildrenSafe(screensBox, h('p', { class: 'exv-m2-bad' }, 'Sin permiso para ver los monitores: ' + e.message))),
      }, 'Ver monitores')),
      screensBox,
      h('p', { class: 'exv-muted' }, 'El navegador solo coloca la ventana en otro monitor si la abre la lista de estudios (botón Ver imágenes) y el usuario dio permiso de administración de ventanas.'),
      h('h3', {}, 'Series sincronizadas'),
      h('div', { class: 'exv-row' }, h('button', { onclick: () => syncSeries(1, 2) }, '2 series'), h('button', { onclick: () => syncSeries(2, 2) }, '4 series'),
        h('button', { onclick: () => enableSliceSync([...S().viewportGridService.getState().viewports.keys()]) }, 'Sincronizar las vistas actuales')),
      M.seriesSync ? h('p', { class: 'exv-m2-ok' }, M.seriesSync + ' vistas sincronizadas por posición, con líneas de referencia.') : h('p', { class: 'exv-muted' }, 'Cada serie en su vista; al recorrer una, las del mismo plano van al corte de la misma posición y las de otro plano muestran la línea del corte.'),
      h('h3', {}, 'Estudios del paciente'),
      entries.length ? h('table', {}, h('tr', {}, h('th', {}, 'Fecha'), h('th', {}, 'Mod.'), h('th', {}, 'Informe'), h('th', {}, '')),
        entries.slice().reverse().map((e) => h('tr', {}, h('td', {}, e.date || ''), h('td', {}, (e.modalities || []).join('/')), h('td', {}, e.signed_report ? 'Firmado' : '-'),
          h('td', {}, e.current ? 'Abierto' : h('button', { onclick: () => compareWith(e.study_uid) }, 'Comparar'))))) : h('p', { class: 'exv-muted' }, M.timeline && M.timeline.error ? M.timeline.error : 'Sin otros estudios con imágenes.'));
  };

  function replaceChildrenSafe(el, ...nodes) {
    el.replaceChildren(...nodes.flat().filter(Boolean));
  }

  const PANELS = [
    { name: 'm2measures', label: 'Medidas, SUV y edad gestacional', iconName: 'tab-linear' },
    { name: 'm2spine', label: 'Etiquetado de columna', iconName: 'tab-segmentation' },
    { name: 'm2mammo', label: 'Mastografía', iconName: 'icon-patient' },
    { name: 'm2layout', label: 'Disposición, monitor y previos', iconName: 'icon-multiple-patients' },
  ];

  // ── Extensión y envoltorio del modo ────────────────────────────────────────────────────────────────

  const extension = {
    id: EXT_ID,
    getPanelModule() {
      return PANELS.map((p) => ({ name: p.name, iconName: p.iconName, iconLabel: p.label, label: p.label, component: L.panelComponent(p.name) }));
    },
    getCommandsModule() {
      const actions = {
        exclieM2Units: ({ unit } = {}) => applyUnits(unit),
        exclieM2Spine: () => (M.spine.active ? stopSpine() : startSpine()),
        exclieM2Triangulate: () => {
          M.triangulate = !M.triangulate;
          refresh();
        },
        exclieM2AlignMammo: () => alignWhenReady(),
        exclieM2SyncSeries: ({ rows, cols } = {}) => syncSeries(rows || 1, cols || 2),
        exclieM2GestationalAge: ({ param } = {}) => gaFromSelected(param || 'BPD'),
      };
      const definitions = {};
      Object.keys(actions).forEach((k) => {
        definitions[k] = { commandFn: actions[k] };
      });
      return { actions, definitions, defaultContext: 'EXCLIE_M2' };
    },
  };

  // Ajustes a protocolos de visor-exclie.js sin tocar ese archivo: preferir la serie volumétrica a la
  // localizadora en TC y RM, y no dejar una vista vacía en radiografía con una sola imagen.
  function patchBaseProtocols() {
    const { hangingProtocolService } = S();
    const volumeRule = { attribute: 'numImageFrames', weight: 15, constraint: { greaterThan: { value: 20 } } };
    ['exclie.ctChest', 'exclie.ctBrain', 'exclie.ctPrior', 'exclie.mr'].forEach((id) => {
      const p = hangingProtocolService.getProtocolById && hangingProtocolService.getProtocolById(id);
      if (!p) {
        return;
      }
      Object.values(p.displaySetSelectors || {}).forEach((sel) => {
        if (!sel.seriesMatchingRules.some((r) => r.exclieM2)) {
          sel.seriesMatchingRules.push(Object.assign({ exclieM2: true }, volumeRule));
        }
      });
    });
    const xr = hangingProtocolService.getProtocolById && hangingProtocolService.getProtocolById('exclie.xr');
    if (xr && !xr.protocolMatchingRules.some((r) => r.exclieM2)) {
      // En OHIF 3.9, greaterThan con {value: N} acepta N (es «mayor o igual»): dos imágenes o más.
      xr.protocolMatchingRules.push({ exclieM2: true, attribute: 'exclieImagesInStudy', required: true, constraint: { greaterThan: { value: 2 } } });
    }
  }

  function registerM2Protocols() {
    const { hangingProtocolService } = S();
    if (!hangingProtocolService) {
      return;
    }
    hangingProtocolService.addCustomAttribute('exclieMammoSlot', 'Proyección de mastografía (lado:vista)', (ds) => mammoSlotAttr(ds));
    // Imágenes del estudio sin contar informes, estados de presentación ni objetos clave.
    hangingProtocolService.addCustomAttribute('exclieImagesInStudy', 'Imágenes del estudio', (st) => ((st && st.series) || [])
      .filter((se) => !['SR', 'PR', 'KO', 'SEG', 'RTSTRUCT', 'DOC'].includes(se.Modality))
      .reduce((n, se) => n + ((se.instances || []).length || Number(se.NumberOfSeriesRelatedInstances) || 0), 0));
    M2_PROTOCOLS.forEach((p) => hangingProtocolService.addProtocol(p.id, p));
    patchBaseProtocols();
  }

  let enteredOnce = false;

  async function afterStudyLoaded() {
    const uid = study();
    if (M.studyLoaded === uid) {
      return;
    }
    M.studyLoaded = uid;
    try {
      M.settings = await api('GET', '/api/viewer/settings');
    } catch (e) {
      M.settings = { preferences: {}, lossless_only: false };
    }
    const params = new URLSearchParams(location.search);
    if (!params.get('hangingprotocolId')) {
      await applyLayoutPref();
    }
    moveToPreferredScreen();
    setTimeout(() => {
      M.appliedPref = true;
      M.lastLayoutKey = null;
    }, 2500);
    checkLossy();
    loadTimeline();
    if (!isMammoProtocol()) {
      setTimeout(keyImagesFirst, 1200);
    }
  }

  function customizeMode(mode) {
    mode.hangingProtocol = ['exclie.mammoPrior', 'exclie.mammo', 'exclie.petct', ...(mode.hangingProtocol || []).filter((id) => id !== 'exclie.mg4')];
    const originalEnter = mode.onModeEnter;
    mode.onModeEnter = function (args) {
      originalEnter.call(this, args);
      injectCss();
      watchUserLayoutCommands();
      try {
        const saved = localStorage.getItem('exclie-visor-unidad');
        if (saved) {
          M.unit = saved;
        }
      } catch (e) {
        // Sin almacenamiento local.
      }
      setTimeout(() => applyUnits(M.unit), 500);
      if (!enteredOnce) {
        enteredOnce = true;
        // Fase de captura y pointerdown: Cornerstone cancela el pointerdown y el navegador ya no emite mousedown.
        // Así los clics de etiquetado y triangulación llegan antes que las herramientas del visor.
        document.addEventListener('pointerdown', (ev) => {
          onSpineClick(ev);
          onTriangulateClick(ev);
        }, true);
      }
      const { cornerstone } = libs();
      cornerstone.eventTarget.addEventListener(cornerstone.Enums.Events.STACK_NEW_IMAGE, onStackNewImage);
      // Volumen completo: se pintan otra vez todos los visores que lo usan (renderVolumeViewports).
      cornerstone.eventTarget.addEventListener(cornerstone.Enums.Events.IMAGE_VOLUME_LOADING_COMPLETED, (ev) => {
        setTimeout(() => renderVolumeViewports((ev.detail || {}).volumeId || null), 100);
      });
      document.addEventListener(cornerstone.Enums.Events.STACK_NEW_IMAGE, onStackNewImage, true);
      const { hangingProtocolService, viewportGridService, displaySetService } = S();
      // OHIF marca como volumen dinámico (4D) las series con varias imágenes por posición (DWI con varios b,
      // GRE con varios ecos) y las abre en una vista de volumen que aquí queda negra. Este visor no tiene modo
      // 4D: se muestran como pila, corte por corte.
      const notDynamic = (sets) => (sets || []).forEach((ds) => {
        if (ds && ds.isDynamicVolume && ds.Modality === 'MR') {
          ds.isDynamicVolume = false;
          M.undynamic = (M.undynamic || 0) + 1;
        }
      });
      notDynamic(displaySetService.getActiveDisplaySets());
      displaySetService.subscribe(displaySetService.EVENTS.DISPLAY_SETS_ADDED, ({ displaySetsAdded }) => notDynamic(displaySetsAdded));
      // Cada evento con su propio temporizador: uno no debe cancelar al otro.
      const later = (fn, ms) => {
        let t = null;
        return () => {
          clearTimeout(t);
          t = setTimeout(fn, ms);
        };
      };
      // Visores de volumen sobre algo que no es imagen (ver fixVolumeViewports): se revisa al cambiar de protocolo.
      hangingProtocolService.subscribe(hangingProtocolService.EVENTS.PROTOCOL_CHANGED, later(fixVolumeViewports, 1200));
      hangingProtocolService.subscribe(hangingProtocolService.EVENTS.PROTOCOL_CHANGED, later(watchVolumes, 300));
      viewportGridService.subscribe(viewportGridService.EVENTS.GRID_STATE_CHANGED || 'event::viewportGridService:gridStateChanged', later(() => {
        if (volumeViewports().length) {
          watchVolumes();
        }
      }, 800));
      hangingProtocolService.subscribe(hangingProtocolService.EVENTS.PROTOCOL_CHANGED, later(() => {
        afterStudyLoaded();
        if (isMammoProtocol()) {
          alignWhenReady();
        }
        maybeLearn();
        refresh();
      }, 600));
      viewportGridService.subscribe(viewportGridService.EVENTS.LAYOUT_CHANGED || 'event::viewportGridService:layoutChanged', later(maybeLearn, 1500));
    };
    const route = mode.routes[0];
    const originalLayout = route.layoutTemplate;
    route.layoutTemplate = function (args) {
      const layout = originalLayout.call(this, args);
      layout.props.rightPanels = [...layout.props.rightPanels, ...PANELS.map((p) => EXT_ID + '.panelModule.' + p.name)];
      return layout;
    };
    return mode;
  }

  const base = (cfg.modes || []).find((m) => m.id === '@ohif/mode-longitudinal');
  if (!base) {
    return;
  }
  const baseFactory = base.modeFactory;
  base.modeFactory = async (args) => {
    const mode = await baseFactory(args);
    registerM2Protocols();
    return customizeMode(mode);
  };
  cfg.extensions = [...(cfg.extensions || []), extension];

  // Para pruebas en navegador.
  Object.assign(M, { fixVolumeViewports, ensureActiveVolume, isVolumeImageSet, watchVolumes, volumeProgress, isUniform, renderVolumeViewports, alignMammo, suvOfActive, gaFromSelected, writeGA, applyUnits, startSpine, stopSpine, spineAnnotations, triangulateTo, syncSeries, enableSliceSync, layoutNow, savePref, loadTimeline, keyImagesFirst, addTextAnnotation, measureOf, screens, mammoSlotAttr });
})();
