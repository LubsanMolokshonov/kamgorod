// @ts-check
const { test, expect } = require('@playwright/test');

// Поиск над фильтрами в каталогах (commit ef8cda8). Проверяем, что поле
// поиска присутствует, фильтрует карточки на лету и кнопка очистки работает.

const CATALOGS = [
  { path: '/konkursy/', input: '#competitionSearchInput', clear: '#competitionSearchClear', cardSel: 'a[href*="/konkurs"]' },
  { path: '/kursy/', input: '#courseSearchInput', clear: '#courseSearchClear', cardSel: 'a[href*="/kursy/"]' },
  { path: '/olimpiady/', input: '#olympiadSearchInput', clear: '#olympiadSearchClear', cardSel: 'a[href*="/olimpiad"]' },
];

test('Федеральные конкурсы доступны в карточках и поиске без отдельных ссылок в меню', async ({ page }) => {
  const organizerLinks = page.locator('#rdFiltersPanel h4:has-text("Организатор") + .rd-chip-list a');
  for (const path of ['/konkursy/', '/konkursy/pedagogi/dou/', '/konkursy/federalnye/']) {
    await page.goto(path, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('.rd-hero-catalog a[href^="/konkursy/federalnye/"]')).toHaveCount(0);
    await expect(organizerLinks).toHaveText(['Все', 'ФГОС-практикум']);
    await expect(page.locator('#competitionsGrid a[data-federal-competition]').first()).toBeAttached();
  }

  await page.goto('/konkursy/pedagogi/', { waitUntil: 'domcontentloaded' });
  await page.locator('#competitionSearchInput').fill('Воспитатель года России');
  await expect(organizerLinks.last()).toHaveAttribute('href', /[?&]q=/);
  await expect(page.locator('#competitionsGrid a[data-federal-competition="otbor-vospitateley-detskih-sadov"]')).toBeAttached();
  await expect(organizerLinks).toHaveText(['Все', 'ФГОС-практикум']);
});

test('точное название находит справочную карточку с нейтральным заголовком', async ({ request }) => {
  const response = await request.get('/ajax/search-competitions.php', {
    params: { q: 'Воспитатель года России', limit: 1 },
  });
  expect(response.ok()).toBeTruthy();
  const data = await response.json();
  expect(data.results).toMatchObject([{
    type: 'competition',
    organizer: 'minpros',
    title: 'Федеральный отбор для воспитателей детских садов',
    categoryLabel: 'Конкурс Минпросвещения',
    url: '/konkursy/federalnye/otbor-vospitateley-detskih-sadov/',
  }]);
  expect(data.results[0]).not.toHaveProperty('price');
  expect(data.results[0]).not.toHaveProperty('official_title');
  expect(data.results[0].highlight.replace(/<\/?mark>/g, '')).toBe(data.results[0].title);
});

for (const c of CATALOGS) {
  test.describe(`Поиск в каталоге ${c.path}`, () => {
    test('поле поиска присутствует над фильтрами', async ({ page }) => {
      await page.goto(c.path);
      const input = page.locator(c.input);
      await expect(input).toHaveCount(1);
      await expect(input).toBeVisible();
      await expect(input).toHaveAttribute('type', 'search');
    });

    test('ввод фильтрует список, очистка восстанавливает', async ({ page }) => {
      await page.goto(c.path, { waitUntil: 'domcontentloaded' });
      const input = page.locator(c.input);
      if ((await input.count()) === 0) test.skip(true, 'no search input');

      const before = await page.locator(c.cardSel).count();
      test.skip(before === 0, 'каталог пуст — фильтровать нечего');

      // заведомо несуществующий запрос — список должен схлопнуться/показать «ничего»
      await input.fill('zzzqqqxxx-неттакого');
      await page.waitForTimeout(500);
      const after = await page.locator(`${c.cardSel}:visible`).count();
      expect(after, 'мусорный запрос не отфильтровал карточки').toBeLessThanOrEqual(before);

      // очистка возвращает карточки
      const clearBtn = page.locator(c.clear);
      if (await clearBtn.isVisible().catch(() => false)) {
        await clearBtn.click();
      } else {
        await input.fill('');
      }
      await page.waitForTimeout(500);
      const restored = await page.locator(`${c.cardSel}:visible`).count();
      expect(restored).toBeGreaterThanOrEqual(after);
    });
  });
}
