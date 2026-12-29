import { createServer } from 'node:http';
import { chromium } from 'playwright-core';
import { rm } from 'node:fs/promises';
import { exactChatUrl, allowedOrigin, safeKeys, ensureOwnerBinding } from './safety.mjs';

process.umask(0o077);
const secret = process.env.STOX_COMPANION_TOKEN || '';
const chrome = process.env.STOX_CHROME_PATH || '';
const profile = process.env.STOX_CHATGPT_PROFILE || '';
const internalBase = process.env.STOX_INTERNAL_BASE_URL || '';
const port = Number(process.env.STOX_COMPANION_PORT || 9298);
const ownerId = Number(process.env.STOX_OWNER_ID || 0);
let internalUrl;
try { internalUrl = new URL(internalBase); } catch { /* rejected below */ }
if (secret.length < 32 || !chrome.startsWith('/') || profile !== '/var/www/stoxla/shared/chatgpt-supervisor-private/profile'
    || !internalUrl || !['stoxla.in', 'www.stoxla.in', '127.0.0.1'].includes(internalUrl.hostname)
    || (internalUrl.hostname === '127.0.0.1' ? internalUrl.protocol !== 'http:' : internalUrl.protocol !== 'https:')
    || internalUrl.pathname !== '/' || internalUrl.search || internalUrl.hash || internalUrl.username || internalUrl.password
    || !Number.isInteger(port) || port < 1024 || port > 65535
    || !Number.isSafeInteger(ownerId) || ownerId <= 0) {
  throw new Error('Companion environment incomplete');
}

let context;
let activePage;
let activeRun;
let manualUntil = 0;
let browserError = null;

async function browser() {
  if (context) return context;
  try {
    await ensureOwnerBinding(profile, ownerId);
    context = await chromium.launchPersistentContext(profile, {
      executablePath: chrome, headless: false, chromiumSandbox: true,
      viewport: { width: 1280, height: 800 }, acceptDownloads: false,
      args: ['--no-first-run', '--no-default-browser-check', '--disable-dev-shm-usage'],
    });
    // Manual clicks may follow links. Refuse top-level navigation outside the
    // supported login origins, including localhost/private-network targets.
    await context.route('**/*', async route => {
      let topNavigation = route.request().isNavigationRequest();
      try { topNavigation = topNavigation && !route.request().frame().parentFrame(); }
      catch { /* Treat a popup's first navigation as top-level. */ }
      if (topNavigation && !allowedOrigin(route.request().url())) await route.abort();
      else await route.continue();
    });
    context.on('page', page => { activePage = page; });
    activePage = context.pages()[0] || await context.newPage();
    if (activePage.url() === 'about:blank') await activePage.goto('https://chatgpt.com/', { waitUntil: 'domcontentloaded' });
    browserError = null;
    return context;
  } catch (error) {
    browserError = ['owner_binding_missing', 'owner_binding_mismatch'].includes(error.message) ? error.message : 'browser_start_failed';
    context = undefined;
    throw new Error('browser_start_failed');
  }
}

function controlled() { return manualUntil > Date.now(); }
function pages() { return (context?.pages() || []).filter(page => !page.isClosed() && allowedOrigin(page.url())); }
function page() {
  if (!activePage || activePage.isClosed() || !allowedOrigin(activePage.url())) activePage = pages()[0];
  if (!activePage) throw new Error('page_unavailable');
  return activePage;
}
function publicPage(page) {
  const url = page.url();
  return url === 'about:blank' ? 'New window' : new URL(url).origin;
}
async function status() {
  try {
    await browser();
    const p = page();
    const composer = p.locator('[role="textbox"][aria-label="Work with ChatGPT"],#prompt-textarea');
    const signedIn = (await composer.count()) === 1 && await composer.first().isVisible().catch(() => false);
    return { available: true, state: signedIn ? 'signed_in' : 'login_or_verification_required',
      page_origin: publicPage(p), manual_control: controlled(), pages: pages().length };
  } catch { return { available: false, state: browserError || 'browser_unavailable' }; }
}

async function allowedToClick(run) {
  const response = await fetch(`${internalBase.replace(/\/$/, '')}/api/internal/chatgpt/runs/${run.run_id}/guard`, {
    headers: { 'X-Stox-Companion-Token': secret, Accept: 'application/json' },
    redirect: 'error',
    signal: AbortSignal.timeout(8000),
  });
  return response.ok && (await response.json()).allowed === true;
}

async function send(run) {
  if (activeRun || controlled()) return { status: 'skipped', detail: 'Browser is under manual control or already busy.' };
  if (!exactChatUrl(run.chat_url) || typeof run.message !== 'string' || !run.message.trim() || [...run.message].length > 10000) {
    return { status: 'skipped', detail: 'Invalid schedule input.' };
  }
  const work = { scheduleId: run.schedule_id, cancelled: false };
  activeRun = work;
  let clicked = false;
  try {
    await browser();
    const p = page();
    p.setDefaultTimeout(15000);
    if (!allowedOrigin(p.url()) || controlled()) return { status: 'skipped', detail: 'Browser control or origin changed.' };
    await p.goto(run.chat_url, { waitUntil: 'domcontentloaded', timeout: 25000 });
    if (p.url() !== run.chat_url) return { status: 'skipped', detail: 'Conversation redirected; sign in or inspect verification.' };
    const composer = p.locator('[role="textbox"][aria-label="Work with ChatGPT"],#prompt-textarea');
    if (await composer.count() !== 1 || !await composer.isVisible()) return { status: 'skipped', detail: 'Composer unavailable; sign in or verification required.' };
    const body = (await p.locator('body').innerText()).slice(0, 30000);
    if (/verify you are human|checking your browser|just a moment|requires your approval|allow once|approve action|confirm action/i.test(body)) {
      return { status: 'skipped', detail: 'Verification or possible approval requires manual inspection.' };
    }
    const busy = p.locator('button[aria-label="Stop"],button[aria-label="Stop generating"],button[data-testid="stop-button"]');
    if (await busy.count() && await busy.first().isVisible()) return { status: 'skipped', detail: 'Conversation is busy.' };
    if ((await composer.innerText()).trim()) return { status: 'skipped', detail: 'Existing draft preserved.' };
    const ids = p.locator('[data-accepted-prompt-id]');
    const before = await ids.evaluateAll(nodes => nodes.map(n => n.getAttribute('data-accepted-prompt-id')).filter(Boolean));
    if (before.length === 0) {
      const older = p.locator('[data-message-author-role="user"][data-message-id]');
      const oldIds = await older.evaluateAll(nodes => nodes.map(n => n.getAttribute('data-message-id')).filter(Boolean));
      if (oldIds.length === 0) return { status: 'skipped', detail: 'No stable accepted-message IDs; inspect adapter.' };
      return await clickAndConfirm(p, composer, busy, older, oldIds, run, work, () => { clicked = true; }, 'data-message-id');
    }
    return await clickAndConfirm(p, composer, busy, ids, before, run, work, () => { clicked = true; }, 'data-accepted-prompt-id');
  } catch {
    return { status: clicked ? 'uncertain' : 'skipped', detail: clicked ? 'Send outcome unknown; inspect conversation before reconciliation.' : 'Browser check failed before Send; inspect session and draft.' };
  } finally { activeRun = undefined; }
}

async function clickAndConfirm(p, composer, busy, nodes, before, run, work, markClicked, attribute) {
  if (work.cancelled || controlled()) return { status: 'skipped', detail: 'Run cancelled before composing.' };
  await composer.fill(run.message);
  const sendButton = p.locator('button[aria-label="Send"],button[aria-label="Send prompt"],button[data-testid="send-button"]');
  if (await sendButton.count() !== 1 || !await sendButton.isEnabled()) return { status: 'skipped', detail: 'Send control not uniquely ready; draft preserved.' };
  if (await busy.count() && await busy.first().isVisible()) return { status: 'skipped', detail: 'Conversation became busy; draft preserved.' };
  if (work.cancelled || controlled() || !await allowedToClick(run)) return { status: 'skipped', detail: 'Run cancelled or authorization changed; draft preserved.' };
  if (work.cancelled || controlled()) return { status: 'skipped', detail: 'Run cancelled; draft preserved.' };
  // Laravel has already committed an uncertain marker. From this point only positive
  // accepted-message evidence can clear it; a crash or timeout requires owner review.
  markClicked();
  await sendButton.click({ timeout: 5000 });
  await p.waitForFunction(({ old, message, attribute }) => {
    const last = [...document.querySelectorAll(`[${attribute}]`)].at(-1);
    return Boolean(last && !old.includes(last.getAttribute(attribute)) && last.innerText.trim() === message.trim());
  }, { old: before, message: run.message, attribute }, { timeout: 20000 });
  // The send is confirmed even if the assistant turn is still running. Never
  // inspect or log the assistant reply or click an approval control.
  return { status: 'sent', detail: 'Accepted message visible; response completion not verified.' };
}

async function frame() {
  if (!controlled()) throw new Error('control_expired');
  await browser();
  manualUntil = Date.now() + 600000;
  const p = page();
  if (!allowedOrigin(p.url())) throw new Error('origin_blocked');
  return { image: (await p.screenshot({ type: 'jpeg', quality: 70, timeout: 10000 })).toString('base64'),
    width: 1280, height: 800, active_page: pages().indexOf(p), pages: pages().map(publicPage) };
}

async function input(data) {
  if (!controlled()) throw new Error('control_expired');
  const p = page();
  if (!allowedOrigin(p.url())) throw new Error('origin_blocked');
  if (data.type === 'click' && Number.isInteger(data.x) && Number.isInteger(data.y)
      && data.x >= 0 && data.x <= 1280 && data.y >= 0 && data.y <= 800) await p.mouse.click(data.x, data.y);
  else if (data.type === 'text' && typeof data.text === 'string' && data.text.length <= 2000) await p.keyboard.insertText(data.text);
  else if (data.type === 'key' && safeKeys.has(data.key)) await p.keyboard.press(data.key);
  else if (data.type === 'scroll' && Number.isInteger(data.delta) && Math.abs(data.delta) <= 1000) await p.mouse.wheel(0, data.delta);
  else if (data.type === 'page' && Number.isInteger(data.page) && pages()[data.page]) activePage = pages()[data.page];
  else if (data.type === 'conversation' && exactChatUrl(data.chat_url)) {
    activePage = context.pages().find(candidate => candidate.url().startsWith('https://chatgpt.com/')) || p;
    await activePage.goto(data.chat_url, { waitUntil: 'domcontentloaded', timeout: 25000 });
  }
  else throw new Error('invalid_input');
  if (!allowedOrigin(page().url())) throw new Error('origin_blocked');
  manualUntil = Date.now() + 600000;
  return { ok: true };
}

async function reset() {
  if (!controlled() || activeRun) throw new Error('control_required');
  await ensureOwnerBinding(profile, ownerId);
  if (context) await context.close();
  context = undefined;
  activePage = undefined;
  await rm(profile, { recursive: true, force: true });
  await browser();
  return { ok: true };
}

const actions = {
  '/status': async () => status(),
  '/run': send,
  '/cancel': async data => {
    if (activeRun && (data.schedule_id == null || Number(data.schedule_id) === Number(activeRun.scheduleId))) activeRun.cancelled = true;
    return { ok: true };
  },
  '/control/open': async () => { if (activeRun) activeRun.cancelled = true; manualUntil = Date.now() + 600000; return { ok: true }; },
  '/control/close': async () => { manualUntil = 0; return { ok: true }; },
  '/control/frame': frame,
  '/control/input': input,
  '/control/reset': reset,
};

createServer(async (request, response) => {
  response.setHeader('Content-Type', 'application/json');
  response.setHeader('Cache-Control', 'no-store');
  if (request.method !== 'POST' || request.headers['x-stox-companion-token'] !== secret
      || request.headers['x-stox-owner-id'] !== String(ownerId) || !actions[request.url]) {
    response.writeHead(404).end('{}'); return;
  }
  try {
    let raw = '';
    for await (const chunk of request) { raw += chunk; if (raw.length > 128000) throw new Error('request_too_large'); }
    const data = raw ? JSON.parse(raw) : {};
    const result = await actions[request.url](data);
    response.writeHead(200).end(JSON.stringify(result));
  } catch (error) {
    // Never print request bodies, pages, screenshots, credentials, or browser errors.
    response.writeHead(409).end(JSON.stringify({ error: error.message === 'control_expired' ? 'control_expired' : 'operation_failed' }));
  }
}).listen(port, '127.0.0.1');
