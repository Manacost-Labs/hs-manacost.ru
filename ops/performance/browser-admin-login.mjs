import { navigateWithNetworkRecovery } from './browser-fixture-request.mjs';

export async function loginAdmin(page, origin) {
  await navigateWithNetworkRecovery(page, origin + '/wp-login.php', { waitUntil: 'domcontentloaded' });
  // Wait for core's delayed autofocus before filling either field.
  await page.waitForFunction(() => document.activeElement?.id === 'user_login');
  await page.locator('#user_login').fill(process.env.WP_TEST_ADMIN_USER);
  await page.locator('#user_pass').fill(process.env.WP_TEST_ADMIN_PASSWORD);
  await page.locator('#wp-submit').click();
  await page.waitForURL(url => url.origin === origin && url.pathname.startsWith('/wp-admin/'));
}
