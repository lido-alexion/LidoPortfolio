import test from 'node:test';
import assert from 'node:assert/strict';
import { exactChatUrl, allowedOrigin, safeKeys, ensureOwnerBinding } from '../safety.mjs';
import { mkdtemp, mkdir, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

test('conversation URLs reject other hosts, paths, query strings and schemes', () => {
  assert.equal(exactChatUrl('https://chatgpt.com/c/6b24f4a2-ce64-83ec-8c59-6537300382d0'), true);
  for (const url of ['http://chatgpt.com/c/12345678', 'https://chatgpt.com.evil.test/c/12345678',
    'https://chatgpt.com/c/12345678?next=evil', 'https://chatgpt.com/g/12345678',
    'https://chatgpt.com/c/%2e%2e', 'https://chatgpt.com/c/12345678/other']) {
    assert.equal(exactChatUrl(url), false, url);
  }
});

test('manual browser origins and keys are bounded', () => {
  assert.equal(allowedOrigin('https://accounts.google.com/o/oauth2/v2/auth'), true);
  assert.equal(allowedOrigin('https://chatgpt.com.evil.test'), false);
  assert.equal(allowedOrigin('http://127.0.0.1:9297'), false);
  assert.equal(safeKeys.has('Tab'), true);
  assert.equal(safeKeys.has('Control+L'), false);
});

test('browser profile remains bound to its original owner', async () => {
  const root = await mkdtemp(join(tmpdir(), 'stox-chatgpt-binding-'));
  try {
    const fresh = join(root, 'fresh');
    await ensureOwnerBinding(fresh, 42);
    await ensureOwnerBinding(fresh, 42);
    await assert.rejects(ensureOwnerBinding(fresh, 43), /owner_binding_mismatch/);
    const unmarked = join(root, 'unmarked');
    await mkdir(unmarked);
    await assert.rejects(ensureOwnerBinding(unmarked, 42), /owner_binding_missing/);
  } finally { await rm(root, { recursive: true, force: true }); }
});
