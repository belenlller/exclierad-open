/*
 * Cálculos puros del visor para la segunda matriz (renglones 31, 35, 37 y 38). Sin DOM ni Cornerstone, para
 * probarlos con `node --test tests/js/visor-m2-calculos.test.mjs`. En el navegador quedan en window.ExclieM2Calc.
 * Documentación: docs/VISOR_MATRIZ2.md.
 */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) {
    module.exports = factory();
  } else {
    root.ExclieM2Calc = factory();
  }
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  // ── Edad gestacional (renglón 31) ────────────────────────────────────────────────────────────────────
  // LCC (longitud cráneo caudal, CRL): Robinson HP, Fleming JE. A critical evaluation of sonar «crown-rump
  // length» measurements. Br J Obstet Gynaecol 1975;82:702-710. EG (días) = 8.052 × √LCC(mm) + 23.73.
  // DBP, CC, CA y LF: Hadlock FP, Deter RL, Harrist RB, Park SK. Estimating fetal age: computer-assisted
  // analysis of multiple fetal growth parameters. Radiology 1984;152:497-501, tabla 1 (medidas en cm,
  // resultado en semanas de edad menstrual).
  const GA_PARAMS = {
    CRL: { label: 'Longitud cráneo caudal (LCC)', tool: 'Length', minMm: 5, maxMm: 84, source: 'Robinson y Fleming, BJOG 1975' },
    BPD: { label: 'Diámetro biparietal (DBP)', tool: 'Length', minMm: 20, maxMm: 105, source: 'Hadlock y cols., Radiology 1984' },
    HC: { label: 'Circunferencia cefálica (CC)', tool: 'EllipticalROI', minMm: 80, maxMm: 380, source: 'Hadlock y cols., Radiology 1984' },
    AC: { label: 'Circunferencia abdominal (CA)', tool: 'EllipticalROI', minMm: 60, maxMm: 420, source: 'Hadlock y cols., Radiology 1984' },
    FL: { label: 'Longitud del fémur (LF)', tool: 'Length', minMm: 8, maxMm: 85, source: 'Hadlock y cols., Radiology 1984' },
  };

  function gaWeeks(param, mm) {
    const cm = mm / 10;
    switch (param) {
      case 'CRL':
        return (8.052 * Math.sqrt(mm) + 23.73) / 7;
      case 'BPD':
        return 9.54 + 1.482 * cm + 0.1676 * cm * cm;
      case 'HC':
        return 8.96 + 0.54 * cm + 0.0003 * cm * cm * cm;
      case 'AC':
        return 8.14 + 0.753 * cm + 0.0036 * cm * cm;
      case 'FL':
        return 10.35 + 2.46 * cm + 0.17 * cm * cm;
      default:
        return NaN;
    }
  }

  /** Edad gestacional en semanas y días a partir de una medida en mm. */
  function gestationalAge(param, mm) {
    const p = GA_PARAMS[param];
    const value = Number(mm);
    if (!p || !(value > 0)) {
      return null;
    }
    // Días cumplidos, como se informa la edad gestacional (11+0 empieza en el día 77).
    const totalDays = Math.floor(gaWeeks(param, value) * 7 + 1e-9);
    const weeks = Math.floor(totalDays / 7);
    const days = totalDays - weeks * 7;
    return {
      param,
      label: p.label,
      mm: value,
      totalDays,
      weeks,
      days,
      text: weeks + ' semanas ' + days + (days === 1 ? ' día' : ' días'),
      short: weeks + 's ' + days + 'd',
      inRange: value >= p.minMm && value <= p.maxMm,
      source: p.source,
    };
  }

  /** Perímetro de una elipse por la segunda aproximación de Ramanujan (semiejes a y b). */
  function ellipsePerimeter(a, b) {
    const h = Math.pow(a - b, 2) / Math.pow(a + b, 2);
    return Math.PI * (a + b) * (1 + (3 * h) / (10 + Math.sqrt(4 - 3 * h)));
  }

  // ── Unidades (renglón 31) ────────────────────────────────────────────────────────────────────────────
  function formatLength(mm, unit) {
    if (mm === null || mm === undefined || Number.isNaN(Number(mm))) {
      return '-';
    }
    const v = unit === 'cm' ? Number(mm) / 10 : Number(mm);
    return v.toLocaleString('es-MX', { minimumFractionDigits: unit === 'cm' ? 2 : 1, maximumFractionDigits: unit === 'cm' ? 2 : 1 }) + ' ' + (unit === 'cm' ? 'cm' : 'mm');
  }

  // ── SUV de PET (renglón 31) ──────────────────────────────────────────────────────────────────────────
  // SUV por peso corporal: SUVbw = C(Bq/mL) × peso(g) / dosis corregida por decaimiento al inicio del estudio.
  // Sigue el pseudocódigo de QIBA y del grupo QIN de la Universidad de Washington (Kinahan), que es el que
  // implementa la librería abierta @cornerstonejs/calculate-suv: con DecayCorrection START y Units BQML, la
  // hora de referencia es SeriesTime salvo que sea posterior a la primera AcquisitionTime.

  /** Segundos desde la medianoche de un TM de DICOM (HHMMSS.ffffff, también HH:MM:SS). */
  function dicomTimeToSeconds(tm) {
    const s = String(tm || '').replace(/:/g, '').trim();
    const m = s.match(/^(\d{2})(\d{2})?(\d{2})?(\.\d+)?$/);
    if (!m) {
      return null;
    }
    return Number(m[1]) * 3600 + Number(m[2] || 0) * 60 + Number(m[3] || 0) + Number(m[4] || 0);
  }

  /** Fecha y hora DICOM (DA + TM o DT) a segundos absolutos (UTC ingenuo, sirve para restar). */
  function dicomDateTimeToSeconds(date, time) {
    const d = String(date || '').match(/^(\d{4})(\d{2})(\d{2})/);
    const t = dicomTimeToSeconds(time);
    if (!d || t === null) {
      return null;
    }
    return Date.UTC(Number(d[1]), Number(d[2]) - 1, Number(d[3])) / 1000 + t;
  }

  /**
   * Factor que convierte el valor del pixel (Bq/mL, ya con pendiente e intercepto) a SUVbw.
   * meta: { units, decayCorrection, weightKg, totalDoseBq, halfLifeS, injectionDateTime?, injectionTime,
   *         seriesDate, seriesTime, acquisitionDate?, acquisitionTime? }
   */
  function suvFactor(meta) {
    const m = meta || {};
    const missing = [];
    if (String(m.units || '').toUpperCase() !== 'BQML') {
      return { factor: null, error: 'Las unidades de la serie no son Bq/mL (Units = ' + (m.units || 'vacío') + ').' };
    }
    const corr = String(m.decayCorrection || '').toUpperCase();
    if (corr !== 'START' && corr !== 'ADMIN') {
      return { factor: null, error: 'Corrección de decaimiento no soportada (' + (corr || 'vacía') + ').' };
    }
    ['weightKg', 'totalDoseBq', 'halfLifeS'].forEach((k) => {
      if (!(Number(m[k]) > 0)) {
        missing.push(k);
      }
    });
    let inj = null;
    if (m.injectionDateTime) {
      const dt = String(m.injectionDateTime).match(/^(\d{8})(\d{2,6}(\.\d+)?)/);
      inj = dt ? dicomDateTimeToSeconds(dt[1], dt[2]) : null;
    }
    if (inj === null) {
      inj = dicomDateTimeToSeconds(m.seriesDate, m.injectionTime);
    }
    let scan = dicomDateTimeToSeconds(m.seriesDate, m.seriesTime);
    const acq = dicomDateTimeToSeconds(m.acquisitionDate || m.seriesDate, m.acquisitionTime);
    if (scan !== null && acq !== null && scan > acq) {
      scan = acq;
    }
    if (inj === null) {
      missing.push('injectionTime');
    }
    if (scan === null) {
      missing.push('seriesTime');
    }
    if (missing.length) {
      return { factor: null, error: 'Faltan datos en la cabecera: ' + missing.join(', ') + '.' };
    }
    let elapsed = scan - inj;
    if (elapsed < 0) {
      // Inyección registrada «después» del estudio: casi siempre cruzó la medianoche.
      elapsed += 86400;
    }
    const decayed = corr === 'ADMIN' ? Number(m.totalDoseBq) : Number(m.totalDoseBq) * Math.pow(2, -elapsed / Number(m.halfLifeS));
    return { factor: (Number(m.weightKg) * 1000) / decayed, elapsedS: elapsed, decayedDoseBq: decayed, error: null };
  }

  // ── Orientación de la imagen (renglones 37 y 38) ─────────────────────────────────────────────────────

  function cross(a, b) {
    return [a[1] * b[2] - a[2] * b[1], a[2] * b[0] - a[0] * b[2], a[0] * b[1] - a[1] * b[0]];
  }

  /** Plano de una imagen por su ImageOrientationPatient: axial, sagital, coronal u oblicua. */
  function planeOf(iop) {
    const v = (iop || []).map(Number);
    if (v.length < 6 || v.some((x) => Number.isNaN(x))) {
      return null;
    }
    const n = cross(v.slice(0, 3), v.slice(3, 6)).map(Math.abs);
    const max = Math.max(n[0], n[1], n[2]);
    if (max < 0.8) {
      return 'oblicua';
    }
    return ['sagital', 'coronal', 'axial'][n.indexOf(max)];
  }

  /** Plano propuesto con la orientación del paciente (0020,0020) cuando no hay ImageOrientationPatient. */
  function planeFromPatientOrientation(po) {
    const parts = (Array.isArray(po) ? po : String(po || '').split('\\')).map((s) => String(s).toUpperCase());
    if (parts.length < 2) {
      return null;
    }
    const axis = (s) => (/[LR]/.test(s[0] || '') ? 'x' : /[AP]/.test(s[0] || '') ? 'y' : /[HF]/.test(s[0] || '') ? 'z' : null);
    const a = axis(parts[0]);
    const b = axis(parts[1]);
    const set = [a, b].sort().join('');
    return { xy: 'axial', xz: 'coronal', yz: 'sagital' }[set] || null;
  }

  function distanceToPlane(point, ipp, normal) {
    return (point[0] - ipp[0]) * normal[0] + (point[1] - ipp[1]) * normal[1] + (point[2] - ipp[2]) * normal[2];
  }

  /** Índice del corte cuyo plano queda más cerca del punto (triangulación) y su distancia en mm. */
  function nearestSlice(point, planes) {
    let best = -1;
    let dist = Infinity;
    (planes || []).forEach((p, i) => {
      if (!p || !p.ipp || !p.normal) {
        return;
      }
      const d = Math.abs(distanceToPlane(point, p.ipp, p.normal));
      if (d < dist) {
        dist = d;
        best = i;
      }
    });
    return { index: best, distance: dist };
  }

  // ── Etiquetado de columna (renglón 38) ───────────────────────────────────────────────────────────────
  const SPINE = ['C1', 'C2', 'C3', 'C4', 'C5', 'C6', 'C7', 'T1', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'T8', 'T9', 'T10', 'T11', 'T12', 'L1', 'L2', 'L3', 'L4', 'L5', 'S1'];
  const SPINE_TEMPLATES = {
    cervical: { label: 'Cervical', from: 'C1', to: 'C7' },
    toracica: { label: 'Torácica', from: 'T1', to: 'T12' },
    lumbar: { label: 'Lumbar y sacro', from: 'L1', to: 'S1' },
    completa: { label: 'Columna completa', from: 'C1', to: 'S1' },
  };

  /**
   * Etiquetas de una plantilla: vértebras («L3») o espacios intervertebrales («L3-L4»). Entre C1 y C2 no hay
   * disco, así que la lista de espacios empieza en C2-C3. `direction` = 'desc' (de arriba abajo) o 'asc'.
   */
  function spineLabels(template, kind, direction) {
    const t = SPINE_TEMPLATES[template] || SPINE_TEMPLATES.lumbar;
    const a = SPINE.indexOf(t.from);
    const b = SPINE.indexOf(t.to);
    let out;
    if (kind === 'espacios') {
      out = [];
      // Cada espacio va de una vértebra de la plantilla a la siguiente (C7-T1, T12-L1, L5-S1); S1 es el tope.
      for (let i = Math.max(a, 1); i < Math.min(b + 1, SPINE.length - 1); i++) {
        out.push(SPINE[i] + '-' + SPINE[i + 1]);
      }
    } else {
      out = SPINE.slice(a, b + 1);
    }
    return direction === 'asc' ? out.slice().reverse() : out;
  }

  /** Tipo de etiqueta propuesto según el plano: vértebras en sagital o coronal, espacios en axial. */
  function proposeSpineKind(plane) {
    return plane === 'axial' ? 'espacios' : 'vertebras';
  }

  // ── Mastografía (renglón 35) ─────────────────────────────────────────────────────────────────────────

  /**
   * Lado, proyección y si hay que voltear la imagen para que el borde torácico quede hacia el centro de la
   * pantalla (convención de lectura: derecha con el tórax a la derecha de su visor, izquierda con el tórax a la
   * izquierda, espalda con espalda). meta: { laterality, patientOrientation, viewPosition, viewCode }.
   */
  function mammoView(meta) {
    const m = meta || {};
    const po = (Array.isArray(m.patientOrientation) ? m.patientOrientation : String(m.patientOrientation || '').split('\\')).map((s) => String(s || '').toUpperCase());
    let side = String(m.laterality || '').toUpperCase().slice(0, 1);
    if (side !== 'R' && side !== 'L') {
      // Sin lateralidad: el lado que apunta la columna en CC (L o R) es el lateral de la mama.
      side = po[1] && /^[LR]$/.test(po[1].slice(-1)) ? (po[1].slice(-1) === 'L' ? 'R' : 'L') : '';
    }
    let view = String(m.viewPosition || '').toUpperCase();
    const code = String(m.viewCode || '');
    if (!view) {
      // SNOMED CT y sus equivalentes SNOMED RT antiguos (R-10242 CC, R-10226 MLO, R-10224 ML), que aún usan
      // muchos equipos de tomosíntesis.
      if (code.includes('399162004') || code.includes('R-10242')) {
        view = 'CC';
      } else if (code.includes('399368009') || code.includes('R-10226')) {
        view = 'MLO';
      } else if (code.includes('399260004') || code.includes('R-10224')) {
        view = 'ML';
      } else if (po[1]) {
        view = /[FH]/.test(po[1]) ? 'MLO' : 'CC';
      }
    }
    const row = (po[0] || '').slice(0, 1);
    // La fila apunta a P (posterior, el tórax) o a A (anterior, el pezón).
    const flipH = (side === 'R' && row === 'A') || (side === 'L' && row === 'P');
    return { side, view, flipH, chestWall: side === 'R' ? 'right' : side === 'L' ? 'left' : null, known: !!(side && row) };
  }

  /** Letra de orientación (L, R, A, P, H, F) del eje dominante de un vector de cosenos directores. */
  function orientationLetter(v) {
    const a = (v || []).map(Number);
    if (a.length < 3 || a.some((x) => Number.isNaN(x))) {
      return '';
    }
    const i = [0, 1, 2].reduce((best, k) => (Math.abs(a[k]) > Math.abs(a[best]) ? k : best), 0);
    return [['R', 'L'], ['A', 'P'], ['F', 'H']][i][a[i] > 0 ? 1 : 0];
  }

  /** PatientOrientation («P\\L») deducida de ImageOrientationPatient cuando la cabecera no la trae. */
  function patientOrientationFromIop(iop) {
    const v = (iop || []).map(Number);
    return v.length >= 6 ? [orientationLetter(v.slice(0, 3)), orientationLetter(v.slice(3, 6))] : null;
  }

  /** Orden de lectura de las cuatro proyecciones: RCC, LCC, RMLO, LMLO. */
  function mammoSlot(v) {
    const view = v.view === 'ML' ? 'MLO' : v.view;
    const order = ['R:CC', 'L:CC', 'R:MLO', 'L:MLO'];
    return order.indexOf(v.side + ':' + view);
  }

  // ── Preferencias de disposición (renglones 19 y 34) ──────────────────────────────────────────────────
  const MODALITY_ORDER = ['MG', 'PT', 'CT', 'MR', 'US', 'NM', 'XA', 'RF', 'DX', 'CR', 'OT'];

  /** Modalidad principal de un estudio para guardar la disposición (sin SR, PR, KO, SEG ni RTSTRUCT). */
  function mainModality(mods) {
    const list = (mods || []).map((m) => String(m).toUpperCase()).filter((m) => !['SR', 'PR', 'KO', 'SEG', 'RTSTRUCT', 'DOC'].includes(m));
    for (const m of MODALITY_ORDER) {
      if (list.includes(m)) {
        return m;
      }
    }
    return list[0] || '*';
  }

  return {
    GA_PARAMS,
    gestationalAge,
    ellipsePerimeter,
    formatLength,
    dicomTimeToSeconds,
    dicomDateTimeToSeconds,
    suvFactor,
    planeOf,
    planeFromPatientOrientation,
    nearestSlice,
    SPINE_TEMPLATES,
    spineLabels,
    proposeSpineKind,
    mammoView,
    mammoSlot,
    orientationLetter,
    patientOrientationFromIop,
    mainModality,
  };
});
