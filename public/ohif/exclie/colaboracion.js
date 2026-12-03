/*
 * Colaboración en tiempo real dentro del visor (cédula PACS/RIS, numerales 55 a 59, 62 a 65 y 68).
 * Documentación: docs/COLABORACION.md.
 *
 * Se carga después de visor-exclie.js (public/ohif/index.html) y solo hace algo si la URL trae `collab=<uuid>`.
 * Cada estación descarga sus propias imágenes del PACS; por el canal viaja solo el estado del visor:
 *  - disposición (protocolo de OHIF, etapa, filas y columnas, serie de cada visor), que incluye MPR y 3D;
 *  - por visor: corte, cámara en coordenadas del paciente (zoom, desplazamiento, giro, plano MPR y cámara 3D),
 *    ventana y nivel, inversión, grosor y tipo de proyección (MIP, MinIP, promedio);
 *  - mediciones y anotaciones: alta, cambio y baja, con sus puntos en coordenadas del paciente.
 * Los visores se emparejan por su posición en la cuadrícula y la serie que muestran, no por el id interno de
 * OHIF, y la cámara va en milímetros del paciente: dos pantallas de distinto tamaño ven la misma anatomía.
 *
 * Todo lo que se publica pasa por el servidor (POST /colaboracion/{uuid}/estado), que comprueba el modo de la
 * sesión (todos o solo el anfitrión) y lo reparte por Reverb. Los eventos de cliente del WebSocket están apagados
 * (config/reverb.php), así que nadie publica sin pasar por esa comprobación.
 */
(function () {
  'use strict';

  const params = new URLSearchParams(location.search);
  const SESSION = params.get('collab');
  const TEST = params.get('collabtest') === '1' && /^(127\.0\.0\.1|localhost)$/.test(location.hostname);
  if (!SESSION || !/^[0-9a-f-]{36}$/i.test(SESSION)) {
    return;
  }

  const SEND_MS = 66; // hasta 15 envíos por segundo por clave (un visor, una anotación)
  const QUIET_MS = 1500; // tras aplicar una disposición remota, el visor se reacomoda sin publicar
  const USER_MS = 1200; // un cambio local se publica solo si hubo interacción reciente del usuario

  const C = {
    session: SESSION,
    client: Math.random().toString(36).slice(2, 10),
    seq: 0,
    transport: null, // { publish(kind, payload) -> Promise }
    stats: { sent: {}, received: {}, applied: {}, errors: [] },
    canPublish: true,
    lastRemoteView: new Map(), // clave de visor -> último estado remoto
    remoteAnn: new Map(), // annotationUID -> firma del último estado conocido
    lastSeq: new Map(), // remitente:clave -> último número de secuencia aplicado
  };
  window.__exclieCollab = C;

  let applying = 0;
  let quietUntil = 0;
  let userUntil = 0;

  function V() {
    return window.__exclieVisor;
  }

  function services() {
    return V() && V().services;
  }

  function libs() {
    const entry = V().extensionManager.getModuleEntry('@ohif/extension-cornerstone.utilityModule.common');
    return entry.exports.getCornerstoneLibraries();
  }

  function engine() {
    const s = services();
    return s && s.cornerstoneViewportService ? s.cornerstoneViewportService.getRenderingEngine() : null;
  }

  // Redondeo para que el mensaje pese poco: 0.01 mm alcanza para la cámara y los puntos.
  function r(v, d) {
    if (Array.isArray(v)) {
      return v.map((x) => r(x, d));
    }
    if (typeof v === 'number') {
      const f = Math.pow(10, d === undefined ? 2 : d);
      return Math.round(v * f) / f;
    }
    if (v && typeof v === 'object') {
      const o = {};
      Object.keys(v).forEach((k) => {
        o[k] = r(v[k], d);
      });
      return o;
    }
    return v;
  }

  function sig(o) {
    return JSON.stringify(o);
  }

  // ── Interacción del usuario: solo se publica lo que él provoca ────────────────────────────────────────
  ['pointerdown', 'wheel', 'keydown', 'touchstart'].forEach((ev) =>
    window.addEventListener(ev, () => {
      userUntil = Date.now() + USER_MS;
    }, true),
  );
  window.addEventListener('pointermove', (e) => {
    if (e.buttons) {
      userUntil = Date.now() + USER_MS;
    }
  }, true);

  function mayPublish() {
    return C.canPublish && applying === 0 && Date.now() > quietUntil && Date.now() < userUntil;
  }

  // ── Visores: clave estable por posición en la cuadrícula ──────────────────────────────────────────────

  function gridEntries() {
    const s = services();
    const state = s.viewportGridService.getState();
    const list = Array.from(state.viewports.values ? state.viewports.values() : Object.values(state.viewports));
    list.sort((a, b) => (a.y || 0) - (b.y || 0) || (a.x || 0) - (b.x || 0));
    return list.map((v, i) => ({ key: 'p' + i, viewportId: v.viewportId, entry: v }));
  }

  function seriesOfViewport(viewportId) {
    const s = services();
    const uids = s.viewportGridService.getDisplaySetsUIDsForViewport(viewportId) || [];
    const ds = uids.length ? s.displaySetService.getDisplaySetByUID(uids[0]) : null;
    return ds ? ds.SeriesInstanceUID : null;
  }

  function keyOfViewport(viewportId) {
    const e = gridEntries().find((g) => g.viewportId === viewportId);
    return e ? e.key : null;
  }

  function viewportOfKey(key) {
    const e = gridEntries().find((g) => g.key === key);
    if (!e) {
      return null;
    }
    const re = engine();
    return re ? re.getViewport(e.viewportId) : null;
  }

  function displaySetOfSeries(series) {
    const s = services();
    return s.displaySetService.getActiveDisplaySets().find((d) => d.SeriesInstanceUID === series) || null;
  }

  // ── Disposición (protocolo, etapa, cuadrícula y serie por visor) ──────────────────────────────────────

  function captureLayout() {
    const s = services();
    let proto = null;
    let stage = 0;
    try {
      const a = s.hangingProtocolService.getActiveProtocol();
      proto = a.protocol ? a.protocol.id : null;
      stage = a.stageIndex || 0;
    } catch (e) {
      /* sin protocolo aún */
    }
    const layout = s.viewportGridService.getState().layout || {};
    const active = s.viewportGridService.getActiveViewportId();
    return {
      proto,
      stage,
      rows: layout.numRows,
      cols: layout.numCols,
      act: keyOfViewport(active),
      vps: gridEntries().map((g) => ({
        k: g.key,
        ser: seriesOfViewport(g.viewportId),
        type: (g.entry.viewportOptions || {}).viewportType || null,
        ori: (g.entry.viewportOptions || {}).orientation || null,
      })),
    };
  }

  function layoutMatches(m) {
    const cur = captureLayout();
    return cur.proto === m.proto && cur.stage === m.stage && cur.rows === m.rows && cur.cols === m.cols &&
      cur.vps.length === m.vps.length && cur.vps.every((v, i) => v.ser === m.vps[i].ser && v.type === m.vps[i].type && v.ori === m.vps[i].ori);
  }

  async function waitFor(fn, ms) {
    const t0 = Date.now();
    while (Date.now() - t0 < (ms || 15000)) {
      let v = null;
      try {
        v = fn();
      } catch (e) {
        v = null;
      }
      if (v) {
        return v;
      }
      await new Promise((res) => setTimeout(res, 120));
    }
    return null;
  }

  function viewportsReady() {
    const re = engine();
    if (!re) {
      return false;
    }
    const ids = gridEntries().map((g) => g.viewportId);
    return ids.every((id) => {
      const vp = re.getViewport(id);
      if (!vp) {
        return false;
      }
      if (vp.type === 'stack') {
        return vp.getImageIds().length > 0;
      }
      return vp.getActors().length > 0;
    });
  }

  let layoutBusy = Promise.resolve();

  function applyLayout(m) {
    layoutBusy = layoutBusy.then(() => doApplyLayout(m)).catch((e) => note('layout', e));
    return layoutBusy;
  }

  async function doApplyLayout(m) {
    if (layoutMatches(m)) {
      return;
    }
    const s = services();
    const cmd = V().commandsManager;
    quietUntil = Date.now() + QUIET_MS * 4;
    applying++;
    try {
      const cur = captureLayout();
      if (m.proto && (cur.proto !== m.proto || cur.stage !== m.stage)) {
        // OHIF arma MPR y 3D con la serie del visor activo: primero se activa el que muestra la serie de origen.
        const wanted = (m.vps.find((v) => v.k === m.act) || m.vps[0] || {}).ser;
        const src = gridEntries().find((g) => seriesOfViewport(g.viewportId) === wanted);
        // El aviso de cambio de visor activo sale después; si el protocolo ya rehízo la cuadrícula, el servicio de
        // precarga de OHIF busca un visor que ya no existe. Por eso solo se cambia si hace falta y se espera.
        if (src && s.viewportGridService.getActiveViewportId() !== src.viewportId) {
          s.viewportGridService.setActiveViewportId(src.viewportId);
          await new Promise((res) => setTimeout(res, 250));
        }
        cmd.runCommand('setHangingProtocol', { protocolId: m.proto, stageIndex: m.stage || 0 });
        await waitFor(() => captureLayout().proto === m.proto && viewportsReady(), 20000);
      }
      if (m.rows && m.cols) {
        const lay = s.viewportGridService.getState().layout || {};
        if (lay.numRows !== m.rows || lay.numCols !== m.cols) {
          cmd.runCommand('setViewportGridLayout', { numRows: m.rows, numCols: m.cols });
          await waitFor(() => gridEntries().length === m.rows * m.cols, 10000);
        }
      }
      // Serie de cada visor (solo en visores 2D; MPR y 3D las fija el protocolo).
      const entries = gridEntries();
      m.vps.forEach((v) => {
        const e = entries.find((g) => g.key === v.k);
        if (!e || !v.ser || seriesOfViewport(e.viewportId) === v.ser) {
          return;
        }
        const ds = displaySetOfSeries(v.ser);
        if (ds && (!v.type || v.type === 'stack')) {
          s.viewportGridService.setDisplaySetsForViewport({ viewportId: e.viewportId, displaySetInstanceUIDs: [ds.displaySetInstanceUID] });
        }
      });
      await waitFor(viewportsReady, 20000);
      await new Promise((res) => setTimeout(res, 300));
    } finally {
      applying--;
      quietUntil = Date.now() + QUIET_MS;
      lastLayoutSig = sig(captureLayout());
    }
    // Lo último que se recibió de cada visor se vuelve a aplicar sobre los visores nuevos.
    C.lastRemoteView.forEach((view) => applyView(view, true));
  }

  // ── Estado de cada visor ──────────────────────────────────────────────────────────────────────────────

  function captureView(key, vp) {
    const cam = vp.getCamera();
    const out = {
      k: key,
      t: vp.type === 'stack' ? 's' : vp.type === 'volume3d' ? '3' : 'o',
      cam: r({ p: cam.position, f: cam.focalPoint, u: cam.viewUp, s: cam.parallelScale }),
    };
    if (vp.type === 'stack') {
      out.i = vp.getCurrentImageIdIndex();
    }
    try {
      const pr = vp.getProperties() || {};
      if (pr.voiRange && vp.type !== 'volume3d') {
        out.voi = r([pr.voiRange.lower, pr.voiRange.upper], 1);
      }
      if (pr.invert) {
        out.inv = 1;
      }
      if (vp.type === 'volume3d' && pr.preset) {
        out.pre = pr.preset;
      }
    } catch (e) {
      /* visor sin propiedades aún */
    }
    if (vp.type === 'orthographic') {
      try {
        out.bl = vp.getBlendMode();
        out.sl = r(vp.getSlabThickness(), 1);
      } catch (e) {
        /* sin volumen aún */
      }
    }
    return out;
  }

  const viewSig = new Map(); // clave -> firma del último estado publicado o aplicado

  function onViewChange(viewportId) {
    const key = keyOfViewport(viewportId);
    const re = engine();
    const vp = key && re ? re.getViewport(viewportId) : null;
    if (!vp) {
      return;
    }
    const view = captureView(key, vp);
    const s = sig(view);
    if (viewSig.get(key) === s) {
      return;
    }
    if (!mayPublish()) {
      return;
    }
    viewSig.set(key, s);
    C.lastRemoteView.delete(key);
    queue('view:' + key, 'view', view);
  }

  // Los estados de un mismo visor se aplican en fila y solo el más nuevo que esté esperando: si dos aplicaciones
  // corrieran a la vez, la que espera a que cargue su corte podría terminar después y dejar el estado viejo.
  const applyQueue = new Map(); // clave -> { busy, next, checks }

  function applyView(m, force) {
    C.lastRemoteView.set(m.k, m);
    const slot = applyQueue.get(m.k) || { busy: null, next: null, checks: 0 };
    applyQueue.set(m.k, slot);
    slot.next = { m, force };
    slot.checks = 0;
    slot.waits = 0;
    if (!slot.busy) {
      slot.busy = drainView(m.k, slot);
    }
    return slot.busy;
  }

  async function drainView(key, slot) {
    while (slot.next) {
      const { m, force } = slot.next;
      slot.next = null;
      await applyViewNow(m, force);
    }
    slot.busy = null;
    setTimeout(() => recheckView(key), 800);
  }

  // Comprobación de llegada: OHIF a veces reacomoda la cámara cuando termina de cargar un volumen o una imagen.
  // Si el visor ya no coincide con lo último recibido y el usuario no lo está moviendo, se vuelve a aplicar.
  function recheckView(key) {
    const m = C.lastRemoteView.get(key);
    const slot = applyQueue.get(key);
    const vp = viewportOfKey(key);
    if (!m || !slot || slot.busy || !vp || Date.now() < userUntil) {
      return;
    }
    const mine = captureView(key, vp);
    // Volumen que aún no termina de bajar (red lenta, o quien entra tarde con MPR): todavía no tiene ventana ni
    // nivel. Se espera a que cargue, hasta un minuto, sin gastar los reintentos, y entonces se aplica todo.
    if (m.voi && !mine.voi && m.t === mine.t) {
      if ((slot.waits = (slot.waits || 0) + 1) <= 75) {
        setTimeout(() => recheckView(key), 800);
      }
      return;
    }
    if (slot.checks >= 3) {
      return;
    }
    if (sig(mine) !== sig(m)) {
      slot.checks++;
      C.stats.rechecks = (C.stats.rechecks || 0) + 1;
      const n = slot.checks;
      applyView(m, true);
      slot.checks = n;
    }
  }

  async function applyViewNow(m, force) {
    const vp = viewportOfKey(m.k);
    if (!vp) {
      return;
    }
    const kind = vp.type === 'stack' ? 's' : vp.type === 'volume3d' ? '3' : 'o';
    if (kind !== m.t) {
      return; // el visor todavía no tiene la disposición del remitente
    }
    if (!force && sig(captureView(m.k, vp)) === sig(m)) {
      return;
    }
    applying++;
    try {
      if (m.t === 's' && typeof m.i === 'number' && vp.getCurrentImageIdIndex() !== m.i) {
        // Se espera a que cargue el corte (la cámara 2D va pegada a su plano), con tope: si la imagen tarda, la
        // fila no se detiene y la comprobación de llegada vuelve a aplicar la cámara después.
        await Promise.race([vp.setImageIdIndex(m.i), new Promise((res) => setTimeout(res, 2500))]);
      }
      if (m.cam) {
        vp.setCamera({ position: m.cam.p, focalPoint: m.cam.f, viewUp: m.cam.u, parallelScale: m.cam.s });
      }
      if (m.t === 'o') {
        const { cornerstone } = libs();
        if (m.bl !== undefined && vp.getBlendMode() !== m.bl) {
          vp.setBlendMode(m.bl);
        }
        if (m.sl !== undefined) {
          vp.setSlabThickness(m.sl);
        }
        void cornerstone;
      }
      const props = {};
      if (m.voi) {
        props.voiRange = { lower: m.voi[0], upper: m.voi[1] };
      }
      if (m.t !== '3') {
        props.invert = !!m.inv;
      }
      if (m.t === '3' && m.pre) {
        props.preset = m.pre;
      }
      if (Object.keys(props).length) {
        vp.setProperties(props);
      }
      vp.render();
      viewSig.set(m.k, sig(captureView(m.k, vp)));
      C.stats.applied.view = (C.stats.applied.view || 0) + 1;
    } catch (e) {
      note('view', e);
    } finally {
      applying--;
    }
  }

  // ── Anotaciones y mediciones ─────────────────────────────────────────────────────────────────────────

  // Las imágenes se nombran por la ruta DICOMweb desde /studies/ (el host puede cambiar entre estaciones).
  function imageRef(imageId) {
    if (!imageId) {
      return null;
    }
    const i = imageId.indexOf('/studies/');
    return i >= 0 ? imageId.slice(i) : imageId;
  }

  function localImageId(ref) {
    if (!ref) {
      return undefined;
    }
    let found;
    services().displaySetService.getActiveDisplaySets().some((ds) => {
      found = (ds.imageIds || []).find((id) => id.endsWith(ref));
      return !!found;
    });
    return found || ref;
  }

  // El volumen se nombra por su serie: el id local de OHIF cambia en cada estación.
  function volumeRef(volumeId) {
    if (!volumeId) {
      return null;
    }
    const [scheme, dsUid] = volumeId.split(':');
    const ds = services().displaySetService.getDisplaySetByUID(dsUid);
    return ds ? { sc: scheme, ser: ds.SeriesInstanceUID } : null;
  }

  function localVolumeId(ref) {
    if (!ref) {
      return undefined;
    }
    const ds = displaySetOfSeries(ref.ser);
    return ds ? ref.sc + ':' + ds.displaySetInstanceUID : undefined;
  }

  function cleanData(data) {
    const out = {};
    Object.keys(data || {}).forEach((k) => {
      if (k === 'cachedStats') {
        return;
      }
      out[k] = data[k];
    });
    return r(JSON.parse(JSON.stringify(out)));
  }

  function serializeAnnotation(a) {
    const md = a.metadata || {};
    return {
      u: a.annotationUID,
      md: r({
        toolName: md.toolName,
        FrameOfReferenceUID: md.FrameOfReferenceUID,
        viewPlaneNormal: md.viewPlaneNormal,
        viewUp: md.viewUp,
        cameraPosition: md.cameraPosition,
        cameraFocalPoint: md.cameraFocalPoint,
        sliceIndex: md.sliceIndex,
        referencedImageId: imageRef(md.referencedImageId),
        volume: volumeRef(md.volumeId),
      }, 4),
      d: cleanData(a.data),
    };
  }

  function annotationSig(a) {
    return sig({ md: a.md, d: a.d });
  }

  // Anotaciones internas de las herramientas (cruz del MPR, líneas de referencia): cada estación pone las suyas.
  const INTERNAL_TOOLS = ['Crosshairs', 'ReferenceLines', 'ReferenceCursors', 'ScaleOverlay', 'OrientationMarker', 'OverlayGrid', 'ImageOverlayViewer', 'SegmentationDisplay', 'TrackballRotate'];

  function isShared(annotation) {
    return !!annotation && !!annotation.metadata && INTERNAL_TOOLS.indexOf(annotation.metadata.toolName) === -1;
  }

  function onAnnotation(op, annotation) {
    if (!annotation || !annotation.annotationUID || applying > 0 || !C.canPublish || !isShared(annotation)) {
      return;
    }
    const uid = annotation.annotationUID;
    if (op === 'del') {
      if (!C.remoteAnn.has(uid) && !localAnn.has(uid)) {
        return;
      }
      C.remoteAnn.delete(uid);
      localAnn.delete(uid);
      queue('ann:' + uid, 'ann', { op: 'del', u: uid });
      return;
    }
    const s = serializeAnnotation(annotation);
    const sg = annotationSig(s);
    if (C.remoteAnn.get(uid) === sg) {
      return;
    }
    C.remoteAnn.set(uid, sg);
    localAnn.add(uid);
    queue('ann:' + uid, 'ann', { op: op, a: s });
  }

  const localAnn = new Set();

  function renderAnnotations() {
    const re = engine();
    if (!re) {
      return;
    }
    const { cornerstoneTools } = libs();
    const ids = re.getViewports().map((v) => v.id);
    // En esta versión de Cornerstone la firma es (viewportIds); la vieja era (renderingEngine, viewportIds).
    try {
      cornerstoneTools.utilities.triggerAnnotationRenderForViewportIds(ids);
    } catch (e) {
      re.render();
    }
  }

  function applyAnnotation(m) {
    const { cornerstoneTools } = libs();
    const state = cornerstoneTools.annotation.state;
    applying++;
    try {
      if (m.op === 'del') {
        C.remoteAnn.delete(m.u);
        localAnn.delete(m.u);
        if (state.getAnnotation(m.u)) {
          state.removeAnnotation(m.u);
        }
        renderAnnotations();
        return;
      }
      const a = m.a;
      const md = Object.assign({}, a.md, {
        referencedImageId: localImageId(a.md.referencedImageId),
        volumeId: localVolumeId(a.md.volume),
      });
      delete md.volume;
      Object.keys(md).forEach((k) => md[k] === undefined || md[k] === null ? delete md[k] : null);
      const data = JSON.parse(JSON.stringify(a.d));
      data.cachedStats = {};
      const existing = state.getAnnotation(a.u);
      if (existing) {
        Object.assign(existing.metadata, md);
        Object.keys(data).forEach((k) => {
          existing.data[k] = data[k];
        });
        existing.invalidated = true;
      } else {
        state.addAnnotation({ annotationUID: a.u, highlighted: false, isLocked: false, isVisible: true, invalidated: true, metadata: md, data }, md.FrameOfReferenceUID);
      }
      if (data.exclieStyle && V().setAnnotationStyle) {
        V().setAnnotationStyle(state.getAnnotation(a.u), data.exclieStyle, true);
      }
      C.remoteAnn.set(a.u, annotationSig(a));
      renderAnnotations();
      C.stats.applied.ann = (C.stats.applied.ann || 0) + 1;
    } catch (e) {
      note('ann', e);
    } finally {
      applying--;
    }
  }

  // ── Envío con coalescencia: lo último de cada clave, a lo más cada SEND_MS ────────────────────────────

  const pending = new Map();
  let timer = null;

  function queue(key, kind, payload) {
    pending.set(key, { kind, payload });
    if (!timer) {
      timer = setTimeout(flush, SEND_MS);
    }
  }

  function flush() {
    timer = null;
    const items = Array.from(pending.values());
    pending.clear();
    items.forEach(({ kind, payload }) => publish(kind, payload));
  }

  function publish(kind, payload) {
    if (!C.transport) {
      return Promise.resolve();
    }
    const msg = { c: C.client, s: ++C.seq, k: kind, p: payload };
    C.stats.sent[kind] = (C.stats.sent[kind] || 0) + 1;
    return Promise.resolve(C.transport.publish(msg)).catch((e) => note('publish', e));
  }

  // Lo que llega de otra estación.
  C.receive = function (msg) {
    if (!msg || msg.c === C.client || !msg.p) {
      return;
    }
    const key = msg.c + ':' + msg.k + ':' + (msg.p.k || msg.p.u || (msg.p.a && msg.p.a.u) || '');
    if ((C.lastSeq.get(key) || 0) > msg.s) {
      return; // llegó tarde un estado más viejo
    }
    C.lastSeq.set(key, msg.s);
    C.stats.received[msg.k] = (C.stats.received[msg.k] || 0) + 1;
    if (msg.k === 'layout') {
      return applyLayout(msg.p);
    }
    if (msg.k === 'view') {
      if (applying > 0 && Date.now() < quietUntil) {
        C.lastRemoteView.set(msg.p.k, msg.p);
        return;
      }
      return applyView(msg.p);
    }
    if (msg.k === 'ann') {
      return applyAnnotation(msg.p);
    }
  };

  // Estado completo para quien entra tarde (lo guarda el servidor; aquí se arma igual para pruebas).
  C.snapshot = function () {
    const re = engine();
    const views = gridEntries().map((g) => {
      const vp = re && re.getViewport(g.viewportId);
      return vp ? captureView(g.key, vp) : null;
    }).filter(Boolean);
    const { cornerstoneTools } = libs();
    const anns = (cornerstoneTools.annotation.state.getAllAnnotations() || []).filter(isShared).map(serializeAnnotation);
    return { layout: captureLayout(), views, anns };
  };

  C.applySnapshot = async function (snap) {
    if (!snap) {
      return;
    }
    if (snap.layout) {
      await applyLayout(snap.layout);
    }
    for (const v of snap.views || []) {
      await applyView(v, true);
    }
    (snap.anns || []).forEach((a) => applyAnnotation({ op: 'add', a }));
  };

  function note(where, e) {
    C.stats.errors.push(where + ': ' + (e && e.message ? e.message : String(e)));
    if (C.stats.errors.length > 50) {
      C.stats.errors.shift();
    }
    console.warn('[colaboración]', where, e);
  }

  // ── Enganche con OHIF y Cornerstone ──────────────────────────────────────────────────────────────────

  let lastLayoutSig = null;
  let layoutTimer = null;

  function onLayoutMaybeChanged() {
    clearTimeout(layoutTimer);
    layoutTimer = setTimeout(() => {
      if (!services() || applying > 0) {
        return;
      }
      const l = captureLayout();
      const s = sig(l);
      if (s === lastLayoutSig) {
        return;
      }
      if (!mayPublish() && Date.now() > userUntil + 4000) {
        lastLayoutSig = s; // cambio que no provocó el usuario (carga inicial, reacomodo)
        return;
      }
      if (!C.canPublish || Date.now() < quietUntil) {
        lastLayoutSig = s;
        return;
      }
      lastLayoutSig = s;
      publish('layout', l);
    }, 400);
  }

  const hooked = new WeakSet();

  function hookElement(el, viewportId) {
    if (!el || hooked.has(el)) {
      return;
    }
    hooked.add(el);
    const { cornerstone } = libs();
    const E = cornerstone.Enums.Events;
    const handler = () => onViewChange(viewportId);
    [E.CAMERA_MODIFIED, E.VOI_MODIFIED, E.STACK_NEW_IMAGE, E.VOLUME_NEW_IMAGE].forEach((name) => name && el.addEventListener(name, handler));
  }

  function hookAll() {
    const re = engine();
    if (!re) {
      return;
    }
    re.getViewports().forEach((vp) => hookElement(vp.element, vp.id));
  }

  let started = false;

  function start() {
    if (started) {
      return true;
    }
    const s = services();
    try {
      if (!s || !s.viewportGridService || !s.hangingProtocolService || !engine() || !s.viewportGridService.getState().viewports) {
        return false;
      }
    } catch (e) {
      return false; // OHIF todavía no arma la cuadrícula
    }
    started = true;
    const { cornerstone, cornerstoneTools } = libs();
    const E = cornerstone.Enums.Events;
    const T = cornerstoneTools.Enums.Events;
    hookAll();
    cornerstone.eventTarget.addEventListener(E.ELEMENT_ENABLED, (e) => {
      const d = e.detail || {};
      setTimeout(() => {
        hookAll();
        void d;
      }, 0);
    });
    cornerstone.eventTarget.addEventListener(T.ANNOTATION_COMPLETED, (e) => onAnnotation('add', e.detail && e.detail.annotation));
    cornerstone.eventTarget.addEventListener(T.ANNOTATION_MODIFIED, (e) => {
      const a = e.detail && e.detail.annotation;
      // Mientras se dibuja, la anotación aún no existe para los demás: se manda al completarse.
      if (a && (C.remoteAnn.has(a.annotationUID) || localAnn.has(a.annotationUID))) {
        onAnnotation('mod', a);
      }
    });
    cornerstone.eventTarget.addEventListener(T.ANNOTATION_REMOVED, (e) => onAnnotation('del', e.detail && e.detail.annotation));
    const vg = s.viewportGridService;
    Object.values(vg.EVENTS || {}).forEach((ev) => vg.subscribe(ev, onLayoutMaybeChanged));
    s.hangingProtocolService.subscribe(s.hangingProtocolService.EVENTS.PROTOCOL_CHANGED, onLayoutMaybeChanged);
    lastLayoutSig = sig(captureLayout());
    // Cambios de estilo desde el panel «Anotaciones y ROI» (visor-exclie.js).
    V().onAnnotationStyle = (ann) => {
      if (ann && (C.remoteAnn.has(ann.annotationUID) || localAnn.has(ann.annotationUID))) {
        userUntil = Date.now() + USER_MS;
        onAnnotation('mod', ann);
      }
    };
    if (C.onStart) {
      C.onStart();
    }
    return true;
  }

  C.ready = false;
  const boot = setInterval(() => {
    if (start()) {
      clearInterval(boot);
      waitFor(viewportsReady, 60000).then(() => {
        C.ready = true;
        lastLayoutSig = sig(captureLayout());
        if (C.onReady) {
          C.onReady();
        }
      });
    }
  }, 300);

  // ── Conexión con el servidor: HTTP para publicar, WebSocket (protocolo Pusher de Reverb) para recibir ────

  function xsrf() {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
  }

  const BASE = '/colaboracion/' + SESSION;
  const net = { ws: null, socketId: null, members: new Map(), retry: 0, closed: false, info: null };
  C.net = net;

  async function http(method, url, body, extra) {
    const opts = { method, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, keepalive: !!(extra && extra.keepalive) };
    if (method !== 'GET') {
      opts.headers['X-XSRF-TOKEN'] = xsrf();
      if (net.socketId) {
        opts.headers['X-Socket-ID'] = net.socketId;
      }
    }
    if (body instanceof FormData) {
      opts.body = body;
    } else if (body !== undefined) {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }
    const r = await fetch(url, opts);
    const text = await r.text();
    let data = null;
    try {
      data = text ? JSON.parse(text) : null;
    } catch (e) {
      data = null;
    }
    if (!r.ok) {
      const err = new Error((data && data.message) || 'Error ' + r.status);
      err.status = r.status;
      throw err;
    }
    return data;
  }

  // Publicar: el servidor comprueba el modo y lo reparte. Se mide lo que sale (cuerpo del POST) para la cédula 62.
  const serverTransport = {
    publish(msg) {
      const body = JSON.stringify(msg);
      C.stats.bytesOut = (C.stats.bytesOut || 0) + body.length;
      return http('POST', BASE + '/estado', msg).catch((e) => {
        if (e.status === 403) {
          C.canPublish = false;
          ui.render();
        }
        throw e;
      });
    },
  };

  function wsUrl(cfg) {
    const port = cfg.port ? ':' + cfg.port : '';
    return cfg.scheme + '://' + cfg.host + port + '/app/' + encodeURIComponent(cfg.key) + '?protocol=7&client=js&version=8.4.0&flash=false';
  }

  function wsSend(event, data) {
    if (net.ws && net.ws.readyState === 1) {
      net.ws.send(JSON.stringify({ event, data }));
    }
  }

  function connect() {
    if (net.closed || !net.info) {
      return;
    }
    const ws = new WebSocket(wsUrl(net.info.ws));
    net.ws = ws;
    ws.onmessage = (ev) => {
      C.stats.bytesIn = (C.stats.bytesIn || 0) + (ev.data ? ev.data.length : 0);
      let m;
      try {
        m = JSON.parse(ev.data);
      } catch (e) {
        return;
      }
      const data = typeof m.data === 'string' ? safeJson(m.data) : m.data || {};
      switch (m.event) {
        case 'pusher:connection_established':
          net.socketId = data.socket_id;
          net.retry = 0;
          subscribe();
          return;
        case 'pusher:ping':
          wsSend('pusher:pong', {});
          return;
        case 'pusher:error':
          note('ws', new Error((data && data.message) || 'error del WebSocket'));
          return;
        case 'pusher_internal:subscription_succeeded':
          net.members.clear();
          Object.entries((data.presence && data.presence.hash) || {}).forEach(([id, info]) => net.members.set(String(id), info));
          ui.render();
          return;
        case 'pusher_internal:member_added':
          net.members.set(String(data.user_id), data.user_info || {});
          ui.render();
          return;
        case 'pusher_internal:member_removed':
          net.members.delete(String(data.user_id));
          ui.render();
          return;
        default:
          if (m.channel === net.info.channel) {
            onServerEvent(m.event, data);
          }
      }
    };
    ws.onclose = () => {
      net.ws = null;
      net.socketId = null;
      net.members.clear();
      ui.render();
      if (!net.closed) {
        net.retry++;
        setTimeout(connect, Math.min(10000, 1000 * net.retry));
      }
    };
  }

  function safeJson(t) {
    try {
      return JSON.parse(t);
    } catch (e) {
      return {};
    }
  }

  async function subscribe() {
    try {
      const body = new URLSearchParams({ socket_id: net.socketId, channel_name: net.info.channel });
      const r = await fetch('/broadcasting/auth', {
        method: 'POST', credentials: 'same-origin', body,
        headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' },
      });
      if (!r.ok) {
        ui.error(r.status === 403 ? 'Ya no tienes acceso a esta sesión.' : 'No se pudo entrar al canal de la sesión (' + r.status + ').');
        net.closed = true;
        net.ws && net.ws.close();
        return;
      }
      const auth = await r.json();
      wsSend('pusher:subscribe', { channel: net.info.channel, auth: auth.auth, channel_data: auth.channel_data });
    } catch (e) {
      note('auth', e);
    }
  }

  function onServerEvent(name, d) {
    if (name === 'state') {
      C.receive({ c: d.c, s: d.s, k: d.k, p: d.p });
    } else if (name === 'mode') {
      net.info.mode = d.mode;
      C.canPublish = d.mode === 'all' || net.info.me.is_host;
      ui.render();
      ui.toast(d.mode === 'host' ? 'Ahora solo el anfitrión controla la imagen.' : 'Ahora todos pueden actuar sobre la imagen.');
    } else if (name === 'chat' || name === 'voice') {
      addMessage(d);
    } else if (name === 'participants') {
      net.info.participants = d.participants || [];
      ui.render();
    } else if (name === 'study') {
      net.info.study.status_label = d.status_label;
      ui.render();
      ui.toast('Estado del estudio: ' + d.status_label);
    } else if (name === 'note') {
      net.info.study.notes.push(d);
      ui.render();
    } else if (name === 'ended') {
      net.closed = true;
      C.canPublish = false;
      C.transport = null;
      net.ws && net.ws.close();
      ui.error('El anfitrión terminó la sesión. Puedes seguir viendo el estudio por tu cuenta.');
    }
  }

  function addMessage(m) {
    if (!net.info.messages.some((x) => x.id === m.id)) {
      net.info.messages.push(m);
      ui.render();
    }
  }

  async function startServer() {
    try {
      net.info = await http('GET', BASE);
    } catch (e) {
      ui.error(e.status === 410 ? 'La sesión de colaboración ya terminó.' : e.status === 403 ? 'No participas en esta sesión de colaboración.' : 'No se pudo abrir la sesión de colaboración.');
      return;
    }
    net.info.messages = net.info.messages || [];
    C.canPublish = net.info.mode === 'all' || net.info.me.is_host;
    C.transport = serverTransport;
    ui.render();
    connect();
    // Quien entra tarde recibe la foto del estado cuando su visor ya está listo.
    const st = net.info.state || {};
    const snap = { layout: st.layout, views: Object.values(st.views || {}), anns: Object.values(st.anns || {}) };
    const apply = () => C.applySnapshot(snap).catch((e) => note('snapshot', e));
    if (C.ready) {
      apply();
    } else {
      C.onReady = apply;
    }
    window.addEventListener('pagehide', () => {
      http('POST', BASE + '/salir', {}, { keepalive: true }).catch(() => {});
    });
  }

  // ── Panel de la sesión: participantes, modo, mensajes, notas de voz y estado del estudio ─────────────

  const CSS = `
  .exc{position:fixed;right:52px;bottom:12px;z-index:60;width:320px;max-height:70vh;display:flex;flex-direction:column;background:#04121f;border:1px solid #2b5a8a;border-radius:8px;color:#d6e2f0;font:12px/1.4 Inter,system-ui,sans-serif;box-shadow:0 2px 8px rgba(0,0,0,.35)}
  .exc.exc-min{width:auto;max-height:none}
  .exc header{display:flex;align-items:center;gap:6px;padding:6px 8px;border-bottom:1px solid #18324f;cursor:pointer}
  .exc header b{font-size:12px;color:#e8f1fb;flex:1}
  .exc .exc-dot{width:8px;height:8px;border-radius:50%;background:#e11d48;display:inline-block}
  .exc .exc-dot.on{background:#10b981}
  .exc .exc-body{overflow:auto;padding:6px 8px;display:flex;flex-direction:column;gap:6px}
  .exc .exc-row{display:flex;flex-wrap:wrap;gap:5px;align-items:center}
  .exc button{background:#0b2a4a;color:#e8f1fb;border:1px solid #2b5a8a;border-radius:6px;padding:3px 8px;cursor:pointer;font-size:12px}
  .exc button:hover{background:#12406f}
  .exc button.exc-on{background:#1f6fb2;border-color:#5aa8ec}
  .exc button.exc-rec{background:#9f1239;border-color:#e11d48}
  .exc .exc-muted{color:#7f93a8;font-size:11px}
  .exc .exc-chip{border:1px solid #18324f;border-radius:10px;padding:1px 7px;display:inline-flex;gap:4px;align-items:center}
  .exc .exc-msgs{display:flex;flex-direction:column;gap:4px;max-height:28vh;overflow:auto;border:1px solid #18324f;border-radius:6px;padding:4px}
  .exc .exc-msg b{color:#7fb2e5;font-weight:600}
  .exc .exc-msg audio{width:100%;height:28px;margin-top:2px}
  .exc textarea{width:100%;box-sizing:border-box;background:#05172b;color:#e8f1fb;border:1px solid #2b5a8a;border-radius:5px;padding:4px;font:12px Inter,system-ui,sans-serif;resize:none}
  .exc .exc-banner{background:#3b2a05;border:1px solid #d97706;border-radius:6px;padding:4px 6px;color:#fde68a}
  .exc .exc-err{background:#3b0712;border:1px solid #e11d48;border-radius:6px;padding:4px 6px;color:#fecdd3}
  .exc .exc-notes{max-height:14vh;overflow:auto}
  `;

  function h(tag, attrs, ...children) {
    const el = document.createElement(tag);
    Object.entries(attrs || {}).forEach(([k, v]) => {
      if (v === undefined || v === null || v === false) {
        return;
      }
      if (k.startsWith('on') && typeof v === 'function') {
        el.addEventListener(k.slice(2).toLowerCase(), v);
      } else if (k === 'class') {
        el.className = v;
      } else {
        el.setAttribute(k, v === true ? '' : v);
      }
    });
    children.flat().forEach((c) => {
      if (c !== null && c !== undefined && c !== false) {
        // Todo texto del servidor entra como nodo de texto: nunca como HTML.
        el.appendChild(c instanceof Node ? c : document.createTextNode(String(c)));
      }
    });
    return el;
  }

  function hhmm(iso) {
    try {
      return new Date(iso).toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' });
    } catch (e) {
      return '';
    }
  }

  const rec = { recorder: null, chunks: [], started: 0, timer: null, stream: null };

  function pickMime() {
    const list = ['audio/webm;codecs=opus', 'audio/ogg;codecs=opus', 'audio/mp4', 'audio/webm'];
    return list.find((t) => window.MediaRecorder && MediaRecorder.isTypeSupported && MediaRecorder.isTypeSupported(t)) || '';
  }

  async function toggleRecording() {
    if (rec.recorder) {
      rec.recorder.stop();
      return;
    }
    if (!navigator.mediaDevices || !window.MediaRecorder) {
      ui.toast('Este navegador no graba audio (se necesita HTTPS y un navegador actual).');
      return;
    }
    try {
      rec.stream = await navigator.mediaDevices.getUserMedia({ audio: true });
    } catch (e) {
      note('mic', e);
      ui.toast('No se pudo usar el micrófono: ' + e.message);
      return;
    }
    const mime = pickMime();
    rec.chunks = [];
    rec.recorder = new MediaRecorder(rec.stream, mime ? { mimeType: mime, audioBitsPerSecond: 32000 } : { audioBitsPerSecond: 32000 });
    rec.recorder.ondataavailable = (e) => e.data && e.data.size && rec.chunks.push(e.data);
    rec.recorder.onstop = sendRecording;
    rec.started = Date.now();
    rec.recorder.start(1000);
    const max = ((net.info && net.info.limits.voice_max_seconds) || 120) * 1000;
    rec.timer = setTimeout(() => rec.recorder && rec.recorder.state === 'recording' && rec.recorder.stop(), max);
    ui.render();
  }

  async function sendRecording() {
    clearTimeout(rec.timer);
    const duration = Date.now() - rec.started;
    const type = (rec.recorder && rec.recorder.mimeType) || 'audio/webm';
    const blob = new Blob(rec.chunks, { type });
    rec.stream && rec.stream.getTracks().forEach((t) => t.stop());
    rec.recorder = null;
    rec.stream = null;
    ui.render();
    if (duration < 400 || !blob.size) {
      return;
    }
    const fd = new FormData();
    fd.append('audio', blob, 'nota.' + (type.includes('ogg') ? 'ogg' : type.includes('mp4') ? 'm4a' : 'webm'));
    fd.append('duration_ms', String(Math.round(duration)));
    try {
      addMessage(await http('POST', BASE + '/voz', fd));
      C.stats.voiceBytes = (C.stats.voiceBytes || 0) + blob.size;
    } catch (e) {
      note('voice', e);
      ui.toast('No se envió la nota de voz: ' + e.message);
    }
  }

  async function sendText(text) {
    const body = String(text || '').trim();
    if (!body) {
      return;
    }
    try {
      addMessage(await http('POST', BASE + '/mensajes', { body }));
    } catch (e) {
      note('text', e);
      ui.toast('No se envió el mensaje: ' + e.message);
    }
  }

  async function setMode(mode) {
    try {
      const r = await http('POST', BASE + '/modo', { mode });
      net.info.mode = r.mode;
      ui.render();
      return true;
    } catch (e) {
      note('mode', e);
      ui.toast(e.message);
      return false;
    }
  }

  async function endSession() {
    if (!window.confirm('¿Terminar la sesión para todos los participantes?')) {
      return;
    }
    try {
      await http('POST', BASE + '/terminar', {});
      onServerEvent('ended', {});
    } catch (e) {
      ui.toast(e.message);
    }
  }

  const ui = {
    el: null,
    min: false,
    errorText: null,
    draft: '',
    toast(msg) {
      try {
        V().services.uiNotificationService.show({ title: 'Colaboración', message: msg, type: 'info', duration: 3000 });
      } catch (e) {
        console.info('[colaboración]', msg);
      }
    },
    error(msg) {
      ui.errorText = msg;
      ui.render();
    },
    render() {
      if (TEST) {
        return;
      }
      if (!document.body) {
        document.addEventListener('DOMContentLoaded', () => ui.render(), { once: true });
        return;
      }
      if (!ui.el) {
        if (!document.getElementById('exclie-collab-css')) {
          document.head.appendChild(h('style', { id: 'exclie-collab-css' }, CSS));
        }
        ui.el = h('section', { class: 'exc', 'data-collab': SESSION, 'aria-label': 'Sesión de colaboración' });
        document.body.appendChild(ui.el);
      }
      const info = net.info;
      // Si llega un mensaje mientras alguien escribe, el panel se redibuja: se conservan el foco y el cursor.
      const typing = document.activeElement && ui.el.contains(document.activeElement) && document.activeElement.tagName === 'TEXTAREA'
        ? [document.activeElement.selectionStart, document.activeElement.selectionEnd] : null;
      const online = !!(net.ws && net.ws.readyState === 1 && net.members.size);
      const header = h('header', { onclick: () => { ui.min = !ui.min; ui.render(); } },
        h('span', { class: 'exc-dot' + (online ? ' on' : ''), title: online ? 'Conectado' : 'Sin conexión' }),
        h('b', {}, 'Colaboración'),
        info ? h('span', { class: 'exc-muted' }, net.members.size + ' en línea') : null,
        h('span', { class: 'exc-muted' }, ui.min ? 'abrir' : 'ocultar'));
      ui.el.className = 'exc' + (ui.min ? ' exc-min' : '');
      if (ui.min) {
        ui.el.replaceChildren(header);
        return;
      }
      const body = h('div', { class: 'exc-body' });
      if (ui.errorText) {
        body.appendChild(h('div', { class: 'exc-err', role: 'alert' }, ui.errorText));
      }
      if (info) {
        const isHost = info.me.is_host;
        body.appendChild(h('div', { class: 'exc-row' },
          ...(info.participants || []).map((p) => h('span', { class: 'exc-chip', title: p.is_host ? 'Anfitrión' : 'Invitado' },
            h('span', { class: 'exc-dot' + (net.members.has(String(p.id)) ? ' on' : '') }), p.name + (p.is_host ? ' (anfitrión)' : '')))));
        if (isHost) {
          body.appendChild(h('div', { class: 'exc-row' }, h('span', { class: 'exc-muted' }, 'Control:'),
            h('button', { class: info.mode === 'all' ? 'exc-on' : '', onclick: () => setMode('all'), 'data-mode': 'all' }, 'Todos actúan'),
            h('button', { class: info.mode === 'host' ? 'exc-on' : '', onclick: () => setMode('host'), 'data-mode': 'host' }, 'Solo yo'),
            h('button', { onclick: endSession, 'data-action': 'end' }, 'Terminar')));
        } else if (info.mode === 'host') {
          body.appendChild(h('div', { class: 'exc-banner' }, 'Solo el anfitrión controla la imagen; tu visor sigue el suyo.'));
        }
        body.appendChild(h('div', { class: 'exc-muted' }, 'Estudio: ' + (info.study.status_label || 'sin estado')));
        if ((info.study.notes || []).length) {
          body.appendChild(h('div', { class: 'exc-notes exc-muted' }, ...info.study.notes.slice(-5).map((n) => h('div', {}, hhmm(n.at) + ' ' + (n.name || '') + ': ' + n.body))));
        }
        const msgs = h('div', { class: 'exc-msgs', 'aria-live': 'polite' },
          ...(info.messages.length ? info.messages.slice(-60).map((m) => h('div', { class: 'exc-msg', 'data-msg': m.id },
            h('b', {}, m.name || ''), ' ', h('span', { class: 'exc-muted' }, hhmm(m.at)), h('br'),
            m.type === 'voice' ? h('audio', { controls: true, preload: 'none', src: m.url }) : m.body)) : [h('span', { class: 'exc-muted' }, 'Sin mensajes.')]));
        body.appendChild(msgs);
        const ta = h('textarea', { rows: 2, maxlength: info.limits.text_max_chars, placeholder: 'Mensaje para todos', 'aria-label': 'Mensaje para todos' });
        ta.value = ui.draft;
        ta.addEventListener('input', () => { ui.draft = ta.value; });
        ta.addEventListener('keydown', (e) => {
          e.stopPropagation(); // los atajos del visor no deben capturar lo que se escribe
          if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            const v = ta.value;
            ui.draft = '';
            sendText(v);
          }
        });
        body.appendChild(ta);
        body.appendChild(h('div', { class: 'exc-row' },
          h('button', { onclick: () => { const v = ui.draft; ui.draft = ''; sendText(v); }, 'data-action': 'send' }, 'Enviar'),
          h('button', { class: rec.recorder ? 'exc-rec' : '', onclick: toggleRecording, 'data-action': 'voice' }, rec.recorder ? 'Detener y enviar nota de voz' : 'Grabar nota de voz')));
        setTimeout(() => { msgs.scrollTop = msgs.scrollHeight; }, 0);
      } else if (!ui.errorText) {
        body.appendChild(h('div', { class: 'exc-muted' }, 'Conectando con la sesión...'));
      }
      ui.el.replaceChildren(header, body);
      const ta = typing && ui.el.querySelector('textarea');
      if (ta) {
        ta.focus();
        ta.setSelectionRange(typing[0], typing[1]);
      }
    },
  };
  C.ui = ui;
  C.sendText = sendText;
  C.setMode = setMode;
  C.toggleRecording = toggleRecording;

  // Transporte de prueba (solo en 127.0.0.1 con collabtest=1): los mensajes quedan en C.outbox y una prueba
  // de punta a punta los pasa a la otra estación con C.receive. Sirve para probar la sincronización sin Reverb.
  if (TEST) {
    C.outbox = [];
    C.transport = { publish: (msg) => { C.outbox.push(JSON.stringify(msg)); } };
  } else {
    startServer();
  }

  C.internal = { captureLayout, captureView, viewportOfKey, gridEntries, serializeAnnotation, markUser: () => { userUntil = Date.now() + USER_MS; } };
})();
