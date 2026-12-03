// Sonda de la parte incierta (docs/COLABORACION.md): sincronizar MPR y anotaciones entre dos navegadores con
// ventanas de distinto tamaño, sin Reverb. Los mensajes que publica cada visor (transporte de prueba,
// collabtest=1) se pasan al otro con __exclieCollab.receive. Uso:
//   node tools/colaboracion/sonda-sincronizacion.mjs http://127.0.0.1:8765 <studyImageId> <carpeta-capturas>
import { launch, login, sleep } from './cdp.mjs';
import { mkdirSync } from 'node:fs';

const [base = 'http://127.0.0.1:8765', imageId = '1', out = 'storage/app/private/evidencia-colaboracion'] = process.argv.slice(2);
mkdirSync(out, { recursive: true });
const A = await launch({ width: 1600, height: 1000, name: 'a' });
const B = await launch({ width: 1024, height: 700, name: 'b' });
const results = [];
const mark = async (t) => { for (const p of [A, B]) await p.eval('console.log(' + JSON.stringify('PASO ' + t) + ')').catch(() => {}); };
const check = (name, ok, extra) => { results.push({ name, ok: !!ok, extra }); console.log((ok ? 'OK   ' : 'FALLA') + ' ' + name + (extra ? ' ' + JSON.stringify(extra) : '')); };

async function open(p, email) {
  await login(p, base, email, 'password');
  const l = await p.eval(`fetch('/api/dicomweb/launch/${imageId}',{headers:{Accept:'application/json'}}).then(r=>r.json())`);
  await p.goto(base + l.viewer_url + '&collab=00000000-0000-4000-8000-000000000001&collabtest=1');
  await p.waitFor('window.__exclieCollab && window.__exclieCollab.ready', 90000);
}

let relaying = true;
let bytes = { ab: [], ba: [] };
async function relay() {
  while (relaying) {
    for (const [from, to, tag] of [[A, B, 'ab'], [B, A, 'ba']]) {
      const msgs = await from.eval('(() => { const o = window.__exclieCollab.outbox.splice(0); return o; })()').catch(() => []);
      for (const m of msgs) {
        bytes[tag].push({ k: JSON.parse(m).k, n: Buffer.byteLength(m) });
        await to.eval('window.__exclieCollab.receive(' + m + ')').catch((e) => console.log('receive', e.message));
      }
    }
    await sleep(40);
  }
}

const rect = (p, key) => p.eval(`(() => { const g = window.__exclieCollab.internal.gridEntries().find(x => x.key === '${key}'); const vp = window.cornerstone.getRenderingEngines()[0].getViewport(g.viewportId); const b = vp.element.getBoundingClientRect(); return { x: b.x, y: b.y, w: b.width, h: b.height }; })()`);
// En OHIF el primer clic sobre un visor inactivo solo lo activa: se activa antes (como el clic previo del usuario).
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
  for (let i = 1; i <= 8; i++) {
    await p.send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: x0 + dx * i / 8, y: y0 + dy * i / 8, button, buttons: btn });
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
const near = (a, b, tol = 0.05) => Array.isArray(a) ? a.length === b.length && a.every((x, i) => near(x, b[i], tol)) : Math.abs(a - b) <= tol * Math.max(1, Math.abs(a));
function sameView(a, b) {
  if (!a || !b) return false;
  return near(a.cam.f, b.cam.f, 0.01) && near(a.cam.s, b.cam.s, 0.01) && near(a.cam.u, b.cam.u, 0.01) && (a.i === b.i) && (!a.voi || near(a.voi, b.voi, 0.01));
}

try {
  await Promise.all([open(A, 'radiologo@exclierad.test'), open(B, 'maestro@exclierad.test')]);
  const loop = relay();
  await sleep(1000);

  // 1) 2D: ventana y nivel (arrastre izquierdo), zoom (derecho), desplazamiento (medio) y corte (rueda) en A.
  await mark('// 1)');
  await drag(A, 'p0', 80, -40, 'left');
  await drag(A, 'p0', 0, -60, 'right');
  await drag(A, 'p0', 50, 30, 'middle');
  await wheel(A, 'p0', 7);
  await sleep(1500);
  let va = await view(A, 'p0'), vb = await view(B, 'p0');
  check('2D: corte, cámara y ventana iguales en B', sameView(va, vb), { a: va, b: vb });

  // 2) B mueve y A sigue (bidireccional).
  await mark('// 2)');
  await wheel(B, 'p0', -3);
  await drag(B, 'p0', -40, 20, 'left');
  await sleep(1500);
  va = await view(A, 'p0'); vb = await view(B, 'p0');
  check('2D bidireccional: lo que hace B aparece en A', sameView(va, vb), { a: va, b: vb });
  await A.screenshot(out + '/sonda-2d-a.png'); await B.screenshot(out + '/sonda-2d-b.png');

  // 3) MPR desde A (botón de la barra = comando que corre el botón).
  await mark('// 3)');
  await A.eval('(window.__exclieCollab.internal.markUser(), window.__exclieVisor.commandsManager.runCommand("exclieReconstruction", { mode: "MPR" }))');
  await A.waitFor('window.__exclieCollab.internal.captureLayout().proto === "mpr"', 30000);
  await sleep(4000);
  const la = await layout(A), lb = await layout(B);
  check('MPR: B cambia a la misma disposición', la.proto === lb.proto && la.vps.length === lb.vps.length && la.vps.every((v, i) => v.ori === lb.vps[i].ori), { a: la, b: lb });

  // 4) En MPR: corte con rueda y ventana en el plano p1 (sagital o el que toque), zoom en p2.
  await mark('// 4)');
  const la0voi = (await view(A, 'p1')).voi;
  await wheel(A, 'p1', 6);
  await drag(A, 'p1', 60, 0, 'left');
  await drag(A, 'p2', 0, -50, 'right');
  await sleep(2000);
  {
    const p1 = await view(A, 'p1'), p2 = await view(A, 'p2'), p0 = await view(A, 'p0');
    check('MPR: los gestos de A sí cambiaron el estado (ventana en p1, zoom en p2)', p1 && p2 && p0 && !near(p2.cam.s, p0.cam.s, 0.01) && !near(p1.voi, la0voi, 0.01), { p0s: p0 && p0.cam.s, p2s: p2 && p2.cam.s, p1voi: p1 && p1.voi, antes: la0voi });
  }
  for (const k of ['p0', 'p1', 'p2']) {
    va = await view(A, k); vb = await view(B, k);
    check('MPR ' + k + ': plano, corte, zoom y ventana iguales', sameView(va, vb), { a: va && { f: va.cam.f, s: va.cam.s, voi: va.voi }, b: vb && { f: vb.cam.f, s: vb.cam.s, voi: vb.voi } });
  }

  // 5) Anotación: medición de longitud dibujada en A dentro del MPR.
  await mark('// 5)');
  await A.eval('window.__exclieVisor.commandsManager.runCommand("setToolActiveToolbar", { toolName: "Length" })');
  await sleep(300);
  await drag(A, 'p0', 120, 60, 'left', [0.4, 0.4]);
  await sleep(2000);
  const annA = await A.eval('window.cornerstoneTools.annotation.state.getAllAnnotations().map(a => ({ u: a.annotationUID, t: a.metadata.toolName, p: a.data.handles.points }))');
  const annB = await B.eval('window.cornerstoneTools.annotation.state.getAllAnnotations().map(a => ({ u: a.annotationUID, t: a.metadata.toolName, p: a.data.handles.points }))');
  if (process.env.SONDA_DEBUG) { console.log('herramientas', JSON.stringify(await A.eval(`window.cornerstoneTools.ToolGroupManager.getAllToolGroups().map(g => [g.id, Object.entries(g.toolOptions).filter(([k,v]) => v.mode === 'Active').map(([k]) => k), g.viewportsInfo.map(v=>v.viewportId)])`))); console.log('rect', JSON.stringify(await rect(A, 'p0')), JSON.stringify(await A.eval('window.__exclieCollab.internal.gridEntries().map(g=>g.viewportId)'))); await A.screenshot(out + '/debug-a.png'); }
  if (process.env.SONDA_DEBUG) console.log('anotaciones', JSON.stringify({ A: annA.map((x) => x.t), B: annB.map((x) => x.t), sA: await A.eval('window.__exclieCollab.stats'), sB: await B.eval('window.__exclieCollab.stats') }));
  const la1 = annA.find((x) => x.t === 'Length'), lb1 = annB.find((x) => x && la1 && x.u === la1.u);
  check('Anotación: la longitud de A aparece en B con los mismos puntos (mm del paciente)', la1 && lb1 && la1.p.flat().every((x, i) => Math.abs(x - lb1.p.flat()[i]) <= 0.006), { a: la1, b: lb1 });
  if (process.env.SONDA_DEBUG && lb1) {
    console.log('B anotación', JSON.stringify(await B.eval(`(() => { const a = window.cornerstoneTools.annotation.state.getAnnotation('${lb1.u}'); const vp = window.__exclieCollab.internal.viewportOfKey('p0'); const tg = window.cornerstoneTools.ToolGroupManager.getToolGroupForViewport(vp.id, vp.renderingEngineId); return { md: a.metadata, vis: window.cornerstoneTools.annotation.visibility.isAnnotationVisible(a.annotationUID), inv: a.invalidated, vpId: vp.id, tool: tg && tg.toolOptions.Length, mgr: window.cornerstoneTools.annotation.state.getAnnotations('Length', vp.element)?.length, cam: vp.getCamera().focalPoint }; })()`)));
    const svg = `(() => { const vp = window.__exclieCollab.internal.viewportOfKey('p0'); const el = vp.element.querySelector('svg'); return el ? el.querySelectorAll('[data-annotation-uid]').length + ' / ' + el.innerHTML.length : 'sin svg'; })()`;
    console.log('svg A', await A.eval(svg), 'svg B', await B.eval(svg));
    console.log('fn', await B.eval('window.cornerstoneTools.utilities.triggerAnnotationRenderForViewportIds.toString().slice(0,200)'));
    await B.eval(`(() => { const vp = window.__exclieCollab.internal.viewportOfKey('p0'); window.cornerstoneTools.utilities.triggerAnnotationRenderForViewportIds([vp.id]); })()`).catch(e => console.log('t1', e.message));
    await sleep(500);
    console.log('svg B tras render', await B.eval(svg));
    console.log('A anotación', JSON.stringify(await A.eval(`(() => { const a = window.cornerstoneTools.annotation.state.getAnnotation('${lb1.u}'); return { md: a.metadata, inv: a.invalidated }; })()`)));
  }
  await A.screenshot(out + '/sonda-mpr-a.png'); await B.screenshot(out + '/sonda-mpr-b.png');

  // 6) B mueve un extremo de la medición (cambio) y A lo ve.
  await mark('// 6)');
  if (lb1) {
    await B.eval('window.__exclieVisor.commandsManager.runCommand("setToolActiveToolbar", { toolName: "Length" })');
    const handle = await B.eval(`(() => { const C = window.__exclieCollab; const vp = C.internal.viewportOfKey('p0'); const a = window.cornerstoneTools.annotation.state.getAnnotation('${lb1.u}'); const c = vp.worldToCanvas(a.data.handles.points[1]); const b = vp.element.getBoundingClientRect(); return [ (c[0]) / b.width, (c[1]) / b.height ]; })()`);
    await drag(B, 'p0', -30, 25, 'left', handle);
    await sleep(2000);
    const pa = await A.eval(`window.cornerstoneTools.annotation.state.getAnnotation('${lb1.u}')?.data.handles.points`);
    const pb = await B.eval(`window.cornerstoneTools.annotation.state.getAnnotation('${lb1.u}')?.data.handles.points`);
    check('Anotación: el cambio de B llega a A', pa && pb && pa.flat().every((x, i) => Math.abs(x - pb.flat()[i]) <= 0.006) && !near(pb.flat(), lb1.p.flat(), 0.001), { a: pa, b: pb });
    // 7) Baja en A.
    await A.eval(`(window.__exclieCollab.internal.markUser(), window.cornerstoneTools.annotation.state.removeAnnotation('${lb1.u}'), window.cornerstone.getRenderingEngines()[0].render())`);
    await sleep(1500);
    const gone = await B.eval(`!window.cornerstoneTools.annotation.state.getAnnotation('${lb1.u}')`);
    check('Anotación: la baja en A la quita en B', gone);
  }

  // 8) 3D: cámara del volumen.
  await mark('// 8)');
  await A.eval('(window.__exclieCollab.internal.markUser(), window.__exclieVisor.commandsManager.runCommand("exclieReconstruction", { mode: "3D" }))');
  await A.waitFor('window.__exclieCollab.internal.captureLayout().proto === "only3D"', 30000);
  await sleep(5000);
  await drag(A, 'p0', 90, 40, 'left');
  await sleep(2500);
  va = await view(A, 'p0'); vb = await view(B, 'p0');
  check('3D: B gira la cámara igual que A', va && vb && va.t === '3' && vb.t === '3' && near(va.cam.p, vb.cam.p, 0.01) && near(va.cam.u, vb.cam.u, 0.01), { a: va && va.cam, b: vb && vb.cam });
  await A.screenshot(out + '/sonda-3d-a.png'); await B.screenshot(out + '/sonda-3d-b.png');

  relaying = false;
  await loop;
  const sum = (arr) => arr.reduce((acc, x) => { (acc[x.k] ||= { n: 0, bytes: 0, max: 0 }); acc[x.k].n++; acc[x.k].bytes += x.n; acc[x.k].max = Math.max(acc[x.k].max, x.n); return acc; }, {});
  console.log('BYTES A->B', JSON.stringify(sum(bytes.ab)));
  console.log('BYTES B->A', JSON.stringify(sum(bytes.ba)));
  console.log('errores A', JSON.stringify(await A.eval('window.__exclieCollab.stats.errors')));
  console.log('errores B', JSON.stringify(await B.eval('window.__exclieCollab.stats.errors')));
  console.log('consola A', A.console.filter((l) => /exception|error/i.test(l)).slice(0, 8));
  console.log('consola B', B.console.filter((l) => /exception|error/i.test(l)).slice(0, 8));
  if (process.env.SONDA_DEBUG) console.log('secuencia B', B.console.filter((l) => /PASO|Boundary/.test(l)).map((l) => l.slice(0, 120)));
} finally {
  relaying = false;
  await A.close();
  await B.close();
}
const failed = results.filter((x) => !x.ok).length;
console.log(failed ? failed + ' comprobaciones fallaron' : 'todas las comprobaciones pasaron');
process.exit(failed ? 1 : 0);
