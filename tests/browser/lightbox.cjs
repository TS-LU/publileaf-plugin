/* Real-browser test of the sample over a book page. Run only on a disposable loopback WordPress site. */
'use strict';

const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const [origin, book] = process.argv.slice(2);
if (new URL(origin).hostname !== '127.0.0.1' || !/^\d+$/.test(book)) {
	throw new Error('Pass a loopback WordPress URL and the ID of a published book with a book page and a text sample.');
}
const address = `${origin}/?publileaf_book_page=${book}`;

async function run() {
	const browser = await chromium.launch({ executablePath: process.env.CHROME_EXECUTABLE || undefined });
	try {
		for (const viewport of [{ width: 1280, height: 900 }, { width: 390, height: 844 }]) {
			const page = await browser.newPage({ viewport });
			page.setDefaultTimeout(15000);
			const errors = [];
			page.on('pageerror', (error) => errors.push(error.message));
			await page.goto(origin);
			await page.goto(address);
			const link = page.locator('a[data-publileaf-sample]').first();
			const dialog = page.locator('dialog.publileaf-lightbox');
			const open = async () => {
				await link.focus();
				await page.keyboard.press('Enter');
				await page.frameLocator('dialog.publileaf-lightbox iframe').locator('#publileaf-settings').waitFor();
			};
			const closed = () => dialog.waitFor({ state: 'detached' });

			await open();
			assert.equal(page.url(), address, 'The page stays where it is.');
			await page.locator('dialog.publileaf-lightbox:not(.publileaf-lightbox-loading)').waitFor();
			// The width of the theme's content does not narrow the dialog.
			const wide = Math.min(52 * 16, viewport.width - 32);
			assert.equal(Math.round((await dialog.boundingBox()).width), viewport.width > 640 ? wide : viewport.width);
			for (let presses = 0; presses < 12; presses++) {
				await page.keyboard.press('Tab');
				assert.ok(await page.evaluate(() => document.activeElement === document.body || null !== document.activeElement.closest('dialog')), 'The focus stays in the dialog.');
			}
			await page.locator('.publileaf-lightbox-close').focus();
			await page.keyboard.press('Escape');
			await closed();
			assert.ok(await link.evaluate((element) => element === document.activeElement), 'The focus returns to the link.');

			// Escape while reading.
			await open();
			await page.frameLocator('dialog.publileaf-lightbox iframe').locator('h1').click();
			await page.keyboard.press('Escape');
			await closed();

			// The end of the sample leads back to the book page it was opened from.
			await open();
			await page.frameLocator('dialog.publileaf-lightbox iframe').locator('#publileaf-to-book').click();
			await closed();
			assert.equal(page.url(), address);
			await page.waitForFunction(() => !window.history.state?.publileafSample);

			// The close button and Back.
			await open();
			await page.locator('.publileaf-lightbox-close').click();
			await closed();
			await open();
			await page.goBack();
			await closed();
			assert.equal(page.url(), address);
			// Forward shows it again, Back closes it again.
			await page.goForward();
			await page.frameLocator('dialog.publileaf-lightbox iframe').locator('#publileaf-settings').waitFor();
			await page.goBack();
			await closed();
			assert.equal(await page.evaluate(() => document.documentElement.classList.contains('publileaf-lightbox-open')), false);
			await page.goBack();
			assert.equal(new URL(page.url()).search, '', 'Closing left no history entry behind.');
			// A reload keeps the entry of the sample; one close must still be enough afterwards.
			await page.goto(address);
			await open();
			await page.reload();
			await open();
			await page.locator('.publileaf-lightbox-close').click();
			await closed();
			await page.waitForFunction(() => !window.history.state?.publileafSample);
			assert.equal(await dialog.count(), 0, 'The sample stays closed after a reload.');
			assert.deepEqual(errors, []);
			await page.close();
		}

		// Only this website's reader opens over the page, with an address built from its own parts.
		const probe = await browser.newPage();
		await probe.goto(address);
		const taken = (path) => probe.evaluate((wrong) => {
			const link = document.querySelector('a[data-publileaf-sample]').cloneNode(true);
			const url = new URL(link.href);
			url.pathname = wrong || url.pathname;
			url.searchParams.set('extra', '1');
			link.href = url.href;
			document.querySelector('a[data-publileaf-sample]').after(link);
			let prevented = false;
			window.addEventListener('click', (event) => {
				prevented = event.defaultPrevented;
				event.preventDefault();
			}, { once: true });
			link.click();
			link.remove();
			return prevented;
		}, path);
		assert.equal(await taken('/elsewhere/'), false);
		assert.equal(await probe.locator('dialog.publileaf-lightbox').count(), 0);
		assert.equal(await taken(''), true);
		assert.equal(new URL(await probe.locator('dialog.publileaf-lightbox iframe').getAttribute('src')).searchParams.has('extra'), false);
		await probe.close();

		// Opened from another page, such as the catalogue, the end of the sample leads to the book.
		const elsewhere = await browser.newPage();
		await elsewhere.goto(address);
		await elsewhere.evaluate(() => window.history.replaceState({}, '', '/?elsewhere=1'));
		await elsewhere.locator('a[data-publileaf-sample]').first().click();
		await elsewhere.frameLocator('dialog.publileaf-lightbox iframe').locator('#publileaf-to-book').click();
		await elsewhere.waitForURL(address);
		await elsewhere.close();

		const context = await browser.newContext({ javaScriptEnabled: false });
		const page = await context.newPage();
		await page.goto(address);
		await page.locator('a[data-publileaf-sample]').first().click();
		await page.waitForURL(/\?publileaf_sample=/);
		console.log('PASS the sample opens over the book page, and without JavaScript as its own page');
	} finally {
		await browser.close();
	}
}

run().catch((error) => {
	console.error(error);
	process.exitCode = 1;
});
