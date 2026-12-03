/*
 * Visor de ExclieRAD: extensión propia de OHIF 3.9.2 que se carga en tiempo de ejecución.
 *
 * OHIF vive compilado en public/ohif (sin código fuente en el repo). En vez de reconstruirlo, este archivo
 * usa los puntos de extensión que el build ya trae:
 *  - window.config.extensions: una extensión más (comandos, paneles, protocolos de presentación);
 *  - window.config.modes: un envoltorio del modo «viewer» (@ohif/mode-longitudinal) que carga el modo original
 *    con loadModules, conserva todo lo suyo y le agrega botones, atajos, presets en español y paneles;
 *  - el acceso a Cornerstone3D va por el módulo utilitario de la extensión cornerstone de OHIF.
 * Se carga después de app-config.js (public/ohif/index.html). Documentación: docs/VISOR_LICITACION.md.
 *
 * Los paneles son DOM simple montado dentro del contenedor que pinta React (sin JSX ni compilación).
 */
(function () {
  'use strict';

  const cfg = window.config;
  if (!cfg) {
    return;
  }

  const EXT_ID = '@exclie/extension-visor';
  const S = { services: null, servicesManager: null, commandsManager: null, extensionManager: null, keyImages: new Map() };
  // Para pruebas en navegador y soporte: solo expone lo que la sesión ya tiene.
  window.__exclieVisor = S;

  // ── Utilidades ──────────────────────────────────────────────────────────────────────────────────────

  function libs() {
    const entry = S.extensionManager.getModuleEntry('@ohif/extension-cornerstone.utilityModule.common');
    return entry.exports.getCornerstoneLibraries();
  }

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
      } else if (k === 'style' && typeof v === 'object') {
        Object.assign(el.style, v);
      } else if (k in el && typeof v !== 'string') {
        el[k] = v;
      } else {
        el.setAttribute(k, v === true ? '' : v);
      }
    });
    children.flat().forEach((c) => {
      if (c === null || c === undefined || c === false) {
        return;
      }
      el.appendChild(c instanceof Node ? c : document.createTextNode(String(c)));
    });
    return el;
  }

  function notify(message, type) {
    try {
      S.services.uiNotificationService.show({ title: 'Visor', message, type: type || 'info', duration: 2500 });
    } catch (e) {
      console.info('[visor]', message);
    }
  }

  // ── Aviso de guardado fallido ───────────────────────────────────────────────────────────────────────
  // Las notificaciones de OHIF se van solas a los 2.5 s. Si guardar en el PACS falla, sale una caja propia que se
  // queda hasta que la persona la cierra (o hasta que esa misma acción se guarda bien). Español llano: la causa se
  // deduce del código HTTP y nunca se muestra el texto técnico del servidor o del validador, que va a la consola.
  const SAVE_NOTICE_ID = 'exclie-aviso-guardado';

  function saveErrorReason(err) {
    const status = err && typeof err.status === 'number' ? err.status : null;
    if (status === 401 || status === 419) {
      return 'Tu sesión terminó: vuelve a entrar y guarda otra vez.';
    }
    if (status === 403) {
      return 'Tu puesto no tiene permiso para guardar en el PACS.';
    }
    if (status === 404) {
      return 'No se encontró el estudio en el PACS.';
    }
    if (status === 422) {
      return 'El archivo que se arma para el PACS no pasó la revisión de formato.';
    }
    if (status === 413 || status === 429 || status === 507) {
      return 'Se llegó al límite de espacio para guardar desde el visor. Intenta más tarde.';
    }
    if (status === 503) {
      return 'El guardado en el PACS no está disponible en este servidor.';
    }
    if (status === 502 || status === 504) {
      return 'El PACS no aceptó el archivo o no respondió. Intenta de nuevo en unos minutos.';
    }
    if (status === null && err && /fetch|network|load failed/i.test(String(err.message || ''))) {
      return 'No hubo conexión con el servidor. Revisa la red e intenta otra vez.';
    }
    return 'Ocurrió un error inesperado.';
  }

  function showSaveError(action, title, keep, err) {
    console.error('[visor] ' + title, err);
    const old = document.getElementById(SAVE_NOTICE_ID);
    if (old) {
      old.remove();
    }
    const close = h('button', {
      type: 'button', 'aria-label': 'Cerrar el aviso',
      style: { marginTop: '6px', background: '#fef2f2', color: '#7f1d1d', border: '0', borderRadius: '4px', padding: '3px 10px', cursor: 'pointer', font: 'inherit', fontWeight: '600' },
    }, 'Cerrar');
    const box = h('div', {
      id: SAVE_NOTICE_ID, role: 'alert', 'aria-live': 'assertive', 'data-accion': action,
      style: {
        position: 'fixed', top: '60px', right: '16px', zIndex: '2147483000', maxWidth: '380px', background: '#7f1d1d',
        color: '#fef2f2', font: '13px/1.4 system-ui, sans-serif', padding: '10px 12px', borderRadius: '6px', boxShadow: '0 2px 10px rgba(0,0,0,.45)',
      },
    }, h('strong', { style: { display: 'block', marginBottom: '2px' } }, title),
    h('div', {}, saveErrorReason(err) + ' ' + keep + ' Si vuelve a pasar, avisa a soporte.'),
    close);
    close.addEventListener('click', () => box.remove());
    document.body.appendChild(box);
    return box;
  }

  function clearSaveError(action) {
    const box = document.getElementById(SAVE_NOTICE_ID);
    if (box && box.getAttribute('data-accion') === action) {
      box.remove();
    }
  }

  function activeViewport() {
    const { viewportGridService, cornerstoneViewportService } = S.services;
    const id = viewportGridService.getActiveViewportId();
    const vp = id ? cornerstoneViewportService.getCornerstoneViewport(id) : null;
    return { id, vp };
  }

  // Tipos de visor de Cornerstone3D: 'stack' (2D), 'orthographic' (MPR) y 'volume3d'.
  function isVolumeViewport(vp) {
    return !!vp && (vp.type === 'orthographic' || vp.type === 'volume3d');
  }

  function isStackViewport(vp) {
    return !!vp && vp.type === 'stack';
  }

  function fmt(n, d) {
    if (n === null || n === undefined || Number.isNaN(n)) {
      return '-';
    }
    return Number(n).toLocaleString('es-MX', { minimumFractionDigits: d ?? 1, maximumFractionDigits: d ?? 1 });
  }

  // Cookie XSRF-TOKEN de Laravel (no es httpOnly): va como cabecera en los POST del visor.
  function xsrf() {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
  }

  async function api(method, url, body) {
    const opts = { method, credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } };
    if (body !== undefined) {
      opts.headers['Content-Type'] = 'application/json';
      opts.headers['X-XSRF-TOKEN'] = xsrf();
      opts.body = JSON.stringify(body);
    }
    const r = await fetch(url, opts);
    const text = await r.text();
    let data = null;
    try {
      data = text ? JSON.parse(text) : null;
    } catch (e) {
      data = { message: text.slice(0, 200) };
    }
    if (!r.ok) {
      const err = new Error((data && (data.message || data.error)) || 'Error ' + r.status);
      err.status = r.status;
      throw err;
    }
    return data;
  }

  function download(blob, name) {
    const a = h('a', { href: URL.createObjectURL(blob), download: name });
    document.body.appendChild(a);
    a.click();
    setTimeout(() => {
      URL.revokeObjectURL(a.href);
      a.remove();
    }, 2000);
  }

  function currentStudyUIDs() {
    const p = new URLSearchParams(location.search);
    const v = p.get('StudyInstanceUIDs') || p.get('studyInstanceUIDs') || '';
    return v.split(',').map((s) => s.trim()).filter(Boolean);
  }

  function displaySetOfViewport(viewportId) {
    const { viewportGridService, displaySetService } = S.services;
    const uids = viewportGridService.getDisplaySetsUIDsForViewport(viewportId) || [];
    return uids.length ? displaySetService.getDisplaySetByUID(uids[0]) : null;
  }

  // ── Presets de ventana, etiquetas y atajos en español ───────────────────────────────────────────────

  const WL_PRESETS = {
    CT: [
      { description: 'Tejido blando', window: '400', level: '40' },
      { description: 'Pulmón', window: '1500', level: '-600' },
      { description: 'Mediastino', window: '350', level: '50' },
      { description: 'Hueso', window: '2500', level: '480' },
      { description: 'Hígado', window: '150', level: '90' },
      { description: 'Cerebro', window: '80', level: '40' },
      { description: 'Abdomen', window: '400', level: '50' },
      { description: 'Angio', window: '600', level: '170' },
      { description: 'Columna', window: '1800', level: '400' },
    ],
    PT: [
      { description: 'Predeterminado', window: '5', level: '2.5' },
      { description: 'SUV 0 a 3', window: '0', level: '3' },
      { description: 'SUV 0 a 5', window: '0', level: '5' },
      { description: 'SUV 0 a 10', window: '0', level: '10' },
    ],
  };

  const PREDEFINED_TEXTS = ['Nódulo', 'Masa', 'Quiste', 'Lesión', 'Calcificación', 'Derrame', 'Fractura', 'Ver informe',
    'Comparar con previo', 'Hallazgo incidental', 'Derecha', 'Izquierda'];

  function presetHotkeys() {
    return WL_PRESETS.CT.map((p, i) => ({
      commandName: 'setWindowLevel',
      commandOptions: { window: p.window, level: p.level },
      label: 'Ventana ' + (i + 1) + ': ' + p.description,
      keys: [String(i + 1)],
      isEditable: true,
    }));
  }

  function hotkeys() {
    return [
      { commandName: 'setToolActive', commandOptions: { toolName: 'Zoom' }, label: 'Zoom', keys: ['z'], isEditable: true },
      { commandName: 'scaleUpViewport', label: 'Acercar', keys: ['+'], isEditable: true },
      { commandName: 'scaleDownViewport', label: 'Alejar', keys: ['-'], isEditable: true },
      { commandName: 'fitViewportToWindow', label: 'Ajustar a la ventana', keys: ['='], isEditable: true },
      { commandName: 'rotateViewportCW', label: 'Girar a la derecha', keys: ['r'], isEditable: true },
      { commandName: 'rotateViewportCCW', label: 'Girar a la izquierda', keys: ['l'], isEditable: true },
      { commandName: 'flipViewportHorizontal', label: 'Espejo horizontal', keys: ['h'], isEditable: true },
      { commandName: 'flipViewportVertical', label: 'Espejo vertical', keys: ['v'], isEditable: true },
      { commandName: 'toggleCine', label: 'Cine', keys: ['c'] },
      { commandName: 'exclieCinePlayPause', label: 'Cine: reproducir o pausar', keys: ['p'], isEditable: true },
      { commandName: 'exclieCineSpeed', commandOptions: { delta: 5 }, label: 'Cine: más rápido', keys: [']'], isEditable: true },
      { commandName: 'exclieCineSpeed', commandOptions: { delta: -5 }, label: 'Cine: más lento', keys: ['['], isEditable: true },
      { commandName: 'invertViewport', label: 'Invertir', keys: ['i'], isEditable: true },
      { commandName: 'incrementActiveViewport', label: 'Siguiente visor', keys: ['right'], isEditable: true },
      { commandName: 'decrementActiveViewport', label: 'Visor anterior', keys: ['left'], isEditable: true },
      { commandName: 'updateViewportDisplaySet', commandOptions: { direction: -1 }, label: 'Serie anterior', keys: ['pageup'], isEditable: true },
      { commandName: 'updateViewportDisplaySet', commandOptions: { direction: 1 }, label: 'Serie siguiente', keys: ['pagedown'], isEditable: true },
      { commandName: 'nextStage', context: 'DEFAULT', label: 'Siguiente etapa del protocolo', keys: ['.'], isEditable: true },
      { commandName: 'previousStage', context: 'DEFAULT', label: 'Etapa anterior del protocolo', keys: [','], isEditable: true },
      { commandName: 'nextImage', label: 'Imagen siguiente', keys: ['down'], isEditable: true },
      { commandName: 'previousImage', label: 'Imagen anterior', keys: ['up'], isEditable: true },
      { commandName: 'firstImage', label: 'Primera imagen', keys: ['home'], isEditable: true },
      { commandName: 'lastImage', label: 'Última imagen', keys: ['end'], isEditable: true },
      { commandName: 'resetViewport', label: 'Restablecer', keys: ['space'], isEditable: true },
      { commandName: 'cancelMeasurement', label: 'Cancelar medición', keys: ['esc'] },
      { commandName: 'exclieReconstruction', commandOptions: { mode: 'MPR' }, label: 'MPR en 3 planos', keys: ['m'], isEditable: true },
      { commandName: 'exclieReconstruction', commandOptions: { mode: 'MIP' }, label: 'MIP', keys: ['x'], isEditable: true },
      { commandName: 'exclieReconstruction', commandOptions: { mode: 'MINIP' }, label: 'MinIP', keys: ['n'], isEditable: true },
      { commandName: 'exclieToggleKeyImage', label: 'Marcar imagen clave', keys: ['k'], isEditable: true },
      ...presetHotkeys(),
    ];
  }

  // ── Reconstrucción: MPR, 3D, MIP/MinIP, grosor, recorte ─────────────────────────────────────────────

  const BLEND = { NORMAL: 'COMPOSITE', MIP: 'MAXIMUM_INTENSITY_BLEND', MINIP: 'MINIMUM_INTENSITY_BLEND', AVG: 'AVERAGE_INTENSITY_BLEND' };
  const recon = { mode: 'NORMAL', thickness: 10 };

  function protocolId() {
    try {
      return S.services.hangingProtocolService.getActiveProtocol().protocol.id;
    } catch (e) {
      return null;
    }
  }

  function setProtocol(id) {
    return S.commandsManager.runCommand('setHangingProtocol', { protocolId: id });
  }

  function volumeViewports() {
    const { cornerstoneViewportService } = S.services;
    const re = cornerstoneViewportService.getRenderingEngine();
    return re ? re.getViewports().filter((vp) => isVolumeViewport(vp) && vp.type !== 'volume3d') : [];
  }

  async function waitFor(fn, ms) {
    const t0 = Date.now();
    while (Date.now() - t0 < (ms || 15000)) {
      const v = fn();
      if (v) {
        return v;
      }
      await new Promise((r) => setTimeout(r, 200));
    }
    return null;
  }

  function applyBlend(mode, thickness) {
    const { cornerstone } = libs();
    const blend = cornerstone.Enums.BlendModes[BLEND[mode] || BLEND.NORMAL];
    const vps = volumeViewports();
    vps.forEach((vp) => {
      vp.setBlendMode(blend);
      vp.setSlabThickness(mode === 'NORMAL' ? 0.1 : Math.max(0.5, Number(thickness) || 10));
      vp.render();
    });
    return vps.length;
  }

  async function reconstruction({ mode, thickness }) {
    if (thickness !== undefined) {
      recon.thickness = Number(thickness);
    }
    if (mode === 'MPR' || mode === '3D' || mode === 'MPR3D') {
      const target = { MPR: 'mpr', '3D': 'only3D', MPR3D: 'mprAnd3DVolumeViewport' }[mode];
      if (setProtocol(target) === false) {
        notify('Esta serie no admite reconstrucción (se necesita una serie volumétrica).', 'warning');
        return;
      }
      if (mode !== 'MPR') {
        // Volumen 3D con el preset de hueso de Cornerstone, visto de frente y un poco desde arriba.
        const re = S.services.cornerstoneViewportService.getRenderingEngine();
        const vp3 = await waitFor(() => re && re.getViewports().find((v) => v.type === 'volume3d' && v.getActors().length), 20000);
        if (vp3) {
          vp3.setProperties({ preset: 'CT-Bone' });
          const cam = vp3.getCamera();
          const f = cam.focalPoint;
          vp3.setCamera({ viewUp: [0, 0, 1], focalPoint: f, position: [f[0] + 350, f[1] - 550, f[2] + 250] });
          vp3.render();
        }
      }
      S.refreshPanels();
      return;
    }
    recon.mode = mode;
    if (!volumeViewports().length) {
      setProtocol('mpr');
      await waitFor(() => volumeViewports().every((vp) => vp.getActors().length) && volumeViewports().length, 20000);
    }
    const n = applyBlend(mode, recon.thickness);
    const label = { NORMAL: 'Corte normal', MIP: 'MIP', MINIP: 'MinIP', AVG: 'Proyección promedio' }[mode] || mode;
    notify(n ? (mode === 'NORMAL' ? label : label + ' con grosor de ' + recon.thickness + ' mm') : 'Abre una serie volumétrica en MPR.', n ? 'info' : 'warning');
    S.refreshPanels();
  }

  // Recorte del volumen 3D con 6 planos (cubo de corte). vtk.js acepta cualquier objeto con la interfaz de vtkPlane.
  // Plano oblicuo del visor MPR activo: giro alrededor del eje vertical de la vista, inclinación alrededor del eje
  // horizontal (los dos mueven el vector normal del plano) y desplazamiento a lo largo de la normal, en mm.
  const oblique = { yaw: 0, pitch: 0, offset: 0 };
  const baseCams = {};

  function rotate(v, axis, deg) {
    const a = (deg * Math.PI) / 180;
    const [x, y, z] = axis;
    const n = Math.hypot(x, y, z) || 1;
    const k = [x / n, y / n, z / n];
    const c = Math.cos(a);
    const s = Math.sin(a);
    const d = k[0] * v[0] + k[1] * v[1] + k[2] * v[2];
    const cr = [k[1] * v[2] - k[2] * v[1], k[2] * v[0] - k[0] * v[2], k[0] * v[1] - k[1] * v[0]];
    return [0, 1, 2].map((i) => v[i] * c + cr[i] * s + k[i] * d * (1 - c));
  }

  function obliqueCamera(vp, offsetExtra) {
    const b = baseCams[vp.id];
    const up = b.viewUp;
    const right = [up[1] * b.viewPlaneNormal[2] - up[2] * b.viewPlaneNormal[1], up[2] * b.viewPlaneNormal[0] - up[0] * b.viewPlaneNormal[2], up[0] * b.viewPlaneNormal[1] - up[1] * b.viewPlaneNormal[0]];
    const n1 = rotate(b.viewPlaneNormal, up, oblique.yaw);
    const r1 = rotate(right, up, oblique.yaw);
    const normal = rotate(n1, r1, oblique.pitch);
    const viewUp = rotate(up, r1, oblique.pitch);
    const off = oblique.offset + (offsetExtra || 0);
    const focalPoint = [0, 1, 2].map((i) => b.focalPoint[i] + normal[i] * off);
    const dist = Math.hypot(...[0, 1, 2].map((i) => b.position[i] - b.focalPoint[i])) || 500;
    return { viewPlaneNormal: normal, viewUp, focalPoint, position: [0, 1, 2].map((i) => focalPoint[i] + normal[i] * dist), parallelScale: b.parallelScale };
  }

  function applyOblique() {
    const { vp } = activeViewport();
    if (!vp || vp.type !== 'orthographic') {
      notify('Elige uno de los visores del MPR.', 'warning');
      return null;
    }
    if (!baseCams[vp.id]) {
      baseCams[vp.id] = vp.getCamera();
    }
    vp.setCamera(obliqueCamera(vp));
    vp.render();
    return vp.getCamera().viewPlaneNormal;
  }

  function resetOblique() {
    Object.assign(oblique, { yaw: 0, pitch: 0, offset: 0 });
    const { vp } = activeViewport();
    if (vp && baseCams[vp.id]) {
      vp.setCamera(baseCams[vp.id]);
      vp.render();
      delete baseCams[vp.id];
    }
    S.refreshPanels();
  }

  // Serie reformateada: N cortes del plano del visor MPR activo, separados S mm, guardados como capturas
  // secundarias en el estudio (con el grosor y la proyección que tenga el visor).
  async function reformatSeries({ count, spacing }) {
    const { vp } = activeViewport();
    if (!vp || vp.type !== 'orthographic') {
      notify('Elige uno de los visores del MPR.', 'warning');
      return null;
    }
    const n = Math.max(1, Math.min(200, Number(count) || 10));
    const step = Math.max(0.1, Number(spacing) || 2);
    const start = vp.getCamera();
    if (!baseCams[vp.id]) {
      baseCams[vp.id] = start;
    }
    const images = [];
    for (let k = 0; k < n; k++) {
      images.push(sampleSlice(vp, obliqueCamera(vp, (k - (n - 1) / 2) * step)));
    }
    vp.setCamera(start);
    vp.render();
    const res = await api('POST', '/api/viewer/secondary-captures', {
      study_uid: currentStudyUIDs()[0],
      kind: 'reformat',
      description: ('REFORMATEO ' + n + ' X ' + step + ' MM').slice(0, 64),
      images,
    });
    S.lastReformat = res;
    notify('Serie reformateada guardada: ' + res.images + ' imágenes');
    return res;
  }

  // Corte del volumen en el plano de una cámara: muestreo trilineal de los valores reales (UH en TC), con la
  // ventana del visor, a la resolución más fina del volumen. No depende de lo que pinte la pantalla.
  function sampleSlice(vp, cam) {
    const { cornerstone } = libs();
    const vol = cornerstone.cache.getVolume(vp.getVolumeId ? vp.getVolumeId() : vp.getAllVolumeIds()[0]);
    // Esta versión de Cornerstone guarda los vóxeles en el voxelManager; versiones previas, en getScalarData().
    const data = vol.voxelManager && vol.voxelManager.getCompleteScalarDataArray ? vol.voxelManager.getCompleteScalarDataArray() : vol.getScalarData();
    const [dx, dy, dz] = vol.dimensions;
    const sp = Math.min(...vol.spacing);
    const d = vol.direction;
    const dirs = [[d[0], d[1], d[2]], [d[3], d[4], d[5]], [d[6], d[7], d[8]]];
    const n = cam.viewPlaneNormal;
    const up = cam.viewUp;
    const right = [up[1] * n[2] - up[2] * n[1], up[2] * n[0] - up[0] * n[2], up[0] * n[1] - up[1] * n[0]];
    const extent = Math.hypot(dx * vol.spacing[0], dy * vol.spacing[1], dz * vol.spacing[2]);
    const size = Math.min(1024, Math.ceil(extent / sp));
    const { lower, upper } = (vp.getProperties() || {}).voiRange || { lower: -160, upper: 240 };
    const canvas = h('canvas', { width: size, height: size });
    const ctx = canvas.getContext('2d');
    const img = ctx.createImageData(size, size);
    const at = (i, j, k) => data[i + dx * (j + dy * k)];
    for (let row = 0; row < size; row++) {
      for (let col = 0; col < size; col++) {
        const u = (col - size / 2) * sp;
        const v = (size / 2 - row) * sp;
        const p = [0, 1, 2].map((q) => cam.focalPoint[q] + right[q] * u + up[q] * v);
        const rel = [0, 1, 2].map((q) => p[q] - vol.origin[q]);
        const fi = (rel[0] * dirs[0][0] + rel[1] * dirs[0][1] + rel[2] * dirs[0][2]) / vol.spacing[0];
        const fj = (rel[0] * dirs[1][0] + rel[1] * dirs[1][1] + rel[2] * dirs[1][2]) / vol.spacing[1];
        const fk = (rel[0] * dirs[2][0] + rel[1] * dirs[2][1] + rel[2] * dirs[2][2]) / vol.spacing[2];
        let val = null;
        if (fi >= 0 && fj >= 0 && fk >= 0 && fi <= dx - 1 && fj <= dy - 1 && fk <= dz - 1) {
          const i0 = Math.floor(fi);
          const j0 = Math.floor(fj);
          const k0 = Math.floor(fk);
          const i1 = Math.min(i0 + 1, dx - 1);
          const j1 = Math.min(j0 + 1, dy - 1);
          const k1 = Math.min(k0 + 1, dz - 1);
          const ti = fi - i0;
          const tj = fj - j0;
          const tk = fk - k0;
          const c00 = at(i0, j0, k0) * (1 - ti) + at(i1, j0, k0) * ti;
          const c10 = at(i0, j1, k0) * (1 - ti) + at(i1, j1, k0) * ti;
          const c01 = at(i0, j0, k1) * (1 - ti) + at(i1, j0, k1) * ti;
          const c11 = at(i0, j1, k1) * (1 - ti) + at(i1, j1, k1) * ti;
          val = (c00 * (1 - tj) + c10 * tj) * (1 - tk) + (c01 * (1 - tj) + c11 * tj) * tk;
        }
        const g = val === null ? 0 : Math.max(0, Math.min(255, ((val - lower) / (upper - lower)) * 255));
        const o = (row * size + col) * 4;
        img.data[o] = img.data[o + 1] = img.data[o + 2] = g;
        img.data[o + 3] = 255;
      }
    }
    ctx.putImageData(img, 0, 0);
    return canvas.toDataURL('image/png');
  }

  async function uploadDigitized(file) {
    if (!file || !/^image\/(jpeg|png)$/.test(file.type)) {
      notify('Elige una imagen JPG o PNG.', 'warning');
      return null;
    }
    const url = await new Promise((r) => {
      const fr = new FileReader();
      fr.onload = () => r(fr.result);
      fr.readAsDataURL(file);
    });
    const res = await api('POST', '/api/viewer/secondary-captures', { study_uid: currentStudyUIDs()[0], kind: 'digitized', description: 'IMAGEN DIGITALIZADA', images: [url] });
    notify('Imagen agregada al estudio como DICOM. Ábrela y calíbrala con una línea de longitud conocida.');
    return res;
  }

  const crop = { x0: 0, x1: 100, y0: 0, y1: 100, z0: 0, z1: 100 };

  function plane(origin, normal) {
    return { isA: (n) => n === 'vtkPlane', getOrigin: () => origin, getNormal: () => normal, getMTime: () => 0 };
  }

  function applyCrop() {
    const { cornerstoneViewportService } = S.services;
    const re = cornerstoneViewportService.getRenderingEngine();
    const vps = re ? re.getViewports().filter((vp) => vp.type === 'volume3d') : [];
    vps.forEach((vp) => {
      vp.getActors().forEach(({ actor }) => {
        const mapper = actor.getMapper();
        const b = actor.getBounds();
        const at = (lo, hi, pct) => lo + ((hi - lo) * pct) / 100;
        mapper.removeAllClippingPlanes();
        mapper.addClippingPlane(plane([at(b[0], b[1], crop.x0), 0, 0], [1, 0, 0]));
        mapper.addClippingPlane(plane([at(b[0], b[1], crop.x1), 0, 0], [-1, 0, 0]));
        mapper.addClippingPlane(plane([0, at(b[2], b[3], crop.y0), 0], [0, 1, 0]));
        mapper.addClippingPlane(plane([0, at(b[2], b[3], crop.y1), 0], [0, -1, 0]));
        mapper.addClippingPlane(plane([0, 0, at(b[4], b[5], crop.z0)], [0, 0, 1]));
        mapper.addClippingPlane(plane([0, 0, at(b[4], b[5], crop.z1)], [0, 0, -1]));
      });
      vp.render();
    });
    return vps.length;
  }

  // ── Cine ─────────────────────────────────────────────────────────────────────────────────────────────

  function cineSpeed({ delta }) {
    const { cineService } = S.services;
    const { id } = activeViewport();
    if (!id) {
      return;
    }
    const st = cineService.getState();
    const cine = (st.cines && st.cines[id]) || {};
    const fps = Math.min(90, Math.max(1, (Number(cine.frameRate) || 24) + Number(delta || 0)));
    if (!st.isCineEnabled) {
      cineService.setIsCineEnabled(true);
    }
    cineService.setCine({ id, frameRate: fps, isPlaying: !!cine.isPlaying });
    notify('Cine: ' + fps + ' cuadros por segundo');
    S.refreshPanels();
  }

  function cinePlayPause() {
    const { cineService } = S.services;
    const { id } = activeViewport();
    if (!id) {
      return;
    }
    const st = cineService.getState();
    if (!st.isCineEnabled) {
      cineService.setIsCineEnabled(true);
    }
    const cine = (st.cines && st.cines[id]) || {};
    cineService.setCine({ id, frameRate: Number(cine.frameRate) || 24, isPlaying: !cine.isPlaying });
    S.refreshPanels();
  }

  // ── Captura del visor (imagen con anotaciones) ──────────────────────────────────────────────────────

  // Imagen de una serie 2D pintada desde sus píxeles con la ventana del visor (gris o color). No depende de leer
  // el lienzo de la pantalla, que algunos navegadores entregan vacío si la GPU ya lo descartó.
  function imageToCanvas(imageId, voiRange, invert) {
    const { cornerstone } = libs();
    const img = cornerstone.cache.getImage(imageId);
    if (!img) {
      return null;
    }
    const px = img.getPixelData();
    const w = img.columns;
    const hgt = img.rows;
    const out = h('canvas', { width: w, height: hgt });
    const ctx = out.getContext('2d');
    const data = ctx.createImageData(w, hgt);
    const n = w * hgt;
    if (img.color || px.length >= n * 3) {
      const comps = px.length >= n * 4 ? 4 : 3;
      for (let i = 0; i < n; i++) {
        data.data[i * 4] = px[i * comps];
        data.data[i * 4 + 1] = px[i * comps + 1];
        data.data[i * 4 + 2] = px[i * comps + 2];
        data.data[i * 4 + 3] = 255;
      }
    } else {
      const scaled = img.preScale && img.preScale.scaled;
      const slope = img.slope || 1;
      const intercept = img.intercept || 0;
      const lower = voiRange ? voiRange.lower : img.minPixelValue;
      const upper = voiRange ? voiRange.upper : img.maxPixelValue;
      const span = upper - lower || 1;
      for (let i = 0; i < n; i++) {
        const v = scaled ? px[i] : px[i] * slope + intercept;
        let g = Math.max(0, Math.min(255, ((v - lower) / span) * 255));
        if (invert) {
          g = 255 - g;
        }
        data.data[i * 4] = data.data[i * 4 + 1] = data.data[i * 4 + 2] = g;
        data.data[i * 4 + 3] = 255;
      }
    }
    ctx.putImageData(data, 0, 0);
    return out;
  }

  function isBlank(canvas) {
    const t = h('canvas', { width: 64, height: 64 });
    const x = t.getContext('2d');
    x.drawImage(canvas, 0, 0, 64, 64);
    const d = x.getImageData(0, 0, 64, 64).data;
    for (let i = 0; i < d.length; i += 4) {
      if (d[i] || d[i + 1] || d[i + 2]) {
        return false;
      }
    }
    return true;
  }

  async function captureViewport(vp) {
    let src = vp.getCanvas();
    // Si el lienzo llega vacío, la imagen se pinta desde sus píxeles (sin el zoom ni el desplazamiento de la pantalla).
    if (isStackViewport(vp) && isBlank(src)) {
      const pr = vp.getProperties ? vp.getProperties() : {};
      src = imageToCanvas(vp.getCurrentImageId(), pr.voiRange, pr.invert) || src;
    }
    const out = h('canvas', { width: src.width, height: src.height });
    const ctx = out.getContext('2d');
    ctx.drawImage(src, 0, 0);
    const svg = vp.element.querySelector('svg.svg-layer') || vp.element.querySelector('svg');
    if (svg) {
      const clone = svg.cloneNode(true);
      clone.setAttribute('xmlns', 'http://www.w3.org/2000/svg');
      clone.setAttribute('width', src.width);
      clone.setAttribute('height', src.height);
      const rect = svg.getBoundingClientRect();
      clone.setAttribute('viewBox', '0 0 ' + rect.width + ' ' + rect.height);
      const url = URL.createObjectURL(new Blob([new XMLSerializer().serializeToString(clone)], { type: 'image/svg+xml' }));
      await new Promise((resolve) => {
        const img = new Image();
        img.onload = () => {
          ctx.drawImage(img, 0, 0, src.width, src.height);
          resolve();
        };
        img.onerror = resolve;
        img.src = url;
      });
      URL.revokeObjectURL(url);
    }
    return out;
  }

  // Exporta a video WebM lo que se reproduce en el visor activo (serie o multicuadro), cuadro por cuadro.
  async function exportVideo({ fps } = {}) {
    const { vp } = activeViewport();
    if (!isStackViewport(vp)) {
      notify('Abre una serie o un multicuadro en vista 2D para exportar video.', 'warning');
      return null;
    }
    const ids = vp.getImageIds();
    if (ids.length < 2) {
      notify('La serie tiene una sola imagen.', 'warning');
      return null;
    }
    const rate = Number(fps) || Number(((S.services.cineService.getState().cines || {})[activeViewport().id] || {}).frameRate) || 15;
    const { cornerstone } = libs();
    const firstImg = cornerstone.cache.getImage(vp.getCurrentImageId());
    const first = firstImg ? { width: firstImg.columns, height: firstImg.rows } : vp.getCanvas();
    const off = h('canvas', { width: first.width + (first.width % 2), height: first.height + (first.height % 2) });
    const ctx = off.getContext('2d');
    const stream = off.captureStream(0);
    const track = stream.getVideoTracks()[0];
    const mime = ['video/webm;codecs=vp9', 'video/webm;codecs=vp8', 'video/webm'].find((m) => window.MediaRecorder && MediaRecorder.isTypeSupported(m));
    if (!mime) {
      notify('Este navegador no puede grabar video.', 'error');
      return null;
    }
    const chunks = [];
    const rec = new MediaRecorder(stream, { mimeType: mime, videoBitsPerSecond: 4000000 });
    rec.ondataavailable = (e) => e.data.size && chunks.push(e.data);
    const done = new Promise((r) => (rec.onstop = r));
    const start = vp.getCurrentImageIdIndex();
    const means = [];
    rec.start();
    for (let i = 0; i < ids.length; i++) {
      await vp.setImageIdIndex(i);
      vp.render();
      await new Promise((r) => setTimeout(r, 1000 / rate));
      const pr = vp.getProperties ? vp.getProperties() : {};
      const frame = imageToCanvas(ids[i], pr.voiRange, pr.invert) || (await captureViewport(vp));
      ctx.fillStyle = '#000';
      ctx.fillRect(0, 0, off.width, off.height);
      ctx.drawImage(frame, 0, 0, off.width, off.height);
      if (i === 0 || i === Math.floor(ids.length / 2)) {
        // Control de calidad: brillo medio del cuadro grabado (un cuadro negro delata una captura fallida).
        const d = ctx.getImageData(0, 0, off.width, off.height).data;
        let sum = 0;
        for (let q = 0; q < d.length; q += 16) {
          sum += d[q];
        }
        means.push(Number((sum / (d.length / 16)).toFixed(1)));
      }
      if (track.requestFrame) {
        track.requestFrame();
      }
    }
    await new Promise((r) => setTimeout(r, 1000 / rate));
    rec.stop();
    await done;
    await vp.setImageIdIndex(start);
    const blob = new Blob(chunks, { type: 'video/webm' });
    download(blob, 'serie-' + ids.length + '-cuadros.webm');
    S.lastVideo = { size: blob.size, frames: ids.length, fps: rate, mime, width: off.width, height: off.height, frameMeans: means };
    S.lastVideoBlob = blob;
    notify('Video exportado: ' + ids.length + ' cuadros a ' + rate + ' cps');
    return S.lastVideo;
  }

  // Descarga el archivo original (DICOM tal cual está en el PACS) de la imagen activa, con bitácora en el servidor.
  async function downloadOriginal() {
    const { id, vp } = activeViewport();
    const videoEl = vp && vp.element && vp.element.querySelector('video');
    const ds = displaySetOfViewport(id);
    let inst = null;
    if (isStackViewport(vp)) {
      const imageId = vp.getCurrentImageId();
      const { cornerstone } = libs();
      const gen = cornerstone.metaData.get('generalImageModule', imageId) || {};
      const sop = cornerstone.metaData.get('sopCommonModule', imageId) || {};
      const ser = cornerstone.metaData.get('generalSeriesModule', imageId) || {};
      inst = { study: ser.studyInstanceUID, series: ser.seriesInstanceUID, sop: sop.sopInstanceUID || gen.sopInstanceUID };
    } else if (ds && ds.instances && ds.instances[0]) {
      const i0 = ds.instances[0];
      inst = { study: i0.StudyInstanceUID, series: i0.SeriesInstanceUID, sop: i0.SOPInstanceUID };
    }
    if (!inst || !inst.sop) {
      notify('No hay una imagen activa para descargar.', 'warning');
      return null;
    }
    const url = '/api/viewer/original/' + [inst.study, inst.series, inst.sop].map(encodeURIComponent).join('/');
    const r = await fetch(url, { credentials: 'same-origin' });
    if (!r.ok) {
      notify('No se pudo descargar el original (' + r.status + ').', 'error');
      return null;
    }
    const blob = await r.blob();
    download(blob, inst.sop + '.dcm');
    if (videoEl && videoEl.src) {
      notify('Video DICOM descargado en su formato original.');
    }
    return { size: blob.size, type: r.headers.get('content-type') };
  }

  // ── Anotaciones: estilo, textos predefinidos, estadística, propagación y VOI ────────────────────────

  const ROI_TOOLS = ['EllipticalROI', 'RectangleROI', 'CircleROI', 'PlanarFreehandROI', 'SplineROI', 'LivewireContour'];
  const STYLE_DEFAULT = { color: '#ffff00', lineWidth: 1, fontSize: 14, fontFamily: 'Helvetica Neue, Helvetica, Arial, sans-serif', textOnly: false };
  const FONTS = [
    ['Helvetica Neue, Helvetica, Arial, sans-serif', 'Sans'],
    ['Georgia, Times New Roman, serif', 'Serif'],
    ['Menlo, Consolas, monospace', 'Monoespaciada'],
    ['Arial Black, Arial, sans-serif', 'Negrita'],
  ];

  function allAnnotations() {
    const { cornerstoneTools } = libs();
    const st = cornerstoneTools.annotation.state;
    return (st.getAllAnnotations ? st.getAllAnnotations() : []).filter((a) => a && a.metadata && a.data);
  }

  function selectedAnnotation() {
    const { cornerstoneTools } = libs();
    // Cornerstone devuelve los UID de las anotaciones seleccionadas, no las anotaciones.
    const sel = cornerstoneTools.annotation.selection.getAnnotationsSelected() || [];
    const last = sel[sel.length - 1];
    if (!last) {
      return null;
    }
    const ann = typeof last === 'string' ? cornerstoneTools.annotation.state.getAnnotation(last) : last;
    return ann && ann.data ? ann : null;
  }

  function hexToRgb(hex) {
    const n = parseInt(hex.replace('#', ''), 16);
    return 'rgb(' + ((n >> 16) & 255) + ', ' + ((n >> 8) & 255) + ', ' + (n & 255) + ')';
  }

  function rgbToHex(rgb) {
    const m = String(rgb || '').match(/(\d+)\D+(\d+)\D+(\d+)/);
    if (!m) {
      return STYLE_DEFAULT.color;
    }
    return '#' + [m[1], m[2], m[3]].map((v) => Number(v).toString(16).padStart(2, '0')).join('');
  }

  // Estilo propio de cada anotación (Cornerstone: annotation.config.style). Se guarda también en data.exclieStyle
  // para que viaje al estado de presentación (GSPS).
  function setAnnotationStyle(ann, style, fromRemote) {
    const { cornerstoneTools } = libs();
    const s = Object.assign({}, STYLE_DEFAULT, ann.data.exclieStyle || {}, style || {});
    ann.data.exclieStyle = s;
    const color = hexToRgb(s.color);
    cornerstoneTools.annotation.config.style.setAnnotationStyles(ann.annotationUID, {
      color: s.textOnly ? 'rgba(0, 0, 0, 0)' : color,
      colorHighlighted: s.textOnly ? 'rgba(0, 0, 0, 0)' : color,
      colorSelected: s.textOnly ? 'rgba(0, 0, 0, 0)' : color,
      lineWidth: String(s.lineWidth),
      textBoxColor: color,
      textBoxColorHighlighted: color,
      textBoxColorSelected: color,
      textBoxFontSize: s.fontSize + 'px',
      textBoxFontFamily: s.fontFamily,
      textBoxLinkLineWidth: s.textOnly ? '0' : '1',
    });
    renderAll();
    // Colaboración en tiempo real (colaboracion.js): el cambio de estilo también se comparte.
    if (!fromRemote && S.onAnnotationStyle) {
      S.onAnnotationStyle(ann);
    }
  }
  S.setAnnotationStyle = setAnnotationStyle;

  function renderAll() {
    const { cornerstoneViewportService } = S.services;
    const re = cornerstoneViewportService.getRenderingEngine();
    if (re) {
      re.render();
    }
  }

  function imagePlane(imageId) {
    const { cornerstone } = libs();
    return cornerstone.metaData.get('imagePlaneModule', imageId) || {};
  }

  function calibrationScale(imageId) {
    const { cornerstone } = libs();
    const img = cornerstone.cache.getImage(imageId);
    const c = img && img.calibration;
    return c && c.scale ? Number(c.scale) : 1;
  }

  // Puntos del contorno de una ROI en coordenadas de imagen (columna, fila) y la prueba de pertenencia.
  function roiGeometry(ann) {
    const { cornerstone } = libs();
    const imageId = ann.metadata.referencedImageId;
    if (!imageId) {
      return null;
    }
    const toImg = (p) => cornerstone.utilities.worldToImageCoords(imageId, p);
    const dist = (a, b) => Math.hypot(a[0] - b[0], a[1] - b[1], a[2] - b[2]);
    const tool = ann.metadata.toolName;
    const pts = (ann.data.handles && ann.data.handles.points) || [];
    const scale = calibrationScale(imageId);
    if (tool === 'EllipticalROI' && pts.length >= 4) {
      const [bottom, top, left, right] = pts.map(toImg);
      const c = [(top[0] + bottom[0]) / 2, (top[1] + bottom[1]) / 2];
      const v1 = [(top[0] - bottom[0]) / 2, (top[1] - bottom[1]) / 2];
      const v2 = [(right[0] - left[0]) / 2, (right[1] - left[1]) / 2];
      const l1 = Math.hypot(v1[0], v1[1]) || 1e-6;
      const l2 = Math.hypot(v2[0], v2[1]) || 1e-6;
      const a = dist(pts[0], pts[1]) / 2 / scale;
      const b = dist(pts[2], pts[3]) / 2 / scale;
      const perim = Math.PI * (3 * (a + b) - Math.sqrt((3 * a + b) * (a + 3 * b)));
      return {
        imageId,
        bbox: [c[0] - Math.max(l1, l2), c[1] - Math.max(l1, l2), c[0] + Math.max(l1, l2), c[1] + Math.max(l1, l2)],
        inside: (x, y) => {
          const d = [x - c[0], y - c[1]];
          const p1 = (d[0] * v1[0] + d[1] * v1[1]) / l1 / l1;
          const p2 = (d[0] * v2[0] + d[1] * v2[1]) / l2 / l2;
          return p1 * p1 + p2 * p2 <= 1;
        },
        area: Math.PI * a * b,
        perimeter: perim,
      };
    }
    if (tool === 'CircleROI' && pts.length >= 2) {
      const [c, e] = pts.map(toImg);
      const rpx = Math.hypot(e[0] - c[0], e[1] - c[1]);
      const r = dist(pts[0], pts[1]) / scale;
      return {
        imageId,
        bbox: [c[0] - rpx, c[1] - rpx, c[0] + rpx, c[1] + rpx],
        inside: (x, y) => Math.hypot(x - c[0], y - c[1]) <= rpx,
        area: Math.PI * r * r,
        perimeter: 2 * Math.PI * r,
      };
    }
    let polyWorld = null;
    if (tool === 'RectangleROI' && pts.length >= 4) {
      polyWorld = [pts[0], pts[1], pts[3], pts[2]];
    } else if (ann.data.contour && ann.data.contour.polyline && ann.data.contour.polyline.length > 2) {
      polyWorld = ann.data.contour.polyline;
    } else if (ann.data.polyline && ann.data.polyline.length > 2) {
      polyWorld = ann.data.polyline;
    }
    if (!polyWorld) {
      return null;
    }
    const poly = polyWorld.map(toImg);
    const plane = imagePlane(imageId);
    const sx = (plane.columnPixelSpacing || 1) / scale;
    const sy = (plane.rowPixelSpacing || 1) / scale;
    let area = 0;
    let perim = 0;
    for (let i = 0; i < poly.length; i++) {
      const p = poly[i];
      const q = poly[(i + 1) % poly.length];
      area += p[0] * q[1] - q[0] * p[1];
      perim += Math.hypot((q[0] - p[0]) * sx, (q[1] - p[1]) * sy);
    }
    const xs = poly.map((p) => p[0]);
    const ys = poly.map((p) => p[1]);
    return {
      imageId,
      bbox: [Math.min(...xs), Math.min(...ys), Math.max(...xs), Math.max(...ys)],
      inside: (x, y) => {
        let ins = false;
        for (let i = 0, j = poly.length - 1; i < poly.length; j = i++) {
          const [xi, yi] = poly[i];
          const [xj, yj] = poly[j];
          if (yi > y !== yj > y && x < ((xj - xi) * (y - yi)) / (yj - yi + 1e-12) + xi) {
            ins = !ins;
          }
        }
        return ins;
      },
      area: (Math.abs(area) / 2) * sx * sy,
      perimeter: perim,
    };
  }

  // Estadística de una ROI sobre los valores de la modalidad (UH en TC). Masa estimada solo en TC:
  // densidad = 1 + UH/1000 g/cm³ por vóxel (área del píxel por espesor de corte).
  function roiStats(ann) {
    const g = roiGeometry(ann);
    if (!g) {
      return null;
    }
    const { cornerstone } = libs();
    const img = cornerstone.cache.getImage(g.imageId);
    if (!img) {
      return Object.assign({ pending: true }, g);
    }
    const px = img.getPixelData();
    const cols = img.columns;
    const rows = img.rows;
    const scaled = img.preScale && img.preScale.scaled;
    const slope = img.slope || 1;
    const intercept = img.intercept || 0;
    const modality = (cornerstone.metaData.get('generalSeriesModule', g.imageId) || {}).modality || '';
    const plane = imagePlane(g.imageId);
    const thick = Number(plane.sliceThickness) || Number((cornerstone.metaData.get('imagePlaneModule', g.imageId) || {}).sliceThickness) || 1;
    const scale = calibrationScale(g.imageId);
    const pxArea = ((plane.columnPixelSpacing || 1) * (plane.rowPixelSpacing || 1)) / scale / scale;
    let n = 0;
    let sum = 0;
    let sum2 = 0;
    let min = Infinity;
    let max = -Infinity;
    let mass = 0;
    const x0 = Math.max(0, Math.floor(g.bbox[0]));
    const y0 = Math.max(0, Math.floor(g.bbox[1]));
    const x1 = Math.min(cols - 1, Math.ceil(g.bbox[2]));
    const y1 = Math.min(rows - 1, Math.ceil(g.bbox[3]));
    for (let y = y0; y <= y1; y++) {
      for (let x = x0; x <= x1; x++) {
        if (!g.inside(x, y)) {
          continue;
        }
        const raw = px[y * cols + x];
        const v = scaled ? raw : raw * slope + intercept;
        n++;
        sum += v;
        sum2 += v * v;
        if (v < min) {
          min = v;
        }
        if (v > max) {
          max = v;
        }
        if (modality === 'CT') {
          mass += Math.max(0, 1 + v / 1000) * ((pxArea * thick) / 1000);
        }
      }
    }
    const mean = n ? sum / n : NaN;
    const sd = n ? Math.sqrt(Math.max(0, sum2 / n - mean * mean)) : NaN;
    return {
      imageId: g.imageId,
      tool: ann.metadata.toolName,
      uid: ann.annotationUID,
      n,
      mean,
      sd,
      min: n ? min : NaN,
      max: n ? max : NaN,
      area: g.area,
      perimeter: g.perimeter,
      mass: modality === 'CT' ? mass : null,
      unit: modality === 'CT' ? 'UH' : '',
      thickness: thick,
      group: ann.data.exclieGroup || null,
      units: scale !== 1 ? 'calibrado' : (plane.columnPixelSpacing ? 'mm' : 'px'),
    };
  }

  function sliceIndexOf(imageId) {
    const { vp } = activeViewport();
    return isStackViewport(vp) ? vp.getImageIds().indexOf(imageId) : -1;
  }

  // Copia una ROI a los cortes de la serie (todos o un rango) proyectando sus puntos sobre el plano de cada corte.
  function propagateRoi(ann, { from, to } = {}) {
    const { cornerstone, cornerstoneTools } = libs();
    const { id, vp } = activeViewport();
    if (!ann || !isStackViewport(vp) || !ann.metadata.referencedImageId) {
      notify('Selecciona una ROI en una vista 2D de la serie.', 'warning');
      return 0;
    }
    const ids = vp.getImageIds();
    const srcIdx = ids.indexOf(ann.metadata.referencedImageId);
    const a = Math.max(0, from === undefined ? 0 : Number(from));
    const b = Math.min(ids.length - 1, to === undefined ? ids.length - 1 : Number(to));
    const group = ann.data.exclieGroup || cornerstone.utilities.uuidv4();
    ann.data.exclieGroup = group;
    const clone = (p) => [p[0], p[1], p[2]];
    let made = 0;
    for (let i = a; i <= b; i++) {
      if (i === srcIdx) {
        continue;
      }
      const target = ids[i];
      const already = allAnnotations().some((x) => x.data.exclieGroup === group && x.metadata.referencedImageId === target);
      if (already) {
        continue;
      }
      const pl = imagePlane(target);
      if (!pl.imagePositionPatient || !pl.rowCosines || !pl.columnCosines) {
        continue;
      }
      const r = pl.rowCosines;
      const c = pl.columnCosines;
      const nrm = [r[1] * c[2] - r[2] * c[1], r[2] * c[0] - r[0] * c[2], r[0] * c[1] - r[1] * c[0]];
      const o = pl.imagePositionPatient;
      const proj = (p) => {
        const d = (p[0] - o[0]) * nrm[0] + (p[1] - o[1]) * nrm[1] + (p[2] - o[2]) * nrm[2];
        return [p[0] - nrm[0] * d, p[1] - nrm[1] * d, p[2] - nrm[2] * d];
      };
      const copy = {
        annotationUID: cornerstone.utilities.uuidv4(),
        highlighted: false,
        invalidated: true,
        isLocked: false,
        isVisible: true,
        metadata: Object.assign({}, ann.metadata, { referencedImageId: target }),
        data: {
          label: ann.data.label || '',
          text: ann.data.text,
          exclieGroup: group,
          exclieStyle: ann.data.exclieStyle,
          cachedStats: {},
          handles: {
            points: (ann.data.handles.points || []).map((p) => proj(clone(p))),
            activeHandleIndex: null,
            textBox: ann.data.handles.textBox
              ? Object.assign({}, ann.data.handles.textBox, { hasMoved: false, worldPosition: proj(clone(ann.data.handles.textBox.worldPosition || [0, 0, 0])) })
              : undefined,
          },
        },
      };
      if (ann.data.contour) {
        copy.data.contour = { closed: ann.data.contour.closed !== false, polyline: (ann.data.contour.polyline || []).map((p) => proj(clone(p))) };
      }
      if (ann.data.polyline) {
        copy.data.polyline = ann.data.polyline.map((p) => proj(clone(p)));
      }
      cornerstoneTools.annotation.state.addAnnotation(copy, vp.element);
      if (ann.data.exclieStyle) {
        setAnnotationStyle(copy, ann.data.exclieStyle);
      }
      made++;
    }
    vp.render();
    notify('ROI propagada a ' + made + ' cortes');
    S.refreshPanels();
    return made;
  }

  // Volumen de interés: suma de las ROI de un grupo propagado (área por separación entre cortes) y la
  // estadística de todos sus vóxeles.
  function voiStats(group) {
    const { vp } = activeViewport();
    const anns = allAnnotations().filter((a) => a.data.exclieGroup === group);
    const stats = anns.map(roiStats).filter((s) => s && !s.pending && s.n);
    if (!stats.length) {
      return null;
    }
    let spacing = stats[0].thickness;
    if (isStackViewport(vp)) {
      const ids = vp.getImageIds();
      const p0 = imagePlane(ids[0]).imagePositionPatient;
      const p1 = imagePlane(ids[1] || ids[0]).imagePositionPatient;
      if (p0 && p1 && ids.length > 1) {
        spacing = Math.hypot(p1[0] - p0[0], p1[1] - p0[1], p1[2] - p0[2]) || spacing;
      }
    }
    let n = 0;
    let sum = 0;
    let sum2 = 0;
    let min = Infinity;
    let max = -Infinity;
    let mass = 0;
    let vol = 0;
    stats.forEach((s) => {
      n += s.n;
      sum += s.mean * s.n;
      sum2 += (s.sd * s.sd + s.mean * s.mean) * s.n;
      min = Math.min(min, s.min);
      max = Math.max(max, s.max);
      mass += s.mass ? (s.mass * spacing) / s.thickness : 0;
      vol += s.area * spacing;
    });
    const mean = sum / n;
    return { slices: stats.length, n, mean, sd: Math.sqrt(Math.max(0, sum2 / n - mean * mean)), min, max, volumeMl: vol / 1000, massG: mass || null, spacing };
  }

  // ── Imágenes clave (KO) y estados de presentación (GSPS) ────────────────────────────────────────────

  function currentImageRef() {
    const { vp } = activeViewport();
    if (!isStackViewport(vp)) {
      return null;
    }
    const { cornerstone } = libs();
    const imageId = vp.getCurrentImageId();
    const sop = cornerstone.metaData.get('sopCommonModule', imageId) || {};
    const ser = cornerstone.metaData.get('generalSeriesModule', imageId) || {};
    const frame = frameOf(imageId);
    return {
      imageId,
      study: ser.studyInstanceUID,
      series: ser.seriesInstanceUID,
      sopClass: sop.sopClassUID,
      sop: sop.sopInstanceUID,
      frame,
    };
  }

  // Número de cuadro solo en imágenes multicuadro (DICOM no lo pide en las de un solo cuadro).
  function frameOf(imageId) {
    const { cornerstone } = libs();
    const n = Number((cornerstone.metaData.get('multiframeModule', imageId) || {}).NumberOfFrames || 1);
    const f = (imageId.match(/\/frames\/(\d+)/) || [])[1];
    return n > 1 && f ? Number(f) : null;
  }

  function toggleKeyImage() {
    const ref = currentImageRef();
    if (!ref || !ref.sop) {
      notify('Abre una imagen en vista 2D para marcarla como clave.', 'warning');
      return;
    }
    const key = ref.sop + (ref.frame ? ':' + ref.frame : '');
    if (S.keyImages.has(key)) {
      S.keyImages.delete(key);
      notify('Imagen quitada de las imágenes clave');
    } else {
      S.keyImages.set(key, ref);
      notify('Imagen marcada como clave (' + S.keyImages.size + ')');
    }
    S.refreshPanels();
  }

  // Convierte las anotaciones de Cornerstone de un estudio en objetos gráficos y de texto del GSPS
  // (coordenadas de imagen en píxeles, origen 1,1 como pide DICOM).
  function annotationsForPresentation(studyUID) {
    const { cornerstone } = libs();
    const out = [];
    allAnnotations().forEach((ann) => {
      const imageId = ann.metadata.referencedImageId;
      if (!imageId) {
        return;
      }
      const ser = cornerstone.metaData.get('generalSeriesModule', imageId) || {};
      if (studyUID && ser.studyInstanceUID !== studyUID) {
        return;
      }
      const sop = cornerstone.metaData.get('sopCommonModule', imageId) || {};
      const toImg = (p) => {
        const q = cornerstone.utilities.worldToImageCoords(imageId, p);
        return [Number((q[0] + 1).toFixed(2)), Number((q[1] + 1).toFixed(2))];
      };
      const pts = ((ann.data.handles && ann.data.handles.points) || []).map(toImg);
      const tool = ann.metadata.toolName;
      const item = {
        tool,
        series: ser.seriesInstanceUID,
        sop: sop.sopInstanceUID,
        sopClass: sop.sopClassUID,
        frame: frameOf(imageId),
        style: ann.data.exclieStyle || null,
        text: ann.data.text || ann.data.label || '',
        points: pts,
      };
      if (ann.data.contour && ann.data.contour.polyline) {
        item.polyline = ann.data.contour.polyline.map(toImg);
      }
      out.push(item);
    });
    return out;
  }

  function voiOfActive() {
    const { vp } = activeViewport();
    if (!vp || !vp.getProperties) {
      return null;
    }
    const pr = vp.getProperties();
    if (!pr || !pr.voiRange) {
      return null;
    }
    const { lower, upper } = pr.voiRange;
    return { window: Number((upper - lower).toFixed(2)), center: Number(((upper + lower) / 2).toFixed(2)) };
  }

  // Guardar el GSPS no rechaza: si falla por cualquier causa, avisa con la caja que se queda y devuelve null.
  async function savePresentationState(label) {
    try {
      const res = await storePresentationState(label);
      if (res) {
        clearSaveError('gsps');
      }
      return res;
    } catch (e) {
      showSaveError('gsps', 'No se guardó el estado de presentación en el PACS.', 'Tus anotaciones siguen en pantalla.', e);
      return null;
    }
  }

  async function storePresentationState(label) {
    const studies = currentStudyUIDs();
    const ref = currentImageRef();
    const studyUID = (ref && ref.study) || studies[0];
    const anns = annotationsForPresentation(studyUID);
    const images = [];
    const { vp } = activeViewport();
    const { cornerstone } = libs();
    // Cada imagen con su tamaño y espaciado (área mostrada del GSPS).
    const describe = (imageId) => {
      const sop = cornerstone.metaData.get('sopCommonModule', imageId) || {};
      const ser = cornerstone.metaData.get('generalSeriesModule', imageId) || {};
      const pix = cornerstone.metaData.get('imagePixelModule', imageId) || {};
      const pl = cornerstone.metaData.get('imagePlaneModule', imageId) || {};
      const out = { series: ser.seriesInstanceUID, sop: sop.sopInstanceUID, sopClass: sop.sopClassUID, rows: pix.rows || pl.rows, columns: pix.columns || pl.columns, study: ser.studyInstanceUID };
      if (pl.rowPixelSpacing && pl.columnPixelSpacing) {
        out.pixel_spacing = [pl.rowPixelSpacing, pl.columnPixelSpacing];
      }
      return out;
    };
    const seen = new Set();
    const add = (imageId) => {
      const d = describe(imageId);
      if (d.study === studyUID && d.sop && !seen.has(d.sop)) {
        seen.add(d.sop);
        delete d.study;
        images.push(d);
      }
    };
    if (isStackViewport(vp)) {
      vp.getImageIds().forEach(add);
    }
    allAnnotations().forEach((a) => a.metadata.referencedImageId && add(a.metadata.referencedImageId));
    let modalityLut = null;
    const firstId = isStackViewport(vp) ? vp.getCurrentImageId() : null;
    if (firstId) {
      const m = cornerstone.metaData.get('modalityLutModule', firstId) || {};
      const mod = (cornerstone.metaData.get('generalSeriesModule', firstId) || {}).modality;
      if (m.rescaleSlope !== undefined && m.rescaleIntercept !== undefined) {
        modalityLut = { slope: Number(m.rescaleSlope), intercept: Number(m.rescaleIntercept), type: mod === 'CT' ? 'HU' : 'US' };
      }
    }
    if (!images.length) {
      notify('No hay imágenes que referenciar.', 'warning');
      return null;
    }
    const res = await api('POST', '/api/viewer/presentation-states', {
      study_uid: studyUID,
      label: (label || 'ANOTACIONES').slice(0, 64),
      images,
      annotations: anns,
      voi: voiOfActive(),
      modality_lut: modalityLut,
    });
    notify('Estado de presentación guardado en el PACS');
    S.refreshPanels();
    return res;
  }

  async function saveKeyImages(title) {
    try {
      const res = await storeKeyImages(title);
      if (res) {
        clearSaveError('ko');
      }
      return res;
    } catch (e) {
      showSaveError('ko', 'No se guardó la selección de imágenes clave en el PACS.', 'Tus imágenes marcadas siguen seleccionadas.', e);
      return null;
    }
  }

  async function storeKeyImages(title) {
    const refs = [...S.keyImages.values()];
    if (!refs.length) {
      notify('Marca al menos una imagen clave (tecla K).', 'warning');
      return null;
    }
    const studyUID = refs[0].study;
    const res = await api('POST', '/api/viewer/key-objects', {
      study_uid: studyUID,
      title: title || 'Of Interest',
      description: S.keyNote || '',
      images: refs.filter((r) => r.study === studyUID).map((r) => ({ series: r.series, sop: r.sop, sopClass: r.sopClass, frame: r.frame })),
    });
    notify('Selección de imágenes clave guardada en el PACS');
    S.refreshPanels();
    return res;
  }

  async function listObjects() {
    const study = currentStudyUIDs()[0];
    if (!study) {
      return { objects: [] };
    }
    return api('GET', '/api/viewer/objects?study=' + encodeURIComponent(study));
  }

  function imageIdForSop(sop, frame) {
    const { cornerstone } = libs();
    const { displaySetService } = S.services;
    let found = null;
    displaySetService.getActiveDisplaySets().forEach((ds) => {
      (ds.images || ds.instances || []).forEach((inst, idx) => {
        if (found || inst.SOPInstanceUID !== sop) {
          return;
        }
        const ids = ds.imageIds || [];
        const imageId = ids.find((id) => (cornerstone.metaData.get('sopCommonModule', id) || {}).sopInstanceUID === sop && (!frame || (id.match(/\/frames\/(\d+)/) || [])[1] === String(frame))) || ids[idx];
        found = { ds, imageId, index: ids.indexOf(imageId) };
      });
    });
    return found;
  }

  async function jumpToImage(sop, frame) {
    const target = imageIdForSop(sop, frame);
    if (!target) {
      notify('La imagen no está en las series abiertas.', 'warning');
      return false;
    }
    const { viewportGridService } = S.services;
    const { id } = activeViewport();
    const current = viewportGridService.getDisplaySetsUIDsForViewport(id) || [];
    if (current[0] !== target.ds.displaySetInstanceUID) {
      viewportGridService.setDisplaySetsForViewport({ viewportId: id, displaySetInstanceUIDs: [target.ds.displaySetInstanceUID] });
      await waitFor(() => {
        const v = activeViewport().vp;
        return isStackViewport(v) && v.getImageIds().includes(target.imageId) && v;
      }, 10000);
    }
    const { vp } = activeViewport();
    if (isStackViewport(vp)) {
      await vp.setImageIdIndex(Math.max(0, vp.getImageIds().indexOf(target.imageId)));
      vp.render();
    }
    return true;
  }

  // Crea en Cornerstone las anotaciones de un GSPS leído del PACS y aplica su ventana.
  async function applyPresentationState(obj) {
    const { cornerstone, cornerstoneTools } = libs();
    let first = null;
    let made = 0;
    for (const g of obj.graphics || []) {
      const refs = g.images && g.images.length ? g.images : obj.images || [];
      for (const ref of refs) {
        const target = imageIdForSop(ref.sop, ref.frame);
        if (!target) {
          continue;
        }
        if (!first) {
          first = ref;
        }
        const imageId = target.imageId;
        const pl = imagePlane(imageId);
        const r = pl.rowCosines || [1, 0, 0];
        const c = pl.columnCosines || [0, 1, 0];
        const normal = [r[1] * c[2] - r[2] * c[1], r[2] * c[0] - r[0] * c[2], r[0] * c[1] - r[1] * c[0]];
        const toWorld = (p) => cornerstone.utilities.imageToWorldCoords(imageId, [p[0] - 1, p[1] - 1]);
        const pts = (g.points || []).map(toWorld);
        const tool = g.tool;
        const ann = {
          annotationUID: cornerstone.utilities.uuidv4(),
          highlighted: false,
          invalidated: true,
          isLocked: false,
          isVisible: true,
          metadata: {
            toolName: tool,
            referencedImageId: imageId,
            FrameOfReferenceUID: pl.frameOfReferenceUID,
            viewPlaneNormal: normal,
            viewUp: [-c[0], -c[1], -c[2]],
          },
          data: { label: g.text || '', text: g.text || '', cachedStats: {}, handles: { points: pts, activeHandleIndex: null, textBox: { hasMoved: false, worldPosition: [0, 0, 0], worldBoundingBox: { topLeft: [0, 0, 0], topRight: [0, 0, 0], bottomLeft: [0, 0, 0], bottomRight: [0, 0, 0] } } }, fromPresentationState: obj.sop },
        };
        if (g.polyline) {
          ann.data.contour = { closed: true, polyline: g.polyline.map(toWorld) };
        }
        cornerstoneTools.annotation.state.addAnnotation(ann, cornerstone.metaData.get('imagePlaneModule', imageId).frameOfReferenceUID);
        setAnnotationStyle(ann, g.style || { color: g.color || STYLE_DEFAULT.color });
        made++;
      }
    }
    if (first) {
      await jumpToImage(first.sop, first.frame);
    }
    if (obj.voi && obj.voi.window) {
      const { vp } = activeViewport();
      if (vp && vp.setProperties) {
        const { window: w, center } = obj.voi;
        vp.setProperties({ voiRange: { lower: center - w / 2, upper: center + w / 2 } });
      }
    }
    renderAll();
    notify('Estado de presentación aplicado: ' + made + ' anotaciones');
    return made;
  }

  // ── Protocolos de presentación propios ──────────────────────────────────────────────────────────────

  function stack(id, extra) {
    return Object.assign({ viewportOptions: { viewportType: 'stack', toolGroupId: 'default', allowUnmatchedView: true }, displaySets: [{ id }] }, extra || {});
  }

  // Solo series de imagen: una SEG, un SR, un PR o un DOC nunca ocupan un visor de estos protocolos. Sin esta regla,
  // en un estudio con objetos de lectura junto a la TC (o con dos estudios en la URL) el visor podía quedar con una
  // segmentación, y el MPR que se armara después sobre él salía negro (atributo `exclieImagen`, registerProtocols).
  const NOT_IMAGE_MODALITIES = ['SEG', 'SR', 'PR', 'KO', 'DOC', 'RTSTRUCT', 'RTPLAN', 'RTDOSE', 'RTRECORD', 'REG', 'RWV', 'PLAN', 'ECG', 'AU'];

  function isImageSeries(ds) {
    return !!ds && !ds.unsupported && !NOT_IMAGE_MODALITIES.includes(ds.Modality) && (ds.numImageFrames || 0) > 0;
  }

  function series(rules) {
    return { seriesMatchingRules: [{ attribute: 'exclieImagen', required: true, constraint: { equals: { value: true } } }, ...rules] };
  }

  // En TC: las series de corte (más de 20 imágenes) antes que el topograma.
  const ctSeries = (extra) => series([{ attribute: 'Modality', weight: 5, constraint: { equals: 'CT' } }, { attribute: 'numImageFrames', weight: 3, constraint: { greaterThan: { value: 20 } } }, ...(extra || [])]);

  const priorRule = (idx) => [{ attribute: 'studyInstanceUIDsIndex', from: 'options', required: true, constraint: { equals: { value: idx } } }];

  function bodyPartRule(words) {
    return { attribute: 'exclieBodyPart', weight: 20, required: true, constraint: { containsI: words } };
  }

  const PROTOCOLS = [
    {
      id: 'exclie.mg4', name: 'Mastografía: 4 proyecciones',
      protocolMatchingRules: [{ attribute: 'ModalitiesInStudy', weight: 30, required: true, constraint: { contains: ['MG'] } }],
      selectors: {
        RCC: series([{ attribute: 'SeriesDescription', weight: 10, required: true, constraint: { containsI: 'R CC' } }]),
        LCC: series([{ attribute: 'SeriesDescription', weight: 10, required: true, constraint: { containsI: 'L CC' } }]),
        RMLO: series([{ attribute: 'SeriesDescription', weight: 10, required: true, constraint: { containsI: 'R MLO' } }]),
        LMLO: series([{ attribute: 'SeriesDescription', weight: 10, required: true, constraint: { containsI: 'L MLO' } }]),
      },
      grid: [2, 2], viewports: [stack('RCC'), stack('LCC'), stack('RMLO'), stack('LMLO')],
    },
    {
      id: 'exclie.ctPrior', name: 'TC con estudio previo', numberOfPriorsReferenced: 1,
      protocolMatchingRules: [
        { attribute: 'ModalitiesInStudy', weight: 20, required: true, constraint: { contains: ['CT'] } },
        { id: 'previo', weight: 1000, attribute: 'StudyInstanceUID', from: 'prior', required: true, constraint: { notNull: true } },
      ],
      selectors: {
        actual: Object.assign({ studyMatchingRules: priorRule(0) }, ctSeries()),
        previo: Object.assign({ studyMatchingRules: priorRule(1) }, ctSeries()),
      },
      grid: [1, 2],
      viewports: [stack('actual'), stack('previo')].map((v) => Object.assign(v, { viewportOptions: Object.assign({}, v.viewportOptions, { syncGroups: [{ type: 'voi', id: 'exclie-previo-voi', source: true, target: true }, { type: 'zoompan', id: 'exclie-previo-zoom', source: true, target: true }] }) })),
    },
    {
      id: 'exclie.anyPrior', name: 'Estudio actual y previo (cualquier modalidad)', numberOfPriorsReferenced: 1,
      protocolMatchingRules: [{ id: 'previo', weight: 500, attribute: 'StudyInstanceUID', from: 'prior', required: true, constraint: { notNull: true } }],
      selectors: {
        actual: Object.assign({ studyMatchingRules: priorRule(0) }, series([])),
        previo: Object.assign({ studyMatchingRules: priorRule(1) }, series([])),
      },
      grid: [1, 2], viewports: [stack('actual'), stack('previo')],
    },
    {
      id: 'exclie.ctChest', name: 'TC de tórax: ventana de pulmón y mediastino',
      protocolMatchingRules: [
        { attribute: 'ModalitiesInStudy', weight: 10, required: true, constraint: { contains: ['CT'] } },
        bodyPartRule('TORAX'),
      ],
      selectors: { ct: ctSeries() },
      grid: [1, 2],
      viewports: [
        stack('ct', { displaySets: [{ id: 'ct', options: { voi: { windowWidth: 1500, windowCenter: -600 } } }] }),
        stack('ct', { displaySets: [{ id: 'ct', options: { voi: { windowWidth: 350, windowCenter: 50 } } }] }),
      ],
    },
    {
      id: 'exclie.ctBrain', name: 'TC de cráneo: cerebro y hueso',
      protocolMatchingRules: [
        { attribute: 'ModalitiesInStudy', weight: 10, required: true, constraint: { contains: ['CT'] } },
        bodyPartRule('CRANEO'),
      ],
      selectors: { ct: ctSeries() },
      grid: [1, 2],
      viewports: [
        stack('ct', { displaySets: [{ id: 'ct', options: { voi: { windowWidth: 80, windowCenter: 40 } } }] }),
        stack('ct', { displaySets: [{ id: 'ct', options: { voi: { windowWidth: 2500, windowCenter: 480 } } }] }),
      ],
    },
    {
      id: 'exclie.mr', name: 'RM: series en mosaico 2 x 2',
      protocolMatchingRules: [{ attribute: 'ModalitiesInStudy', weight: 10, required: true, constraint: { contains: ['MR'] } }],
      selectors: { s: series([{ attribute: 'Modality', weight: 5, constraint: { equals: 'MR' } }]) },
      grid: [2, 2],
      viewports: [0, 1, 2, 3].map((i) => stack('s', { displaySets: [{ id: 's', matchedDisplaySetsIndex: i }] })),
    },
    {
      id: 'exclie.xr', name: 'Radiografía: proyecciones lado a lado',
      protocolMatchingRules: [{ attribute: 'ModalitiesInStudy', weight: 10, required: true, constraint: { contains: ['CR', 'DX', 'RF'] } }],
      selectors: { s: series([]) },
      grid: [1, 2],
      viewports: [0, 1].map((i) => stack('s', { displaySets: [{ id: 's', matchedDisplaySetsIndex: i }] })),
    },
  ];

  function buildProtocol(p) {
    const viewports = p.viewports;
    return {
      id: p.id,
      name: p.name,
      description: p.name,
      locked: true,
      numberOfPriorsReferenced: p.numberOfPriorsReferenced || 0,
      protocolMatchingRules: p.protocolMatchingRules,
      toolGroupIds: ['default'],
      displaySetSelectors: p.selectors,
      defaultViewport: { viewportOptions: { viewportType: 'stack', toolGroupId: 'default', allowUnmatchedView: true }, displaySets: [{ id: Object.keys(p.selectors)[0], matchedDisplaySetsIndex: -1 }] },
      stages: [{ name: p.name, viewportStructure: { layoutType: 'grid', properties: { rows: p.grid[0], columns: p.grid[1] } }, viewports }],
    };
  }

  // Parte del cuerpo del estudio: BodyPartExamined de la primera imagen o, si falta, la descripción del estudio.
  const BODY_WORDS = { TORAX: ['CHEST', 'TORAX', 'TÓRAX', 'THORAX', 'PULMON'], CRANEO: ['HEAD', 'BRAIN', 'CRANEO', 'CRÁNEO', 'SKULL', 'CEREBRO'], ABDOMEN: ['ABDOMEN', 'PELVIS'], MAMA: ['BREAST', 'MAMA'], COLUMNA: ['SPINE', 'COLUMNA', 'LUMBAR', 'CERVICAL'] };

  function bodyPartOfStudy(study) {
    const words = [];
    (study.series || []).forEach((s) => {
      const i0 = (s.instances || [])[0] || {};
      words.push(i0.BodyPartExamined, s.SeriesDescription, i0.StudyDescription);
    });
    words.push(study.StudyDescription);
    const text = words.filter(Boolean).join(' ').toUpperCase();
    return Object.keys(BODY_WORDS).filter((k) => BODY_WORDS[k].some((w) => text.includes(w))).join(' ');
  }

  function registerProtocols() {
    const { hangingProtocolService } = S.services;
    if (hangingProtocolService.addCustomAttribute) {
      hangingProtocolService.addCustomAttribute('exclieBodyPart', 'Parte del cuerpo', (study) => bodyPartOfStudy(study || {}));
      hangingProtocolService.addCustomAttribute('exclieImagen', 'Serie de imagen', (ds) => isImageSeries(ds));
    }
    PROTOCOLS.forEach((p) => hangingProtocolService.addProtocol(p.id, buildProtocol(p)));
  }

  // Preferencias de previos del usuario (en este navegador): misma modalidad o cualquiera, y cuántos.
  function priorPrefs() {
    try {
      return Object.assign({ sameModality: true, max: 1 }, JSON.parse(localStorage.getItem('exclie-visor-previos') || '{}'));
    } catch (e) {
      return { sameModality: true, max: 1 };
    }
  }

  async function findPriors() {
    const study = currentStudyUIDs()[0];
    const p = priorPrefs();
    return api('GET', '/api/viewer/priors?study=' + encodeURIComponent(study) + '&same_modality=' + (p.sameModality ? 1 : 0) + '&max=' + p.max);
  }

  function openWithPriors(uids, protocol) {
    const url = new URL(location.href);
    url.searchParams.set('StudyInstanceUIDs', [currentStudyUIDs()[0], ...uids].join(','));
    if (protocol) {
      url.searchParams.set('hangingprotocolId', protocol);
    } else {
      url.searchParams.delete('hangingprotocolId');
    }
    location.href = url.toString();
  }

  // ── Película (composición para impresión) ───────────────────────────────────────────────────────────

  const film = { rows: 2, cols: 2, cells: [], format: '14INX17IN', copies: 1 };

  async function addToFilm() {
    const { vp } = activeViewport();
    if (!vp) {
      return;
    }
    const canvas = await captureViewport(vp);
    film.cells.push(canvas.toDataURL('image/png'));
    notify('Imagen agregada a la película (' + film.cells.length + ')');
    S.refreshPanels();
  }

  async function composeFilm() {
    const W = 1400;
    const Hh = Math.round((W * 17) / 14);
    const out = h('canvas', { width: W, height: Hh });
    const ctx = out.getContext('2d');
    ctx.fillStyle = '#000';
    ctx.fillRect(0, 0, W, Hh);
    const cw = W / film.cols;
    const ch = Hh / film.rows;
    const per = film.rows * film.cols;
    for (let i = 0; i < Math.min(per, film.cells.length); i++) {
      const img = await new Promise((r) => {
        const im = new Image();
        im.onload = () => r(im);
        im.src = film.cells[i];
      });
      const s = Math.min(cw / img.width, ch / img.height);
      const x = (i % film.cols) * cw + (cw - img.width * s) / 2;
      const y = Math.floor(i / film.cols) * ch + (ch - img.height * s) / 2;
      ctx.drawImage(img, x, y, img.width * s, img.height * s);
      ctx.strokeStyle = '#333';
      ctx.strokeRect((i % film.cols) * cw, Math.floor(i / film.cols) * ch, cw, ch);
    }
    return out;
  }

  async function printFilm() {
    if (!film.cells.length) {
      notify('Agrega imágenes a la película primero.', 'warning');
      return null;
    }
    // Cada cuadro va como JPEG; DCMTK arma la película con el formato STANDARD\\columnas,filas.
    const jpegs = [];
    for (const url of film.cells.slice(0, film.rows * film.cols)) {
      const img = await new Promise((r) => {
        const im = new Image();
        im.onload = () => r(im);
        im.src = url;
      });
      const c = h('canvas', { width: img.width, height: img.height });
      c.getContext('2d').drawImage(img, 0, 0);
      jpegs.push(c.toDataURL('image/jpeg', 0.92));
    }
    const res = await api('POST', '/api/viewer/film', {
      study_uid: currentStudyUIDs()[0],
      images: jpegs,
      rows: film.rows,
      columns: film.cols,
      film_size: film.format,
      copies: film.copies,
    });
    S.lastFilm = res;
    notify(res && res.message ? res.message : 'Película enviada');
    return res;
  }

  // ── Paneles ─────────────────────────────────────────────────────────────────────────────────────────

  const CSS = `
  .exv{padding:10px 12px;color:#d6e2f0;font:13px/1.45 Inter,system-ui,sans-serif}
  .exv h3{font-size:12px;letter-spacing:.06em;text-transform:uppercase;color:#7fb2e5;margin:14px 0 6px}
  .exv h3:first-child{margin-top:2px}
  .exv .exv-row{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin:4px 0;border:0;padding:0;height:auto;min-height:0;background:none}
  .exv button{background:#0b2a4a;color:#e8f1fb;border:1px solid #2b5a8a;border-radius:6px;padding:4px 9px;cursor:pointer;font-size:12px}
  .exv button:hover{background:#12406f}
  .exv button:disabled{opacity:.45;cursor:default}
  .exv button.exv-on{background:#1f6fb2;border-color:#5aa8ec}
  .exv label{font-size:12px;color:#a9bdd3}
  .exv input,.exv select,.exv textarea{background:#05172b;color:#e8f1fb;border:1px solid #2b5a8a;border-radius:5px;padding:3px 5px;font-size:12px}
  .exv input[type=range]{width:130px;padding:0;border:0;background:none;accent-color:#5aa8ec;appearance:auto;-webkit-appearance:auto}
  .exv input[type=checkbox]{appearance:auto;-webkit-appearance:auto;accent-color:#5aa8ec}
  .exv input[type=color]{width:34px;height:24px;padding:0 2px}
  .exv table{width:100%;border-collapse:collapse;font-size:11px;margin-top:4px}
  .exv td,.exv th{border-bottom:1px solid #18324f;padding:2px 3px;text-align:right;color:#d6e2f0}
  .exv th{color:#7fb2e5;font-weight:600}
  .exv td:first-child,.exv th:first-child{text-align:left}
  .exv .exv-card{border:1px solid #18324f;border-radius:6px;padding:5px 7px;margin:5px 0;background:#04121f}
  .exv .exv-card.exv-sel{border-color:#5aa8ec;background:#0b2a4a}
  .exv .exv-card-title{font-weight:600;color:#e8f1fb;font-size:12px;margin-bottom:2px}
  .exv .exv-dl{display:grid;grid-template-columns:auto 1fr auto 1fr;gap:1px 8px;font-size:11px;margin:0}
  .exv .exv-dl dt{color:#7f93a8}
  .exv .exv-dl dd{margin:0;text-align:right;color:#e8f1fb;font-variant-numeric:tabular-nums}
  .exv .exv-muted{color:#7f93a8;font-size:11px;margin:4px 0}
  .exv a{color:#7fb2e5;text-decoration:underline}
  .exv ul{margin:4px 0 4px 16px;list-style:disc}
  .exv .exv-report{white-space:pre-wrap;background:#04121f;border:1px solid #18324f;border-radius:6px;padding:8px;max-height:60vh;overflow:auto}
  .exv .exv-film{display:grid;gap:3px;background:#000;padding:3px;border:1px solid #2b5a8a;aspect-ratio:14/17;margin:6px 0}
  .exv .exv-film img{width:100%;height:100%;object-fit:contain;background:#111;cursor:pointer}
  `;

  function injectCss() {
    if (!document.getElementById('exclie-visor-css')) {
      document.head.appendChild(h('style', { id: 'exclie-visor-css' }, CSS));
    }
  }

  const PANEL_RENDERERS = {};
  const mounted = new Set();

  S.refreshPanels = function () {
    mounted.forEach((m) => {
      if (!m.el.isConnected) {
        mounted.delete(m);
        return;
      }
      try {
        m.render();
      } catch (e) {
        console.error('[visor] panel', m.name, e);
      }
    });
  };

  function panelComponent(name) {
    return function ExcliePanel() {
      const React = window.__exclieReact;
      const ref = (el) => {
        if (!el || el.__exclie) {
          return;
        }
        el.__exclie = true;
        injectCss();
        // Un error de un panel no debe tumbar el visor (React desmonta todo si un ref lanza).
        const m = {
          name,
          el,
          render: () => {
            try {
              PANEL_RENDERERS[name](el);
            } catch (e) {
              console.error('[visor] panel ' + name, e);
              el.replaceChildren(h('p', { class: 'exv-muted' }, 'No se pudo mostrar este panel: ' + e.message));
            }
          },
        };
        mounted.add(m);
        m.render();
      };
      return React.createElement('div', { ref, className: 'exv', 'data-panel': name, style: { overflowY: 'auto', height: '100%' } });
    };
  }

  function replace(el, ...nodes) {
    el.replaceChildren(...nodes.flat().filter(Boolean));
  }

  PANEL_RENDERERS.reconstruction = function (el) {
    const vols = volumeViewports().length;
    const btn = (label, mode, on) => h('button', { class: on ? 'exv-on' : '', onclick: () => reconstruction({ mode }) }, label);
    const slider = (key, label) =>
      h('div', { class: 'exv-row' }, h('label', {}, label),
        h('input', { type: 'range', min: 0, max: 100, value: crop[key], oninput: (e) => { crop[key] = Number(e.target.value); applyCrop(); } }));
    replace(el,
      h('h3', {}, 'Reconstrucción'),
      h('div', { class: 'exv-row' }, btn('MPR 3 planos', 'MPR', protocolId() === 'mpr'), btn('3D', '3D', protocolId() === 'only3D'), btn('MPR + 3D', 'MPR3D', protocolId() === 'mprAnd3DVolumeViewport')),
      h('div', { class: 'exv-row' }, btn('Normal', 'NORMAL', vols && recon.mode === 'NORMAL'), btn('MIP', 'MIP', vols && recon.mode === 'MIP'), btn('MinIP', 'MINIP', vols && recon.mode === 'MINIP'), btn('Promedio', 'AVG', vols && recon.mode === 'AVG')),
      h('div', { class: 'exv-row' }, h('label', {}, 'Grosor del corte (mm)'),
        h('input', { type: 'number', min: 1, max: 200, step: 1, value: recon.thickness, style: { width: '60px' }, onchange: (e) => { recon.thickness = Number(e.target.value); if (recon.mode !== 'NORMAL') { applyBlend(recon.mode, recon.thickness); } } })),
      h('p', { class: 'exv-muted' }, 'Planos oblicuos: en MPR activa la cruz (botón de mira). Arrastra el centro para mover el plano y los extremos de cada línea para girarlo.'),
      h('div', { class: 'exv-row' }, h('button', { onclick: () => S.commandsManager.runCommand('setToolActiveToolbar', { toolName: 'Crosshairs', toolGroupIds: ['mpr'] }) }, 'Activar cruz (oblicuos)')),
      h('h3', {}, 'Plano oblicuo (visor MPR activo)'),
      ...[['yaw', 'Giro', -90, 90, '°'], ['pitch', 'Inclinación', -90, 90, '°'], ['offset', 'Desplazamiento', -150, 150, ' mm']].map(([key, label, min, max, unit]) =>
        h('div', { class: 'exv-row' }, h('label', {}, label), h('input', { type: 'range', min, max, step: 1, value: oblique[key], oninput: (e) => { oblique[key] = Number(e.target.value); e.target.nextSibling.textContent = oblique[key] + unit; applyOblique(); } }), h('span', {}, oblique[key] + unit))),
      h('div', { class: 'exv-row' }, h('button', { onclick: resetOblique }, 'Plano original')),
      h('h3', {}, 'Serie reformateada'),
      (() => {
        const cnt = h('input', { type: 'number', min: 1, max: 200, value: 20, style: { width: '52px' } });
        const sp = h('input', { type: 'number', min: 0.5, max: 20, step: 0.5, value: 2, style: { width: '52px' } });
        return h('div', { class: 'exv-row' }, h('label', {}, 'Imágenes'), cnt, h('label', {}, 'cada'), sp, h('label', {}, 'mm'),
          h('button', { onclick: () => reformatSeries({ count: cnt.value, spacing: sp.value }).catch((e) => notify(e.message, 'error')) }, 'Generar y guardar'));
      })(),
      h('p', { class: 'exv-muted' }, 'Toma el plano del visor MPR activo (también oblicuo) y guarda la serie en el estudio como capturas secundarias.'),
      h('h3', {}, 'Recorte del volumen 3D'),
      slider('x0', 'Izquierda'), slider('x1', 'Derecha'), slider('y0', 'Anterior'), slider('y1', 'Posterior'), slider('z0', 'Inferior'), slider('z1', 'Superior'),
      h('div', { class: 'exv-row' }, h('button', { onclick: () => { Object.assign(crop, { x0: 0, x1: 100, y0: 0, y1: 100, z0: 0, z1: 100 }); applyCrop(); S.refreshPanels(); } }, 'Quitar recorte')),
      h('p', { class: 'exv-muted' }, 'El recorte actúa sobre la vista 3D (botones 3D o MPR + 3D).'));
  };

  PANEL_RENDERERS.annotations = function (el) {
    const sel = selectedAnnotation();
    const style = Object.assign({}, STYLE_DEFAULT, (sel && sel.data.exclieStyle) || {});
    const apply = (patch) => sel && setAnnotationStyle(sel, patch);
    const rows = [];
    const groups = new Set();
    const currentId = isStackViewport(activeViewport().vp) ? activeViewport().vp.getCurrentImageId() : null;
    let hidden = 0;
    allAnnotations().filter((a) => ROI_TOOLS.includes(a.metadata.toolName)).forEach((a) => {
      if (a.data.exclieGroup) {
        groups.add(a.data.exclieGroup);
      }
      // Solo se detallan las ROI del corte a la vista y la seleccionada; las demás cuentan en su VOI.
      if (currentId && a.metadata.referencedImageId !== currentId && !(sel && sel.annotationUID === a.annotationUID)) {
        hidden++;
        return;
      }
      const s = roiStats(a);
      if (!s) {
        return;
      }
      if (s.group) {
        groups.add(s.group);
      }
      const isSel = sel && sel.annotationUID === a.annotationUID;
      const unit = s.unit ? ' ' + s.unit : '';
      // Ficha por ROI: el panel es angosto y una tabla de 9 columnas no cabe.
      rows.push(h('div', { class: 'exv-card' + (isSel ? ' exv-sel' : ''), 'data-roi': a.annotationUID },
        h('div', { class: 'exv-card-title' }, (a.metadata.toolName || '').replace('ROI', ' ROI') + ' · corte ' + (sliceIndexOf(s.imageId) + 1) + (s.group ? ' · VOI' : '')),
        s.pending ? h('p', { class: 'exv-muted' }, 'Imagen sin cargar') : h('dl', { class: 'exv-dl' },
          h('dt', {}, 'Área'), h('dd', {}, fmt(s.area, 1) + ' mm²'),
          h('dt', {}, 'Perímetro'), h('dd', {}, fmt(s.perimeter, 1) + ' mm'),
          h('dt', {}, 'Media'), h('dd', {}, fmt(s.mean, 1) + unit),
          h('dt', {}, 'Desviación'), h('dd', {}, fmt(s.sd, 1) + unit),
          h('dt', {}, 'Mínimo'), h('dd', {}, fmt(s.min, 0) + unit),
          h('dt', {}, 'Máximo'), h('dd', {}, fmt(s.max, 0) + unit),
          h('dt', {}, 'Píxeles'), h('dd', {}, String(s.n)),
          h('dt', {}, 'Masa est.'), h('dd', {}, s.mass === null ? 'solo TC' : fmt(s.mass, 2) + ' g'))));
    });
    const voiRows = [...groups].map((g) => {
      const v = voiStats(g);
      return v ? h('div', { class: 'exv-card', 'data-voi': g }, h('div', { class: 'exv-card-title' }, 'VOI de ' + v.slices + ' cortes'), h('dl', { class: 'exv-dl' },
        h('dt', {}, 'Volumen'), h('dd', {}, fmt(v.volumeMl, 2) + ' mL'),
        h('dt', {}, 'Media'), h('dd', {}, fmt(v.mean, 1)),
        h('dt', {}, 'Desviación'), h('dd', {}, fmt(v.sd, 1)),
        h('dt', {}, 'Mín / máx'), h('dd', {}, fmt(v.min, 0) + ' / ' + fmt(v.max, 0)),
        h('dt', {}, 'Vóxeles'), h('dd', {}, String(v.n)),
        h('dt', {}, 'Masa est.'), h('dd', {}, v.massG ? fmt(v.massG, 1) + ' g' : 'solo TC'))) : null;
    });
    const fromI = h('input', { type: 'number', min: 1, value: 1, style: { width: '52px' } });
    const toI = h('input', { type: 'number', min: 1, value: isStackViewport(activeViewport().vp) ? activeViewport().vp.getImageIds().length : 1, style: { width: '52px' } });
    replace(el,
      h('h3', {}, 'Estilo de la anotación'),
      sel ? h('p', { class: 'exv-muted' }, 'Seleccionada: ' + sel.metadata.toolName + (sel.data.text ? ' «' + sel.data.text + '»' : '')) : h('p', { class: 'exv-muted' }, 'Selecciona una anotación con un clic para cambiar su estilo.'),
      h('div', { class: 'exv-row' }, h('label', {}, 'Color'), h('input', { type: 'color', value: style.color, disabled: !sel, oninput: (e) => apply({ color: e.target.value }) }),
        h('label', {}, 'Grosor'), h('input', { type: 'number', min: 1, max: 8, value: style.lineWidth, disabled: !sel, style: { width: '46px' }, onchange: (e) => apply({ lineWidth: Number(e.target.value) }) })),
      h('div', { class: 'exv-row' }, h('label', {}, 'Texto'), h('input', { type: 'number', min: 8, max: 48, value: style.fontSize, disabled: !sel, style: { width: '46px' }, onchange: (e) => apply({ fontSize: Number(e.target.value) }) }),
        h('select', { disabled: !sel, onchange: (e) => apply({ fontFamily: e.target.value }) }, FONTS.map(([v, l]) => h('option', { value: v, selected: v === style.fontFamily }, l)))),
      h('div', { class: 'exv-row' }, h('label', {}, h('input', { type: 'checkbox', checked: !!style.textOnly, disabled: !sel, onchange: (e) => apply({ textOnly: e.target.checked }) }), ' Solo texto (sin flecha)')),
      h('p', { class: 'exv-muted' }, 'Textos predefinidos: usa la herramienta Anotación (flecha) y elige de la lista o escribe uno propio.'),
      h('h3', {}, 'Estadística de ROI'),
      rows,
      hidden ? h('p', { class: 'exv-muted' }, hidden + ' ROI más en otros cortes.') : null,
      rows.length || hidden ? null : h('p', { class: 'exv-muted' }, 'Dibuja una ROI elíptica, rectangular, circular o a mano libre.'),
      h('p', { class: 'exv-muted' }, 'Media, mínimo y máximo en unidades de la modalidad (UH en TC). Masa estimada en TC: densidad 1 + UH/1000 g/cm³ por el espesor del corte.'),
      h('h3', {}, 'Propagar ROI a la serie'),
      h('div', { class: 'exv-row' }, h('label', {}, 'Cortes del'), fromI, h('label', {}, 'al'), toI,
        h('button', { disabled: !sel, onclick: () => propagateRoi(selectedAnnotation(), { from: Number(fromI.value) - 1, to: Number(toI.value) - 1 }) }, 'Propagar')),
      h('h3', {}, 'Volumen de interés (VOI)'),
      voiRows.length ? voiRows
        : h('p', { class: 'exv-muted' }, 'Propaga una ROI para formar un VOI: su volumen es la suma de áreas por la separación entre cortes.'),
      h('div', { class: 'exv-row' }, h('button', { onclick: () => S.refreshPanels() }, 'Recalcular')),
      h('h3', {}, 'Calibración'),
      h('div', { class: 'exv-row' }, h('button', { onclick: () => S.commandsManager.runCommand('setToolActiveToolbar', { toolName: 'CalibrationLine', toolGroupIds: ['default'] }) }, 'Calibrar con una línea de longitud conocida')),
      h('p', { class: 'exv-muted' }, 'Para imágenes digitalizadas sin escala: traza una línea sobre una distancia conocida y escribe su longitud en mm.'),
      h('div', { class: 'exv-row' }, h('label', {}, 'Agregar imagen digitalizada (JPG o PNG)'),
        h('input', { type: 'file', accept: 'image/jpeg,image/png', onchange: (e) => uploadDigitized(e.target.files[0]).catch((err) => notify(err.message, 'error')) })));
  };

  PANEL_RENDERERS.cine = function (el) {
    const filmBox = h('div', {});
    PANEL_RENDERERS.film(filmBox);
    const st = S.services.cineService.getState();
    const { id } = activeViewport();
    const cine = (st.cines && st.cines[id]) || {};
    const fps = Number(cine.frameRate) || 24;
    replace(el,
      h('h3', {}, 'Cine'),
      h('div', { class: 'exv-row' }, h('button', { onclick: cinePlayPause }, cine.isPlaying ? 'Pausar (P)' : 'Reproducir (P)'),
        h('button', { onclick: () => cineSpeed({ delta: -5 }) }, 'Más lento ['), h('button', { onclick: () => cineSpeed({ delta: 5 }) }, 'Más rápido ]')),
      h('div', { class: 'exv-row' }, h('label', {}, 'Velocidad'), h('input', { type: 'range', min: 1, max: 90, value: fps, oninput: (e) => { S.services.cineService.setCine({ id, frameRate: Number(e.target.value), isPlaying: !!cine.isPlaying }); }, onchange: () => S.refreshPanels() }), h('span', {}, fps + ' cps')),
      h('p', { class: 'exv-muted' }, 'También con el ratón en el reproductor de cine del visor y con la rueda sobre la imagen para avanzar cuadro por cuadro.'),
      h('h3', {}, 'Video y original'),
      h('div', { class: 'exv-row' }, h('button', { onclick: () => exportVideo({ fps }) }, 'Exportar video (WebM)'), h('button', { onclick: downloadOriginal }, 'Descargar original (DICOM)')),
      h('p', { class: 'exv-muted' }, 'El original es el archivo del PACS sin cambios: un video DICOM conserva su compresión MPEG. Cada descarga queda en la bitácora.'),
      filmBox);
  };

  PANEL_RENDERERS.cpi = function (el) {
    const list = h('div', {}, h('p', { class: 'exv-muted' }, 'Cargando objetos guardados...'));
    const label = h('input', { type: 'text', value: 'ANOTACIONES', maxlength: 64, style: { width: '140px' } });
    const note = h('textarea', { rows: 2, style: { width: '100%' }, placeholder: 'Nota para las imágenes clave (opcional)', oninput: (e) => { S.keyNote = e.target.value; } });
    note.value = S.keyNote || '';
    const keys = [...S.keyImages.values()];
    replace(el,
      h('h3', {}, 'Estado de presentación (GSPS)'),
      h('p', { class: 'exv-muted' }, 'Guarda en el PACS las anotaciones, sus colores y la ventana actual. Se vuelven a aplicar al reabrir el estudio.'),
      h('div', { class: 'exv-row' }, label, h('button', { onclick: () => savePresentationState(label.value).catch((e) => notify(e.message, 'error')) }, 'Guardar en el PACS')),
      h('h3', {}, 'Imágenes clave (KO)'),
      h('div', { class: 'exv-row' }, h('button', { onclick: toggleKeyImage }, 'Marcar o quitar imagen actual (K)'), h('span', {}, keys.length + ' marcadas')),
      keys.length ? h('ul', {}, keys.map((k) => h('li', {}, h('a', { href: '#', onclick: (e) => { e.preventDefault(); jumpToImage(k.sop, k.frame); } }, 'Imagen ' + k.sop.slice(-10))))) : null,
      note,
      h('div', { class: 'exv-row' }, h('button', { onclick: () => saveKeyImages().catch((e) => notify(e.message, 'error')) }, 'Guardar selección en el PACS')),
      h('h3', {}, 'Guardados en el PACS'),
      list);
    listObjects().then((res) => {
      const objs = (res && res.objects) || [];
      replace(list, objs.length ? h('table', {},
        h('tr', {}, h('th', {}, 'Tipo'), h('th', {}, 'Etiqueta'), h('th', {}, 'Fecha'), h('th', {}, '')),
        objs.map((o) => h('tr', {},
          h('td', {}, o.type === 'PR' ? 'GSPS' : 'KO'),
          h('td', {}, o.label || o.title || ''),
          h('td', {}, (o.date || '') + ' ' + (o.time || '')),
          h('td', {}, o.type === 'PR'
            ? h('button', { onclick: () => applyPresentationState(o) }, 'Aplicar')
            : h('button', { onclick: () => { (o.images || []).forEach((r) => S.keyImages.set(r.sop + (r.frame ? ':' + r.frame : ''), Object.assign({ study: o.study }, r))); jumpToImage(o.images[0].sop, o.images[0].frame); S.refreshPanels(); } }, 'Ver'))))) : h('p', { class: 'exv-muted' }, 'Este estudio no tiene estados de presentación ni imágenes clave guardados.'));
    }).catch((e) => replace(list, h('p', { class: 'exv-muted' }, 'No se pudieron leer: ' + e.message)));
  };

  PANEL_RENDERERS.protocols = function (el) {
    const { hangingProtocolService } = S.services;
    const active = protocolId();
    const prefs = priorPrefs();
    const priorsBox = h('div', {}, h('p', { class: 'exv-muted' }, 'Pulsa «Buscar previos».'));
    const save = (patch) => {
      localStorage.setItem('exclie-visor-previos', JSON.stringify(Object.assign(priorPrefs(), patch)));
    };
    replace(el,
      h('h3', {}, 'Protocolos de presentación'),
      h('p', { class: 'exv-muted' }, 'Se eligen solos por modalidad, parte del cuerpo y previos; aquí puedes aplicar otro.'),
      h('div', {}, [...PROTOCOLS.map((p) => [p.id, p.name]), ['default', 'Una serie'], ['mpr', 'MPR 3 planos']].map(([pid, name]) =>
        h('div', { class: 'exv-row' }, h('button', { class: pid === active ? 'exv-on' : '', onclick: () => { setProtocol(pid); setTimeout(S.refreshPanels, 800); } }, name)))),
      h('h3', {}, 'Estudios previos'),
      h('div', { class: 'exv-row' }, h('label', {}, h('input', { type: 'checkbox', checked: prefs.sameModality, onchange: (e) => save({ sameModality: e.target.checked }) }), ' Solo de la misma modalidad')),
      h('div', { class: 'exv-row' }, h('label', {}, 'Cuántos'), h('select', { onchange: (e) => save({ max: Number(e.target.value) }) }, [1, 2, 3].map((n) => h('option', { value: n, selected: n === prefs.max }, String(n))))),
      h('div', { class: 'exv-row' }, h('button', {
        onclick: () => findPriors().then((r) => {
          const items = (r && r.priors) || [];
          replace(priorsBox, items.length ? [
            h('table', {}, h('tr', {}, h('th', {}, 'Fecha'), h('th', {}, 'Modalidad'), h('th', {}, 'Estudio')), items.map((p) => h('tr', {}, h('td', {}, p.date || ''), h('td', {}, p.modality || ''), h('td', {}, p.description || '')))),
            h('div', { class: 'exv-row' }, h('button', { onclick: () => openWithPriors(items.map((p) => p.study_uid), items.length === 1 ? (r.same_modality_ct ? 'exclie.ctPrior' : 'exclie.anyPrior') : null) }, 'Abrir con previos')),
          ] : h('p', { class: 'exv-muted' }, 'Sin estudios previos con imágenes para este paciente.'));
        }).catch((e) => replace(priorsBox, h('p', { class: 'exv-muted' }, e.message))),
      }, 'Buscar previos')),
      priorsBox,
      hangingProtocolService.getActiveProtocol && hangingProtocolService.getActiveProtocol().protocol
        ? h('p', { class: 'exv-muted' }, 'Protocolo activo: ' + (hangingProtocolService.getActiveProtocol().protocol.name || active)) : null);
  };

  PANEL_RENDERERS.report = function (el) {
    const box = h('div', {}, h('p', { class: 'exv-muted' }, 'Cargando informe...'));
    replace(el, h('h3', {}, 'Informe del estudio'), box);
    const study = currentStudyUIDs()[0];
    api('GET', '/api/viewer/report?study=' + encodeURIComponent(study)).then((r) => {
      const reps = (r && r.reports) || [];
      replace(box, reps.length ? reps.map((x) => h('div', {},
        h('p', {}, h('strong', {}, x.study_type || 'Estudio'), ' ', h('span', { class: 'exv-muted' }, x.status_label + (x.approved_at ? ' · ' + x.approved_at : '') + (x.author ? ' · ' + x.author : ''))),
        x.tecnica ? h('div', {}, h('h3', {}, 'Técnica'), h('div', { class: 'exv-report' }, x.tecnica)) : null,
        h('h3', {}, 'Hallazgos'), h('div', { class: 'exv-report' }, x.text || 'Sin texto'),
        x.impresion ? h('div', {}, h('h3', {}, 'Impresión diagnóstica'), h('div', { class: 'exv-report' }, x.impresion)) : null))
        : h('p', { class: 'exv-muted' }, 'Este estudio todavía no tiene informe.'));
    }).catch((e) => replace(box, h('p', { class: 'exv-muted' }, e.status === 403 ? 'Tu puesto no consulta informes.' : 'No se pudo leer el informe: ' + e.message)));
  };

  PANEL_RENDERERS.film = function (el) {
    const per = film.rows * film.cols;
    const grid = h('div', { class: 'exv-film', style: { gridTemplateColumns: 'repeat(' + film.cols + ',1fr)', gridTemplateRows: 'repeat(' + film.rows + ',1fr)' } },
      Array.from({ length: per }, (_, i) => (film.cells[i] ? h('img', { src: film.cells[i], title: 'Quitar', onclick: () => { film.cells.splice(i, 1); S.refreshPanels(); } }) : h('div', { style: { background: '#0a0a0a' } }))));
    replace(el,
      h('h3', {}, 'Película'),
      h('div', { class: 'exv-row' }, h('label', {}, 'Formato'), h('select', { onchange: (e) => { const [r, c] = e.target.value.split('x').map(Number); film.rows = r; film.cols = c; S.refreshPanels(); } },
        ['1x1', '1x2', '2x2', '2x3', '3x3', '3x4', '4x5'].map((v) => h('option', { value: v, selected: v === film.rows + 'x' + film.cols }, v.replace('x', ' x '))))),
      h('div', { class: 'exv-row' }, h('label', {}, 'Tamaño'), h('select', { onchange: (e) => { film.format = e.target.value; } }, ['14INX17IN', '14INX14IN', '11INX14IN', '10INX12IN', '8INX10IN'].map((v) => h('option', { value: v, selected: v === film.format }, v.toLowerCase().replace('inx', ' x ').replace('in', ' pulg')))),
        h('label', {}, 'Copias'), h('input', { type: 'number', min: 1, max: 5, value: film.copies, style: { width: '42px' }, onchange: (e) => { film.copies = Number(e.target.value); } })),
      h('div', { class: 'exv-row' }, h('button', { onclick: addToFilm }, 'Agregar imagen actual'), h('button', { onclick: () => { film.cells = []; S.refreshPanels(); } }, 'Vaciar')),
      grid,
      h('p', { class: 'exv-muted' }, film.cells.length + ' de ' + per + ' cuadros. Clic en un cuadro para quitarlo.'),
      h('div', { class: 'exv-row' }, h('button', { onclick: () => composeFilm().then((c) => c.toBlob((b) => download(b, 'pelicula.png'))) }, 'Descargar PNG'),
        h('button', { onclick: () => printFilm().catch((e) => notify(e.message, 'error')) }, 'Enviar a impresora DICOM')));
  };

  const PANELS = [
    { name: 'reconstruction', label: 'Reconstrucción', iconName: 'icon-mpr' },
    { name: 'annotations', label: 'Anotaciones y ROI', iconName: 'tab-roi-threshold' },
    { name: 'cine', label: 'Cine, video y película', iconName: 'tab-4d' },
    { name: 'cpi', label: 'GSPS e imágenes clave', iconName: 'tab-patient-info' },
    { name: 'protocols', label: 'Protocolos y previos', iconName: 'icon-multiple-patients' },
    { name: 'report', label: 'Informe', iconName: 'tab-studies' },
  ];

  // ── Extensión ───────────────────────────────────────────────────────────────────────────────────────

  const extension = {
    id: EXT_ID,
    preRegistration({ servicesManager, commandsManager, extensionManager }) {
      S.servicesManager = servicesManager;
      S.services = servicesManager.services;
      S.commandsManager = commandsManager;
      S.extensionManager = extensionManager;
    },
    getPanelModule() {
      return PANELS.map((p) => ({ name: p.name, iconName: p.iconName, iconLabel: p.label, label: p.label, component: panelComponent(p.name) }));
    },
    getCommandsModule() {
      const actions = {
        exclieReconstruction: (o) => reconstruction(o || {}),
        exclieCineSpeed: (o) => cineSpeed(o || {}),
        exclieCinePlayPause: () => cinePlayPause(),
        exclieExportVideo: (o) => exportVideo(o || {}),
        exclieDownloadOriginal: () => downloadOriginal(),
        exclieToggleKeyImage: () => toggleKeyImage(),
        exclieSavePresentationState: (o) => savePresentationState((o || {}).label),
        exclieSaveKeyImages: (o) => saveKeyImages((o || {}).title),
        exclieAddToFilm: () => addToFilm(),
        exclieReformatSeries: (o) => reformatSeries(o || {}),
        exclieOblique: (o) => {
          Object.assign(oblique, o || {});
          S.refreshPanels();
          return applyOblique();
        },
        exclieCrop: (o) => {
          Object.assign(crop, o || {});
          S.refreshPanels();
          return applyCrop();
        },
      };
      // Compatibilidad con los atajos viejos de app-config.js (windowLevelPreset1..9 no existían en OHIF 3.9).
      WL_PRESETS.CT.forEach((p, i) => {
        actions['windowLevelPreset' + (i + 1)] = () => S.commandsManager.runCommand('setWindowLevel', { window: p.window, level: p.level });
      });
      const definitions = {};
      Object.keys(actions).forEach((k) => {
        definitions[k] = { commandFn: actions[k] };
      });
      return { actions, definitions, defaultContext: 'EXCLIE' };
    },
  };

  // ── Envoltorio del modo «viewer» ────────────────────────────────────────────────────────────────────

  const EXTRA_BUTTONS = [
    {
      id: 'ExclieReconstruccion',
      uiType: 'ohif.splitButton',
      props: {
        groupId: 'ExclieReconstruccion',
        evaluate: 'evaluate.group.promoteToPrimary',
        primary: { id: 'ExclieMPR', icon: 'icon-mpr', label: 'MPR', tooltip: 'MPR en 3 planos (M)', commands: { commandName: 'exclieReconstruction', commandOptions: { mode: 'MPR' } }, evaluate: 'evaluate.action' },
        secondary: { icon: 'chevron-down', label: '', tooltip: 'Reconstrucción' },
        items: [
          { id: 'ExclieMPR', icon: 'icon-mpr', label: 'MPR 3 planos', tooltip: 'MPR en 3 planos (M)', commands: { commandName: 'exclieReconstruction', commandOptions: { mode: 'MPR' } }, evaluate: 'evaluate.action' },
          { id: 'ExclieMIP', icon: 'tab-4d', label: 'MIP', tooltip: 'Proyección de máxima intensidad (X)', commands: { commandName: 'exclieReconstruction', commandOptions: { mode: 'MIP' } }, evaluate: 'evaluate.action' },
          { id: 'ExclieMinIP', icon: 'tab-4d', label: 'MinIP', tooltip: 'Proyección de mínima intensidad (N)', commands: { commandName: 'exclieReconstruction', commandOptions: { mode: 'MINIP' } }, evaluate: 'evaluate.action' },
          { id: 'ExclieAvgIP', icon: 'tab-4d', label: 'Promedio', tooltip: 'Proyección de intensidad promedio', commands: { commandName: 'exclieReconstruction', commandOptions: { mode: 'AVG' } }, evaluate: 'evaluate.action' },
          { id: 'ExclieNormal', icon: 'tool-reset', label: 'Sin proyección', tooltip: 'Corte fino normal', commands: { commandName: 'exclieReconstruction', commandOptions: { mode: 'NORMAL' } }, evaluate: 'evaluate.action' },
          { id: 'Exclie3D', icon: 'tool-3d-rotate', label: 'Volumen 3D', tooltip: 'Reconstrucción 3D', commands: { commandName: 'exclieReconstruction', commandOptions: { mode: '3D' } }, evaluate: 'evaluate.action' },
          { id: 'ExclieMPR3D', icon: 'tool-layout', label: 'MPR + 3D', tooltip: 'Tres planos y volumen 3D', commands: { commandName: 'exclieReconstruction', commandOptions: { mode: 'MPR3D' } }, evaluate: 'evaluate.action' },
        ],
      },
    },
    { id: 'ExclieKeyImage', uiType: 'ohif.radioGroup', props: { icon: 'viewport-status-tracked', label: 'Imagen clave', tooltip: 'Marcar imagen clave (K)', commands: 'exclieToggleKeyImage', evaluate: 'evaluate.action' } },
    { id: 'ExclieFlipV', uiType: 'ohif.radioGroup', props: { icon: 'tool-flip-horizontal', label: 'Espejo vertical', tooltip: 'Espejo vertical (V)', commands: 'flipViewportVertical', evaluate: 'evaluate.action' } },
  ];

  function customizeMode(mode) {
    const originalEnter = mode.onModeEnter;
    mode.displayName = 'Visor';
    mode.hotkeys = hotkeys();
    mode.hangingProtocol = [...PROTOCOLS.map((p) => p.id), 'default'];
    mode.onModeEnter = function (args) {
      originalEnter.call(this, args);
      const { customizationService, toolbarService } = S.services;
      customizationService.addModeCustomizations([
        { id: 'cornerstone.windowLevelPresets', presets: WL_PRESETS },
        { id: 'measurementLabels', labelOnMeasure: false, exclusive: false, items: PREDEFINED_TEXTS.map((t) => ({ value: t, label: t })) },
      ]);
      toolbarService.addButtons(EXTRA_BUTTONS);
      toolbarService.createButtonSection('primary', EXTRA_BUTTONS.map((b) => b.id));
      // Al cambiar de imagen, de visor o de anotación se refrescan los paneles abiertos.
      const { cornerstone, cornerstoneTools } = libs();
      const ev = cornerstoneTools.Enums.Events;
      let t = null;
      const later = () => {
        clearTimeout(t);
        t = setTimeout(S.refreshPanels, 250);
      };
      [ev.ANNOTATION_COMPLETED, ev.ANNOTATION_MODIFIED, ev.ANNOTATION_REMOVED, ev.ANNOTATION_SELECTION_CHANGE].forEach((name) => name && cornerstone.eventTarget.addEventListener(name, later));
      cornerstone.eventTarget.addEventListener(cornerstone.Enums.Events.IMAGE_LOADED, later);
      S.services.viewportGridService.subscribe(S.services.viewportGridService.EVENTS.ACTIVE_VIEWPORT_ID_CHANGED, later);
      S.services.hangingProtocolService.subscribe(S.services.hangingProtocolService.EVENTS.PROTOCOL_CHANGED, later);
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

  // El modo de la configuración va antes que los de fábrica y OHIF descarta el segundo con el mismo id.
  const viewerMode = {
    id: '@ohif/mode-longitudinal',
    modeFactory: async ({ modeConfiguration, loadModules }) => {
      const [original] = await loadModules(['@ohif/mode-longitudinal']);
      const mode = await original.modeFactory({ modeConfiguration, loadModules });
      registerProtocolsLater();
      return customizeMode(mode);
    },
  };

  // Los protocolos se registran cuando el servicio existe (después de registrar las extensiones).
  function registerProtocolsLater() {
    if (S.services && S.services.hangingProtocolService) {
      registerProtocols();
    }
  }

  // ── Segunda matriz: utilidades que reutiliza public/ohif/exclie/visor-m2.js (sin cambiar nada de arriba) ──
  S.lib = { h, api, notify, libs, activeViewport, isStackViewport, isVolumeViewport, waitFor, renderAll, currentStudyUIDs,
    displaySetOfViewport, imagePlane, imageIdForSop, jumpToImage, listObjects, setAnnotationStyle, allAnnotations,
    selectedAnnotation, savePresentationState, saveKeyImages, saveErrorReason, showSaveError, roiStats, setProtocol, protocolId, injectCss, panelComponent,
    PANEL_RENDERERS, PROTOCOLS, buildProtocol, stack, series, priorRule, fmt, download, captureViewport };

  cfg.extensions = [...(cfg.extensions || []), extension];
  cfg.modes = [viewerMode, ...(cfg.modes || [])];
})();
