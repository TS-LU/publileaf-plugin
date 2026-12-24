/* Real-browser test of the sample reader's script. Run only on a disposable loopback WordPress site. */
'use strict';

const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const [origin, textBook, imageBook] = process.argv.slice(2);
const url = new URL(origin);
if (url.hostname !== '127.0.0.1' || !/^\d+$/.test(textBook) || !/^\d+$/.test(imageBook)) {
	throw new Error('Pass a loopback WordPress URL and the IDs of an approved text sample (three sections) and an approved image sample.');
}
const sample = (book) => `${origin}/?publileaf_sample=${book}`;
const settle = (page) => page.waitForTimeout(500);

async function run() {
	const browser = await chromium.launch({ executablePath: process.env.CHROME_EXECUTABLE || undefined });
	try {
		const context = await browser.newContext({ viewport: { width: 320, height: 320 } });
		const page = await context.newPage();
		page.setDefaultTimeout(15000);
		const errors = [];
		page.on('pageerror', (error) => errors.push(error.message));
		// The content policy must not hold back anything of the reader itself.
		page.on('console', (message) => {
			if (/Content.Security.Policy/i.test(message.text())) {
				errors.push(message.text());
			}
		});

		// Zoom, focus and keyboard access on page images.
		await page.goto(sample(imageBook));
		const panel = page.locator('#publileaf-settings');
		await panel.waitFor();
		const image = page.locator('section img').first();
		const width = (await image.boundingBox()).width;
		const larger = panel.locator('button[data-step="1"]');
		await larger.focus();
		await page.keyboard.press('Enter');
		assert.ok((await image.boundingBox()).width > width, 'Larger zooms the page image.');
		assert.equal(await page.locator('section').first().getAttribute('tabindex'), '0');
		const standard = panel.locator('button[data-step="0"]');
		await standard.focus();
		await page.keyboard.press('Enter');
		assert.equal(await standard.getAttribute('aria-disabled'), 'true');
		assert.ok(await standard.evaluate((button) => document.activeElement === button), 'The button keeps the focus.');
		assert.equal(await page.locator('section').first().getAttribute('tabindex'), null);
		assert.ok(await page.locator('#publileaf-error').isHidden());

		// Colors survive a reload.
		await panel.locator('select').selectOption('sepia');
		await page.reload();
		assert.equal(await page.locator('html').getAttribute('data-scheme'), 'sepia');

		// The place is stored only on request, and unticking removes it, also from another tab.
		await page.goto(sample(textBook));
		const key = `publileaf-place-/${textBook}`;
		const stored = () => page.evaluate((name) => localStorage.getItem(name), key);
		assert.equal(await stored(), null);
		await page.mouse.wheel(0, 2000);
		await settle(page);
		assert.equal(await stored(), null, 'Nothing is stored without the checkbox.');
		const box = panel.locator('input[type="checkbox"]');
		await box.check();
		assert.notEqual(await stored(), null);
		const other = await context.newPage();
		await other.goto(sample(textBook));
		await other.locator('#publileaf-settings input[type="checkbox"]').uncheck();
		await settle(page);
		assert.equal(await box.isChecked(), false, 'Unticking counts in the other tab.');
		await page.mouse.wheel(0, -200);
		await settle(page);
		assert.equal(await stored(), null);
		await other.close();

		// Small scrolling before using the continue link keeps the earlier place.
		// A tall window, so that the next section starts in its upper third after the jump.
		await page.setViewportSize({ width: 320, height: 640 });
		await page.evaluate((name) => localStorage.setItem(name, '2'), key);
		await page.goto(sample(textBook));
		const link = page.locator('#publileaf-continue');
		assert.equal(await link.getAttribute('href'), '#publileaf-section-2');
		await page.mouse.wheel(0, 20);
		await settle(page);
		assert.equal(await stored(), '2');
		await link.click();
		await settle(page);
		// Without these two the next check would say nothing about the place moving on.
		const top = (id) => page.locator(id).evaluate((section) => section.getBoundingClientRect().top);
		assert.ok(await top('#publileaf-section-2') < 640 / 3, 'The link went to the place.');
		assert.ok(await top('#publileaf-section-3') <= 640 / 3, 'The fixture needs a short second section.');
		assert.equal(await stored(), '2', 'Continuing does not move the place by itself.');
		await box.uncheck();
		await box.check();
		assert.equal(await box.isChecked(), true, 'The place can be remembered again after continuing.');

		// A page image that cannot be loaded is reported.
		await page.route(/[?&]image=\d/, (route) => route.abort());
		await page.goto(sample(imageBook));
		await page.locator('#publileaf-error').waitFor({ state: 'visible' });
		assert.deepEqual(errors, []);
		console.log('PASS sample reader settings, reading place and load failure');
	} finally {
		await browser.close();
	}
}

run().catch((error) => {
	console.error(error);
	process.exitCode = 1;
});
