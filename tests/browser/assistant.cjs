// The script and style sheet of the book assistant in a real browser, without WordPress.
// Usage: NODE_PATH=<folder with playwright> node tests/browser/assistant.cjs
// CHROME_EXECUTABLE picks a browser other than the one Playwright brings.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

const source = (name) => fs.readFileSync(path.join(__dirname, '..', '..', 'src', 'Assistant', name), 'utf8');
const script = source('assistant.js');
const pdfScript = source(path.join('..', 'Admin', 'pdf-upload.js'));
const style = source('assistant.css');
const PHONE = { width: 390, height: 844 };
const primary = '<button type="submit" class="pla-button is-primary">Save</button>';
const sections = (count) => Array.from({ length: count }, (_, i) =>
	`<li><label class="pla-section"><input type="checkbox" name="publileaf_sections[]" value="${i + 1}"><strong>Page ${i + 1}</strong></label></li>`).join('');
const sample = (count) => `<form data-busy="Please wait …">
	<div class="pla-tally"><strong class="pla-tally-text" data-template="%1$d of %2$d"></strong><progress max="${count - 1}"></progress><a data-suggest href="#">Suggestion</a></div>
	<ul class="pla-sections" data-limit="${count - 1}">${sections(count)}</ul>
	<p><a class="pla-link" href="#">Show all ${count}</a></p>
	<p class="pla-warning pla-limit" role="alert" data-message="Full."></p>
	<div class="pla-note"><p role="status" data-publileaf-pdf-status></p></div>
	<p class="pla-actions pla-sample-actions"><a class="pla-button" href="#">Back</a><button type="submit" class="pla-link">Skip</button><span class="pla-way-on"><span class="pla-share-hint" role="status" data-half="${count / 2}" data-message="More than half."></span>${primary}</span></p>
</form>`;

(async () => {
	const browser = await chromium.launch({ executablePath: process.env.CHROME_EXECUTABLE || undefined });
	let page = await browser.newPage({ viewport: PHONE });
	const show = async (html) => {
		// Each fixture is the form of a step, which the script knows by its id.
		const step = html.replace('<form', '<form id="publileaf-step"');
		await page.setContent(`<!doctype html><meta name="viewport" content="width=device-width"><style>${style}</style><div class="publileaf-assistant">${step}</div>`);
		await page.addScriptTag({ content: script });
		// Counts what would really leave the page, and keeps the page. Registered after the script.
		await page.evaluate(() => {
			window.sent = 0;
			window.addEventListener('submit', (event) => {
				window.sent += event.defaultPrevented ? 0 : 1;
				event.preventDefault();
			});
		});
	};
	const sent = () => page.evaluate(() => window.sent);
	const label = () => page.textContent('.is-primary');
	// Stands for a script that holds the form back once and sends it again, as for a PDF.
	const hold = () => page.evaluate(() => {
		let held = false;
		document.addEventListener('submit', (event) => {
			if (!held) {
				held = true;
				event.preventDefault();
				// As the PDF script does: the same button once more.
				const pressed = event.submitter;
				window.resend = () => document.querySelector('form').requestSubmit(pressed);
			}
		});
	});
	const checks = [];
	const check = (name, run) => checks.push([name, run]);

	check('a second tap is not sent', async () => {
		await show(`<form>${primary}</form>`);
		await page.evaluate(() => { document.querySelector('form').requestSubmit(); document.querySelector('form').requestSubmit(); });
		assert.equal(await sent(), 1);
	});
	check('a form held back by another script still goes out', async () => {
		await show(`<form data-busy="Please wait …">${primary}</form>`);
		await hold();
		await page.click('.is-primary');
		assert.equal(await label(), 'Save', 'nothing is under way yet');
		await page.evaluate(() => window.resend());
		assert.equal(await sent(), 1);
		assert.equal(await label(), 'Please wait …');
	});
	check('a file chosen again is sent again', async () => {
		await show('<form data-upload data-max-bytes="1000"><div class="pla-drop"><input type="file"></div><p class="pla-warning" hidden></p><p class="pla-busy" hidden></p></form>');
		const file = (name) => ({ name, mimeType: 'application/epub+zip', buffer: Buffer.from(name) });
		await page.setInputFiles('input', file('first.epub'));
		await page.setInputFiles('input', file('second.epub'));
		assert.equal(await sent(), 2);
	});
	check('Enter in the cover description does not send', async () => {
		await show(`<form><input type="text" name="publileaf_alt">${primary}</form>`);
		await page.press('input', 'Enter');
		assert.equal(await sent(), 0);
	});
	check('the pressed button says that the page is busy, until the page is shown again', async () => {
		await show(`<form data-busy="Please wait …"><button type="submit" class="pla-link" name="later" value="1">Later</button>${primary}</form>`);
		await page.click('.pla-link');
		assert.equal(await page.textContent('.pla-link'), 'Please wait …');
		assert.equal(await page.getAttribute('.pla-link', 'aria-disabled'), 'true');
		assert.equal(await page.getAttribute('.pla-link', 'disabled'), null, 'its name and value still travel');
		assert.equal(await label(), 'Save');
		assert.equal(await page.textContent('form > [role="status"]'), 'Please wait …');
		await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
		assert.equal(await page.textContent('.pla-link'), 'Later');
		assert.equal(await page.getAttribute('.pla-link', 'aria-disabled'), null);
		await page.click('.is-primary');
		assert.equal(await sent(), 2, 'the form can be sent again');
	});
	check('a send that was stopped gives the button back', async () => {
		page = await browser.newPage({ viewport: PHONE });
		await page.clock.install();
		await show(`<form data-busy="Please wait …">${primary}</form>`);
		await page.click('.is-primary');
		await page.clock.fastForward('00:30');
		assert.equal(await label(), 'Please wait …', 'a slow send is still waited for');
		await page.clock.fastForward('00:31');
		assert.equal(await label(), 'Save');
		assert.equal(await page.getAttribute('.is-primary', 'aria-disabled'), null);
		await page.click('.is-primary');
		assert.equal(await sent(), 2);
		page = await browser.newPage({ viewport: PHONE });
	});
	check('files on their way hold the lock for ten minutes, not for ever', async () => {
		page = await browser.newPage({ viewport: PHONE });
		await page.clock.install();
		// As on the sample step of a PDF: pages a script made, nothing the author could choose again.
		await show(`<form data-busy="Please wait …"><input type="file" data-publileaf-pdf-added hidden>${primary}</form>`);
		const file = (name) => ({ name, mimeType: 'image/jpeg', buffer: Buffer.from(name) });
		await page.setInputFiles('input', file('page-1.jpg'));
		await page.click('.is-primary');
		await page.clock.fastForward('09:00');
		assert.equal(await label(), 'Please wait …', 'still under way after nine minutes');
		await page.click('.is-primary', { force: true });
		assert.equal(await sent(), 1, 'a second tap is not sent');
		await page.clock.fastForward('02:00');
		assert.equal(await label(), 'Save', 'a stopped send does not lock the form for good');
		await page.click('.is-primary');
		assert.equal(await sent(), 2);
		await page.setInputFiles('input', file('other.jpg'));
		assert.equal(await label(), 'Save', 'choosing a file frees the form at once');
		page = await browser.newPage({ viewport: PHONE });
	});
	check('a send that is already held back is not prepared again', async () => {
		// The same words for working and failed: there is no stored file to fetch here.
		await show(`<form data-publileaf-pdf="sample" data-publileaf-pdf-messages='{"working":"Preparing","pdf_processing_failed":"Preparing"}'>
			<p data-publileaf-pdf-status></p>${primary}</form>`);
		// A module runs later than the call that adds it.
		await page.addScriptTag({ content: `${pdfScript}\nwindow.pdfReady = true;`, type: 'module' });
		await page.waitForFunction(() => window.pdfReady);
		const status = () => page.textContent('[data-publileaf-pdf-status]');
		// The form is on its way, so the assistant refuses another tap.
		await page.evaluate(() => { document.querySelector('form').dataset.sent = '1'; });
		await page.click('.is-primary');
		assert.equal(await status(), '', 'nothing is said or prepared for a refused tap');
		await page.evaluate(() => { delete document.querySelector('form').dataset.sent; });
		await page.click('.is-primary');
		assert.equal(await status(), 'Preparing', 'the script is at work otherwise');
	});
	check('a send nobody pressed a button for leaves the buttons alone', async () => {
		await show('<form data-busy="Please wait …"><a class="pla-button is-primary" href="#">Continue</a><button type="submit" class="pla-button is-primary">Upload</button></form>');
		await page.evaluate(() => document.querySelector('form').requestSubmit());
		assert.equal(await sent(), 1);
		assert.equal(await page.textContent('a'), 'Continue');
		assert.equal(await page.textContent('button'), 'Upload');
		assert.equal(await page.getAttribute('a', 'aria-disabled'), null);
	});
	check('Enter in a field shows it on the visible button', async () => {
		await show(`<form data-busy="Please wait …"><button type="submit" class="pla-default">Save</button><input type="text" name="title">${primary}</form>`);
		await page.press('input', 'Enter');
		assert.equal(await label(), 'Please wait …');
	});
	check('more than half of the sections is pointed out', async () => {
		await show(sample(4));
		const boxes = page.locator('input[type="checkbox"]');
		await boxes.nth(0).check();
		await boxes.nth(1).check();
		assert.equal(await page.textContent('.pla-share-hint'), '');
		await boxes.nth(2).check();
		assert.equal(await page.textContent('.pla-share-hint'), 'More than half.');
		await boxes.nth(2).uncheck();
		assert.equal(await page.textContent('.pla-share-hint'), '');
	});
	const inView = (selector) => page.evaluate((target) => {
		const box = document.querySelector(target).getBoundingClientRect();
		return box.top >= 0 && box.bottom <= window.innerHeight;
	}, selector);
	check('on a phone the way on stays in reach of a long list', async () => {
		await show(sample(40));
		assert.ok(await inView('.is-primary'), 'at the top of the list');
		await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight / 2));
		assert.ok(await inView('.is-primary'), 'in the middle of the list');
		await page.setViewportSize({ width: 1280, height: 844 });
		await page.evaluate(() => window.scrollTo(0, 0));
		assert.equal(await inView('.is-primary'), false, 'a wide screen keeps its layout');
		await page.setViewportSize(PHONE);
	});
	// Whether what has the focus is free of the button and of the hint above it.
	const uncovered = () => page.evaluate(() => {
		const box = document.activeElement.getBoundingClientRect();
		return [...document.querySelectorAll('.pla-sample-actions .is-primary, .pla-share-hint:not(:empty)')].every((other) => {
			const way = other.getBoundingClientRect();
			return other === document.activeElement || box.bottom <= way.top || box.top >= way.bottom;
		});
	});
	const tick = async (from, to) => {
		for (let i = from; i < to; i++) {
			await page.locator('input[type="checkbox"]').nth(i).check();
		}
	};
	check('nothing that gets the focus hides behind the button', async () => {
		await show(sample(40));
		await tick(0, 21);
		await page.locator('input[type="checkbox"]').nth(37).focus();
		const seen = [];
		for (let i = 0; i < 5; i++) {
			await page.keyboard.press('Tab');
			const name = await page.evaluate(() => document.activeElement.textContent || document.activeElement.value);
			assert.ok(await uncovered(), `covered: ${name}`);
			seen.push(name);
		}
		assert.deepEqual(seen, ['39', '40', 'Show all 40', 'Back', 'Skip']);
	});
	check('the hint is on screen when it appears, next to the button', async () => {
		await show(sample(40));
		await tick(0, 21);
		assert.equal(await page.textContent('.pla-share-hint'), 'More than half.');
		assert.ok(await inView('.pla-share-hint'), 'on a phone');
		const above = () => page.evaluate(() => document.querySelector('.is-primary').getBoundingClientRect().top
			- document.querySelector('.pla-share-hint').getBoundingClientRect().bottom);
		assert.ok(await above() >= 0, 'and not over the button');
		await page.setViewportSize({ width: 1280, height: 844 });
		await page.locator('.is-primary').scrollIntoViewIfNeeded();
		assert.ok(await inView('.pla-share-hint') && await above() >= 0, 'and above it on a wide screen');
		await page.setViewportSize(PHONE);
	});
	check('on a phone the cover is a small card or not there', async () => {
		await show('<form><div class="pla-side">Cover</div><div class="pla-preview"><div class="pla-cover">c</div><p class="pla-preview-title">Title</p></div></form>');
		assert.equal(await page.isVisible('.pla-side'), false);
		const cover = await page.locator('.pla-cover').boundingBox();
		assert.ok(cover.width <= 90 && cover.height <= 120);
		assert.equal(await page.evaluate(() => getComputedStyle(document.querySelector('.pla-cover')).float), 'left');
	});
	check('a host page can keep its own bar free', async () => {
		await show(sample(40));
		await page.evaluate(() => document.body.style.setProperty('--publileaf-bottom', '100px'));
		const gap = await page.evaluate(() => window.innerHeight - document.querySelector('.is-primary').getBoundingClientRect().bottom);
		assert.equal(Math.round(gap), 108);
	});
	check('a message of the PDF script comes into view', async () => {
		await show(sample(40));
		await page.evaluate(() => { document.querySelector('[data-publileaf-pdf-status]').textContent = 'Preparing'; });
		await page.waitForTimeout(100);
		const free = await page.evaluate(() => document.querySelector('.is-primary').getBoundingClientRect().top
			- document.querySelector('[data-publileaf-pdf-status]').getBoundingClientRect().bottom);
		assert.ok(await inView('[data-publileaf-pdf-status]') && free >= 0, 'and not behind the button');
	});
	check('the finished heading has the focus but no frame', async () => {
		// A page nobody has clicked in yet, as after sending a form.
		page = await browser.newPage({ viewport: PHONE });
		await show('<div class="publileaf-done"><h1 tabindex="-1" autofocus>Done</h1><a class="pla-button" href="#">Next</a></div>');
		const outline = () => page.evaluate(() => [document.activeElement.tagName, getComputedStyle(document.activeElement).outlineStyle]);
		assert.deepEqual(await outline(), ['H1', 'none']);
		await page.keyboard.press('Tab');
		assert.deepEqual(await outline(), ['A', 'solid']);
	});

	check('leaving asks first only while something entered was not sent', async () => {
		page = await browser.newPage({ viewport: PHONE });
		// Stands for the question the browser asks when the page is left, also by the way to the other view.
		const asks = () => page.evaluate(() => !window.dispatchEvent(new Event('beforeunload', { cancelable: true })));
		await show(`<form><input type="text" name="title" value="From the file"><input type="checkbox" name="publileaf_sections[]" value="1">${primary}</form>`);
		assert.equal(await asks(), false, 'nothing was changed');
		await page.check('input[type="checkbox"]');
		assert.equal(await asks(), true, 'a tick would be lost');
		await page.click('.is-primary');
		assert.equal(await asks(), false, 'what is sent is not lost');
		await show(`<form><input type="text" name="title"></form><form data-busy="Please wait …">${primary}</form>`);
		await page.fill('input', 'Typed');
		await page.click('.is-primary');
		assert.equal(await asks(), true, 'the notice does not send the entries');
		await page.waitForTimeout(50);
		await page.click('.is-primary');
		assert.equal(await sent(), 2, 'whoever stays can press the button of the notice again');
		await show(`<form>${primary}<input type="text" name="title"></form>`);
		await page.fill('input', 'Typed');
		assert.equal(await asks(), true, 'typed words would be lost');
		await show('<form data-upload data-max-bytes="1"><div class="pla-drop"><input type="file"></div><p class="pla-warning" hidden></p><p class="pla-busy" hidden></p></form>');
		await page.setInputFiles('input', { name: 'large.epub', mimeType: 'application/epub+zip', buffer: Buffer.from('too large') });
		assert.equal(await asks(), false, 'a refused file is nothing to lose');
		await show(sample(4));
		const first = page.locator('input[type="checkbox"]').first();
		await first.check();
		await first.uncheck();
		assert.equal(await asks(), false, 'a tick taken back is nothing to lose');
		await page.evaluate(() => document.querySelector('input[type="checkbox"]').setAttribute('data-suggested', ''));
		await page.click('[data-suggest]');
		assert.equal(await asks(), true, 'the suggestion changes what is ticked');
		const shownAgain = () => page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
		await shownAgain();
		assert.equal(await asks(), true, 'still not sent');
		await page.click('.is-primary');
		await shownAgain();
		assert.equal(await asks(), false, 'back to a page that was sent');
	});

	// The file step as WordPress prints it, with a request the test drives.
	const uploadStep = async () => {
		page = await browser.newPage({ viewport: PHONE });
		await page.route('http://site.test/**', (route) => route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>Next</title>' }));
		await page.goto('http://site.test/upload');
		await show(`<form data-upload data-max-bytes="1000" data-too-large="Too large." data-failed="Not arrived." data-expired="Too old."><label class="pla-drop"><input type="file" name="epub"></label>
			<div class="pla-busy" hidden><p class="pla-busy-text" role="status" data-uploading="Uploading." data-checking="Checking.">Uploading.</p><p class="pla-progress" hidden><progress max="1" value="0"></progress><span></span><button type="button" class="pla-link">Cancel</button></p></div>
			<p class="pla-warning" role="alert" hidden></p><p data-publileaf-pdf-status></p></form>`);
		await page.evaluate(() => {
			window.requests = [];
			window.XMLHttpRequest = class extends EventTarget {
				upload = new EventTarget();
				headers = {};
				constructor() { super(); window.requests.push(this); }
				open(method, url) { this.method = method; this.url = url; }
				setRequestHeader(name, value) { this.headers[name] = value; }
				send(data) { this.file = data.get('epub').name; }
				abort() { this.aborted = true; }
				answer(status, responseText) { Object.assign(this, { status, responseText }); this.dispatchEvent(new Event('load')); }
			};
		});
	};
	const choose = (name) => page.setInputFiles('input', { name, mimeType: 'application/epub+zip', buffer: Buffer.from(name) });
	const last = (code) => page.evaluate(`(() => { const request = window.requests.at(-1); ${code} })()`);
	check('an upload shows how far it is and opens the next page', async () => {
		await uploadStep();
		await choose('book.epub');
		assert.equal(await sent(), 0, 'the page itself does not send');
		assert.deepEqual(await last('return [request.file, request.method, request.headers["X-PubliLeaf-Upload"]];'), ['book.epub', 'POST', '1']);
		await last('request.upload.dispatchEvent(new ProgressEvent("progress", { lengthComputable: true, loaded: 456, total: 1000 }));');
		assert.equal(await page.isVisible('progress'), true);
		assert.match(await page.textContent('.pla-progress span'), /^45/);
		assert.equal(await page.evaluate(() => document.querySelector('progress').value), 0.45);
		assert.equal(await page.textContent('.pla-busy-text'), 'Uploading.');
		await last('request.upload.dispatchEvent(new Event("load"));');
		assert.equal(await page.textContent('.pla-busy-text'), 'Checking.');
		assert.equal(await page.isVisible('.pla-progress'), false, 'too late to cancel');
		await Promise.all([page.waitForURL('http://site.test/details'), last('request.answer(200, JSON.stringify({ url: "http://site.test/details" }));')]);
	});
	check('an upload starts under any language the page names', async () => {
		for (const lang of ['pt-PT-ao90', 'de_DE', '']) {
			await uploadStep();
			await page.evaluate((value) => { document.documentElement.lang = value; }, lang);
			await choose('book.epub');
			assert.equal(await last('return request.file;'), 'book.epub', lang);
			assert.match(await page.textContent('.pla-progress span'), /0/);
		}
	});
	check('an upload can be cancelled and the same file chosen again', async () => {
		await uploadStep();
		await choose('book.epub');
		await page.click('.pla-progress button');
		assert.equal(await last('return request.aborted;'), true);
		assert.equal(await page.isVisible('.pla-busy'), false);
		assert.equal(await page.isVisible('.pla-warning'), false);
		assert.equal(await page.evaluate(() => document.activeElement.name), 'epub', 'the focus is not lost');
		await choose('book.epub');
		assert.equal(await page.evaluate(() => window.requests.length), 2);
		assert.equal(await page.isVisible('.pla-progress'), true);
		await choose('other.epub');
		assert.equal(await page.evaluate(() => window.requests[1].aborted && ! window.requests[2].aborted), true, 'another file replaces the one on its way');
		await page.setInputFiles('input', { name: 'large.epub', mimeType: 'application/epub+zip', buffer: Buffer.alloc(1001) });
		assert.equal(await last('return request.aborted;'), true);
		assert.equal(await page.isVisible('.pla-warning'), true);
		assert.equal(await page.isVisible('.pla-busy'), false, 'nothing is being sent any more');
	});
	check('an upload that fails says what to do', async () => {
		await uploadStep();
		const answers = [
			['request.dispatchEvent(new Event("error"));', 'Not arrived.'],
			['request.answer(500, "<p>Error</p>");', 'Not arrived.'],
			['request.answer(200, "<p>Sign in</p>");', 'Too old.'],
			['request.answer(200, JSON.stringify({ url: "https://elsewhere.test/" }));', 'Not arrived.'],
			['request.answer(403, "<p>Expired</p>");', 'Too old.'],
			['request.answer(413, "");', 'Too large.'],
		];
		for (const [code, message] of answers) {
			await page.evaluate(() => { document.querySelector('[data-publileaf-pdf-status]').textContent = 'Preparing.'; });
			await choose('book.epub');
			assert.equal(await page.isVisible('.pla-warning'), false);
			await last(code);
			assert.equal(await page.textContent('.pla-warning'), message);
			assert.equal(await page.isVisible('.pla-warning'), true);
			assert.equal(await page.isVisible('.pla-busy'), false);
			assert.equal(await page.textContent('[data-publileaf-pdf-status]'), '');
			assert.equal(await page.inputValue('input'), '');
		}
		assert.equal(page.url(), 'http://site.test/upload');
	});

	let failed = 0;
	for (const [name, run] of checks) {
		try {
			await page.setViewportSize(PHONE);
			await run();
			console.log('PASS', name);
		} catch (error) {
			failed += 1;
			console.log('FAIL', name, String(error.message).split('\n')[0]);
		}
	}
	await browser.close();
	process.exit(failed ? 1 : 0);
})();
