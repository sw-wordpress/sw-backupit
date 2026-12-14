import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';

/** The settings page of the standalone restore wizard (packages/restore/public/restore.js), run in jsdom. */
const script = readFileSync(
  resolve(__dirname, '../../../packages/restore/public/restore.js'),
  'utf8',
);

function page(target: string, newPath: string): void {
  document.body.innerHTML = `
    <form><input type="hidden" name="csrf" value="c1">
      <input type="hidden" name="restore_files" value="0"><input type="checkbox" name="restore_files" value="1" checked>
      <label>Target<input name="target" value="${target}" data-check data-t-checking="Checking …"></label>
      <p id="target-check"></p>
      <label>New path<input name="new_path" value="${newPath}" data-follows="target"></label>
    </form>`;
}

function mockFetch(answer: (target: string) => unknown) {
  const fetchMock = vi.fn(async (_url: string, init: RequestInit) => {
    const target = String((init.body as FormData).get('target'));
    return new Response(JSON.stringify(answer(target)), { status: 200 });
  });
  vi.stubGlobal('fetch', fetchMock);
  return fetchMock;
}

/** Lets fetch, Response.json() and the handlers settle (only setTimeout is faked). */
const flush = async () => {
  for (let i = 0; i < 3; i++) await new Promise((done) => setImmediate(done));
};
const field = (name: string) => document.querySelector<HTMLInputElement>(`input[name="${name}"]`)!;

afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
  document.body.innerHTML = '';
});

describe('restore wizard settings', () => {
  it('checks the target live and lets the migration path follow it', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    page('/var/www/site', '/var/www/site');
    const fetchMock = mockFetch((target) =>
      target.endsWith('missing')
        ? {
            ok: false,
            path: '',
            messages: [{ level: 'error', text: 'The target directory does not exist.' }],
          }
        : {
            ok: true,
            path: target.replace(/\/+$/, ''),
            messages: [
              { level: 'ok', text: 'The directory exists and is writable.' },
              { level: 'info', text: 'WordPress found.' },
            ],
          },
    );
    new Function(script)();
    await flush();
    const [url, init] = fetchMock.mock.calls[0]!;
    expect(url).toBe('?a=check_target');
    expect((init.headers as Record<string, string>)['X-CSRF-Token']).toBe('c1');
    const output = document.getElementById('target-check')!;
    expect(output.className).toContain('ok');
    expect(output.querySelectorAll('span')).toHaveLength(2);
    expect((init.body as FormData).get('restore_files')).toBe('1');

    // Typing: the new path follows at once, the check runs once after a pause.
    field('target').value = '/srv/new/';
    field('target').dispatchEvent(new Event('input'));
    field('target').value = '/srv/new/missing';
    field('target').dispatchEvent(new Event('input'));
    expect(field('new_path').value).toBe('/srv/new/missing');
    expect(output.textContent).toBe('The directory exists and is writable.WordPress found.');
    vi.advanceTimersByTime(400);
    await flush();
    expect(fetchMock).toHaveBeenCalledTimes(2);
    expect(output.className).toContain('error');
    expect(field('target').getAttribute('aria-invalid')).toBe('true');

    // A valid directory: the migration path takes the resolved path.
    field('target').value = '/srv/new/';
    field('target').dispatchEvent(new Event('input'));
    vi.advanceTimersByTime(400);
    await flush();
    expect(field('new_path').value).toBe('/srv/new');

    // Edited by hand: the migration path no longer follows.
    field('new_path').value = '/custom';
    field('new_path').dispatchEvent(new Event('input'));
    field('target').value = '/srv/other';
    field('target').dispatchEvent(new Event('input'));
    vi.advanceTimersByTime(400);
    await flush();
    expect(field('new_path').value).toBe('/custom');
  });

  it('checks again without write access when files are not restored', async () => {
    page('/var/www/site', '');
    const fetchMock = mockFetch(() => ({ ok: true, path: '/var/www/site', messages: [] }));
    new Function(script)();
    await flush();
    const box = document.querySelector<HTMLInputElement>('input[type="checkbox"][name="restore_files"]')!;
    box.checked = false;
    box.dispatchEvent(new Event('change'));
    await flush();
    expect(fetchMock).toHaveBeenCalledTimes(2);
    expect((fetchMock.mock.calls[1]![1].body as FormData).get('restore_files')).toBe('0');
  });

  it('keeps a migration path that differs from the target and survives a failed check', async () => {
    page('/var/www/site', '/old/custom');
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => Promise.reject(new Error('offline'))),
    );
    new Function(script)();
    await flush();
    expect(document.getElementById('target-check')!.textContent).toBe('');
    field('target').value = '/srv/x';
    field('target').dispatchEvent(new Event('input'));
    expect(field('new_path').value).toBe('/old/custom');
  });

  it('does nothing on pages without the settings form', () => {
    document.body.innerHTML = '<p>Sign in</p>';
    const fetchMock = vi.fn();
    vi.stubGlobal('fetch', fetchMock);
    new Function(script)();
    expect(fetchMock).not.toHaveBeenCalled();
  });
});
