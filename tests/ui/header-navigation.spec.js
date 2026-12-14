// @ts-check
const { test, expect } = require('@playwright/test');

const olympiadPath = '/olimpiady/olimpiada-logopediya/';
const searchEndpoint = '**/ajax/search-competitions.php?*';

test.beforeEach(async ({ page }) => {
  await page.route('https://mc.yandex.ru/**', route => route.abort());
  await page.route('https://abt.s3.yandex.net/**', route => route.abort());
  await page.route('**/ajax/track-visit.php', route => route.abort());
});

for (const width of [375, 768, 1920]) {
  test(`Поиск с клавиатуры на ширине ${width} px`, async ({ page, browserName }) => {
    await page.setViewportSize({ width, height: 812 });
    await page.route(searchEndpoint, route => {
      expect(new URL(route.request().url()).searchParams.get('q')).toBe('логопедия');
      return route.fulfill({
        json: { success: true, results: [{ title: 'Олимпиада «Логопедия»', type: 'olympiad', url: olympiadPath }] },
      });
    });
    await page.route(`**${olympiadPath}`, route => route.fulfill({ contentType: 'text/html', body: '<title>Олимпиада</title>' }));
    await page.goto('/', { waitUntil: 'domcontentloaded' });

    const mobile = width !== 1920;
    const toggle = page.getByRole('button', { name: 'Поиск по сайту' });
    const field = page.getByRole('combobox', { name: 'Поиск по сайту' });
    if (mobile) {
      await expect(toggle).toHaveAttribute('aria-expanded', 'false');
      await expect(field).toBeHidden();
      await toggle.click();
      await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    } else {
      await field.focus();
    }

    await expect(field).toBeFocused();
    await expect(page.locator('.rd-search-pill')).toHaveCSS('outline-style', 'solid');
    const quickLinks = page.getByRole('listbox', { name: 'Быстрые переходы' });
    await expect(quickLinks.getByRole('option', { name: /Бесплатный тест/ })).toBeVisible();
    await field.press('ArrowUp');
    await expect(quickLinks.getByRole('option', { name: /Опубликовать материал/, selected: true })).toBeVisible();
    // В настройках WebKit по умолчанию Option+Tab включает ссылки в обход.
    await field.press(browserName === 'webkit' ? 'Alt+Tab' : 'Tab');
    await expect(page.getByRole('link', { name: 'Корзина', exact: true })).toBeFocused();
    await expect(quickLinks).toBeHidden();

    if (mobile) await toggle.click();
    else await field.focus();
    await field.press('Escape');
    await expect(mobile ? toggle : field).toBeFocused();
    await expect(quickLinks).toBeHidden();

    if (mobile) await toggle.click();
    await field.fill('логопедия');
    const results = page.getByRole('listbox', { name: 'Результаты поиска' });
    const olympiad = results.getByRole('option', { name: 'Олимпиада «Логопедия»' });
    await expect(olympiad).toBeVisible();
    await field.press('ArrowDown');
    await expect(olympiad).toHaveAttribute('aria-selected', 'true');
    await expect(field).toHaveAttribute('aria-activedescendant', 'rdSearchResult0');
    await expect(results).toMatchAriaSnapshot(`
      - listbox "Результаты поиска":
        - option "Олимпиада «Логопедия»" [selected]
    `);
    await field.press('Enter');
    await expect(page).toHaveURL(new RegExp(`${olympiadPath}$`));
  });
}

test('Пустой ответ, HTTP 503 и повторный поиск различимы и измеримы', async ({ page, browserName }) => {
  await page.setViewportSize({ width: 375, height: 812 });
  await page.addInitScript(() => {
    Object.assign(window, {
      ym: (counter, operation, goal, ...parameters) => {
        if (operation !== 'reachGoal') return;
        const goals = JSON.parse(sessionStorage.getItem('header-test-goals') || '[]');
        sessionStorage.setItem('header-test-goals', JSON.stringify([...goals, [goal, parameters]]));
      },
    });
  });
  let attempts = 0;
  await page.route(searchEndpoint, route => {
    if (new URL(route.request().url()).searchParams.get('q') === 'случайный-777') {
      return route.fulfill({ json: { success: true, results: [] } });
    }
    if (++attempts === 1) return route.fulfill({ status: 503, body: 'Service Unavailable' });
    return route.fulfill({
      json: { success: true, results: [{ title: 'Олимпиада «Логопедия»', type: 'olympiad', url: olympiadPath }] },
    });
  });
  await page.route(`**${olympiadPath}`, route => route.fulfill({ contentType: 'text/html', body: '<title>Олимпиада</title>' }));
  await page.goto('/', { waitUntil: 'domcontentloaded' });
  await page.getByRole('button', { name: 'Поиск по сайту' }).click();
  const field = page.getByRole('combobox', { name: 'Поиск по сайту' });
  const status = page.locator('#rdSearchStatus');
  await field.fill('случайный-777');
  await expect(status).toContainText('ничего не найдено');
  await expect(page.getByRole('button', { name: 'Повторить поиск' })).toBeHidden();

  await field.fill('логопедия');
  await expect(status).toContainText('временно недоступен');
  const retry = page.getByRole('button', { name: 'Повторить поиск' });
  await field.press(browserName === 'webkit' ? 'Alt+Tab' : 'Tab');
  await expect(retry).toBeFocused();
  await retry.press('Enter');
  await expect(field).toBeFocused();
  const olympiad = page.getByRole('option', { name: 'Олимпиада «Логопедия»' });
  await olympiad.click();
  await expect(page).toHaveURL(new RegExp(`${olympiadPath}$`));
  expect(await page.evaluate(() => JSON.parse(sessionStorage.getItem('header-test-goals') || '[]'))).toEqual([
    ['mobile_search_open', []],
    ['mobile_search_empty', []],
    ['mobile_search_error', []],
    ['mobile_search_result_click', []],
  ]);
});

test('Закрытое меню скрыто от клавиатуры, Escape возвращает фокус на кнопку', async ({ page, browserName }) => {
  await page.setViewportSize({ width: 375, height: 812 });
  await page.goto('/', { waitUntil: 'domcontentloaded' });
  const trigger = page.locator('#rdMenuBtn');
  const dialog = page.getByRole('dialog', { name: 'Меню сайта' });

  await expect(dialog).toBeHidden();
  await expect(trigger).toHaveAttribute('aria-expanded', 'false');
  await trigger.focus();
  const tab = browserName === 'webkit' ? 'Alt+Tab' : 'Tab';
  await page.keyboard.press(tab);
  expect(await page.evaluate(() => document.activeElement?.closest('#rdMobileMenu'))).toBeNull();
  await trigger.press('Enter');
  await expect(dialog).toBeVisible();
  await expect(trigger).toHaveAttribute('aria-expanded', 'true');
  await expect(dialog.getByRole('button', { name: 'Закрыть меню' })).toBeFocused();
  await page.keyboard.press(tab);
  await expect(dialog.getByRole('link', { name: 'Конкурсы', exact: true })).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
  await expect(trigger).toHaveAttribute('aria-expanded', 'false');
  await expect(trigger).toBeFocused();
});
