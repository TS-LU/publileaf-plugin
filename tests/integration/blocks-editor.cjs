/* Optional real-browser test. Run only on a disposable loopback WordPress site. */
'use strict';

const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const [origin, pageId, bookId, locale = 'de_DE'] = process.argv.slice(2);
const url = new URL(origin);
if (url.hostname !== '127.0.0.1' || !/^\d+$/.test(pageId) || !/^\d+$/.test(bookId)) {
	throw new Error('Pass a loopback WordPress URL and synthetic page and book IDs.');
}

const title = 'Synthetischer Gutenberg-Testtitel';
const blockNames = ['publileaf/book', 'publileaf/catalog', 'publileaf/sample'];
const localeLabels = {
	de_DE: { picker: 'Freigegebenes Buch nach Titel suchen', choose: 'Buch wählen', layout: 'Layout', style: 'Stil' },
	fr_FR: { picker: 'Rechercher un livre approuvé par titre', choose: 'Choisir un livre', layout: 'Mise en page', style: 'Style' },
	en_US: { picker: 'Find an approved book by title', choose: 'Choose book', layout: 'Layout', style: 'Style' },
	lb_LU: { picker: 'E Buch, dat fräiginn ass, nom Titel sichen', choose: 'Buch auswielen', layout: 'Layout', style: 'Stil' },
};
if (!Object.hasOwn(localeLabels, locale)) {
	throw new Error('Expected editor locale de_DE, fr_FR, en_US or lb_LU.');
}
const labels = localeLabels[locale];

async function run() {
	const browser = await chromium.launch({ executablePath: process.env.CHROME_EXECUTABLE || undefined });
	try {
		const page = await browser.newPage();
		page.setDefaultTimeout(60000);
		// Kept for the failure report: an editor that never loads says why.
		const problems = [];
		page.on('console', (message) => message.type() === 'error' && problems.push('console: ' + message.text()));
		page.on('pageerror', (error) => problems.push('page error: ' + error.message));
		page.on('requestfailed', (request) => new URL(request.url()).origin === url.origin
			&& problems.push('request failed: ' + request.url() + ' ' + (request.failure()?.errorText || '')));
		page.on('response', (response) => response.status() >= 400 && new URL(response.url()).origin === url.origin
			&& problems.push('HTTP ' + response.status() + ': ' + response.url()));
		await page.route('**/*', (route) => new URL(route.request().url()).origin === url.origin ? route.continue() : route.abort());
		await page.goto(origin + '/wp-login.php');
		await page.locator('#user_login').fill('setup_admin');
		await page.locator('#user_pass').fill('disposable-local-setup-only');
		await page.locator('#wp-submit').click();
		if (locale === 'lb_LU') {
			await page.goto(origin + '/wp-admin/profile.php');
			const coreLocale = await page.locator('html').getAttribute('lang');
			await page.locator('#publileaf_interface_language').selectOption('lb_LU');
			await page.locator('#submit').click();
			await page.goto(origin + '/wp-admin/profile.php');
			assert.equal(await page.locator('#publileaf_interface_language').inputValue(), 'lb_LU');
			assert.equal(await page.locator('html').getAttribute('lang'), coreLocale);
		}
		await page.goto(origin + '/wp-admin/post.php?post=' + pageId + '&action=edit', { waitUntil: 'domcontentloaded' });

		const waitForEditor = () => page.waitForFunction((names) =>
			names.every((name) => window.wp?.blocks?.getBlockType(name)) && wp.data.select('core/block-editor'), blockNames
		);
		try {
			await waitForEditor();
		} catch (error) {
			const state = await page.evaluate((names) => ({
				readyState: document.readyState,
				blocks: Boolean(window.wp?.blocks),
				blockEditor: Boolean(window.wp?.data?.select('core/block-editor')),
				missing: names.filter((name) => !window.wp?.blocks?.getBlockType(name)),
			}), blockNames).catch((reason) => ({ unavailable: String(reason) }));
			console.error('Editor did not load:', JSON.stringify(state));
			problems.slice(0, 30).forEach((line) => console.error(line));
			throw error;
		}
		console.log('Gutenberg blocks registered');
		await page.evaluate((names) => {
			wp.data.dispatch('core/block-editor').resetBlocks(names.map((name) => wp.blocks.createBlock(name)));
		}, blockNames);

		await page.waitForFunction((pickerLabel) => {
			const root = document.querySelector('iframe[name="editor-canvas"]')?.contentDocument || document;
			return Array.from(root.querySelectorAll('label')).some((item) => item.textContent === pickerLabel);
		}, labels.picker);
		const editor = page.frame({ name: 'editor-canvas' }) || page;
		const picker = editor.getByRole('textbox', { name: labels.picker }).first();
		await picker.fill(title);
		console.log('Title search entered');
		await editor.getByRole('combobox', { name: labels.choose }).first().selectOption({ label: title });
		console.log('Approved title selected');
		await page.waitForFunction((id) => wp.data.select('core/block-editor').getBlocks()[0]?.attributes.bookId === id, Number(bookId));
		await editor.getByRole('heading', { name: title, exact: true, level: 2 }).waitFor();

		await page.evaluate(() => {
			const [book] = wp.data.select('core/block-editor').getBlocks();
			wp.data.dispatch('core/block-editor').selectBlock(book.clientId);
			wp.data.dispatch('core/edit-post').openGeneralSidebar('edit-post/block');
		});
		await page.getByLabel(labels.layout, { exact: true }).selectOption('feature');
		await page.getByLabel(labels.style, { exact: true }).selectOption('editorial');
		const preview = editor.locator('.publileaf-book.publileaf-view-feature.publileaf-style-editorial');
		await preview.waitFor();
		assert.equal(await preview.evaluate((book) => getComputedStyle(book).display), 'grid');

		await page.evaluate(() => {
			wp.data.dispatch('core/editor').savePost();
		});
		await page.waitForFunction(() => !wp.data.select('core/editor').isSavingPost());
		await page.reload({ waitUntil: 'domcontentloaded' });
		await waitForEditor();
		await page.waitForFunction(() => wp.data.select('core/block-editor').getBlocks().length === 3);
		const restored = await page.evaluate(() => wp.data.select('core/block-editor').getBlocks().map(({ name, attributes }) => ({ name, attributes })));
		assert.deepEqual(restored.map(({ name }) => name), blockNames);
		assert.equal(restored[0].attributes.bookId, Number(bookId));
		assert.equal(restored[0].attributes.view, 'feature');
		assert.equal(restored[0].attributes.preset, 'editorial');
		console.log(`PASS Gutenberg (${locale}): registered blocks, localized title picker, styled preview, save and reopen`);
		if (locale === 'lb_LU') {
			await page.goto(origin + '/wp-admin/options-general.php');
			const siteLanguage = await page.locator('#WPLANG').inputValue();
			await page.locator('#publileaf_interface_language').selectOption('lb_LU');
			await page.locator('#submit').click();
			await page.goto(origin + '/wp-admin/options-general.php');
			assert.equal(await page.locator('#WPLANG').inputValue(), siteLanguage);
			assert.equal(await page.locator('#publileaf_interface_language').inputValue(), 'lb_LU');
			await page.locator('#publileaf_interface_language').selectOption('');
			await page.locator('#submit').click();
			await page.goto(origin + '/wp-admin/profile.php');
			await page.locator('#publileaf_interface_language').selectOption('');
			await page.locator('#submit').click();
			console.log('PASS Luxembourgish preferences save independently of WordPress language settings');
		}
	} finally {
		await browser.close();
	}
}

run().catch((error) => {
	console.error(error);
	process.exitCode = 1;
});
