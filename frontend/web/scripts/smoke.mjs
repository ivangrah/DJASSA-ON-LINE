#!/usr/bin/env node
/**
 * Smoke test frontend Djassa — sans dépendance ajoutée.
 * Prérequis : `npm run build` (dist/ présent).
 * - Démarre `vite preview` (outil déjà présent), vérifie les routes critiques du SPA.
 * - Garde-fous charte : aucune police distante, aucun window.confirm(.
 */
import { spawn } from 'node:child_process';
import { existsSync, readFileSync, readdirSync, statSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const PORT = 41739;
const BASE = `http://127.0.0.1:${PORT}`;
const failures = [];
const check = (ok, label) => {
  console.log(`${ok ? 'PASS' : 'FAIL'} ${label}`);
  if (!ok) failures.push(label);
};

// --- Préconditions statiques ---
check(existsSync(join(root, 'dist/index.html')), 'dist/index.html présent (lancer npm run build sinon)');

const indexHtml = readFileSync(join(root, 'index.html'), 'utf8');
check(!/fonts\.(googleapis|gstatic)\.com/.test(indexHtml), 'index.html : aucune police distante (charte polices auto-hébergées)');
check(!/fonts\.(googleapis|gstatic)\.com/.test(readFileSync(join(root, 'dist/index.html'), 'utf8')), 'dist : aucune police distante');

function walk(dir) {
  return readdirSync(dir).flatMap((name) => {
    const p = join(dir, name);
    return statSync(p).isDirectory() ? walk(p) : [p];
  });
}
const confirmCall = walk(join(root, 'src'))
  .filter((p) => /\.(jsx?|tsx?)$/.test(p))
  .find((p) => /window\.confirm\s*\(/.test(readFileSync(p, 'utf8')));
check(!confirmCall, 'src : aucun window.confirm( (modale de confirmation)');

// --- Aperçu du build + routes critiques ---
const viteBin = join(root, 'node_modules/vite/bin/vite.js');
const server = spawn(process.execPath, [viteBin, 'preview', '--host', '127.0.0.1', '--port', String(PORT)], {
  cwd: root,
  stdio: ['ignore', 'pipe', 'pipe'],
});
let serverLog = '';
server.stdout.on('data', (d) => { serverLog += d; });
server.stderr.on('data', (d) => { serverLog += d; });

async function waitReady(deadlineMs = 20_000) {
  const start = Date.now();
  while (Date.now() - start < deadlineMs) {
    try {
      const res = await fetch(BASE, { signal: AbortSignal.timeout(2000) });
      if (res.ok) return true;
    } catch { /* serveur pas encore prêt */ }
    await new Promise((r) => setTimeout(r, 300));
  }
  return false;
}

try {
  const ready = await waitReady();
  check(ready, `vite preview répond sur ${BASE}${ready ? '' : ` — log: ${serverLog.trim().slice(0, 300)}`}`);
  if (ready) {
    const routes = ['/', '/login', '/register', '/panier', '/publier', '/article/smoke-check', '/boutique/smoke-check', '/dashboard', '/dashboard-pro', '/admin', '/route-inexistante-smoke'];
    for (const route of routes) {
      const res = await fetch(`${BASE}${route}`, { signal: AbortSignal.timeout(5000) });
      const body = await res.text();
      check(res.ok && body.includes('id="root"'), `route ${route} → 200 + #root (statut ${res.status})`);
    }
  }
} finally {
  server.kill('SIGTERM');
  await new Promise((r) => setTimeout(r, 300));
  if (!server.killed) server.kill('SIGKILL');
}

console.log(failures.length === 0 ? '\nSMOKE OK' : `\nSMOKE ÉCHEC (${failures.length}) :\n- ${failures.join('\n- ')}`);
process.exit(failures.length === 0 ? 0 : 1);
