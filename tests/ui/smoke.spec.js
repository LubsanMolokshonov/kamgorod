// @ts-check
const { test, expect } = require('@playwright/test');
const { collectAppErrors } = require('./helpers');

// Критические публичные страницы — должны отдавать 200 и не падать на клиенте.
const PAGES = [
  { path: '/', title: /Каменный город|педагог/i },
  { path: '/konkursy/', title: /онкурс/i },
  { path: '/olimpiady/', title: /лимпиад/i },
  { path: '/vebinary/', title: /ебинар/i },
  { path: '/kursy/', title: /урс/i },
  { path: '/kursy/povyshenie-kvalifikatsii/', title: /валификаци/i },
  { path: '/kursy/perepodgotovka/', title: /ереподготов/i },
  { path: '/zhurnal/', title: /журнал|публикаци/i },
  { path: '/korzina/', title: /орзин/i },
  { path: '/materialy/', title: /атериал/i },
  { path: '/material-generator/', title: /генератор/i },
  { path: '/material-adapter/', title: /адаптаци/i },
];

for (const p of PAGES) {
  test(`page ${p.path} loads without JS errors`, async ({ page }) => {
    const errors = collectAppErrors(page);

    const resp = await page.goto(p.path, { waitUntil: 'domcontentloaded' });
    expect(resp, `no response for ${p.path}`).toBeTruthy();
    expect(resp.status(), `bad status for ${p.path}`).toBeLessThan(400);
    await expect(page).toHaveTitle(p.title);

    // При устаревшей сборке допускается исходник. Две версии одновременно — ошибка.
    for (const name of ['main', 'visit-tracker']) {
      const script = page.locator(`script[src^="/assets/js/${name}.js?"], script[src^="/assets/js/${name}.min.js?"]`);
      await expect(script).toHaveCount(1);
      await expect(script).toHaveAttribute('defer', '');
    }

    // На главной нет окна положения о конкурсе, но Escape обрабатывается на всём сайте.
    if (p.path === '/') await page.keyboard.press('Escape');

    // На этих страницах не должно быть белого экрана — проверяем, что body непустой
    const bodyText = (await page.locator('body').innerText()).trim();
    expect(bodyText.length).toBeGreaterThan(200);

    expect(errors, `console errors on ${p.path}:\n${errors.join('\n')}`).toEqual([]);
  });
}
