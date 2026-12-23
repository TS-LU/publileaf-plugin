// Publish a text book and a comic by keyboard alone, set up an embed template by keyboard,
// copy its shortcode with and without clipboard access, and look at where assets load.
// Started by keyboard.sh.
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

const env = process.env;
const origin = env.ASSISTANT_ORIGIN;
assert.match(origin, /^http:\/\/127\.0\.0\.1:\d+$/);

// Move the focus with Tab only. Fails if the control cannot be reached that way.
async function tabTo(page, locator) {
	await locator.waitFor({ state: 'attached' });
	for (let presses = 0; presses < 200; presses++) {
		if (await locator.evaluate((element) => element === document.activeElement)) {
			return;
		}
		await page.keyboard.press('Tab');
	}
	assert.fail(`Not reachable with the Tab key: ${locator}`);
}

async function press(page, locator, key = 'Enter') {
	await tabTo(page, locator);
	assert.ok(await locator.evaluate((element) => element.matches(':focus-visible')), `No visible focus: ${locator}`);
	await page.keyboard.press(key);
}

async function submit(page, locator, url) {
	await tabTo(page, locator);
	await Promise.all([page.waitForURL(url), page.keyboard.press('Enter')]);
}

async function type(page, locator, text) {
	await tabTo(page, locator);
	await page.keyboard.press('ControlOrMeta+a');
	await page.keyboard.type(text);
}

async function tick(page, locator, wanted) {
	if ((await locator.isChecked()) !== wanted) {
		await press(page, locator, 'Space');
	}
	assert.equal(await locator.isChecked(), wanted);
}

async function publish(page, file, title, sections) {
	const root = page.locator('.publileaf-assistant');
	await page.goto(`${origin}/wp-admin/admin.php?page=publileaf&publileaf_step=upload`);
	const input = root.locator('input[type="file"]');
	await tabTo(page, input);
	const [chooser] = await Promise.all([page.waitForEvent('filechooser'), page.keyboard.press('Space')]);
	await Promise.all([page.waitForURL(/publileaf_step=details/), chooser.setFiles(path.join(env.ASSISTANT_FIXTURES, file))]);
	const book = new URL(page.url()).searchParams.get('publileaf_book');
	assert.match(book, /^\d+$/);

	await type(page, root.locator('[name="publileaf_title"]'), title);
	await type(page, root.locator('[name="publileaf_author"]'), 'Synthetic Author');
	await type(page, root.locator('[name="publileaf_summary"]'), 'A book that exists for this check only.');
	await submit(page, root.locator('.pla-actions button.is-primary'), /publileaf_step=sample/);

	for (const box of await root.locator('input[name="publileaf_sections[]"]').all()) {
		if (!sections.includes(Number(await box.getAttribute('value')))) {
			await tick(page, box, false);
		}
	}
	for (const section of sections) {
		await tick(page, root.locator(`input[name="publileaf_sections[]"][value="${section}"]`), true);
	}
	await submit(page, root.locator('.pla-actions button.is-primary'), /publileaf_step=publish/);

	for (const part of ['page', 'cover', 'sample']) {
		const box = root.locator(`input[name="publileaf_show[]"][value="${part}"]`);
		assert.equal(await box.count(), 1, `The publish step offers no "${part}".`);
		await tick(page, box, true);
	}
	await submit(page, root.locator('button[value="publish"]'), /publileaf_notice=published/);
	const sample = await page.request.get(`${origin}/wp-admin/admin-post.php?action=publileaf_read_sample&book_id=${book}`);
	assert.equal(sample.status(), 200, `The sample of "${title}" is not public.`);
	console.log(`PASS keyboard only: ${file} uploaded, described, sampled and published`);
	return Number(book);
}

async function run() {
	const browser = await chromium.launch({ executablePath: env.CHROME_EXECUTABLE || undefined });
	try {
		const context = await browser.newContext();
		await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin });
		const page = await context.newPage();
		page.setDefaultTimeout(30000);
		const errors = [];
		page.on('pageerror', (error) => /publileaf/i.test(error.stack ?? '') && errors.push(error.stack));

		await page.goto(`${origin}/wp-login.php`);
		await page.fill('#user_login', 'setup_admin');
		await page.fill('#user_pass', 'disposable-local-setup-only');
		await page.click('#wp-submit');
		await page.waitForURL(/wp-admin/);

		const text = await publish(page, 'text.epub', 'Synthetischer Gutenberg-Testtitel', [1, 2, 3]);
		const comic = await publish(page, 'comic.cbz', 'Synthetic Comic', [1, 2]);

		await page.goto(`${origin}/wp-admin/admin.php?page=publileaf-snippets&kind=book&source_book=${text}`);
		await type(page, page.locator('#publileaf-template-name'), 'Keyboard template');
		await submit(page, page.locator('input[name="save_draft"]'), /./);
		await page.locator('button[value="activate"]').waitFor();
		await tabTo(page, page.locator('button[value="activate"]'));
		await Promise.all([page.waitForURL(/template_status=activated/), page.keyboard.press('Enter')]);
		console.log('PASS keyboard only: embed template saved and activated');

		const input = page.locator('#publileaf-template-shortcode');
		const status = page.locator('#publileaf-copy-status');
		const copy = page.locator('#publileaf-copy-shortcode');
		const shortcode = await input.inputValue();
		assert.match(shortcode, /^\[publileaf_snippet id="\d+"\]$/);
		await press(page, copy);
		await status.filter({ hasText: await status.getAttribute('data-copied') }).waitFor();
		assert.equal(await page.evaluate(() => navigator.clipboard.readText()), shortcode);
		await page.evaluate(() => {
			navigator.clipboard.writeText = () => Promise.reject(new Error('refused'));
		});
		await page.keyboard.press('Enter');
		await status.filter({ hasText: await status.getAttribute('data-fallback') }).waitFor();
		assert.equal(await input.evaluate((field) => field.value.slice(field.selectionStart, field.selectionEnd)), shortcode);
		assert.ok(await input.evaluate((field) => document.activeElement === field));
		console.log('PASS shortcode copy, and selection with a message when the clipboard is refused');

		// The check below is only worth something if it finds the files where they belong.
		const loaded = () => page.evaluate(() => Array.from(document.querySelectorAll('script[src], link[rel="stylesheet"]'))
			.map((element) => element.src || element.href).filter((source) => source.includes('/plugins/publileaf/')));
		await page.goto(`${origin}/wp-admin/admin.php?page=publileaf&publileaf_step=upload`);
		assert.notDeepEqual(await loaded(), []);

		// Screens and pages that have nothing to do with PubliLeaf load none of its files.
		for (const address of ['/wp-admin/index.php', '/wp-admin/edit.php', '/wp-admin/plugins.php', '/']) {
			await page.goto(origin + address);
			assert.deepEqual(await loaded(), [], `PubliLeaf files are loaded on ${address}`);
		}
		console.log('PASS no PubliLeaf scripts or styles on unrelated screens and pages');

		assert.deepEqual(errors, []);
		fs.writeFileSync(env.ASSISTANT_RESULT, `${text} ${comic} ${shortcode.match(/\d+/)[0]}\n`);
	} finally {
		await browser.close();
	}
}

run().catch((error) => {
	console.error(error);
	process.exitCode = 1;
});
