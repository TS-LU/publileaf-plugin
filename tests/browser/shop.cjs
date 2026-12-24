// One purchase as a logged-in customer: checkout, order mail and account downloads.
// Started by shop.sh against a disposable loopback store.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

const env = process.env;
const origin = env.SHOP_ORIGIN;
assert.match(origin, /^http:\/\/127\.0\.0\.1:\d+$/);
const pages = JSON.parse(fs.readFileSync(env.SHOP_PAGES, 'utf8'));
const block = env.SHOP_CHECKOUT === 'block';
const sources = { epub: 'reflowable.epub', cbz: 'comic.cbz', pdf: 'book.pdf' };

const wpEval = (code, extra) => execFileSync('wp', [`--path=${env.SHOP_SITE}`, 'eval', code], { env: { ...env, ...extra }, encoding: 'utf8' });

async function mailTo(address, pattern) {
	for (let attempt = 0; attempt < 40; attempt++) {
		const list = await (await fetch(`${env.SHOP_MAIL}/api/v1/search?query=${encodeURIComponent(`to:${address}`)}`)).json();
		for (const item of list.messages || []) {
			const message = await (await fetch(`${env.SHOP_MAIL}/api/v1/message/${item.ID}`)).json();
			if (pattern.test(message.HTML)) return message;
		}
		await new Promise((resolve) => setTimeout(resolve, 250));
	}
	throw new Error(`No mail with ${pattern} reached the trap`);
}

async function download(page, link) {
	const [file] = await Promise.all([page.waitForEvent('download'), link()]);
	const name = file.suggestedFilename();
	const format = name.split('.').pop();
	assert.ok(sources[format], `Unexpected download ${name}`);
	assert.ok(fs.readFileSync(await file.path()).equals(fs.readFileSync(path.join(env.SHOP_FIXTURES, sources[format]))), `${format} differs from the original`);
	return format;
}

(async () => {
	const browser = await chromium.launch({ executablePath: env.CHROME_EXECUTABLE || undefined });
	try {
		const context = await browser.newContext({ acceptDownloads: true, locale: 'de-DE' });
		const page = await context.newPage();
		page.setDefaultTimeout(30000);
		const errors = [];
		page.on('pageerror', (error) => errors.push(error.message));
		// The checkout saves what was typed a moment later, in requests of its own. WooCommerce refuses
		// an order that overlaps with one of them, and 'networkidle' holds only for the first load.
		const open = new Set();
		let last = Date.now();
		const ended = (request) => { if (open.delete(request)) last = Date.now(); };
		page.on('request', (request) => {
			if (/wc\/store|wc%2Fstore|wc-ajax|admin-ajax/.test(request.url())) { open.add(request); last = Date.now(); }
		});
		page.on('requestfinished', ended);
		page.on('requestfailed', ended);
		const settled = async () => {
			const start = Date.now();
			await page.waitForLoadState('networkidle');
			last = Math.max(last, start);
			while (open.size || Date.now() - last < 2500) {
				assert.ok(Date.now() - start < 30000, 'The checkout does not come to rest');
				await page.waitForTimeout(100);
			}
		};
		const shot = async (name) => env.SHOP_SHOTS && page.screenshot({ path: path.join(env.SHOP_SHOTS, `${env.SHOP_CHECKOUT}-${name}.png`), fullPage: true });

		const account = `${origin}/?page_id=${wpEval('echo get_option("woocommerce_myaccount_page_id");').trim()}`;
		await page.goto(account);
		await page.fill('#username', env.SHOP_BUYER);
		await page.fill('#password', env.SHOP_PASSWORD);
		await page.click('button[name="login"]');
		await page.waitForSelector('.woocommerce-MyAccount-navigation');

		await page.goto(`${origin}/?add-to-cart=${pages.product}`);
		await page.goto(`${origin}/?page_id=${env.SHOP_CHECKOUT === 'block' ? pages.block_checkout : pages.classic_checkout}`);
		const prefix = block ? '#billing-' : '#billing_';
		if (block) await page.waitForSelector('.wc-block-components-checkout-place-order-button');
		// A virtual cart asks for the billing address only; fill what the shop shows.
		for (const [field, value] of Object.entries({ first_name: 'Synthetic', last_name: 'Reader', address_1: '1 Rue du Test', city: 'Luxembourg', postcode: '1234', phone: '+352621123456' })) {
			const input = page.locator(`${prefix}${field}`);
			if (await input.isVisible().catch(() => false)) await input.fill(value);
		}
		const consent = block ? page.locator('input[type="checkbox"][id*="digital-consent"]') : page.locator('input[name="publileaf_digital_consent"]');
		await consent.waitFor();
		assert.equal(await consent.isChecked(), false, 'The consent must not be ticked in advance');
		const submit = page.locator(block ? '.wc-block-components-checkout-place-order-button' : '#place_order');

		// Without the tick the shop must refuse the order.
		await settled();
		await submit.click();
		await page.getByText(/dem sofortigen Download zu|consent to the immediate download/i).first().waitFor();
		assert.ok(!/order-received/.test(page.url()), 'Ordered without consent');
		await shot('consent-missing');

		// A buyer who clicks while the shop still saves the tick. WooCommerce refuses an order that
		// overlaps with such a save, so PubliLeaf lets the order wait for it.
		const saving = block ? page.waitForRequest((request) => 'PUT' === request.headers()['x-http-method-override'] && /publileaf/.test(request.postData() || '')) : null;
		await consent.check();
		await saving;
		await submit.click();
		await page.waitForURL(/order-received/).catch(async (error) => {
			// Say what the checkout showed: a bare timeout does not tell why the order stayed open.
			const notices = await page.locator('.wc-block-components-notice-banner, .woocommerce-error, .wc-block-components-validation-error').allInnerTexts();
			console.error('Checkout stayed open:', JSON.stringify({ url: page.url(), consent: await consent.isChecked().catch(() => null), submit: await submit.getAttribute('class').catch(() => null), notices, errors }));
			throw error;
		});
		const key = new URL(page.url()).searchParams.get('key');
		assert.match(key, /^wc_order_[A-Za-z0-9]+$/);
		await shot('received');

		await page.goto(`${account}&downloads`);
		assert.equal(await page.locator('a[href*="download_file="]').count(), 0, 'Unpaid order already offers downloads');

		// Stands in for the payment provider: the merchant confirms the offline payment.
		wpEval('$o = wc_get_order( wc_get_order_id_by_order_key( getenv( "SHOP_KEY" ) ) ); if ( ! $o || ! $o->payment_complete() ) { exit( 1 ); }', { SHOP_KEY: key });

		const mail = await mailTo(env.SHOP_BUYER, /download_file=/);
		const links = [...mail.HTML.matchAll(/href="([^"]*download_file=[^"]*)"/g)].map((match) => match[1].replace(/&#038;|&amp;/g, '&'));
		assert.ok(links.length >= 2, 'The mail lacks the download links');
		assert.ok(links.every((link) => link.startsWith(origin)), 'The mail links to another site');
		assert.match(mail.HTML, /Widerrufsrecht|right of withdrawal/i, 'The mail does not repeat the consent');

		await page.goto(`${account}&downloads`);
		const rows = page.locator('.woocommerce-MyAccount-content a[href*="download_file="]');
		const count = await rows.count();
		assert.equal(count, links.length, 'Mail and account offer different files');
		await shot('account');
		const formats = new Set();
		for (let index = 0; index < count; index++) formats.add(await download(page, () => rows.nth(index).click()));
		assert.equal(formats.size, count);

		// A mail link works in a browser without the customer's session.
		const stranger = await (await browser.newContext({ acceptDownloads: true })).newPage();
		await stranger.setContent(`<a href="${links[0].replace(/&/g, '&amp;')}">mail link</a>`);
		assert.ok(formats.has(await download(stranger, () => stranger.click('a'))));

		// The withdrawal form is public. WooCommerce takes the request even after the consent;
		// it changes no permission by itself, so the merchant decides.
		const order = wpEval('echo wc_get_order( wc_get_order_id_by_order_key( getenv( "SHOP_KEY" ) ) )->get_order_number();', { SHOP_KEY: key }).trim();
		const withdrawal = wpEval('echo wc_get_container()->get( Automattic\\WooCommerce\\Internal\\OrderWithdrawal\\OrderWithdrawalEndpoint::class )->get_url();').trim();
		assert.ok(withdrawal.startsWith(origin), 'No withdrawal page');
		const visitor = await (await browser.newContext({ locale: 'de-DE' })).newPage();
		visitor.on('pageerror', (error) => errors.push(error.message));
		await visitor.goto(withdrawal);
		for (const [field, value] of Object.entries({ first_name: 'Synthetic', last_name: 'Reader', email: env.SHOP_BUYER, email_confirmation: env.SHOP_BUYER, order_number: order })) {
			await visitor.fill(`[name="order_withdrawal_${field}"]`, value);
		}
		await visitor.click('button[name="order_withdrawal_action"][value="review"]');
		await visitor.click('button[name="order_withdrawal_action"][value="confirm"]');
		const state = () => JSON.parse(wpEval('$o = wc_get_order( wc_get_order_id_by_order_key( getenv( "SHOP_KEY" ) ) ); echo wp_json_encode( array( "requested" => (bool) $o->get_meta( "_order_withdrawal_requested" ), "status" => $o->get_status(), "consent" => \\PubliLeaf\\Commerce\\consent_given( $o ) ) );', { SHOP_KEY: key }));
		await visitor.waitForLoadState('networkidle');
		assert.deepEqual(state(), { requested: true, status: 'completed', consent: true });
		await mailTo(env.SHOP_BUYER, /withdrawal request|Widerrufs(antrag|anfrage|erkl)/i);
		await mailTo('local@example.invalid', new RegExp(`^(?=[\\s\\S]*(withdrawal request|Widerrufs(antrag|anfrage|erkl)))(?=[\\s\\S]*${order})`, 'i'));
		await page.goto(`${account}&downloads`);
		assert.equal(await rows.count(), count, 'A withdrawal request alone removed downloads');

		// Accepting the withdrawal with a refund ends the access.
		wpEval('wc_get_order( wc_get_order_id_by_order_key( getenv( "SHOP_KEY" ) ) )->update_status( "refunded" );', { SHOP_KEY: key });
		await page.goto(`${account}&downloads`);
		assert.equal(await rows.count(), 0, 'Refunded order still offers downloads');
		assert.equal((await stranger.request.get(links[0])).status(), 403, 'Refunded mail link still delivers');
		assert.deepEqual(errors, [], 'Script errors during the purchase');
	} finally {
		await browser.close();
	}
})().catch((error) => {
	console.error(error);
	process.exit(1);
});
