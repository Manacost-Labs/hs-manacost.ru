export async function loginToAdmin(page, base, user, password) {
    await page.goto(`${base}/wp-login.php?redirect_to=${encodeURIComponent(base + '/wp-admin/')}`);
    // WordPress sets focus after a timer. Wait for it before entering either field.
    await page.waitForFunction(() => document.activeElement?.id === 'user_login');
    await page.locator('#user_login').fill(user);
    await page.locator('#user_pass').fill(password);
    await page.locator('#wp-submit').click();
    await waitForAdmin(page, base);
}

// Only used on the disposable WordPress site. Repeat a read, never the login POST.
export async function waitForAdmin(page, base) {
    const isAdmin = url => url.origin === base && url.pathname.startsWith('/wp-admin/');
    try {
        await page.waitForURL(isAdmin, { waitUntil: 'domcontentloaded' });
    } catch (error) {
        if (error.name !== 'TimeoutError' || await page.locator('#login_error').count()) throw error;
        console.warn('Login redirect timed out. Checking the admin page once.');
        await page.goto(base + '/wp-admin/', { waitUntil: 'domcontentloaded' });
        await page.waitForURL(isAdmin, { waitUntil: 'domcontentloaded' });
    }
}
