// Look at PubliLeaf's screens and public pages with axe-core, wide and narrow, for what a
// program can find: names, labels, roles, contrast, headings and sizes. It does not replace a
// person with a screen reader. Started by keyboard.sh, and by shop.sh with the address alone for
// the screen that only a shop has.
'use strict';

const assert = require('node:assert/strict');
const { chromium } = require('playwright');
const axe = require.resolve('axe-core');

const [origin, book, comic, catalogue, bookPage] = process.argv.slice(2);
assert.match(origin, /^http:\/\/127\.0\.0\.1:\d+$/);
const admin = `${origin}/wp-admin/admin.php?page=`;
const step = (name) => `${admin}publileaf&publileaf_book=${book}&publileaf_step=${name}`;

// Address and the part of the page that is PubliLeaf's; the rest belongs to WordPress and the theme.
const screens = book ? {
	'My books': [`${admin}publileaf`, '#wpbody-content'],
	'New book': [`${admin}publileaf&publileaf_step=upload`, '#wpbody-content'],
	Details: [step('details'), '#wpbody-content'],
	Sample: [step('sample'), '#wpbody-content'],
	Publish: [step('publish'), '#wpbody-content'],
	Editor: [`${admin}publileaf&book=${book}`, '#wpbody-content'],
	Templates: [`${admin}publileaf-snippets&kind=book&source_book=${book}`, '#wpbody-content'],
	'Review copies': [`${admin}publileaf-copies`, '#wpbody-content'],
	Notifications: [`${admin}publileaf-reservations`, '#wpbody-content'],
	Setup: [`${admin}publileaf-hosting`, '#wpbody-content'],
	Help: [`${admin}publileaf-help`, '#wpbody-content'],
} : {
	// With its table of books, so that an empty screen does not pass.
	Preorders: [`${admin}publileaf-preorders`, '.wrap:has(table)'],
};
const pages = ! book ? {} : {
	Catalogue: [`${origin}/?page_id=${catalogue}`, '[class*="publileaf"]'],
	'Book page': [bookPage, 'main'],
	'Text sample': [`${origin}/wp-admin/admin-post.php?action=publileaf_read_sample&book_id=${book}`, 'html'],
	'Comic sample': [`${origin}/wp-admin/admin-post.php?action=publileaf_read_sample&book_id=${comic}`, 'html'],
};

async function look(page, name, [address, part], width, found) {
	// Tall, so that the bar that stays at the bottom of the screen covers nothing.
	await page.setViewportSize({ width, height: 8000 });
	const response = await page.goto(address);
	assert.equal(response.status(), 200, `${name} answers ${response.status()}`);
	assert.ok(await page.locator(part).count(), `${name} shows nothing of PubliLeaf`);
	// Through the debugger, because the sample reader's policy allows no script from elsewhere.
	await page.evaluate(require('node:fs').readFileSync(axe, 'utf8'));
	const result = await page.evaluate((selector) => window.axe.run(
		{ include: [[selector]] },
		{
			runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'],
			// Not part of these groups.
			rules: {
				'empty-heading': { enabled: true },
				'heading-order': { enabled: true },
			},
		},
	), part);
	assert.ok(result.passes.length, `Nothing was checked on ${name}`);
	for (const open of result.incomplete) {
		console.log(`To check by eye on ${name}, ${width} px: ${open.id} (${open.nodes.length})`);
	}
	for (const problem of result.violations) {
		for (const node of problem.nodes) {
			found.push(`${name}, ${width} px: ${problem.id}: ${node.target.join(' ')}\n    ${node.failureSummary.replace(/\n\s*/g, ' ')}`);
		}
	}
}

(async () => {
	const browser = await chromium.launch({ executablePath: process.env.CHROME_EXECUTABLE || undefined });
	try {
		const found = [];
		const visitor = await browser.newPage();
		// The check must notice a field without a name, or an empty list proves nothing.
		await visitor.setContent('<!doctype html><html lang="en"><title>x</title><main><input></main></html>');
		await visitor.evaluate(require('node:fs').readFileSync(axe, 'utf8'));
		assert.ok((await visitor.evaluate(() => window.axe.run())).violations.some((problem) => problem.id === 'label'), 'The check is blind.');

		const page = await browser.newPage();
		await page.goto(`${origin}/wp-login.php`);
		await page.fill('#user_login', 'setup_admin');
		await page.fill('#user_pass', 'disposable-local-setup-only');
		await page.click('#wp-submit');
		await page.waitForURL(/wp-admin/);
		for (const width of [1280, 390]) {
			for (const [name, screen] of Object.entries(screens)) {
				await look(page, name, screen, width, found);
			}
			for (const [name, screen] of Object.entries(pages)) {
				await look(visitor, name, screen, width, found);
			}
		}
		assert.equal(found.length, 0, `${found.length} accessibility problems:\n${found.join('\n')}`);
		console.log(`PASS axe-core finds no accessibility problem on ${Object.keys(screens).length + Object.keys(pages).length} screens and pages, wide and narrow`);
	} finally {
		await browser.close();
	}
})().catch((error) => {
	console.error(error.message);
	process.exitCode = 1;
});
