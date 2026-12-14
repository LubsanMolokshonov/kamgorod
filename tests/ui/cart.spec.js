// @ts-check
const { test, expect } = require('@playwright/test');
const { randomUUID } = require('node:crypto');

test.describe('Cart UX', () => {
  test('в пустой корзине есть переход к конкурсам', async ({ page }) => {
    await page.goto('/korzina/');
    await expect(page).toHaveTitle(/орзин/i);
    await expect(page.getByRole('heading', { name: 'Корзина пуста' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Перейти к конкурсам' })).toHaveAttribute('href', '/konkursy/');
  });

  test('детальная страница олимпиады имеет кнопку регистрации', async ({ page }) => {
    await page.goto('/olimpiady/');
    // детальные страницы олимпиад: /olimpiady/olimpiada-...; /olimpiady/{категория}/ — это фильтры
    const firstCard = page.locator('a[href*="/olimpiady/olimpiada"]').first();
    await expect(firstCard).toBeVisible();
    await firstCard.click();
    await expect(page).toHaveURL(/\/olimpiady\/olimpiada/);
    const cta = page.getByRole('button', { name: /участ|регистрац|оплат/i }).first();
    await expect(cta).toBeVisible();
  });

  test('гостевая корзина с документом передаёт CSRF и ревизию при оформлении', async ({ page, baseURL }) => {
    test.skip(!baseURL || !['localhost', '127.0.0.1'].includes(new URL(baseURL).hostname),
      'Сценарий записывает синтетическую заявку только в локальный QA-контур');
    const competitionId = Number(process.env.FGOS_QA_COMPETITION_ID);
    const templateId = Number(process.env.FGOS_QA_DIPLOMA_TEMPLATE_ID);
    expect(Number.isInteger(competitionId) && competitionId > 0, 'Укажите FGOS_QA_COMPETITION_ID').toBe(true);
    expect(Number.isInteger(templateId) && templateId > 0, 'Укажите FGOS_QA_DIPLOMA_TEMPLATE_ID').toBe(true);

    await page.goto('/pages/registration.php?competition_id=' + competitionId);
    const csrf = await page.locator('#registrationForm input[name="csrf_token"]').inputValue();
    const fixtureKey = randomUUID();
    const signup = await page.request.post('/ajax/save-registration.php', {
      form: {
        csrf_token: csrf,
        competition_id: String(competitionId),
        template_id: String(templateId),
        fio: 'Участник из тестовой фикстуры',
        email: 'qa-cart-' + fixtureKey + '@example.invalid',
        organization: 'Тестовая школа',
        nomination: 'QA',
        participation_date: new Date().toISOString().slice(0, 10),
      },
    });
    const registration = await signup.json();
    expect(registration.success, registration.message).toBe(true);
    expect(Number(registration.registration_id)).toBeGreaterThan(0);

    await page.goto('/korzina/?pm=A');
    await expect(page.locator('.cart-item')).toHaveCount(1);
    await expect(page.locator('.cart-item')).toContainText(registration.ecommerce.name);
    const form = page.locator('form#paymentForm');
    await expect(form).toHaveAttribute('action', '/ajax/create-payment.php');
    await expect(form).toHaveAttribute('method', /post/i);
    await expect(form.locator('[name="csrf_token"]')).toHaveValue(csrf);
    const revision = await form.locator('[name="cart_revision"]').inputValue();
    expect(revision).toMatch(/^[a-f0-9]{64}$/);
    const price = Number(registration.ecommerce.price);
    expect(price).toBeGreaterThan(0);
    const expectedPrice = price.toLocaleString('ru-RU', {
      minimumFractionDigits: Number.isInteger(price) ? 0 : 2,
      maximumFractionDigits: 2,
    }).replace(/\s/g, ' ');
    const button = form.getByRole('button', { name: /Перейти к оплате/ });
    await expect(button).toContainText(expectedPrice);

    const handoffPath = '/qa-test-checkout/' + fixtureKey;
    await page.route(new URL(handoffPath, baseURL).href, route => route.fulfill({
      contentType: 'text/plain', body: 'Тестовый переход к оплате',
    }));
    let attempts = 0;
    await page.route('**/ajax/create-payment.php', route => {
      attempts++;
      if (attempts === 1) return route.abort();
      return route.fulfill({ json: { success: true, redirect_url: handoffPath } });
    });
    const paymentRequest = page.waitForRequest('**/ajax/create-payment.php');
    await form.evaluate(element => {
      const checkout = /** @type {HTMLFormElement} */ (element);
      checkout.requestSubmit();
      checkout.requestSubmit();
    });
    const request = await paymentRequest;
    expect(request.method()).toBe('POST');
    expect(request.postData()).toContain(csrf);
    expect(request.postData()).toContain(revision);
    await expect(form.getByRole('alert')).toContainText('Не удалось получить ответ сайта');
    await expect(button).toBeEnabled();
    expect(attempts).toBe(1);

    await button.click();
    await expect(page).toHaveURL(new URL(handoffPath, baseURL).href);
    expect(attempts).toBe(2);
  });

  test('рекомендации не ломают вёрстку даже если пусты', async ({ page }) => {
    await page.goto('/korzina/');
    // Секция может быть скрыта, но не должна вызвать JS-ошибки
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e)));
    page.on('console', (m) => m.type() === 'error' && errors.push(m.text()));
    await page.waitForLoadState('networkidle');
    expect(errors).toEqual([]);
  });
});

test.describe('SEO / индексация', () => {
  test('canonical URL присутствует на ключевых страницах', async ({ page }) => {
    for (const path of ['/', '/konkursy/', '/olimpiady/', '/kursy/']) {
      await page.goto(path);
      const canonical = await page.locator('link[rel="canonical"]').getAttribute('href');
      expect(canonical, `no canonical on ${path}`).toBeTruthy();
      expect(canonical).toMatch(/^https?:\/\//);
    }
  });

  test('/apple-app-site-association отдаёт 410', async ({ request }) => {
    const resp = await request.get('/apple-app-site-association');
    expect(resp.status()).toBe(410);
  });
});
