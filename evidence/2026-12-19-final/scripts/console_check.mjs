// LOCAL-ONLY: open pages in a headless Chrome with its own temporary profile and
// collect JavaScript exceptions and console/log errors through the DevTools
// protocol. Cookies come from a file outside the repository (MM_JOBS).
import { spawn } from 'node:child_process';
import fs from 'node:fs';

const port = Number(process.env.MM_PORT || 9333);
const jobs = JSON.parse(fs.readFileSync(process.env.MM_JOBS, 'utf8'));
const proc = spawn(process.env.MM_CHROME, ['--headless=new', `--remote-debugging-port=${port}`, `--user-data-dir=${process.env.MM_PROFILE}`,
  '--no-first-run', '--no-default-browser-check', '--disable-extensions', '--disable-background-networking', 'about:blank'], { stdio: 'ignore' });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let ver;
for (let i = 0; i < 100 && !ver; i++) { try { ver = await (await fetch(`http://127.0.0.1:${port}/json/version`)).json(); } catch { await sleep(200); } }
const ws = new WebSocket(ver.webSocketDebuggerUrl);
await new Promise((r) => ws.addEventListener('open', r));
let seq = 0; const pending = new Map(); const events = [];
ws.addEventListener('message', (ev) => { const m = JSON.parse(ev.data); if (m.id && pending.has(m.id)) { pending.get(m.id)(m); pending.delete(m.id); } else events.push(m); });
const send = (method, params = {}, sessionId) => new Promise((r) => { const id = ++seq; pending.set(id, r); ws.send(JSON.stringify({ id, method, params, sessionId })); });
const results = [];
try {
  for (const job of jobs) {
    const { result: { targetId } } = await send('Target.createTarget', { url: 'about:blank' });
    const { result: { sessionId } } = await send('Target.attachToTarget', { targetId, flatten: true });
    for (const d of ['Runtime', 'Log', 'Network', 'Page']) await send(`${d}.enable`, {}, sessionId);
    await send('Network.clearBrowserCookies', {}, sessionId);
    for (const c of job.cookies) await send('Network.setCookie', { name: c.name, value: c.value, url: job.base + (c.path || '/'), path: c.path || '/' }, sessionId);
    for (const url of job.urls) {
      events.length = 0;
      await send('Page.navigate', { url: job.base + url }, sessionId);
      const t0 = Date.now();
      while (Date.now() - t0 < 45000 && !events.some((e) => e.sessionId === sessionId && e.method === 'Page.loadEventFired')) await sleep(200);
      await sleep(job.settle || 5000);
      const mine = events.filter((e) => e.sessionId === sessionId);
      const errors = [];
      for (const e of mine) {
        if (e.method === 'Runtime.exceptionThrown') { const d = e.params.exceptionDetails; errors.push({ type: 'exception', text: String(d.exception?.description || d.text || '').slice(0, 300), source: d.url || '' }); }
        if (e.method === 'Runtime.consoleAPICalled' && ['error', 'assert'].includes(e.params.type)) errors.push({ type: 'console.' + e.params.type, text: e.params.args.map((a) => a.value ?? a.description ?? '').join(' ').slice(0, 300), source: e.params.stackTrace?.callFrames?.[0]?.url || '' });
        if (e.method === 'Log.entryAdded' && e.params.entry.level === 'error') errors.push({ type: 'log.' + e.params.entry.source, text: String(e.params.entry.text || '').slice(0, 300), source: e.params.entry.url || '' });
      }
      const warnings = mine.filter((e) => e.method === 'Runtime.consoleAPICalled' && e.params.type === 'warning').length;
      results.push({ who: job.who, url, loaded: mine.some((e) => e.method === 'Page.loadEventFired'), errors, warnings });
    }
    await send('Target.closeTarget', { targetId });
  }
} finally {
  ws.close();
  proc.kill();
  fs.writeFileSync(process.env.MM_OUT, JSON.stringify({ pid: proc.pid, results }, null, 1));
}
