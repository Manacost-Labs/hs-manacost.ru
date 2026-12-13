import assert from 'node:assert/strict';

export const readerArticlePath = '/novoe-dopolnenie-hearthstone-%c2%abvlast-temnoj-imperii%c2%bb/';

// Browser-generated requests go only to a synthetic identity boundary, never to real accounts.
export async function testReaderEmail({ page, origin, ready, capture, assertFits }) {
  const guest = page.locator('[data-reader-guest]');
  const open = name => page.getByRole('button', { name, exact: true }).click();
  const email = guest.locator('input[type=email]');
  const password = guest.locator('input[type=password]');
  const checkFieldScale = async () => {
    // Sample both controls in the same frame during the form entrance.
    const { width, height, offset } = await password.evaluate(input => {
      const field = input.getBoundingClientRect();
      const reveal = input.form.querySelector('[data-reveal]').getBoundingClientRect();
      return { width: input.offsetWidth, height: input.offsetHeight, offset: (field.top + field.bottom - reveal.top - reveal.bottom) / 2 };
    });
    const viewport = page.viewportSize().width;
    assert.ok(width >= Math.min(viewport - 40, 448) && height >= (viewport >= 768 ? 56 : 48));
    assert.ok(Math.abs(offset) < 1, 'center the eye in the password field');
  };
  const code = guest.locator('input[autocomplete=one-time-code]');
  const problem = guest.getByRole('alert');
  const account = 'reader@example.test';
  const secret = 'fixture value';
  const posts = [];
  let hiddenWhileSending = false;
  const starts = [];
  let outcome = 'invalid', status = 200, lastReturn = '', prepareStatus = 200;
  const attempts = [];
  const handshake = { intent: 'a'.repeat(64), state: 's'.repeat(43), nonce: 'n'.repeat(43), codeChallenge: 'c'.repeat(43) };
  await page.route('**/reader-auth/email?**', route => {
    const req = route.request();
    assert.equal(req.method(), 'POST');
    assert.equal(req.headers()['x-reader-email'], '1');
    assert.equal(req.postData(), null);
    attempts.push(new URL(req.url()).searchParams.get('returnTo'));
    return route.fulfill({ status: prepareStatus, json: prepareStatus === 404 ? {error:'not_found'} : handshake });
  });
  const provider = 'https://hearthpulse.net/api/auth/';
  await page.route('https://hearthpulse.net/**', async route => {
    const req = route.request();
    const headers = { 'Access-Control-Allow-Origin': origin, 'Access-Control-Allow-Headers': 'Content-Type',
      'Access-Control-Allow-Methods': 'POST' };
    if (req.method() === 'OPTIONS') return route.fulfill({ status: 204, headers });
    assert.equal(req.method(), 'POST');
    assert.equal(req.headers().origin, origin);
    if (req.url() === provider + 'reader/verify') {
      const fields = new URLSearchParams(req.postData());
      if (prepareStatus === 404) {
        assert.deepEqual([...fields.keys()].sort(), ['code', 'email', 'intent']);
        assert.equal(fields.get('email'), account);
        assert.equal(fields.get('code'), '012345');
        assert.match(fields.get('intent'), /^[a-f0-9]{64}$/);
        lastReturn = origin + '/account/#reader-email=ok.' + fields.get('intent');
        return route.fulfill({ status: 303, headers: { location: lastReturn } });
      }
      assert.deepEqual([...fields.keys()].sort(), ['code', 'codeChallenge', 'consent', 'email', 'intent', 'nonce', 'state']);
      for (const [key, value] of Object.entries(handshake)) assert.equal(fields.get(key), value);
      assert.equal(fields.get('consent'), 'reader-30d');
      assert.equal(fields.get('email'), account);
      assert.equal(fields.get('code'), '012345');
      assert.match(fields.get('intent'), /^[a-f0-9]{64}$/);
      if (outcome === 'ok') return route.fulfill({ status: 303, headers: { location: origin + attempts.at(-1) } });
      lastReturn = origin + '/account/#reader-email=' + outcome + '.' + fields.get('intent');
      return route.fulfill({ status: 303, headers: { location: lastReturn } });
    }
    assert.ok([provider + 'login', provider + 'register'].includes(req.url()));
    assert.equal(await req.headerValue('cookie'), null);
    hiddenWhileSending = await guest.locator('[data-reveal]').isDisabled() && await password.isVisible();
    posts.push({ url: req.url(), body: req.postDataJSON() });
    if (status === 0) return route.abort();
    return route.fulfill({ status, headers, json: status === 200 ? {success: true, email: account}
      : { error: '<script>never echo an upstream error</script>' } });
  });
  await page.route('**/reader-auth/start?**', route => {
    starts.push(new URL(route.request().url()).searchParams.get('returnTo'));
    return route.fulfill({ contentType: 'text/html', body: '<title>Reader</title>' });
  });
  await page.context().addCookies([{ url: 'https://hearthpulse.net', name: 'fixture', value: 'omit', sameSite: 'None', secure: true }]);
  for (const width of [320, 390, 720, 768, 1024, 1440]) {
    await page.setViewportSize({ width, height: width === 720 ? 450 : 890 });
    await ready();
    await page.emulateMedia({ reducedMotion: width === 320 ? 'reduce' : 'no-preference' });
    const headingTop = () => guest.locator('h2').evaluate(n => n.getBoundingClientRect().top + scrollY);
    const top = await headingTop();
    await open('Регистрация по почте');
    assert.ok(Math.abs((await headingTop()) - top) < 1, 'keep the heading in place when switching modes');
    const animated = await guest.locator('form').evaluate(async form => {
      const enabled = getComputedStyle(form).animationName !== 'none';
      // A subpixel translation can round a 44px control down during the entrance.
      await Promise.all(form.getAnimations().map(animation => animation.finished));
      return enabled;
    });
    assert.equal(animated, width !== 320);
    if (width === 390) {
      await password.fill(secret);
      await page.keyboard.press('Tab');
      await page.keyboard.press('Space');
      const revealed = guest.getByLabel('Пароль', {exact:true});
      assert.equal(await revealed.getAttribute('type'), 'text');
      assert.equal(await revealed.getAttribute('name'), null);
      await open('Скрыть пароль');
      assert.equal(await password.inputValue(), secret);
      await password.fill('');
      assert.ok(await guest.evaluate(async n => {
        await document.fonts.ready;
        return [...document.fonts].filter(f => f.family.includes('Reader Golos') && f.status === 'loaded').length === 2
          && getComputedStyle(n.querySelector('input')).fontFamily.includes('Reader Golos');
      }));
    }
    assert.equal(await password.getAttribute('autocomplete'), 'new-password');
    await checkFieldScale();
    await assertFits();
    assert.ok(await guest.locator('input:visible,button:visible').evaluateAll(nodes => nodes.every(node =>
      node.getBoundingClientRect().height >= 44 && node.getBoundingClientRect().right <= innerWidth)));
    if ([1440,390].includes(width)) await capture('email-register-' + width);
    await open('Войти');
    assert.equal(await password.getAttribute('autocomplete'), 'current-password');
    assert.equal(await guest.locator('input:visible').count(), 2);
    await checkFieldScale();
    await assertFits();
    if ([1440,390].includes(width)) await capture('email-login-' + width);
  }
  assert.equal(posts.length, 0);
  await email.fill(account);
  for (status of [401, 429, 503, 0]) {
    await password.fill(secret);
    await open('Показать пароль');
    const previous = posts.length;
    await open('Получить код');
    await problem.waitFor();
    assert.ok(hiddenWhileSending, 'lock password visibility until the response');
    assert.equal(await guest.locator('[data-reveal]').isEnabled(), true);
    assert.equal(await password.inputValue(), '');
    assert.ok((await problem.innerText()).length > 8 && !(await problem.innerText()).includes('script'));
    assert.equal(posts.length, previous + 1, 'never retry a password POST automatically');
    assert.deepEqual(posts.at(-1), {url: provider + 'login', body: {email: account, password: secret}});
  }
  // If the request timed out after delivery, the code must still be usable without sending another.
  await open('У меня есть код');
  assert.equal(await code.isVisible(), true);
  assert.equal(await password.isVisible(), false);
  assert.equal(posts.length, 4);
  await open('Другие способы входа');
  assert.equal(await guest.locator('input').count(), 0, 'leaving the form discards all fields');
  status = 200;
  await ready();
  await open('Регистрация по почте');
  await guest.getByLabel('Имя').fill('Читатель');
  await guest.getByLabel('Страна').fill('Казахстан');
  await email.fill(account);
  await password.fill(secret);
  await page.keyboard.press('Enter');
  await code.waitFor();
  assert.deepEqual(posts.at(-1), {url: provider + 'register',
    body: {email: account, password: secret, name: 'Читатель', country: 'Казахстан', newsletterOptIn: false}});
  // A password manager can overwrite even a readonly username field.
  await email.evaluateAll(nodes => nodes.forEach(input => { input.value = 'nickname'; }));
  assert.equal(await email.count(), 0);
  assert.equal(await password.count(), 0);
  assert.ok((await guest.innerText()).includes(account));
  assert.match(await guest.innerText(), /30 дней/);
  await page.evaluate(() => window.dispatchEvent(new Event('focus')));
  assert.equal(await code.isVisible(), true, 'switching to a mailbox preserves the verification step');
  await code.fill('012345');
  await capture('mail-confirm');
  prepareStatus = 503;
  await open('Подтвердить и войти');
  await problem.waitFor();
  assert.equal(await code.inputValue(), '012345');
  assert.equal(lastReturn, '');
  prepareStatus = 200;
  await Promise.all([page.waitForEvent('domcontentloaded'), open('Подтвердить и войти')]);
  await problem.waitFor();
  assert.match(await problem.innerText(), /код/i);
  assert.equal(new URL(page.url()).hash, '');
  assert.equal(starts.length, 0);
  assert.equal(await page.evaluate(value => JSON.stringify([localStorage, sessionStorage]).includes(value), account), false);
  await ready();
  const article = readerArticlePath + '#reader-comments';
  await page.goto(origin + '/account/#login=' + encodeURIComponent(article));
  await password.waitFor();
  assert.equal(new URL(await guest.getByRole('link', {name: 'Google'}).getAttribute('href'), origin).searchParams.get('returnTo'), article);
  await email.fill(account);
  await password.fill(secret);
  await open('Получить код');
  await code.fill('012345');
  outcome = 'ok';
  await open('Подтвердить и войти');
  await page.waitForURL(origin + article);
  await page.getByRole('heading', { name: 'Комментарии', exact: true }).waitFor({ state: 'visible' });
  assert.deepEqual(attempts, ['/account/', '/account/', article]);
  assert.deepEqual(starts, []);
  await page.goto(origin + '/account/#reader-email=ok.' + handshake.intent);
  await guest.waitFor();
  assert.equal(new URL(page.url()).hash, '');
  assert.deepEqual(starts, [], 'a matching intent for direct login cannot trigger a second sign-in');
  // During a rolling upgrade the previous Reader returns JSON not_found.
  prepareStatus = 404;
  await ready();
  await page.goto(origin + '/account/#login=' + encodeURIComponent(article));
  await email.fill(account);
  await password.fill(secret);
  await open('Получить код');
  await code.fill('012345');
  await open('Подтвердить и войти');
  await page.waitForURL(origin + '/reader-auth/start?**', {timeout: 5000});
  assert.deepEqual(starts, [article]);
  await page.goto(lastReturn);
  await guest.waitFor();
  assert.equal(new URL(page.url()).hash, '');
  assert.deepEqual(starts, [article], 'legacy success cannot be replayed');
  for (const bad of ['//example.invalid', '/%2fother', '/a%23b/', '/a%255Cb/', '/%2e%2e/admin/', '/%00a/', '/%ff/',
    '/wp-admin/', '/reader-api/v1/me', '/account/']) {
    await ready();
    await page.goto(origin + '/account/#login=' + encodeURIComponent(bad));
    await password.waitFor();
    assert.equal(new URL(await guest.getByRole('link', {name: 'Google'}).getAttribute('href'), origin).searchParams.get('returnTo'), '/account/', bad);
  }
}
