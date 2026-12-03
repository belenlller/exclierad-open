// Prueba de punta a punta de la colaboración en tiempo real (docs/COLABORACION.md) contra la app local con Reverb.
// Tres Chrome sin ventana, de distinto tamaño y con usuarios distintos (uno a varios), más un cuarto que entra
// tarde. Comprueba que lo que hace uno aparece en los demás, el modo «solo el anfitrión», el chat, la nota de voz
// y la foto del estado para quien entra tarde; mide los bytes por evento y guarda capturas.
//   node tools/colaboracion/prueba-punta-a-punta.mjs http://127.0.0.1:8765 <studyId> <studyImageId | pacs:UID> <carpeta>
// Con <studyImageId>, el estudio es un ZIP DICOM cargado a la app; con pacs:<StudyInstanceUID>, vive en el PACS.
// Requiere COLLAB_ENABLED=true, BROADCAST_CONNECTION=reverb y `php artisan reverb:start` corriendo. Datos ficticios.
import { launch, login, sleep } from './cdp.mjs';
import { mkdirSync, writeFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';

const [base = 'http://127.0.0.1:8765', studyId = '1', imageId = '1', out = 'storage/app/private/evidencia-colaboracion'] = process.argv.slice(2);
const PASS = process.env.DEMO_PASSWORD || 'password';
mkdirSync(out, { recursive: true });
const PACS = String(imageId).startsWith('pacs:');
const TARGET = PACS ? { study_instance_uid: String(imageId).slice(5) } : { study_image_id: Number(imageId) };
const QS = 'study_id=' + studyId + '&' + Object.entries(TARGET).map(([k, v]) => k + '=' + encodeURIComponent(v)).join('&');
const SHOT = PACS ? 'pacs-' : '';

const results = [];
const check = (name, ok, extra) => {
  results.push({ name, ok: !!ok, extra });
  console.log((ok ? 'OK   ' : 'FALLA') + ' ' + name + (extra !== undefined ? ' ' + JSON.stringify(extra).slice(0, 400) : ''));
};
const near = (a, b, tol = 0.01) => Array.isArray(a) ? Array.isArray(b) && a.length === b.length && a.every((x, i) => near(x, b[i], tol)) : Math.abs(a - b) <= tol * Math.max(1, Math.abs(a));
const sameView = (a, b) => !!a && !!b && a.t === b.t && near(a.cam.f, b.cam.f) && near(a.cam.s, b.cam.s) && near(a.cam.u, b.cam.u) && a.i === b.i && (!a.voi || near(a.voi, b.voi));

const A = await launch({ width: 1600, height: 1000, name: 'anfitrion' });
const B = await launch({ width: 1024, height: 700, name: 'invitado1' });
const C = await launch({ width: 1280, height: 800, name: 'invitado2' });
let D = null;
const all = [A, B, C];

// Bytes por evento: cada POST /estado que sale (cuerpo y cabeceras) y cada cuadro del WebSocket que llega.
function meter(p) {
  p.posts = [];
  p.on((m) => {
    if (m.method === 'Network.requestWillBeSent' && /\/colaboracion\/[0-9a-f-]+\/estado$/.test(m.params.request.url)) {
      p.posts.push({ id: m.params.requestId, body: (m.params.request.postData || '').length, k: JSON.parse(m.params.request.postData || '{}').k, headers: 0 });
    }
    if (m.method === 'Network.requestWillBeSentExtraInfo') {
      const r = p.posts.find((x) => x.id === m.params.requestId);
      if (r) r.headers = Object.entries(m.params.headers || {}).reduce((n, [k, v]) => n + k.length + String(v).length + 4, 0) + 60;
    }
  });
}
all.forEach(meter);

const rect = (p, key) => p.eval(`(() => { const g = window.__exclieCollab.internal.gridEntries().find(x => x.key === '${key}'); const vp = window.cornerstone.getRenderingEngines()[0].getViewport(g.viewportId); const b = vp.element.getBoundingClientRect(); return { x: b.x, y: b.y, w: b.width, h: b.height }; })()`);
async function activate(p, key) {
  const changed = await p.eval(`(() => { const C = window.__exclieCollab; const S = window.__exclieVisor.services; const g = C.internal.gridEntries().find(x => x.key === '${key}'); if (S.viewportGridService.getActiveViewportId() === g.viewportId) return false; S.viewportGridService.setActiveViewportId(g.viewportId); return true; })()`);
  if (changed) await sleep(400);
}
async function drag(p, key, dx, dy, button = 'left', from = [0.5, 0.5]) {
  await activate(p, key);
  const b = await rect(p, key);
  const x0 = b.x + b.w * from[0], y0 = b.y + b.h * from[1];
  const btn = { left: 1, right: 2, middle: 4 }[button];
  await p.send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: x0, y: y0 });
  await p.send('Input.dispatchMouseEvent', { type: 'mousePressed', x: x0, y: y0, button, buttons: btn, clickCount: 1 });
  for (let i = 1; i <= 10; i++) {
    await p.send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: x0 + dx * i / 10, y: y0 + dy * i / 10, button, buttons: btn });
    await sleep(30);
  }
  await p.send('Input.dispatchMouseEvent', { type: 'mouseReleased', x: x0 + dx, y: y0 + dy, button, buttons: 0, clickCount: 1 });
}
async function wheel(p, key, n) {
  const b = await rect(p, key);
  for (let i = 0; i < Math.abs(n); i++) {
    await p.send('Input.dispatchMouseEvent', { type: 'mouseWheel', x: b.x + b.w / 2, y: b.y + b.h / 2, deltaX: 0, deltaY: n > 0 ? 100 : -100 });
    await sleep(60);
  }
}
const view = (p, key) => p.eval(`(() => { const C = window.__exclieCollab; const vp = C.internal.viewportOfKey('${key}'); return vp ? C.internal.captureView('${key}', vp) : null; })()`);
const layout = (p) => p.eval('window.__exclieCollab.internal.captureLayout()');
// Espera a que las estaciones coincidan con la de referencia (tope en ms) y devuelve cuánto tardaron, o null.
async function converge(ref, others, keys, ms = 10000) {
  const t0 = Date.now();
  while (Date.now() - t0 < ms) {
    let ok = true;
    for (const k of keys) {
      const r = await view(ref, k);
      for (const o of others) ok = ok && sameView(r, await view(o, k));
    }
    if (ok) return Date.now() - t0;
    await sleep(250);
  }
  return null;
}
const lat = {};
const shot = (p, name) => p.screenshot(out + '/' + SHOT + name + '.png');
const online = (p) => p.eval('window.__exclieCollab.net.members.size');

async function enter(p, url) {
  await p.goto(url);
  await p.waitFor('window.__exclieCollab && window.__exclieCollab.ready && window.__exclieCollab.net.socketId && window.__exclieCollab.net.members.size > 0', 90000);
}

let joinUrl;
try {
  await login(A, base, 'radiologo@exclierad.test', PASS);
  await login(B, base, 'maestro@exclierad.test', PASS);
  await login(C, base, 'residente@exclierad.test', PASS);

  // 1) El anfitrión ve a quién puede invitar y abre la sesión (lo mismo que hace el botón «Colaborar»).
  const users = await A.eval(`fetch('/colaboracion/usuarios?${QS}', { headers: { Accept: 'application/json' } }).then(r => r.json())`);
  const idOf = (mail) => users.users.find((u) => u.name && u.name.length && mail) && null;
  void idOf;
  const ids = await A.eval(`fetch('/colaboracion/usuarios?${QS}', { headers: { Accept: 'application/json' } }).then(r => r.json()).then(d => d.users.filter(u => /Maestra|Residente R1/.test(u.name)).map(u => u.id))`);
  check('Invitables: los dos radiólogos aparecen', ids.length === 2, { users: users.users.map((u) => u.name) });
  const created = await A.eval(`(async () => { const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/); const r = await fetch('/colaboracion', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(m[1]) }, body: JSON.stringify({ study_id: ${studyId}, ...${JSON.stringify(TARGET)}, user_ids: ${JSON.stringify(ids)} }) }); return { status: r.status, body: await r.json() }; })()`);
  check('Sesión creada (uno a varios)', created.status === 201 && created.body.invited.length === 2, created);
  joinUrl = created.body.join_url;
  const uuid = created.body.uuid;

  // 2) El invitado ve el aviso en Interpretaciones.
  await B.goto(base + '/interpretations');
  const banner = await B.waitFor(`document.querySelector('[data-collab-join="${uuid}"]') ? document.querySelector('[data-collab-invitations]').innerText : null`, 30000).catch(() => null);
  check('Aviso de invitación en Interpretaciones del invitado', !!banner, banner);
  await shot(B, '01-invitacion-b');

  // 3) Entran los tres al visor (cada uno descarga sus imágenes).
  await Promise.all([enter(A, joinUrl), enter(B, joinUrl), enter(C, joinUrl)]);
  await A.waitFor('window.__exclieCollab.net.members.size === 3', 20000).catch(() => null);
  check('Presencia: los tres en línea', (await online(A)) === 3 && (await online(B)) === 3, { A: await online(A), B: await online(B), C: await online(C) });
  await sleep(1500);
  if (process.env.PRUEBA_DEBUG) console.log('disposiciones al entrar', JSON.stringify({ A: await layout(A), B: await layout(B) }));
  await shot(A, '02-entrada-a');

  // 4) 2D: A cambia ventana, zoom, desplazamiento y corte; B y C lo ven.
  await drag(A, 'p0', 80, -40, 'left');
  await drag(A, 'p0', 0, -60, 'right');
  await drag(A, 'p0', 50, 30, 'middle');
  await wheel(A, 'p0', 7);
  lat['2d A->B,C'] = await converge(A, [B, C], ['p0']);
  if (process.env.PRUEBA_DEBUG) console.log('tras gestos', JSON.stringify({ A: await layout(A), B: await layout(B), statsB: await B.eval('window.__exclieCollab.stats') }));
  let va = await view(A, 'p0');
  check('2D: lo que hace A aparece en B', sameView(va, await view(B, 'p0')), { a: va, b: await view(B, 'p0') });
  check('2D: lo que hace A aparece en C', sameView(va, await view(C, 'p0')));
  // Bidireccional: B mueve y A y C lo ven.
  await wheel(B, 'p0', -3);
  await drag(B, 'p0', -40, 20, 'left');
  lat['2d B->A,C'] = await converge(B, [A, C], ['p0']);
  const vb = await view(B, 'p0');
  check('2D bidireccional: lo que hace B aparece en A y C', sameView(vb, await view(A, 'p0')) && sameView(vb, await view(C, 'p0')), { b: vb, a: await view(A, 'p0') });
  await shot(A, '03-2d-a');
  await shot(B, '03-2d-b');
  await shot(C, '03-2d-c');

  // 5) MPR desde A y medición en el plano axial.
  await A.eval('(window.__exclieCollab.internal.markUser(), window.__exclieVisor.commandsManager.runCommand("exclieReconstruction", { mode: "MPR" }))');
  await A.waitFor('window.__exclieCollab.internal.captureLayout().proto === "mpr"', 30000);
  await B.waitFor('window.__exclieCollab.internal.captureLayout().proto === "mpr"', 30000).catch(() => null);
  await C.waitFor('window.__exclieCollab.internal.captureLayout().proto === "mpr"', 30000).catch(() => null);
  await sleep(3000);
  const la = await layout(A);
  check('MPR: B y C cambian a la misma disposición', JSON.stringify(la.vps) === JSON.stringify((await layout(B)).vps) && JSON.stringify(la.vps) === JSON.stringify((await layout(C)).vps), la.vps.map((v) => v.ori));
  await wheel(A, 'p1', 6);
  await drag(A, 'p2', 0, -50, 'right');
  await drag(A, 'p0', 70, 0, 'left');
  lat['mpr A->B,C'] = await converge(A, [B, C], ['p0', 'p1', 'p2']);
  let mprOk = true;
  for (const k of ['p0', 'p1', 'p2']) {
    const x = await view(A, k);
    mprOk = mprOk && sameView(x, await view(B, k)) && sameView(x, await view(C, k));
  }
  check('MPR: plano, corte, zoom y ventana de los 3 planos iguales en B y C', mprOk);
  await A.eval('window.__exclieVisor.commandsManager.runCommand("setToolActiveToolbar", { toolName: "Length" })');
  await sleep(300);
  await drag(A, 'p0', 120, 60, 'left', [0.4, 0.4]);
  await sleep(2000);
  const annA = await A.eval(`window.cornerstoneTools.annotation.state.getAllAnnotations().filter(a => a.metadata.toolName === 'Length').map(a => ({ u: a.annotationUID, p: a.data.handles.points }))`);
  const annOf = (p, u) => p.eval(`window.cornerstoneTools.annotation.state.getAnnotation('${u}')?.data.handles.points || null`);
  const pointsEq = (x, y) => !!x && !!y && x.flat().every((v, i) => Math.abs(v - y.flat()[i]) <= 0.006);
  check('Medición de A en B y C con los mismos puntos (mm del paciente)', annA[0] && pointsEq(annA[0].p, await annOf(B, annA[0].u)) && pointsEq(annA[0].p, await annOf(C, annA[0].u)), annA[0]);
  await shot(A, '04-mpr-medicion-a');
  await shot(B, '04-mpr-medicion-b');
  await shot(C, '04-mpr-medicion-c');

  // 6) Modo «solo el anfitrión»: B ya no publica (403 del servidor) y A no se mueve por B.
  const modeOk = await A.eval('window.__exclieCollab.setMode("host")');
  if (!modeOk) console.log('modo: error', JSON.stringify(await A.eval('window.__exclieCollab.stats.errors.slice(-3)')));
  await B.waitFor('window.__exclieCollab.canPublish === false', 10000).catch(() => null);
  check('Modo solo anfitrión: el invitado deja de publicar', (await B.eval('window.__exclieCollab.canPublish')) === false && (await C.eval('window.__exclieCollab.canPublish')) === false);
  const before = await view(A, 'p1');
  const st = await B.eval(`(async () => { const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/); const r = await fetch('/colaboracion/${uuid}/estado', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(m[1]) }, body: JSON.stringify({ c: 'forzado1', s: 999, k: 'view', p: { k: 'p1', t: 'o', cam: { p: [0, 0, 0], f: [0, 0, 0], u: [0, 1, 0], s: 5 } } }) }); return r.status; })()`);
  check('Modo solo anfitrión: el servidor rechaza al invitado aunque se salte el navegador (403)', st === 403, st);
  await wheel(B, 'p1', 4);
  await sleep(1500);
  check('Modo solo anfitrión: lo que mueve B no llega a A', sameView(before, await view(A, 'p1')));
  await wheel(A, 'p1', -2);
  await sleep(1500);
  check('Modo solo anfitrión: lo que mueve A sí llega a B', sameView(await view(A, 'p1'), await view(B, 'p1')));
  await shot(B, '05-solo-anfitrion-b');
  await A.eval('window.__exclieCollab.setMode("all")');
  await B.waitFor('window.__exclieCollab.canPublish === true', 10000).catch(() => null);

  // 7) Mensaje de texto de B y nota de voz de C (micrófono simulado de Chrome), entregados a todos.
  await B.eval('window.__exclieCollab.sendText("Mensaje de prueba: revisemos el plano axial.")');
  await A.waitFor(`window.__exclieCollab.net.info.messages.some(m => m.type === 'text')`, 10000).catch(() => null);
  const txtA = await A.eval(`window.__exclieCollab.net.info.messages.filter(m => m.type === 'text').map(m => m.body)`);
  const txtC = await C.eval(`window.__exclieCollab.net.info.messages.filter(m => m.type === 'text').map(m => m.body)`);
  check('Texto de B llega a A y C', txtA.includes('Mensaje de prueba: revisemos el plano axial.') && txtC.includes('Mensaje de prueba: revisemos el plano axial.'), { txtA, txtC });
  await C.eval('window.__exclieCollab.toggleRecording()');
  await sleep(2500);
  await C.eval('window.__exclieCollab.toggleRecording()');
  await A.waitFor(`window.__exclieCollab.net.info.messages.some(m => m.type === 'voice')`, 15000).catch(async () => console.log('voz: errores de C', JSON.stringify(await C.eval('window.__exclieCollab.stats.errors.slice(-3)'))));
  const voiceA = await A.eval(`window.__exclieCollab.net.info.messages.find(m => m.type === 'voice') || null`);
  const voiceB = await B.eval(`window.__exclieCollab.net.info.messages.find(m => m.type === 'voice') || null`);
  check('Nota de voz de C llega a A y B', !!voiceA && !!voiceB && voiceA.id === voiceB.id, voiceA);
  if (voiceA) {
    const audio = await A.eval(`fetch(${JSON.stringify(voiceA.url)}).then(async r => ({ status: r.status, type: r.headers.get('content-type'), bytes: (await r.arrayBuffer()).byteLength }))`);
    check('El audio se sirve a A (tipo y tamaño)', audio.status === 200 && /^audio\//.test(audio.type) && audio.bytes > 1000, audio);
    results.voice = { ...audio, duration_ms: voiceA.duration_ms };
  }
  await sleep(500);
  await shot(A, '06-chat-voz-a');

  // 8) Quien entra tarde recibe la foto: disposición MPR y la medición.
  const lateId = await A.eval(`fetch('/colaboracion/usuarios?${QS}', { headers: { Accept: 'application/json' } }).then(r => r.json()).then(d => d.users.filter(u => /Residente R2/.test(u.name)).map(u => u.id))`);
  await A.eval(`(async () => { const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/); await fetch('/colaboracion/${uuid}/invitar', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(m[1]) }, body: JSON.stringify({ user_ids: ${JSON.stringify(lateId)} }) }); })()`);
  D = await launch({ width: 1100, height: 760, name: 'tarde' });
  meter(D);
  await login(D, base, 'residente2@exclierad.test', PASS);
  await enter(D, joinUrl);
  await D.waitFor('window.__exclieCollab.internal.captureLayout().proto === "mpr"', 30000).catch(() => null);
  // Los volúmenes del MPR terminan de cargar en D después de aplicar la foto: se espera a que las vistas coincidan.
  const lateT0 = Date.now();
  for (let i = 0; i < 60; i++) {
    let same = true;
    for (const k of ['p0', 'p1', 'p2']) same = same && sameView(await view(A, k), await view(D, k));
    if (same) break;
    await sleep(500);
  }
  const annD = annA[0] ? await annOf(D, annA[0].u) : null;
  let lateOk = (await layout(D)).proto === 'mpr' && pointsEq(annA[0] && annA[0].p, annD);
  const lateViews = {};
  for (const k of ['p0', 'p1', 'p2']) {
    const a = await view(A, k), d = await view(D, k);
    lateViews[k] = sameView(a, d) ? 'igual' : { a, d };
    lateOk = lateOk && sameView(a, d);
  }
  check('Entrada tarde: D recibe MPR, vistas y la medición', lateOk, { proto: (await layout(D)).proto, ann: !!annD, ms: Date.now() - lateT0, vistas: lateViews });
  await shot(D, '07-entrada-tarde-d');

  // 8b) Cédula 68: el estado del estudio cambia en el RIS y llega solo a la sesión abierta (sin recargar).
  if (process.env.PRUEBA_SIN_ARTISAN !== '1') {
    const before68 = await B.eval('window.__exclieCollab.net.info.study.status_label');
    execFileSync('php', ['-d', 'opcache.enable_cli=0', 'artisan', 'tinker', '--execute', `$s = App\\Models\\Study::find(${studyId}); $s->status = $s->status === App\\Enums\\StudyStatus::EN_REVISION ? App\\Enums\\StudyStatus::EN_PROCESO : App\\Enums\\StudyStatus::EN_REVISION; $s->save();`], { stdio: 'ignore' });
    const after68 = await B.waitFor(`window.__exclieCollab.net.info.study.status_label !== ${JSON.stringify(before68)} && window.__exclieCollab.net.info.study.status_label`, 10000).catch(() => null);
    check('Cédula 68: el cambio de estado del estudio llega en línea a B', !!after68, { antes: before68, despues: after68 });
  }

  // 9) 3D desde A.
  await A.eval('(window.__exclieCollab.internal.markUser(), window.__exclieVisor.commandsManager.runCommand("exclieReconstruction", { mode: "3D" }))');
  await A.waitFor('window.__exclieCollab.internal.captureLayout().proto === "only3D"', 30000);
  await sleep(5000);
  await drag(A, 'p0', 90, 40, 'left');
  await sleep(2500);
  va = await view(A, 'p0');
  const v3 = await view(B, 'p0');
  check('3D: B gira la cámara igual que A', va && v3 && va.t === '3' && v3.t === '3' && near(va.cam.p, v3.cam.p) && near(va.cam.u, v3.cam.u), { a: va && va.cam, b: v3 && v3.cam });
  await shot(A, '08-3d-a');
  await shot(B, '08-3d-b');

  // Bytes por evento.
  const bytes = {};
  for (const p of [A, B, C]) {
    for (const r of p.posts) {
      const k = r.k || '?';
      (bytes[k] ||= { posts: 0, body: 0, headers: 0, maxBody: 0 });
      bytes[k].posts++;
      bytes[k].body += r.body;
      bytes[k].headers += r.headers;
      bytes[k].maxBody = Math.max(bytes[k].maxBody, r.body);
    }
  }
  const wsIn = {};
  for (const f of B.wsFrames.filter((x) => x.dir === 'in')) {
    let ev = 'otro';
    try {
      const m = JSON.parse(f.data);
      ev = m.event === 'state' ? 'state:' + JSON.parse(m.data).k : m.event;
    } catch (e) { /* cuadro no JSON */ }
    (wsIn[ev] ||= { frames: 0, bytes: 0, max: 0 });
    wsIn[ev].frames++;
    wsIn[ev].bytes += f.data.length;
    wsIn[ev].max = Math.max(wsIn[ev].max, f.data.length);
  }
  const summary = { http_post_por_tipo: bytes, websocket_recibido_en_B: wsIn, voz: results.voice || null, ms_hasta_coincidir_tras_el_ultimo_gesto: lat };
  console.log('BYTES', JSON.stringify(summary));
  writeFileSync(out + '/' + SHOT + 'bytes.json', JSON.stringify(summary, null, 2));
  for (const p of [A, B, C, D]) {
    const errs = await p.eval('window.__exclieCollab.stats.errors');
    const cons = p.console.filter((l) => /exception|Boundary/i.test(l)).map((l) => l.slice(0, 160));
    console.log('errores', p.name, JSON.stringify(errs), JSON.stringify(cons.slice(0, 4)));
  }
} finally {
  for (const p of [A, B, C, D]) if (p) await p.close();
}
const failed = results.filter((x) => !x.ok).length;
console.log(failed ? failed + ' comprobaciones fallaron' : 'todas las comprobaciones pasaron (' + results.length + ')');
process.exit(failed ? 1 : 0);
