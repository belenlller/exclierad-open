// Cliente mínimo del protocolo de depuración de Chrome (CDP) para las pruebas de punta a punta de la
// colaboración (docs/COLABORACION.md). Sin dependencias: usa el WebSocket y el fetch que trae Node 22+.
// Cada navegador lleva su propio perfil temporal, así que sus cookies (y su sesión) no se mezclan.
import { spawn } from 'node:child_process';
import { mkdtempSync, readFileSync, existsSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const CHROME = process.env.CHROME_BIN || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

export async function launch({ width = 1400, height = 900, name = 'chrome' } = {}) {
  const dir = mkdtempSync(join(tmpdir(), 'colab-' + name + '-'));
  const proc = spawn(CHROME, [
    '--headless=new', '--remote-debugging-port=0', '--user-data-dir=' + dir, '--window-size=' + width + ',' + height,
    '--no-first-run', '--no-default-browser-check', '--enable-unsafe-swiftshader', '--use-fake-ui-for-media-stream',
    '--use-fake-device-for-media-stream', '--autoplay-policy=no-user-gesture-required', 'about:blank',
  ], { stdio: 'ignore' });
  const portFile = join(dir, 'DevToolsActivePort');
  let port = '';
  for (let i = 0; i < 150 && !/^\d+$/.test(port); i++) {
    if (existsSync(portFile)) port = readFileSync(portFile, 'utf8').split('\n')[0].trim();
    if (!/^\d+$/.test(port)) await sleep(100);
  }
  let target;
  for (let i = 0; i < 50 && !target; i++) {
    const list = await (await fetch('http://127.0.0.1:' + port + '/json/list')).json();
    target = list.find((t) => t.type === 'page');
    if (!target) await sleep(100);
  }
  const page = await connect(target.webSocketDebuggerUrl);
  page.close = async () => {
    try { proc.kill('SIGTERM'); } catch (e) { /* ya cerrado */ }
    await sleep(300);
    try { rmSync(dir, { recursive: true, force: true }); } catch (e) { /* perfil temporal */ }
  };
  await page.send('Page.enable');
  await page.send('Runtime.enable');
  await page.send('Network.enable');
  await page.send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: false });
  page.width = width;
  page.height = height;
  page.name = name;
  return page;
}

async function connect(url) {
  const ws = new WebSocket(url);
  await new Promise((res, rej) => { ws.onopen = res; ws.onerror = rej; });
  let id = 0;
  const pending = new Map();
  const listeners = [];
  const page = { console: [], wsFrames: [] };
  ws.onmessage = (ev) => {
    const msg = JSON.parse(ev.data);
    if (msg.id && pending.has(msg.id)) {
      const { res, rej } = pending.get(msg.id);
      pending.delete(msg.id);
      msg.error ? rej(new Error(msg.error.message)) : res(msg.result);
      return;
    }
    if (msg.method === 'Runtime.consoleAPICalled') {
      page.console.push(msg.params.type + ': ' + msg.params.args.map((a) => a.value ?? a.description ?? '').join(' '));
    }
    if (msg.method === 'Runtime.exceptionThrown') {
      page.console.push('exception: ' + (msg.params.exceptionDetails.exception?.description || msg.params.exceptionDetails.text));
    }
    if (msg.method === 'Network.webSocketFrameSent' || msg.method === 'Network.webSocketFrameReceived') {
      page.wsFrames.push({ dir: msg.method.endsWith('Sent') ? 'out' : 'in', data: msg.params.response.payloadData, t: msg.params.timestamp });
    }
    listeners.forEach((l) => l(msg));
  };
  page.send = (method, params = {}) => new Promise((res, rej) => {
    const mid = ++id;
    pending.set(mid, { res, rej });
    ws.send(JSON.stringify({ id: mid, method, params }));
  });
  page.on = (fn) => listeners.push(fn);
  page.eval = async (expr) => {
    const r = await page.send('Runtime.evaluate', { expression: expr, awaitPromise: true, returnByValue: true });
    if (r.exceptionDetails) throw new Error('eval: ' + (r.exceptionDetails.exception?.description || r.exceptionDetails.text));
    return r.result.value;
  };
  page.goto = async (url) => {
    const loaded = new Promise((res) => { const f = (m) => { if (m.method === 'Page.loadEventFired') res(); }; listeners.push(f); });
    await page.send('Page.navigate', { url });
    await Promise.race([loaded, sleep(20000)]);
  };
  page.waitFor = async (expr, timeout = 30000, step = 250) => {
    const t0 = Date.now();
    while (Date.now() - t0 < timeout) {
      try { const v = await page.eval(expr); if (v) return v; } catch (e) { /* aún no */ }
      await sleep(step);
    }
    throw new Error('timeout esperando: ' + expr.slice(0, 120));
  };
  page.screenshot = async (file) => {
    const r = await page.send('Page.captureScreenshot', { format: 'png' });
    writeFileSync(file, Buffer.from(r.data, 'base64'));
    return file;
  };
  return page;
}

// Inicia sesión con correo y contraseña por el mismo POST /login del formulario.
export async function login(page, base, email, password) {
  await page.goto(base + '/login');
  const status = await page.eval(`(async () => {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    const r = await fetch('/login', { method: 'POST', credentials: 'same-origin', redirect: 'manual',
      headers: { 'Content-Type': 'application/json', Accept: 'text/html', 'X-XSRF-TOKEN': m ? decodeURIComponent(m[1]) : '' },
      body: JSON.stringify({ login: ${JSON.stringify(email)}, password: ${JSON.stringify(password)} }) });
    return r.status;
  })()`);
  return status;
}

export { sleep };
