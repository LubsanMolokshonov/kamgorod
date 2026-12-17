const { test, expect } = require('@playwright/test');

// Достаточно страницы со всеми активными программами и её статических ресурсов.
// Не переходим по ссылкам на курсы, не отправляем формы и события аналитики.
test.beforeEach(async ({ page, baseURL }) => {
  const origin = new URL(baseURL).origin;
  await page.route('**/*', route => {
    const request = route.request();
    const url = new URL(request.url());
    const allowed = url.pathname === '/professii/' || url.pathname.startsWith('/assets/');
    return url.origin === origin && request.method() === 'GET' && allowed
      ? route.continue() : route.abort();
  });
  const response = await page.goto('/professii/');
  expect(response.status()).toBe(200);
});

async function checkWidth(page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
}

async function checkOffers(container) {
  for (const kind of ['pp', 'kpk']) {
    const link = container.locator(`a[data-kind="${kind}"]`).first();
    await expect(link).toBeVisible();
    await expect(link).toHaveAttribute('href', /^\/kursy\/[a-z0-9-]+\/$/);
  }
}

test('Профессии и маршруты содержат ссылки на оба вида обучения', async ({ page }) => {
  const cards = page.locator('.pn-card');
  await expect(cards).toHaveCount(42);
  await expect(page.locator('.pn-route')).toHaveCount(10);
  await expect(page.locator('.pn-card:visible')).toHaveCount(9);
  await checkWidth(page);
  await page.locator('#pn-more').click();
  await expect(page.locator('.pn-card:visible')).toHaveCount(42);
  const missing = await page.locator('.pn-card, .pn-route').evaluateAll(sections =>
    sections.filter(section => ['pp', 'kpk'].some(kind => {
      const links = [...section.querySelectorAll(`a[data-kind="${kind}"]`)];
      return !links.length || links.some(a => !/^\/kursy\/[a-z0-9-]+\/$/.test(a.getAttribute('href')));
    })).map(section => section.id));
  expect(missing).toEqual([]);
  await checkWidth(page);
});

test('Фильтры, поиск, пустой результат и сброс', async ({ page }) => {
  const controls = page.locator('.pn-controls');
  const field = controls.locator('input[name="profession"]');
  const visible = page.locator('.pn-card:visible');
  await controls.locator('[name="group"]').selectOption('dou');
  await expect(visible).toHaveCount(7);
  await controls.locator('[name="age"]').selectOption('preschool');
  await controls.locator('[name="path"]').selectOption('other');
  await expect(page.locator('#starshij-vospitatel')).toBeHidden();
  await field.fill('воспитатель детского сада');
  await expect(visible).toHaveCount(1);
  await expect(visible).toHaveAttribute('id', 'vospitatel');
  await controls.locator('[name="goal"]').selectOption('skill');
  await expect(visible.locator('.pn-preview')).toHaveText(await visible.locator('[data-part="skill"]').textContent());
  await controls.locator('[name="age"]').selectOption('teens');
  await expect(visible).toHaveCount(0);
  await expect(page.locator('#pn-empty')).toBeVisible();
  await page.locator('#pn-empty [data-reset]').click();
  await expect(field).toHaveValue('');
  for (const select of await controls.locator('select').all()) await expect(select).toHaveValue('');
  await expect(page.locator('#pn-total')).toHaveText('42');
  await expect(page.locator('#pn-empty')).toBeHidden();
});

test('Карточка, маршрут и сравнение трёх профессий', async ({ page }) => {
  const dialog = page.locator('.pn-dialog[open]');
  const body = dialog.locator('.pn-body');
  const cards = page.locator('.pn-card:visible');
  for (const trigger of [cards.first().locator('.pn-detail > summary'), page.locator('.pn-route > summary').first()]) {
    await trigger.click();
    await checkOffers(body);
    await checkWidth(page);
    await dialog.locator('[data-close]').click();
    await expect(dialog).toHaveCount(0);
  }
  const names = [];
  for (let i = 0; i < 3; i++) {
    const card = cards.nth(i);
    names.push(await card.locator('h3').textContent());
    await card.locator('.pn-add').click();
  }
  await page.locator('.pn-tray [data-compare]').click();
  for (const name of names) await expect(body).toContainText(name);
  await checkOffers(body);
  await checkWidth(page);
});

test('Чек-лист показывает программы выбранной профессии', async ({ page }) => {
  const samples = page.locator('#proverka .pn-samples');
  await checkOffers(samples);
  await page.locator('#proverka [name="example"]').selectOption('nachalnye-klassy');
  await checkOffers(samples);
  for (const kind of ['pp', 'kpk']) {
    const selector = `a[data-kind="${kind}"]`;
    const target = await page.locator('#nachalnye-klassy').locator(selector).first().getAttribute('href');
    await expect(samples.locator(selector).first()).toHaveAttribute('href', target);
  }
  await checkWidth(page);
});

test.describe('Без JavaScript', () => {
  test.use({ javaScriptEnabled: false });
  test('Все карточки, маршруты и оба вида программ доступны через details', async ({ page }) => {
    await expect(page.locator('.pn-card:visible')).toHaveCount(42);
    for (const details of [page.locator('.pn-card .pn-detail').last(), page.locator('.pn-route').first()]) {
      await details.locator(':scope > summary').click();
      await checkOffers(details);
    }
    await checkOffers(page.locator('#proverka .pn-samples'));
    await checkWidth(page);
  });
});

test('Прямая ссылка, фильтры по цели и переход к консультации по выбранному курсу', async ({ page }) => {
  await page.locator('.pn-controls [name=goal]').selectOption('skill');
  await page.evaluate(() => { location.hash = 'vospitatel'; });
  const dialog = page.locator('.pn-dialog[open]');
  const first = dialog.locator('.pn-offer').first();
  const course = first.locator('[data-course]');
  await expect(course).toHaveAttribute('data-kind', 'kpk');
  const consult = first.locator('[data-consult]');
  await expect(consult).toHaveAttribute('href', (await course.getAttribute('href')) + '#consultationInlineForm');
  const id = Number(await course.getAttribute('data-course'));
  await page.evaluate(() => {
    window.navTestEvents = [];
    window.ym = (counter, method, name, params) => {
      if (method === 'reachGoal') window.navTestEvents.push([name, params]);
    };
    document.addEventListener('click', event => {
      if (event.target.closest('.pn-offer')) event.preventDefault();
    });
  });
  await course.click();
  await consult.click();
  const expected = {id, type:'kpk', source:'vospitatel', place:'detail'};
  expect(await page.evaluate(() => window.navTestEvents)).toEqual([
    ['professions_course', expected], ['professions_consult', expected]
  ]);
  await dialog.locator('a[href="#proverka"]').click();
  await expect(dialog).toHaveCount(0);
  await expect(page.locator('#proverka')).toBeInViewport();
});
