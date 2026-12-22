import AxeBuilder from '@axe-core/playwright';
import { expect, Locator, Page, test } from '@playwright/test';
import { ADMIN, adminToken, login, makeImage } from './fixtures';

const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'];
let postSlug = '';
const postTitle = `Audyt dostępności ${Date.now()}`;

/** Strona wyrenderowała właściwą treść (nie stronę błędu / „Ładowanie…”), dopiero wtedy audyt. */
async function expectRendered(page: Page, h1: string | RegExp): Promise<void> {
  await expect(page.getByRole('heading', { level: 1 })).toHaveText(h1);
  await page.waitForLoadState('networkidle');
  await expect(page.getByText('Ładowanie…')).toHaveCount(0);
  await expect(page.getByRole('alert')).toHaveCount(0);
  await expect(page.getByRole('main')).not.toBeEmpty();
}

async function audit(page: Page): Promise<string[]> {
  const results = await new AxeBuilder({ page }).withTags(TAGS).analyze();
  return results.violations.map((v) => `${v.id}: ${v.nodes.length} (${v.nodes.map((n) => n.target.join(' ')).join(', ')})`);
}

// Wpis ze zdjęciem (galeria) do audytu strony szczegółów.
test.beforeAll(async ({ browser, request }) => {
  const page = await browser.newPage();
  const jpeg = await makeImage(page, 1200, 800, 'image/jpeg');
  const thumb = await makeImage(page, 400, 267, 'image/jpeg');
  await page.close();
  const headers = { Authorization: `Bearer ${await adminToken(request)}` };
  const up = await request.post('/api/admin/uploads/image', {
    headers,
    multipart: {
      image: { name: 'a.jpg', mimeType: 'image/jpeg', buffer: jpeg },
      thumb: { name: 'a_thumb.jpg', mimeType: 'image/jpeg', buffer: thumb },
      context: 'posts',
    },
  });
  expect(up.status()).toBe(201);
  const img = await up.json();
  const res = await request.post('/api/admin/posts', {
    headers,
    data: {
      title: postTitle,
      excerpt: 'Wpis do audytu',
      body: '<h2>Nagłówek</h2><p>Treść z <a href="https://example.com">linkiem</a>.</p>',
      images: [{ ...img, alt: 'Dzieci w parku' }],
      targets: { news: true, groupIds: [] },
      status: 'published',
    },
  });
  expect(res.status()).toBe(201);
  postSlug = (await res.json()).slug;
});

const PAGES: [string, string | RegExp][] = [
  ['/', /^Publiczne Przedszkole Parafialne w Mokrzyskach/],
  ['/z-zycia-przedszkola', 'Z życia Przedszkola'],
  ['/aktualnosci', 'Aktualności'],
  ['/grupy', 'Grupy'],
  ['/grupy/pingwinki', 'Pingwinki'],
  ['/dokumenty', 'Dokumenty'],
  ['/deklaracja-dostepnosci', 'Deklaracja dostępności'],
  ['/admin/logowanie', 'Panel administracyjny'],
];

for (const [path, h1] of PAGES) {
  test(`no WCAG A/AA violations on ${path}`, async ({ page }) => {
    await page.goto(path);
    await expectRendered(page, h1);
    expect(await audit(page)).toEqual([]);
  });
}

test('no WCAG A/AA violations with a holiday decor theme on', async ({ page, request }) => {
  const headers = { Authorization: `Bearer ${await adminToken(request)}` };
  expect((await request.put('/api/admin/decor', { headers, data: { decorKey: 'easter' } })).status()).toBe(200);
  try {
    await page.setViewportSize({ width: 1440, height: 900 });
    for (const [path, h1] of [['/aktualnosci', 'Aktualności'], ['/kontakt', 'Kontakt']] as const) {
      await page.goto(path);
      await expectRendered(page, h1);
      await expect(page.locator('.decor img').first()).toBeAttached();
      expect(await audit(page)).toEqual([]);
    }
  } finally {
    await request.put('/api/admin/decor', { headers, data: { decorKey: null } });
  }
});

test('no WCAG A/AA violations on a post detail page', async ({ page }) => {
  await page.goto(`/wpis/${postSlug}`);
  await expectRendered(page, postTitle);
  await expect(page.locator('.gallery img')).toHaveCount(1);
  expect(await audit(page)).toEqual([]);
});

test('no WCAG A/AA violations in the post editor', async ({ page }) => {
  await login(page, ADMIN);
  await page.goto('/admin/wpisy/nowy');
  await expectRendered(page, 'Nowy wpis');
  await expect(page.getByLabel('Tytuł *')).toBeVisible();
  expect(await audit(page)).toEqual([]);
});

test('no violations in high-contrast mode', async ({ page }) => {
  await page.goto('/');
  await expectRendered(page, /^Publiczne Przedszkole Parafialne w Mokrzyskach/);
  await page.getByRole('button', { name: 'Wysoki kontrast' }).click();
  await expect(page.locator('html')).toHaveClass(/a11y-contrast/);
  expect(await audit(page)).toEqual([]);
});

test('high contrast keeps the banner heading on a solid black block (not on the photo)', async ({ page }) => {
  await page.goto('/');
  await expectRendered(page, /^Publiczne Przedszkole Parafialne w Mokrzyskach/);
  await page.getByRole('button', { name: 'Wysoki kontrast' }).click();
  const h1 = page.getByRole('heading', { level: 1 });
  await expect(h1).toBeVisible();
  expect(await h1.evaluate((e) => getComputedStyle(e).backgroundColor)).toBe('rgb(0, 0, 0)');
  expect(await h1.evaluate((e) => getComputedStyle(e).color)).toBe('rgb(255, 255, 0)');
});

test('a very long post title wraps on a phone at 150% text without horizontal scroll', async ({ page, request }) => {
  const title = `Bardzo długi tytuł wpisu ${'o wycieczce do ogrodu botanicznego '.repeat(3)}`.slice(0, 120).trim();
  const res = await request.post('/api/admin/posts', {
    headers: { Authorization: `Bearer ${await adminToken(request)}` },
    data: { title, excerpt: '', body: '<p>Treść</p>', images: [], targets: { news: false, groupIds: [] }, status: 'published' },
  });
  expect(res.status()).toBe(201);
  await page.setViewportSize({ width: 375, height: 800 });
  await page.addInitScript(() => localStorage.setItem('a11y', JSON.stringify({ fontScale: 2, contrast: false, readableFont: false, grayscale: false })));
  await page.goto(`/wpis/${(await res.json()).slug}`);
  await expectRendered(page, title);
  await expect(page.locator('html')).toHaveClass(/a11y-font-2/);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
  const box = (await page.getByRole('heading', { level: 1 }).boundingBox())!;
  expect(box.x).toBeGreaterThanOrEqual(0);
  expect(box.x + box.width).toBeLessThanOrEqual(375);
});

test('home tiles and site name fit a phone at 150% text without horizontal scroll', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 800 });
  await page.addInitScript(() => localStorage.setItem('a11y', JSON.stringify({ fontScale: 2, contrast: false, readableFont: false, grayscale: false })));
  await page.goto('/');
  await expectRendered(page, /^Publiczne Przedszkole Parafialne w Mokrzyskach/);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
});

test('lists fit a phone at 125% and 150% text without horizontal scroll', async ({ page, request }) => {
  test.setTimeout(90_000);
  const headers = { Authorization: `Bearer ${await adminToken(request)}` };
  // Najtrudniejszy przypadek: słowo i nazwa pliku bez miejsca na złamanie wiersza.
  const long = `Najdluzszeslowobezspacji${'abcdefghij'.repeat(5)}`;
  const post = await request.post('/api/admin/posts', {
    headers,
    data: { title: long, excerpt: '', body: '<p>Treść</p>', images: [], targets: { news: true, groupIds: [] }, status: 'published' },
  });
  expect(post.status()).toBe(201);
  const pdf = await request.post('/api/admin/uploads/pdf', {
    headers,
    multipart: { file: { name: `${long}.pdf`, mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n') } },
  });
  expect(pdf.status()).toBe(201);
  const item = await request.post('/api/admin/content', {
    headers,
    data: { page: 'dokumenty', title: long, body: `<p>${long}</p>`, attachments: [await pdf.json()], images: [], order: 99, status: 'published' },
  });
  expect(item.status()).toBe(201);
  const lists = [['/aktualnosci', 'Aktualności', '.grid app-post-card'], ['/dokumenty', 'Dokumenty', '.attachments li'], ['/grupy', 'Grupy', '.groups li']] as const;
  try {
    for (const fontScale of [1, 2]) {
      await page.addInitScript((s) => localStorage.setItem('a11y', JSON.stringify({ fontScale: s, contrast: false, readableFont: false, grayscale: false })), fontScale);
      for (const [path, h1, card] of lists) {
        await page.goto(path);
        await expectRendered(page, h1);
        await expect(page.locator('html')).toHaveClass(new RegExp(`a11y-font-${fontScale}`));
        await expect(page.locator(card).first()).toBeVisible();
        for (const width of [320, 375, 390]) {
          await page.setViewportSize({ width, height: 800 });
          const { scroll, client } = await page.evaluate(() => ({ scroll: document.documentElement.scrollWidth, client: document.documentElement.clientWidth }));
          expect(scroll, `${path} ${width}px, tekst ${fontScale === 1 ? 125 : 150}%`).toBeLessThanOrEqual(client);
        }
      }
    }
  } finally {
    await request.delete(`/api/admin/content/${(await item.json()).id}`, { headers });
    await request.delete(`/api/admin/posts/${(await post.json()).id}`, { headers });
  }
});

for (const readableFont of [false, true]) {
  test(`banner controls stay inside the banner and the screen at 150% text on a 320px phone (readable font: ${readableFont})`, async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 800 });
    await page.addInitScript((rf) => localStorage.setItem('a11y', JSON.stringify({ fontScale: 2, contrast: false, readableFont: rf, grayscale: false })), readableFont);
    await page.goto('/');
    await expectRendered(page, /^Publiczne Przedszkole Parafialne w Mokrzyskach/);
    const banner = (await page.locator('app-banner-slider').boundingBox())!;
    const buttons = await page.getByRole('group', { name: 'Pokaz zdjęć przedszkola' }).getByRole('button').all();
    expect(buttons).toHaveLength(7);
    for (const button of buttons) {
      const box = (await button.boundingBox())!;
      expect(box.x).toBeGreaterThanOrEqual(0);
      expect(box.x + box.width).toBeLessThanOrEqual(320);
      expect(box.y).toBeGreaterThanOrEqual(banner.y);
      expect(box.y + box.height).toBeLessThanOrEqual(banner.y + banner.height);
    }
  });
}

test('the accessibility toolbar is sticky on desktop but not on a phone (it would cover the page at 125/150%)', async ({ page }) => {
  const position = () => page.locator('app-a11y-toolbar').evaluate((e) => getComputedStyle(e).position);
  await page.setViewportSize({ width: 1280, height: 800 });
  await page.goto('/');
  await expectRendered(page, /^Publiczne Przedszkole Parafialne w Mokrzyskach/);
  expect(await position()).toBe('sticky');
  await page.setViewportSize({ width: 390, height: 844 });
  await page.getByRole('button', { name: 'Menu ułatwień dostępu' }).click();
  await page.getByRole('button', { name: 'Powiększ tekst' }).click();
  expect(await position()).toBe('static');
});

test('on a phone the accessibility toolbar shows only "Start" and a menu button that reveals the tools', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/');
  await expectRendered(page, /^Publiczne Przedszkole Parafialne w Mokrzyskach/);
  const bar = page.getByRole('region', { name: 'Ułatwienia dostępu' });
  const menu = bar.getByRole('button', { name: 'Menu ułatwień dostępu' });
  await expect(bar.getByRole('link', { name: 'Start' })).toBeVisible();
  await expect(menu).toHaveAttribute('aria-expanded', 'false');
  await expect(bar.getByRole('button', { name: 'Wysoki kontrast' })).toBeHidden();
  await menu.click();
  await expect(bar.getByRole('button', { name: 'Wysoki kontrast' })).toBeVisible();
  expect(await audit(page)).toEqual([]);
  await page.keyboard.press('Escape');
  await expect(menu).toHaveAttribute('aria-expanded', 'false');
  await expect(menu).toBeFocused();
  await page.setViewportSize({ width: 1280, height: 800 });
  await expect(menu).toBeHidden();
  await expect(bar.getByRole('button', { name: 'Wysoki kontrast' })).toBeVisible();
});

test('the accessibility toolbar collapses to the menu exactly when its items no longer fit on one line', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await page.goto('/');
  await expectRendered(page, /^Publiczne Przedszkole Parafialne w Mokrzyskach/);
  const bar = page.getByRole('region', { name: 'Ułatwienia dostępu' });
  const menu = bar.getByRole('button', { name: 'Menu ułatwień dostępu' });
  // Widoczne elementy paska (bez ukrytych): wszystkie w jednej linii, czyli o wspólnym środku w pionie (wysokości są różne).
  const tops = () =>
    bar.evaluate((b) =>
      [...b.querySelectorAll(':scope > a, :scope > button, .tools > *')]
        .map((e) => e.getBoundingClientRect())
        .filter((r) => r.width > 0)
        .map((r) => Math.round(r.top + r.height / 2)),
    );
  await expect(menu).toBeHidden();
  const collapsedAt: number[] = [];
  for (let width = 1280; width >= 320; width -= 40) {
    await page.setViewportSize({ width, height: 800 });
    await expect.poll(async () => new Set(await tops()).size, { message: `one line at ${width}px` }).toBe(1);
    if (await menu.isVisible()) collapsedAt.push(width);
  }
  // Zwija się tylko poniżej pewnej szerokości (i już nie rozwija przy węższych), a nie dopiero na telefonie.
  expect(collapsedAt.length).toBeGreaterThan(0);
  expect(collapsedAt[0]).toBeGreaterThan(768);
  expect(collapsedAt).toEqual([...collapsedAt].sort((a, b) => b - a));
  expect(collapsedAt.at(-1)).toBe(320);

  // Większy tekst też może przestać się mieścić — przy tej samej szerokości pasek się zwija.
  await page.setViewportSize({ width: collapsedAt[0] + 40, height: 800 });
  await expect(menu).toBeHidden();
  await bar.getByRole('button', { name: 'Powiększ tekst' }).click();
  await expect(menu).toBeVisible();
  await expect.poll(async () => new Set(await tops()).size).toBe(1);
});

test('post editor: admin has the a11y toolbar, Quill icons stay visible in high contrast, link tooltip is Polish', async ({ page }) => {
  await login(page, ADMIN);
  await page.goto('/admin/wpisy/nowy');
  await expectRendered(page, 'Nowy wpis');
  const contrast = page.getByRole('button', { name: 'Wysoki kontrast' });
  await contrast.click();
  await expect(page.locator('html')).toHaveClass(/a11y-contrast/);
  expect(await page.locator('.ql-bold .ql-stroke').first().evaluate((e) => getComputedStyle(e).stroke)).toBe('rgb(255, 255, 0)');
  expect(await audit(page)).toEqual([]);

  const pseudo = (selector: string, which: '::before' | '::after') =>
    page.locator(selector).evaluate((e, w) => getComputedStyle(e, w).content, which);
  await page.locator('.ql-editor').click();
  await page.keyboard.type('Strona parafii');
  await page.keyboard.press('ControlOrMeta+a');
  await page.getByRole('button', { name: 'Link', exact: true }).click();
  const tooltip = page.locator('.ql-tooltip');
  await expect(tooltip).toBeVisible();
  expect(await pseudo('.ql-tooltip', '::before')).toBe('"Wpisz adres:"');
  expect(await pseudo('.ql-tooltip a.ql-action', '::after')).toBe('"Zapisz"');
  await expect(tooltip.getByRole('textbox', { name: 'Adres linku' })).toHaveAttribute('placeholder', 'https://');
  await tooltip.getByRole('textbox', { name: 'Adres linku' }).fill('https://example.com');
  await page.keyboard.press('Enter');
  await page.locator('.ql-editor a').click();
  await expect(tooltip).toBeVisible();
  expect(await pseudo('.ql-tooltip', '::before')).toBe('"Otwórz link:"');
  expect(await pseudo('.ql-tooltip a.ql-action', '::after')).toBe('"Edytuj"');
  expect(await pseudo('.ql-tooltip a.ql-remove', '::before')).toBe('"Usuń"');

  // Ustawienia z części publicznej da się w panelu wyłączyć.
  await contrast.click();
  await expect(page.locator('html')).not.toHaveClass(/a11y-contrast/);
});

test('post editor fields use at least 16px text (iPhone zooms the page into smaller ones)', async ({ page }) => {
  await login(page, ADMIN);
  await page.goto('/admin/wpisy/nowy');
  await expectRendered(page, 'Nowy wpis');
  const jpeg = await makeImage(page, 300, 200, 'image/jpeg');
  await page.locator('input[type=file][accept="image/*"]').setInputFiles({ name: 'a.jpg', mimeType: 'image/jpeg', buffer: jpeg });
  const alt = page.getByLabel('Opis zdjęcia 1');
  await expect(alt).toBeVisible({ timeout: 30_000 });
  const size = (l: Locator) => l.evaluate((e) => parseFloat(getComputedStyle(e).fontSize));
  expect(await size(alt)).toBeGreaterThanOrEqual(16);
  expect(await size(page.locator('.ql-editor'))).toBeGreaterThanOrEqual(16);
  expect(await size(page.locator('.ql-tooltip input[type=text]'))).toBeGreaterThanOrEqual(16);
});
