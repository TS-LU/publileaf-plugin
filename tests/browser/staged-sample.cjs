// Real AJAX stages, authorization and form navigation on a disposable loopback WordPress.
// STAGE_SITE, STAGE_ORIGIN, STAGE_PASSWORD; playwright and optional CHROME_EXECUTABLE.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { chromium } = require('playwright');

const env = process.env;
assert.match(env.STAGE_ORIGIN, /^http:\/\/127\.0\.0\.1:\d+$/);
const wp = (code) => execFileSync('wp', [`--path=${env.STAGE_SITE}`, '--user=admin_test', 'eval', code], { encoding: 'utf8' }).trim();
const book = Number(wp(`
	if (!defined('PUBLILEAF_INTEGRATION_TEST') || !PUBLILEAF_INTEGRATION_TEST || wp_get_environment_type() !== 'local' || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') { throw new RuntimeException('Use a disposable local site.'); }
	$book = PubliLeaf\\Catalogue\\save_draft(0, 'Fictional browser staged sample');
	PubliLeaf\\Import\\with_edition_lock($book, static function($directory) use ($book) {
		$image = imagecreatetruecolor(32,32); ob_start(); imagepng($image); $bytes = ob_get_clean(); imagedestroy($image);
		$file = tempnam($directory, 'publication-'); $zip = new ZipArchive(); $zip->open($file, ZipArchive::OVERWRITE);
		for ($page=1;$page<=400;++$page) { $zip->addFromString(sprintf('%03d.png',$page),$bytes); } $zip->close();
		PubliLeaf\\Import\\store_edition($book,$directory,$file,hash_file('sha256',$file),'cbz');
	});
	$state = PubliLeaf\\Assistant\\read_state($book);
	PubliLeaf\\Assistant\\save_step($book,'details',$state['revision'],['title'=>'Fictional browser staged sample','author'=>'Invented author','summary'=>'']);
	echo $book;
`));
assert.ok(book > 0);
const state = () => JSON.parse(wp(`$edition = PubliLeaf\\Import\\edition(${book}); echo wp_json_encode(['pages'=>array_keys(PubliLeaf\\Import\\read_sample(${book},$edition)),'approved'=>count(PubliLeaf\\Catalogue\\approved_sample(${book})),'pending'=>count(glob(PubliLeaf\\Import\\edition_directory(${book}).'/.pending-*'))]);`));

(async () => {
	const browser = await chromium.launch({ executablePath: env.CHROME_EXECUTABLE || undefined });
	try {
		const page = await browser.newPage();
		const errors = [];
		page.on('pageerror', (error) => errors.push(error.message));
		await page.goto(`${env.STAGE_ORIGIN}/wp-login.php`);
		await page.fill('#user_login', 'admin_test');
		await page.fill('#user_pass', env.STAGE_PASSWORD);
		await page.click('#wp-submit');
		await page.waitForURL(/wp-admin/);
		const classic = `${env.STAGE_ORIGIN}/wp-admin/admin.php?page=publileaf&book=${book}`;
		await page.goto(classic);
		const form = page.locator('form[data-publileaf-sample-stage]');
		assert.equal(await form.count(), 1);
		const params = await form.evaluate((node) => ({
			action: 'publileaf_generate_sample_stage', _wpnonce: node.dataset.sampleNonce,
			book_id: node.elements.book_id.value, edition: node.elements.edition.value, positions: '1-400',
		}));
		const endpoint = `${env.STAGE_ORIGIN}/wp-admin/admin-ajax.php`;
		const badNonce = await page.request.post(endpoint, { form: { ...params, _wpnonce: 'invalid' } });
		assert.equal(badNonce.status(), 403);
		assert.equal((await badNonce.json()).data.code, 'forbidden');
		const malformed = await page.request.post(endpoint, { form: { ...params, positions: '401' } });
		assert.equal(malformed.status(), 400);
		const stale = await page.request.post(endpoint, { form: { ...params, edition: '0'.repeat(64) } });
		assert.equal((await stale.json()).data.code, 'edition_changed');
		const other = Number(wp("echo PubliLeaf\\Catalogue\\save_draft(0,'Fictional other draft');"));
		try {
			const wrongBook = await page.request.post(endpoint, { form: { ...params, book_id: String(other) } });
			assert.equal(wrongBook.status(), 403);
		} finally { wp(`PubliLeaf\\Catalogue\\delete_book(${other});`); }
		console.log('PASS AJAX rejects invalid nonce, invalid positions, stale edition and nonce reuse for another book');

		const results = [];
		await page.route(endpoint, async (route) => {
			const response = await route.fetch();
			const body = await response.text();
			try {
				const json = JSON.parse(body);
				if (json.success && route.request().postData()?.includes('generate_sample_stage')) {
					results.push(json.data);
				}
			} catch { /* non-JSON */ }
			await route.fulfill({ response, body });
		});
		const progress = [];
		await page.exposeFunction('recordSampleProgress', (text) => progress.push(text));
		await form.evaluate((node) => {
			const status = node.querySelector('[data-sample-status]');
			new MutationObserver(() => window.recordSampleProgress(status.textContent)).observe(status, { childList: true });
		});
		await form.locator('[name=units]').fill('1-400');
		const saved = page.waitForURL(/epub_status=sample_saved/, { timeout: 60000 });
		await form.locator('[type=submit]').click();
		await saved;
		assert.ok(progress.includes('25 von 400 Seiten erstellt'), JSON.stringify(progress));
		assert.ok(results.length >= 16);
		assert.deepEqual(results[0], { done: 25, total: 400, finished: false });
		assert.deepEqual(results.at(-1), { done: 400, total: 400, finished: true });
		assert.deepEqual(state(), { pages: Array.from({ length: 400 }, (_, i) => i + 1), approved: 0, pending: 0 });
		console.log('PASS classic editor chains real AJAX stages, displays German progress and saves 400 private pages');

		// Use a different selection in the assistant, so its stages must do actual work again.
		await page.goto(`${env.STAGE_ORIGIN}/wp-admin/admin.php?page=publileaf&publileaf_book=${book}&publileaf_step=sample&publileaf_all=1`);
		const assistant = page.locator('#publileaf-step');
		await assistant.locator('input[name="publileaf_sections[]"][value="400"]').uncheck();
		await assistant.locator('button.pla-button.is-primary').click();
		await page.waitForURL(/publileaf_step=publish/, { timeout: 60000 });
		assert.equal(state().pages.length, 399);
		assert.equal(state().pending, 0);
		assert.equal(state().approved, 0);
		console.log('PASS assistant chains stages and continues to publication without implicitly approving the sample');
		await page.goBack();
		const reused = page.locator('#publileaf-step');
		await reused.locator('input[name="publileaf_sections[]"][value="399"]').uncheck();
		const beforeReuse = results.length;
		await reused.locator('button.pla-button.is-primary').click();
		await page.waitForURL(/publileaf_step=publish/, { timeout: 60000 });
		assert.ok(results.length > beforeReuse);
		assert.equal(state().pages.length, 398);
		console.log('PASS returning to the form stages a changed selection again');
		assert.deepEqual(errors, []);
	} finally {
		await browser.close();
		wp(`PubliLeaf\\Catalogue\\delete_book(${book});`);
	}
})().catch((error) => { console.error(error); process.exitCode = 1; });
