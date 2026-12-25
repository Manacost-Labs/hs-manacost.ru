import { expect, type Page } from '@playwright/test';
import { oneLoginAtATime } from '../support/one-login.mjs';

// WordPress answers a bare «1» here to a signed-in user. The page loads nothing else.
const signedIn = '/wp-admin/admin-ajax.php?action=logged-in';

/**
 * Signs in as the one administrator of the disposable site, but does not open the dashboard. Leaving an admin
 * page while its icon font still loads crashes the network process of WebKit, and the next page.goto fails with
 * «WebKit encountered an internal error».
 */
export async function login(page: Page): Promise<void> {
  const username = process.env.WP_TEST_ADMIN_USER;
  const password = process.env.WP_TEST_ADMIN_PASSWORD;
  if (!username || !password) throw new Error('Integration admin credentials are missing');
  await page.goto('/wp-login.php?redirect_to=' + encodeURIComponent(signedIn));
  // Core focuses this field after 200 ms; wait before typing into either input.
  await expect(page.locator('#user_login')).toBeFocused();
  await page.getByLabel('Username or Email Address').fill(username);
  await page.locator('#user_pass').fill(password);
  await oneLoginAtATime(async () => {
    await page.getByRole('button', { name: 'Log In' }).click();
    await page.waitForURL(url => url.pathname + url.search === signedIn);
  });
  await expect(page.locator('body')).toHaveText('1');
}
