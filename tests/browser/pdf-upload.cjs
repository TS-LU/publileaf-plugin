// Upload and sample of a PDF whose pages the browser renders. Started by pdf-upload.sh.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

const env = process.env;
const origin = env.PDF_ORIGIN;
assert.match(origin, /^http:\/\/127\.0\.0\.1:\d+$/);
const original = path.join(env.PDF_FIXTURES, 'book.pdf');

const wpEval = (code) => JSON.parse(execFileSync('wp', [`--path=${env.PDF_SITE}`, '--user=pdf_author', 'eval', code], { encoding: 'utf8' }));
const state = () => wpEval(`
	$ids = get_posts( array( 'post_type' => 'publileaf_book', 'post_status' => 'draft', 'fields' => 'ids', 'numberposts' => -1 ) );
	$out = array( 'books' => count( $ids ) );
	if ( $ids ) {
		$record = PubliLeaf\\Import\\edition( $ids[0] );
		$sample = PubliLeaf\\Import\\read_sample( $ids[0], $record );
		$master = PubliLeaf\\Import\\edition_directory( $ids[0] ) . '/' . $record['digest'] . '.pdf';
		$out += array(
			'id' => $ids[0], 'digest' => $record['digest'], 'pages' => count( $record['metadata']['spine'] ),
			'master' => hash_file( 'sha256', $master ), 'sample' => array_keys( $sample ),
			'images' => array_map( static fn( $unit ) => getimagesizefromstring( base64_decode( $unit['jpeg'] ) )['mime'] ?? null, array_values( $sample ) ),
			'cover' => getimagesizefromstring( PubliLeaf\\Catalogue\\cover_candidate( $ids[0], $record['digest'] ) )['mime'] ?? null,
		);
	}
	echo wp_json_encode( $out );`);

(async () => {
	const browser = await chromium.launch({ executablePath: env.CHROME_EXECUTABLE || undefined });
	try {
		const context = await browser.newContext();
		// HTTP hosts can provide getRandomValues() while randomUUID() is unavailable.
		await context.addInitScript(() => {
			Object.defineProperty(Crypto.prototype, 'randomUUID', { configurable: true, value: undefined });
		});
		const page = await context.newPage();
		page.setDefaultTimeout(30000);
		const errors = [];
		// Only errors from this plugin: core admin scripts can fail when a navigation interrupts them.
		page.on('pageerror', (error) => /publileaf/i.test(error.stack ?? '') && errors.push(error.stack));

		await page.goto(`${origin}/wp-login.php`);
		await page.fill('#user_login', 'pdf_author');
		await page.fill('#user_pass', env.PDF_PASSWORD);
		await page.click('#wp-submit');
		await page.waitForURL(/wp-admin/);

		const step = (name, book) => `${origin}/wp-admin/admin.php?page=publileaf&publileaf_step=${name}${book ? `&publileaf_book=${book}` : ''}`;
		const form = page.locator('form[data-publileaf-pdf]');
		const status = form.locator('[data-publileaf-pdf-status]');

		// A file the browser cannot read is explained, and nothing is created.
		await page.goto(step('upload'));
		await form.locator('input[name="epub"]').setInputFiles({ name: 'broken.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.7 nothing') });
		await status.filter({ hasText: /nicht gelesen|cannot be read/ }).waitFor();
		assert.equal(await form.locator('.pla-busy').isVisible(), false);
		// The same file, saved anew, can be chosen again.
		assert.equal(await form.locator('input[name="epub"]').inputValue(), '');
		assert.equal(state().books, 0);

		// A renderer that stopped answering, also when it is closed, does not hold the form for good.
		const stuck = await context.newPage();
		await stuck.clock.install();
		await stuck.route(/\/Pdf\/render\.js/, (route) => route.fulfill({
			contentType: 'text/javascript',
			body: 'const never = () => new Promise(() => {}); export const openPdf = async () => ({ pageCount: 1, renderPage: never, close: never });',
		}));
		await stuck.goto(step('upload'));
		const waiting = stuck.locator('form[data-publileaf-pdf]');
		await waiting.locator('input[name="epub"]').setInputFiles(original);
		await waiting.locator('input[data-publileaf-pdf-added]').first().waitFor({ state: 'attached' });
		const chosen = waiting.locator('input[name="epub"]');
		// A large page may take minutes, and a page in the background is not drawn at all.
		await stuck.clock.fastForward(5 * 60000);
		assert.notEqual(await chosen.inputValue(), '');
		const show = (hidden) => stuck.evaluate((value) => {
			Object.defineProperty(document, 'hidden', { configurable: true, get: () => value });
			document.dispatchEvent(new Event('visibilitychange'));
		}, hidden);
		await show(true);
		await stuck.clock.fastForward(60 * 60000);
		await show(false);
		await stuck.clock.fastForward(60000);
		assert.notEqual(await chosen.inputValue(), '');
		assert.equal(await waiting.locator('.pla-busy').isVisible(), true);
		await stuck.clock.fastForward(5 * 60000);
		await stuck.waitForFunction(() => document.querySelector('form[data-publileaf-pdf] input[name="epub"]').value === '', null, { timeout: 5000 });
		assert.equal(await waiting.locator('.pla-busy').isVisible(), false);
		assert.equal(state().books, 0);
		await stuck.close();

		// Upload: choosing the file is enough. The draft, its page count and the cover come from the browser.
		await Promise.all([page.waitForURL(/publileaf_step=details/), form.locator('input[name="epub"]').setInputFiles(original)]);
		let now = state();
		assert.equal(now.books, 1);
		assert.equal(now.pages, 6);
		assert.equal(now.master, now.digest, 'The original was not stored unchanged');
		assert.equal(now.cover, 'image/jpeg');

		for (const name of ['title', 'author', 'summary']) await page.fill(`[name="publileaf_${name}"]`, 'Synthetic detail');
		await Promise.all([page.waitForURL(/publileaf_step=sample/), page.click('.publileaf-assistant .is-primary[type="submit"]')]);

		const sampleStep = step('sample', now.id);
		const save = () => form.locator('.is-primary[type="submit"]').click();
		const tick = async (...pages) => {
			for (const box of await form.locator('[name="publileaf_sections[]"]').all()) await box.uncheck();
			for (const position of pages) await form.locator(`[name="publileaf_sections[]"][value="${position}"]`).check();
		};
		// The server has no pictures of the pages; the browser draws them from the stored file.
		const pictures = form.locator('.pla-peek-picture canvas');
		await pictures.nth(5).waitFor();
		assert.equal(await pictures.first().evaluate((canvas) => Math.max(canvas.width, canvas.height)), 360);
		// A preview shows the page large; only the box in it ticks.
		const dialog = page.locator('dialog.pla-lightbox');
		const second = form.locator('[name="publileaf_sections[]"][value="2"]');
		const ticked = await second.isChecked();
		await form.locator('[data-peek]').nth(1).click();
		await dialog.locator('.pla-lightbox-stage canvas').waitFor();
		assert.equal(await dialog.locator('.pla-lightbox-stage canvas').evaluate((canvas) => Math.max(canvas.width, canvas.height)), 960);
		assert.equal(await second.isChecked(), ticked, 'Looking ticked the page');
		await dialog.locator('.pla-lightbox-tick').click();
		assert.equal(await second.isChecked(), !ticked);
		await page.keyboard.press('Escape');
		assert.equal(await dialog.isVisible(), false);
		assert.ok(await form.locator('[data-peek]').nth(1).evaluate((button) => button === document.activeElement), 'The focus did not return');
		// On a small screen a page is only drawn once its card comes near.
		await page.setViewportSize({ width: 390, height: 300 });
		await page.goto(sampleStep);
		await pictures.first().waitFor();
		await page.waitForTimeout(1000);
		assert.ok(await pictures.count() < 6, 'Pages far below the screen were drawn');
		await form.locator('[data-peek]').last().scrollIntoViewIfNeeded();
		await form.locator('[data-peek]').last().locator('canvas').waitFor();
		await page.setViewportSize({ width: 1280, height: 720 });

		// The file is chosen once: the sample step has no file field.
		assert.equal(await form.locator('input[type="file"]:not([data-publileaf-pdf-added])').count(), 0);

		// "Save and continue later" without a selection leaves and saves no sample.
		await tick();
		await Promise.all([page.waitForURL((url) => !url.search.includes('publileaf_step')), form.locator('[name="publileaf_later"]').click()]);
		assert.deepEqual(state().sample, []);

		// "Continue without a sample" prepares nothing.
		await page.goto(sampleStep);
		await Promise.all([page.waitForURL(/publileaf_step=publish/), form.locator('button[value="skip"]').click()]);
		assert.deepEqual(state().sample, []);

		// The stored PDF goes only to someone who may edit this draft, and is not cached.
		await page.goto(sampleStep);
		const sourceUrl = await form.getAttribute('data-publileaf-pdf-source');
		const given = await context.request.get(sourceUrl);
		assert.equal(given.status(), 200);
		assert.equal(given.headers()['content-type'], 'application/pdf');
		assert.match(given.headers()['cache-control'], /no-store/);
		assert.ok((await given.body()).equals(fs.readFileSync(original)));
		const stranger = await browser.newContext();
		assert.notEqual((await stranger.request.get(sourceUrl)).headers()['content-type'], 'application/pdf');
		const other = await stranger.newPage();
		await other.goto(`${origin}/wp-login.php`);
		wpEval(`echo wp_json_encode( wp_insert_user( array( 'user_login' => 'pdf_other', 'user_pass' => ${JSON.stringify(env.PDF_PASSWORD)}, 'user_email' => 'pdf-other@example.invalid', 'role' => 'subscriber' ) ) );`);
		await other.fill('#user_login', 'pdf_other');
		await other.fill('#user_pass', env.PDF_PASSWORD);
		await other.click('#wp-submit');
		await other.waitForURL(/wp-admin/);
		assert.equal((await stranger.request.get(sourceUrl)).status(), 403);
		await stranger.close();
		assert.equal((await context.request.get(sourceUrl.replace(/_wpnonce=[^&]+/, '_wpnonce=0'))).status(), 403);
		assert.equal((await context.request.get(sourceUrl.replace(/edition=[^&]+/, `edition=${'0'.repeat(64)}`))).status(), 404);

		// A book folder that is missing does not break the list of books.
		const folder = wpEval(`echo wp_json_encode( PubliLeaf\\Import\\edition_directory( ${now.id} ) );`);
		fs.renameSync(folder, `${folder}.away`);
		try {
			await page.goto(`${origin}/wp-admin/admin.php?page=publileaf`);
			assert.match(await page.locator('#wpbody-content').innerText(), /Synthetic (detail|PDF fixture)/);
			await page.goto(`${origin}/wp-admin/admin.php?page=publileaf&publileaf_step=resume&publileaf_book=${now.id}`);
			assert.doesNotMatch(await page.content(), /critical error|kritischen Fehler/);
		} finally {
			fs.renameSync(`${folder}.away`, folder);
		}

		// A stored file that cannot be fetched is reported, and nothing is saved.
		await page.route(/publileaf_pdf_source/, (route) => route.fulfill({ status: 404, body: '' }));
		await page.goto(sampleStep);
		// Without the file the cards keep their page numbers.
		await page.waitForTimeout(1000);
		assert.equal(await pictures.count(), 0);
		assert.match(await form.locator('.pla-section').first().innerText(), /1/);
		await save();
		await status.filter({ hasText: /nicht von dieser Website|could not be loaded/ }).waitFor();
		assert.deepEqual(state().sample, []);
		await page.unroute(/publileaf_pdf_source/);

		// The copy fetched for the pictures also serves the sample.
		let fetched = 0;
		const count = (request) => request.url().includes('publileaf_pdf_source') && fetched++;
		page.on('request', count);
		await page.goto(sampleStep);
		await pictures.first().waitFor();
		await tick(4);
		await Promise.all([page.waitForURL(/publileaf_step=publish/), save()]);
		assert.equal(fetched, 1);
		page.off('request', count);

		// A browser that asks to save data gets the numbers and fetches only for saving.
		const sparing = await context.newPage();
		await sparing.addInitScript(() => Object.defineProperty(navigator, 'connection', { value: { saveData: true } }));
		sparing.on('request', count);
		fetched = 0;
		await sparing.goto(sampleStep);
		await sparing.waitForTimeout(1000);
		assert.equal(fetched, 0);
		// A preview somebody opens does load the file.
		await sparing.locator('[data-peek]').first().click();
		await sparing.locator('dialog.pla-lightbox canvas').waitFor();
		assert.equal(fetched, 1);
		await sparing.close();

		// A selection changed while the pages are prepared is what gets saved.
		await page.goto(sampleStep);
		await tick(2);
		await Promise.all([page.waitForURL(/publileaf_step=publish/), page.evaluate(() => {
			const form = document.querySelector('form[data-publileaf-pdf="sample"]');
			form.requestSubmit(form.querySelector('.is-primary[type="submit"]'));
			for (const box of form.querySelectorAll('[name="publileaf_sections[]"]')) box.checked = box.value === '4';
		})]);
		assert.deepEqual(state().sample, [4]);

		// A second click while the pages are prepared leaves the prepared fields alone.
		await page.goto(sampleStep);
		await tick(2, 3);
		await Promise.all([page.waitForURL(/publileaf_step=publish/), page.evaluate(() => {
			const form = document.querySelector('form[data-publileaf-pdf="sample"]');
			const button = form.querySelector('.is-primary[type="submit"]');
			new MutationObserver((changes, observer) => {
				if (form.querySelector('[data-publileaf-pdf-added]')) {
					observer.disconnect();
					form.requestSubmit(button);
				}
			}).observe(form, { childList: true, subtree: true });
			form.requestSubmit(button);
		})]);
		assert.deepEqual(state().sample, [2, 3]);

		// As after losing Poppler: no saved facts. The sample request supplies them again.
		const facts = () => wpEval(`
			$id = ${now.id};
			$path = PubliLeaf\\Import\\edition_directory( $id ) . '/${now.digest}.pages.json';
			echo wp_json_encode( is_file( $path ) );`);
		wpEval(`
			$path = PubliLeaf\\Import\\edition_directory( ${now.id} ) . '/${now.digest}.pages.json';
			echo wp_json_encode( unlink( $path ) );`);
		assert.equal(facts(), false);

		await page.goto(sampleStep);
		await tick(2, 3);
		await Promise.all([page.waitForURL(/publileaf_step=publish/), save()]);
		now = state();
		assert.deepEqual(now.sample, [2, 3]);
		assert.equal(facts(), true);
		assert.deepEqual(now.images, ['image/jpeg', 'image/jpeg']);

		// "Save and continue later" keeps the new choice.
		await page.goto(sampleStep);
		await tick(1, 2);
		await Promise.all([page.waitForURL((url) => !url.search.includes('publileaf_step')), form.locator('[name="publileaf_later"]').click()]);
		assert.deepEqual(state().sample, [1, 2]);

		// A saved sample can be kept as it is.
		await page.goto(sampleStep);
		await Promise.all([page.waitForURL(/publileaf_step=publish/), form.locator('button[value="skip"]').click()]);
		assert.deepEqual(state().sample, [1, 2]);

		// The same PDF uploaded again with another page picture: a publish form shown before is refused.
		const published = () => wpEval(`echo wp_json_encode( PubliLeaf\\Catalogue\\public_cover( ${now.id} )['revision'] ?? null );`);
		await page.goto(step('publish', now.id));
		const author = await page.context().newPage();
		await author.goto(step('upload', now.id));
		await author.locator('input[type="file"][name="epub"]').evaluate((input) => { input.form.removeAttribute('data-publileaf-pdf'); });
		await author.evaluate(async (bytes) => {
			const form = document.querySelector('form[data-upload]');
			const data = new FormData(form);
			const canvas = document.createElement('canvas');
			canvas.width = 600;
			canvas.height = 800;
			const context = canvas.getContext('2d');
			context.fillStyle = '#c00';
			context.fillRect(0, 0, 600, 800);
			const picture = await new Promise((done) => canvas.toBlob(done, 'image/jpeg'));
			data.set('epub', new Blob([new Uint8Array(bytes)], { type: 'application/pdf' }), 'book.pdf');
			data.set('publileaf_pdf', JSON.stringify({ pages: 6 }));
			data.set('publileaf_pdf_page[1]', picture, 'page-1.jpg');
			await fetch(form.getAttribute('action'), { method: 'POST', body: data });
		}, [...fs.readFileSync(original)]);
		await author.close();
		await Promise.all([page.waitForURL(/publileaf_notice=/), page.click('.publileaf-assistant .is-primary[type="submit"]')]);
		assert.match(page.url(), /publileaf_notice=stale/);
		assert.equal(published(), null, 'A cover nobody had seen became public');
		// The form as it is now publishes the picture that is shown now.
		await page.goto(step('publish', now.id));
		await Promise.all([page.waitForURL(/publileaf_notice=published/), page.click('.publileaf-assistant .is-primary[type="submit"]')]);
		assert.match(published(), /^[a-f0-9]{64}$/);
		const first = published();

		// The original picture again, same description: saving approves it instead of keeping the other.
		await page.goto(step('upload', now.id));
		await Promise.all([page.waitForURL(/publileaf_step=(details|sample|publish)/), page.locator('input[type="file"][name="epub"]').setInputFiles(original)]);
		await page.goto(step('publish', now.id));
		await Promise.all([page.waitForURL(/publileaf_notice=published/), page.click('.publileaf-assistant .is-primary[type="submit"]')]);
		assert.notEqual(published(), first, 'The replaced cover stayed online');

		// A cover taken from a later page while the server had tools cannot be prepared again. It stays.
		const later = wpEval(`
			$record = get_post_meta( ${now.id}, PubliLeaf\\Catalogue\\PUBLIC_COVER_META, true );
			$record['page'] = 3;
			update_post_meta( ${now.id}, PubliLeaf\\Catalogue\\PUBLIC_COVER_META, $record );
			echo wp_json_encode( $record['revision'] );`);
		await page.goto(step('publish', now.id));
		await Promise.all([page.waitForURL(/publileaf_notice=/), page.click('.publileaf-assistant .is-primary[type="submit"]')]);
		assert.match(page.url(), /publileaf_notice=published/);
		assert.equal(published(), later);
		// The picture is not called unusable.
		await page.goto(step('publish', now.id));
		assert.doesNotMatch(await page.locator('#wpbody-content').innerText(), /kann nicht verwendet werden|cannot be used/);

		// The server does not rely on the script: forged requests are refused and keep the sample.
		await page.goto(sampleStep);
		const forge = async (extra) => {
			const response = await page.evaluate(async ({ fields, digest }) => {
				const form = document.querySelector('form[data-publileaf-pdf="sample"]');
				const data = new FormData(form);
				data.delete('publileaf_sections[]');
				data.set('publileaf_sections[]', '1');
				for (const [name, value] of Object.entries(fields)) {
					data.set(name, name.startsWith('publileaf_pdf_page') ? new Blob([value], { type: 'image/jpeg' }) : value === 'DIGEST' ? digest : value);
				}
				return (await fetch(form.getAttribute('action'), { method: 'POST', body: data })).url;
			}, { fields: extra, digest: now.digest });
			assert.deepEqual(state().sample, [1, 2], `Accepted ${JSON.stringify(Object.keys(extra))}`);
			return response;
		};
		assert.match(await forge({}), /pdf_unavailable/, 'A request without page images');
		assert.match(await forge({ publileaf_pdf_digest: 'DIGEST' }), /pdf_pages_missing/);
		assert.match(await forge({ publileaf_pdf_digest: '0'.repeat(64), 'publileaf_pdf_page[1]': 'x' }), /edition_changed/);
		assert.match(await forge({ publileaf_pdf_digest: 'DIGEST', 'publileaf_pdf_page[1]': '<svg onload=alert(1)>' }), /invalid_image/);
		// The batch route checks the object-bound nonce, edition and envelope before staging.
		const batchUrl = await form.getAttribute('data-publileaf-pdf-batch');
		const packet = (positions) => Buffer.concat([Buffer.from('PLPDF001'), ...positions.flatMap((position) => {
			const header = Buffer.alloc(8);
			header.writeUInt32BE(position, 0);
			header.writeUInt32BE(1, 4);
			return [header, Buffer.from('x')];
		})]);
		const batch = (url, buffer, extra = {}) => context.request.post(url, { multipart: {
			batch_token: 'a'.repeat(32), batch_number: '0',
			publileaf_pdf_bundle: { name: 'pages.bin', mimeType: 'application/octet-stream', buffer }, ...extra,
		} });
		assert.equal((await batch(batchUrl.replace(/_wpnonce=[^&]+/, '_wpnonce=invalid'), packet([1]))).status(), 403);
		assert.equal((await batch(batchUrl.replace(/edition=[^&]+/, `edition=${'0'.repeat(64)}`), packet([1]))).status(), 400);
		for (const buffer of [Buffer.from('broken'), packet([1, 1]), packet([401]), packet(Array.from({ length: 16 }, (_, i) => i + 1))]) {
			assert.equal((await batch(batchUrl, buffer)).status(), 400);
		}
		assert.equal((await batch(batchUrl, packet([1]), { batch_token: '../invalid' })).status(), 400);
		assert.equal((await batch(batchUrl, packet([1]), { batch_number: '1' })).status(), 400);
		assert.deepEqual(state().sample, [1, 2]);

		// A whole PDF exceeds PHP's default twenty uploaded files; requests carry at most fifteen pages.
		await page.goto(step('upload', now.id));
		await Promise.all([page.waitForURL(/publileaf_step=(details|sample|publish)/), page.locator('input[type="file"][name="epub"]').setInputFiles(path.join(env.PDF_FIXTURES, 'book-24.pdf'))]);
		now = state();
		assert.equal(now.pages, 24);
		await page.goto(step('details', now.id));
		for (const name of ['title', 'author', 'summary']) await page.fill(`[name="publileaf_${name}"]`, 'Synthetic batch detail');
		await Promise.all([page.waitForURL(/publileaf_step=sample/), page.click('.publileaf-assistant .is-primary[type="submit"]')]);
		let batchRequests = 0;
		const countBatches = (request) => { if (request.url().includes('action=publileaf_pdf_batch')) batchRequests++; };
		page.on('request', countBatches);
		await tick(...Array.from({ length: 24 }, (_, i) => i + 1));
		await Promise.all([page.waitForURL(/publileaf_step=publish/), save()]);
		assert.deepEqual(state().sample, Array.from({ length: 24 }, (_, i) => i + 1));
		page.off('request', countBatches);
		assert.equal(batchRequests, 2);
		console.log('PASS all 24 PDF pages use two bounded upload batches');
		assert.deepEqual(errors, []);
		console.log('PASS PDF upload, cover and sample with pages rendered in the browser');
	} finally {
		await browser.close();
	}
})().catch((error) => {
	console.error(error);
	process.exit(1);
});
