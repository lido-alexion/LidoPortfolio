import { readFile, mkdir, writeFile, lstat } from 'node:fs/promises';

export function exactChatUrl(value) {
  return typeof value === 'string' && /^https:\/\/chatgpt\.com\/c\/[A-Za-z0-9-]{8,80}$/.test(value);
}

export function allowedOrigin(url) {
  if (url === 'about:blank') return true;
  try {
    const parsed = new URL(url);
    if (parsed.protocol !== 'https:' || parsed.port || parsed.username || parsed.password) return false;
    return parsed.hostname === 'chatgpt.com' || parsed.hostname === 'auth.openai.com'
      || parsed.hostname === 'accounts.google.com' || parsed.hostname === 'login.microsoftonline.com'
      || parsed.hostname === 'login.live.com' || parsed.hostname === 'appleid.apple.com';
  } catch { return false; }
}

export const safeKeys = new Set(['Enter', 'Tab', 'Escape', 'Backspace', 'Delete', 'ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight']);

export async function ensureOwnerBinding(profile, ownerId) {
  const marker = `${profile}/.stox-owner-id`;
  try {
    const directory = await lstat(profile);
    if (!directory.isDirectory() || directory.isSymbolicLink()) throw new Error('unsafe_profile_path');
    const bound = (await readFile(marker, 'utf8')).trim();
    if (bound !== String(ownerId)) throw new Error('owner_binding_mismatch');
  } catch (error) {
    if (error.code !== 'ENOENT') throw error;
    // An existing unmarked profile may belong to someone else.
    try { await lstat(profile); throw new Error('owner_binding_missing'); }
    catch (existing) { if (existing.code !== 'ENOENT') throw existing; }
    await mkdir(profile, { mode: 0o700 });
    await writeFile(marker, `${ownerId}\n`, { mode: 0o600, flag: 'wx' });
  }
}
