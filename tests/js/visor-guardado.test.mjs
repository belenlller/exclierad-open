// Aviso de guardado fallido en el visor (public/ohif/exclie/visor-exclie.js), meta M-001 punto 3: si guardar el
// GSPS o el KO falla, sale una caja en español llano que se queda hasta que la persona la cierra.
// Correr desde la raíz: node --test tests/js/visor-guardado.test.mjs (también lo corre tests/Feature/ViewerObjectsTest.php).
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const SRC = fs.readFileSync(new URL('../../public/ohif/exclie/visor-exclie.js', import.meta.url), 'utf8');

// Lo que el servidor contestaba antes del arreglo: salida de dcmpschk con el nombre del paciente (ficticio).
const TECNICO = 'El estado de presentación no pasó la validación de DCMTK (dcmpschk): E: Error: Attribute value does not conform '
  + 'to data type definition. E: Affected attribute: PatientName (0010,0010), Type PN E: Attribute value : [NÚÑEZ PEÑA^JESÚS]';

// DOM mínimo: lo que usan h(), la caja de aviso y document.getElementById.
class FakeNode {
  constructor(tag) {
    this.tagName = tag;
    this.children = [];
    this.attrs = {};
    this.style = {};
    this.listeners = {};
    this.parent = null;
    this.text = '';
  }

  appendChild(c) {
    c.parent = this;
    this.children.push(c);
    return c;
  }

  setAttribute(k, v) {
    this.attrs[k] = String(v);
  }

  getAttribute(k) {
    return k in this.attrs ? this.attrs[k] : null;
  }

  addEventListener(type, fn) {
    (this.listeners[type] ||= []).push(fn);
  }

  click() {
    (this.listeners.click || []).forEach((fn) => fn({}));
  }

  remove() {
    if (this.parent) {
      this.parent.children = this.parent.children.filter((c) => c !== this);
      this.parent = null;
    }
  }

  get textContent() {
    return this.text + this.children.map((c) => c.textContent).join('');
  }
}

// Carga el script como el visor (script de navegador, no módulo) con OHIF y Cornerstone simulados: una anotación
// ficticia sobre una imagen del estudio 1.2.3. `respond` decide la respuesta del servidor a cada POST.
function load(respond) {
  const body = new FakeNode('body');
  const all = (n) => [n, ...n.children.flatMap(all)];
  const document = {
    body,
    cookie: 'XSRF-TOKEN=prueba',
    createElement: (t) => new FakeNode(t),
    createTextNode: (s) => Object.assign(new FakeNode('#text'), { text: String(s) }),
    getElementById: (id) => all(body).find((n) => n.attrs.id === id) || null,
  };
  const timers = [];
  const logged = [];
  const shown = [];
  const posts = [];
  const window = { config: {} };
  const fetch = async (url, opts) => {
    posts.push(url);
    const [status, data] = respond(url, opts);
    return { ok: status >= 200 && status < 300, status, text: async () => JSON.stringify(data) };
  };
  vm.runInNewContext(SRC, {
    window, document, fetch, Node: FakeNode, URLSearchParams, location: { search: '?StudyInstanceUIDs=1.2.3' },
    console: { info() {}, warn() {}, log() {}, error: (...a) => logged.push(a) },
    setTimeout: (fn, ms) => timers.push(ms), clearTimeout() {},
  });
  const S = window.__exclieVisor;
  const meta = {
    generalSeriesModule: { studyInstanceUID: '1.2.3', seriesInstanceUID: '1.2.3.4' },
    sopCommonModule: { sopInstanceUID: '1.2.3.4.5', sopClassUID: '1.2.840.10008.5.1.4.1.1.2' },
    imagePixelModule: { rows: 256, columns: 256 },
    imagePlaneModule: {},
  };
  const ann = { metadata: { referencedImageId: 'wadors:/estudio/imagen', toolName: 'ArrowAnnotate' }, data: { handles: { points: [[10, 10, 0], [20, 20, 0]] }, text: 'Nódulo' } };
  const libs = {
    cornerstone: { metaData: { get: (type) => meta[type] }, utilities: { worldToImageCoords: (id, p) => p } },
    cornerstoneTools: { annotation: { state: { getAllAnnotations: () => [ann] } } },
  };
  S.services = {
    viewportGridService: { getActiveViewportId: () => null },
    cornerstoneViewportService: { getCornerstoneViewport: () => null },
    uiNotificationService: { show: (o) => shown.push(o) },
  };
  S.extensionManager = { getModuleEntry: () => ({ exports: { getCornerstoneLibraries: () => libs } }) };
  S.refreshPanels = () => {};
  S.keyImages.set('1.2.3.4.5', { study: '1.2.3', series: '1.2.3.4', sop: '1.2.3.4.5', sopClass: meta.sopCommonModule.sopClassUID });
  const notice = () => document.getElementById('exclie-aviso-guardado');
  return { S, L: S.lib, notice, timers, logged, shown, posts };
}

test('la causa sale del código HTTP, en español llano y sin el texto técnico del servidor', () => {
  const { L } = load(() => [500, {}]);
  const reason = (status) => L.saveErrorReason(Object.assign(new Error(TECNICO), { status }));
  assert.equal(reason(422), 'El archivo que se arma para el PACS no pasó la revisión de formato.');
  assert.match(reason(401), /sesión terminó/);
  assert.match(reason(419), /sesión terminó/);
  assert.match(reason(403), /permiso/);
  assert.match(reason(404), /No se encontró el estudio/);
  assert.match(reason(429), /límite de espacio/);
  assert.match(reason(507), /límite de espacio/);
  assert.match(reason(503), /no está disponible/);
  assert.match(reason(502), /no aceptó el archivo/);
  assert.match(reason(500), /error inesperado/);
  assert.match(L.saveErrorReason(new TypeError('Failed to fetch')), /conexión/);
  assert.match(L.saveErrorReason(new TypeError("Cannot read properties of undefined (reading 'x')")), /error inesperado/);
  for (const s of [400, 401, 403, 404, 419, 422, 429, 500, 502, 503, 504, 507]) {
    assert.doesNotMatch(reason(s), /dcmpschk|DCMTK|NÚÑEZ|Attribute|PACS_ORTHANC|Orthanc/);
  }
});

test('si el servidor rechaza el GSPS, el aviso se queda hasta cerrarlo y no muestra el texto técnico', async () => {
  const env = load(() => [422, { message: TECNICO }]);

  const res = await env.L.savePresentationState('Nódulo');

  assert.equal(res, null);
  assert.deepEqual(env.posts, ['/api/viewer/presentation-states']);
  const box = env.notice();
  assert.ok(box, 'no salió el aviso');
  assert.equal(box.getAttribute('role'), 'alert');
  assert.equal(box.getAttribute('data-accion'), 'gsps');
  assert.match(box.textContent, /^No se guardó el estado de presentación en el PACS\./);
  assert.match(box.textContent, /no pasó la revisión de formato\. Tus anotaciones siguen en pantalla\./);
  assert.doesNotMatch(box.textContent, /dcmpschk|DCMTK|NÚÑEZ|Attribute/);
  // No hay temporizador que lo quite ni notificación de OHIF (esas se van solas a los 2.5 s).
  assert.deepEqual(env.timers, []);
  assert.deepEqual(env.shown, []);
  // El detalle técnico queda en la consola para soporte.
  assert.ok(env.logged.length > 0);

  const close = box.children.find((c) => c.tagName === 'button');
  assert.equal(close.textContent, 'Cerrar');
  close.click();
  assert.equal(env.notice(), null);
});

test('cualquier otra causa también deja el aviso, y un segundo error lo reemplaza en vez de apilarse', async () => {
  const env = load(() => [503, { message: 'El PACS no tiene configurada la escritura del visor (PACS_ORTHANC_WRITE_USER y PACS_ORTHANC_WRITE_PASSWORD).' }]);
  await env.L.savePresentationState('A');
  assert.match(env.notice().textContent, /no está disponible en este servidor/);
  assert.doesNotMatch(env.notice().textContent, /PACS_ORTHANC/);

  // Falla antes de llegar al servidor (un error de programación o de OHIF): mismo aviso, causa genérica.
  env.S.extensionManager = null;
  assert.equal(await env.L.savePresentationState('A'), null);
  assert.match(env.notice().textContent, /Ocurrió un error inesperado\./);
  const boxes = [];
  const walk = (n) => {
    if (n.attrs.id === 'exclie-aviso-guardado') {
      boxes.push(n);
    }
    n.children.forEach(walk);
  };
  walk(env.notice().parent);
  assert.equal(boxes.length, 1);
});

test('el KO usa el mismo aviso; guardar bien quita solo el aviso de esa misma acción', async () => {
  let status = 422;
  const env = load(() => [status, status === 201 ? { sop: '2.25.1' } : { message: TECNICO }]);

  assert.equal(await env.L.savePresentationState('A'), null);
  assert.equal(env.notice().getAttribute('data-accion'), 'gsps');

  // El KO se guarda bien: el aviso del GSPS sigue ahí.
  status = 201;
  assert.equal((await env.L.saveKeyImages()).sop, '2.25.1');
  assert.equal(env.notice().getAttribute('data-accion'), 'gsps');

  // El GSPS se guarda bien en el siguiente intento: su aviso se va y sale la confirmación normal.
  assert.equal((await env.L.savePresentationState('A')).sop, '2.25.1');
  assert.equal(env.notice(), null);
  assert.ok(env.shown.some((o) => /guardado en el PACS/.test(o.message)));

  status = 422;
  assert.equal(await env.L.saveKeyImages(), null);
  assert.match(env.notice().textContent, /^No se guardó la selección de imágenes clave en el PACS\..*Tus imágenes marcadas siguen seleccionadas\./);
});
