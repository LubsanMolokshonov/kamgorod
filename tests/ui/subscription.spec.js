const { test, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const path = require('node:path');

// Все запросы остаются внутри Playwright. PHP собирает реальные шаблоны с тестовыми данными.
const origin = 'https://subscription.example.test';
function render(mode) {
    return execFileSync('php', [path.join(__dirname, 'subscription-fixture.php'), mode], { encoding: 'utf8' });
}

test.beforeEach(async ({ page }) => {
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin || route.request().method() !== 'GET') return route.abort();
        if (url.pathname === '/vhod/') return route.fulfill({ contentType: 'text/html', body: 'Вход' });
        return route.fulfill({ contentType: 'text/html', body: render(url.searchParams.get('mode') || 'user') });
    });
});

test('Выбор гостя сохраняется после входа без автоматического платежа', async ({ page }) => {
    await page.goto(origin + '/podpiska/?mode=guest');
    await expect(page.locator('#sub-autorenew')).toHaveCount(0);
    await page.locator('#t-yearly').click();
    await expect(page.locator('.sub-price-year').last()).toContainText('3 490 ₽');
    await page.locator('[data-plan=pro]').click();
    await page.waitForURL('**/vhod/**');
    expect(new URL(page.url()).searchParams.get('return')).toBe('/podpiska/?mode=guest');
    await page.goto(origin + '/podpiska/');
    await expect(page.locator('#t-yearly')).toHaveClass('active');
    await expect(page.locator('.sub-price').last()).toContainText('5 990 ₽/год');
    await expect(page.locator('[data-plan=pro]')).toBeEnabled();
});

test('Продлить можно только действующий тариф, бессрочный и будущий уже оплачены', async ({ page }) => {
    await page.goto(origin + '/podpiska/?mode=basic');
    await expect(page.locator('[data-plan=basic]')).toContainText('Продлить');
    await expect(page.locator('[data-plan=pro]')).toBeDisabled();
    for (const mode of ['forever', 'prepaid']) {
        await page.goto(origin + '/podpiska/?mode=' + mode);
        await expect(page.locator('.sub-cta:disabled')).toHaveCount(2);
        await expect(page.locator('.sub-buy')).toHaveCount(0);
    }
});

test('Форма передаёт точную цену, сохраняет ключ при повторе и требует выбора автопродления', async ({ page }) => {
    const requests = [];
    await page.route('**/ajax/create-subscription-payment.php', async route => {
        const req = route.request();
        const body = await new Response(req.postDataBuffer(), { headers: req.headers() }).formData();
        requests.push(Object.fromEntries(body.entries()));
        await route.fulfill({ json: { success: false, error: 'Тест повторной попытки' } });
    });
    page.on('dialog', dialog => dialog.accept());
    await page.goto(origin + '/podpiska/?mode=auto');
    await expect(page.locator('#sub-autorenew')).not.toBeChecked();
    const button = page.locator('[data-plan=basic]');
    await expect(page.locator('.sub-price').first()).toContainText('390,50 ₽/мес');
    await button.click();
    await expect(button).toBeEnabled();
    await button.click();
    await expect(button).toBeEnabled();
    await page.locator('#t-yearly').click();
    await page.locator('#sub-autorenew').check();
    await button.click();
    await expect(button).toBeEnabled();
    expect(requests).toHaveLength(3);
    expect(requests[0]).toMatchObject({plan_slug:'basic',period:'monthly',auto_renew:'0',expected_amount:'390.50'});
    expect(requests[0].request_key).toMatch(/^[a-f0-9]{32}$/);
    expect(requests[1]).toEqual(requests[0]);
    expect(requests[2]).toMatchObject({period:'yearly',auto_renew:'1',expected_amount:'2990.00'});
    expect(requests[2].request_key).not.toEqual(requests[0].request_key);
});

test('Возврат из банка ожидает подтверждения, затем предлагает оформление за 0 ₽', async ({ page }) => {
    let confirmed = false;
    await page.route('**/kabinet/', route => route.fulfill({
        contentType: 'text/html', body: render(confirmed ? 'succeeded' : 'pending')
    }));
    await page.route('**/api/check-payment.php?order_number=QA-1', route => {
        confirmed = true;
        return route.fulfill({ json: {success:true, status:'succeeded'} });
    });
    await page.goto(origin + '/kabinet/');
    await expect(page.locator('#subscription-wait')).toContainText('Повторно платить не нужно');
    await expect(page.locator('a')).toHaveCount(0);
    await expect(page.getByRole('link',{name:/за 0 ₽/})).toHaveAttribute('href','/korzina/', {timeout: 10000});
    for (const [mode, text] of [['failed','отменён'], ['refunded','возвращены']]) {
        await page.goto(origin + '/kabinet/?mode=' + mode);
        await expect(page.getByRole('status')).toContainText(text);
        await expect(page.locator('a[href="/korzina/"]')).toHaveCount(0);
    }
});
