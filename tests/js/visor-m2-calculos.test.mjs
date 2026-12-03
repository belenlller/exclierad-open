// Cálculos del visor para la segunda matriz (public/ohif/exclie/m2-calculos.js).
// Correr desde la raíz: node --test tests/js/visor-m2-calculos.test.mjs (también lo corre tests/Feature/VisorM2JsTest.php).
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

// El archivo es un script de navegador (el paquete es "type": "module"): se evalúa en un contexto aparte, igual
// que lo carga el visor, y deja sus funciones en self.ExclieM2Calc.
const sandbox = {};
vm.runInNewContext(fs.readFileSync(new URL('../../public/ohif/exclie/m2-calculos.js', import.meta.url), 'utf8'), { self: sandbox });
const raw = sandbox.ExclieM2Calc;
// Los objetos del otro contexto tienen otros prototipos: se copian por JSON para compararlos.
const plain = (v) => (v && typeof v === 'object' ? JSON.parse(JSON.stringify(v)) : v);
const C = Object.fromEntries(Object.entries(raw).map(([k, f]) => [k, typeof f === 'function' ? (...a) => plain(f(...a)) : f]));

test('LCC de Robinson: 45 mm son 11+0 y 84 mm son 13+6 (ventana de translucencia nucal)', () => {
  // EG = 8.052 × √LCC + 23.73 días; días cumplidos (sin redondear hacia arriba).
  assert.equal(C.gestationalAge('CRL', 45).short, '11s 0d');
  assert.equal(C.gestationalAge('CRL', 84).short, '13s 6d');
  assert.equal(C.gestationalAge('CRL', 10).totalDays, 49); // 8.052 × 3.1623 + 23.73 = 49.19
  assert.equal(C.gestationalAge('CRL', 84).inRange, true);
  assert.equal(C.gestationalAge('CRL', 120).inRange, false);
});

test('Hadlock 1984: las medidas de su tabla de referencia regresan su edad dentro de 1 DE de la tabla 1', () => {
  // Radiology 1984;152:497-501. Tabla de medidas predichas (cm) por edad menstrual y DE de cada ecuación.
  const sd = { BPD: 1.36, HC: 1.23, AC: 1.31, FL: 1.28 };
  const rows = [
    { ma: 20, BPD: 4.6, HC: 17.7, AC: 15.0, FL: 3.3 },
    { ma: 30, BPD: 7.6, HC: 28.4, AC: 26.1, FL: 5.8 },
  ];
  for (const r of rows) {
    for (const p of ['BPD', 'HC', 'AC', 'FL']) {
      const ga = C.gestationalAge(p, r[p] * 10);
      const weeks = ga.totalDays / 7;
      assert.ok(Math.abs(weeks - r.ma) <= sd[p], `${p} ${r[p]} cm dio ${weeks.toFixed(2)} semanas, esperado ${r.ma}`);
    }
  }
  // Valor exacto de la ecuación del DBP: 9.54 + 1.482 × 9 + 0.1676 × 81 = 36.45 semanas.
  assert.equal(C.gestationalAge('BPD', 90).totalDays, Math.floor(36.4536 * 7));
});

test('semanas y días en español, días cumplidos', () => {
  const ga = C.gestationalAge('FL', 70); // 35.90 semanas = 251.3 días
  assert.equal(ga.weeks, 35);
  assert.equal(ga.days, 6);
  assert.equal(ga.text, '35 semanas 6 días');
  assert.equal(C.gestationalAge('XX', 10), null);
  assert.equal(C.gestationalAge('FL', 0), null);
});

test('perímetro de elipse (Ramanujan) y unidades mm y cm', () => {
  assert.ok(Math.abs(C.ellipsePerimeter(10, 10) - 2 * Math.PI * 10) < 1e-9);
  assert.ok(Math.abs(C.ellipsePerimeter(50, 30) - 255.270) < 0.01);
  assert.equal(C.formatLength(23.456, 'mm'), '23.5 mm');
  assert.equal(C.formatLength(23.456, 'cm'), '2.35 cm');
});

test('SUV por peso: factor con decaimiento al inicio del estudio', () => {
  // 70 kg, 370 MBq de F-18 (vida media 6586.2 s) inyectados a las 10:00, serie a las 11:00.
  const r = C.suvFactor({ units: 'BQML', decayCorrection: 'START', weightKg: 70, totalDoseBq: 370e6, halfLifeS: 6586.2,
    injectionTime: '100000', seriesDate: '20260101', seriesTime: '110000', acquisitionTime: '110500' });
  const decayed = 370e6 * Math.pow(2, -3600 / 6586.2);
  assert.equal(r.error, null);
  assert.ok(Math.abs(r.factor - 70000 / decayed) < 1e-12);
  assert.ok(Math.abs(r.decayedDoseBq / 1e6 - 253.31) < 0.01); // 370 × 2^(-3600/6586.2) = 253.31 MBq
  // 5000 Bq/mL en esa serie son SUV 1.382 (5000 × 70000 / 253.31e6).
  assert.ok(Math.abs(5000 * r.factor - 1.3817) < 0.0001);
});

test('SUV: la hora de la serie posterior a la adquisición se recorta, y faltantes se reportan', () => {
  const base = { units: 'BQML', decayCorrection: 'START', weightKg: 80, totalDoseBq: 300e6, halfLifeS: 6586.2, injectionTime: '090000', seriesDate: '20260101' };
  const a = C.suvFactor({ ...base, seriesTime: '103000', acquisitionTime: '100000' });
  assert.equal(a.elapsedS, 3600);
  const b = C.suvFactor({ ...base, seriesTime: '003000', injectionTime: '233000' }); // cruza medianoche
  assert.equal(b.elapsedS, 3600);
  assert.match(C.suvFactor({ ...base, weightKg: 0, seriesTime: '100000' }).error, /weightKg/);
  assert.match(C.suvFactor({ ...base, units: 'CNTS', seriesTime: '100000' }).error, /Bq\/mL/);
  const dt = C.suvFactor({ ...base, injectionTime: '', injectionDateTime: '20260101093000', seriesTime: '103000' });
  assert.equal(dt.elapsedS, 3600);
});

test('plano de la imagen por ImageOrientationPatient y por PatientOrientation', () => {
  assert.equal(C.planeOf([1, 0, 0, 0, 1, 0]), 'axial');
  assert.equal(C.planeOf([0, 1, 0, 0, 0, -1]), 'sagital');
  assert.equal(C.planeOf([1, 0, 0, 0, 0, -1]), 'coronal');
  assert.equal(C.planeOf([0.7071, 0.7071, 0, 0, 0.7071, -0.7071]), 'oblicua');
  assert.equal(C.planeOf(null), null);
  assert.equal(C.planeFromPatientOrientation('A\\F'), 'sagital');
  assert.equal(C.planeFromPatientOrientation(['L', 'P']), 'axial');
});

test('triangulación: corte más cercano al punto', () => {
  const planes = [0, 5, 10, 15].map((z) => ({ ipp: [0, 0, z], normal: [0, 0, 1] }));
  assert.deepEqual(C.nearestSlice([3, 4, 11.9], planes), { index: 2, distance: 1.9000000000000004 });
});

test('columna: plantillas de vértebras y espacios, y propuesta según el plano', () => {
  assert.deepEqual(C.spineLabels('lumbar', 'vertebras'), ['L1', 'L2', 'L3', 'L4', 'L5', 'S1']);
  assert.deepEqual(C.spineLabels('lumbar', 'espacios'), ['L1-L2', 'L2-L3', 'L3-L4', 'L4-L5', 'L5-S1']);
  assert.deepEqual(C.spineLabels('cervical', 'espacios'), ['C2-C3', 'C3-C4', 'C4-C5', 'C5-C6', 'C6-C7', 'C7-T1']);
  assert.equal(C.spineLabels('toracica', 'vertebras').length, 12);
  assert.equal(C.spineLabels('toracica', 'espacios').at(-1), 'T12-L1');
  assert.equal(C.spineLabels('completa', 'espacios').length, 23);
  assert.deepEqual(C.spineLabels('lumbar', 'vertebras', 'asc').slice(0, 2), ['S1', 'L5']);
  assert.equal(C.proposeSpineKind('sagital'), 'vertebras');
  assert.equal(C.proposeSpineKind('axial'), 'espacios');
});

test('mastografía: lado, proyección y volteo hacia el borde torácico', () => {
  // Las cuatro del conjunto de demostración (CMMD): sin ViewPosition, con PatientOrientation.
  assert.deepEqual(C.mammoView({ laterality: 'R', patientOrientation: 'P\\L' }), { side: 'R', view: 'CC', flipH: false, chestWall: 'right', known: true });
  assert.deepEqual(C.mammoView({ laterality: 'L', patientOrientation: 'A\\R' }), { side: 'L', view: 'CC', flipH: false, chestWall: 'left', known: true });
  assert.equal(C.mammoView({ laterality: 'R', patientOrientation: 'P\\FL' }).view, 'MLO');
  assert.equal(C.mammoView({ laterality: 'L', patientOrientation: 'A\\FR' }).view, 'MLO');
  // Adquirida al revés: hay que voltearla.
  assert.equal(C.mammoView({ laterality: 'R', patientOrientation: 'A\\R' }).flipH, true);
  assert.equal(C.mammoView({ laterality: 'L', patientOrientation: 'P\\L', viewPosition: 'CC' }).flipH, true);
  assert.equal(C.mammoView({ viewCode: 'SCT:399368009', laterality: 'L' }).view, 'MLO');
  assert.equal(C.mammoSlot({ side: 'L', view: 'MLO' }), 3);
  // Tomosíntesis del conjunto de demostración (EA1141): códigos SNOMED RT y lateralidad por cuadro.
  assert.equal(C.mammoView({ laterality: 'R', viewCode: 'SRT:R-10242' }).view, 'CC');
  assert.equal(C.mammoView({ laterality: 'L', viewCode: 'SRT:R-10226' }).view, 'MLO');
  // Sin PatientOrientation se deduce de ImageOrientationPatient: fila hacia +Y es posterior.
  assert.deepEqual(C.patientOrientationFromIop([0, 1, 0, 1, 0, 6.1e-17]), ['P', 'L']);
  assert.deepEqual(C.patientOrientationFromIop([0, -1, 0, 0, 0, -1]), ['A', 'F']);
  assert.equal(C.mammoView({ laterality: 'R', patientOrientation: C.patientOrientationFromIop([0, 1, 0, 1, 0, 0]), viewCode: 'SRT:R-10242' }).flipH, false);
  assert.equal(C.mammoSlot({ side: 'R', view: 'ML' }), 2);
});

test('modalidad principal para recordar la disposición', () => {
  assert.equal(C.mainModality(['SR', 'CT', 'PT']), 'PT');
  assert.equal(C.mainModality(['MG', 'KO']), 'MG');
  assert.equal(C.mainModality(['SR']), '*');
});
