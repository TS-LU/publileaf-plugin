/**
 * Add PDF facts and page images to a marked form before it is sent.
 *
 * Forms carry data-publileaf-pdf="upload" (with a file input named "epub") or "sample"
 * (with the address of the stored edition in data-publileaf-pdf-source and the page selection
 * either in a text field "units" or in checkboxes "publileaf_sections[]").
 * See Admin\pdf_form_attributes(). The server checks everything again.
 */

const prepared = new WeakSet();
const busy = new WeakSet();
const skipped = new WeakSet();
// The button pressed last decides where the form leads, also when it was pressed meanwhile.
const buttons = new WeakMap();
// Twice the height of a section card, for sharp pictures on phones.
const PICTURE_SIDE = 360;
const LONGER_SIDE = 960;
// Above this size the file is only fetched for a preview somebody opens or to save a sample:
// phones may be on mobile data.
const PICTURE_BYTES = 20 * 1024 * 1024;
const RENDER_MILLISECONDS = 30000;
// Fetching and opening the stored file may take much longer on a slow phone, but not for ever.
const LOAD_MILLISECONDS = 10 * 60000;
// Lets the pictures go on after an attempt to save.
const resume = new WeakMap();
// One copy of the stored PDF per form serves the page pictures and the sample.
const books = new WeakMap();

function selectedPages(text, pageCount) {
	const pages = new Set();
	for (const part of text.replaceAll('–', '-').split(',')) {
		const match = /^\s*(\d{1,4})(?:\s*-\s*(\d{1,4}))?\s*$/.exec(part);
		if (!match) {
			return [];
		}
		const from = Number(match[1]);
		const to = Number(match[2] ?? from);
		if (from < 1 || to < from || to > pageCount) {
			return [];
		}
		for (let page = from; page <= to; page++) {
			pages.add(page);
		}
	}
	return [...pages];
}

function selection(form) {
	const field = form.querySelector('[name="units"]');
	if (field) {
		return field.value;
	}
	return [...form.querySelectorAll('[name="publileaf_sections[]"]:checked')].map((box) => box.value).join(',');
}

// The stored edition is fetched again, so the person chooses the file only once.
async function storedPdf(url) {
	try {
		const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout(LOAD_MILLISECONDS) });
		if (response.ok && response.headers.get('content-type')?.startsWith('application/pdf')) {
			return await response.blob();
		}
	} catch {
		// A dropped connection is reported like a refusal.
	}
	throw Object.assign(new Error('load_failed'), { code: 'load_failed' });
}

// A renderer that died, for lack of memory for example, must not leave the form waiting for good.
// Browsers draw nothing for a page in the background, so only the time in front counts.
function inTime(promise, milliseconds = RENDER_MILLISECONDS) {
	let timer;
	let since;
	let left = milliseconds;
	let count;
	const late = new Promise((resolve, reject) => {
		count = () => {
			clearTimeout(timer);
			left -= since === undefined ? 0 : performance.now() - since;
			since = document.hidden ? undefined : performance.now();
			if (!document.hidden) {
				timer = setTimeout(() => reject(new Error('timeout')), Math.max(0, left));
			}
		};
	});
	document.addEventListener('visibilitychange', count);
	count();
	return Promise.race([promise, late]).finally(() => {
		clearTimeout(timer);
		document.removeEventListener('visibilitychange', count);
	});
}

async function openStored(url) {
	const { openPdf } = await import('../Pdf/render.js');
	const book = await inTime(openPdf(await storedPdf(url)), LOAD_MILLISECONDS);
	let last = Promise.resolve();
	// One page at a time keeps the memory use low on phones.
	const renderPage = (number, side) => {
		const next = last.then(() => inTime(book.renderPage(number, side)));
		last = next.catch(() => {});
		return next;
	};
	return { ...book, renderPage };
}

function storedBook(form) {
	let book = books.get(form);
	if (!book) {
		book = openStored(form.dataset.publileafPdfSource);
		books.set(form, book);
		// A failed load is tried again when the sample is saved.
		book.catch(() => books.delete(form));
	}
	return book;
}

// After a page failed, the next attempt starts with a new copy.
function dropBook(form) {
	books.get(form)?.then((book) => book.close()).catch(() => {});
	books.delete(form);
}

// Drawn on a canvas, which every security policy of a website allows.
async function canvasOf(blob) {
	const bitmap = await createImageBitmap(blob);
	const canvas = document.createElement('canvas');
	canvas.width = bitmap.width;
	canvas.height = bitmap.height;
	canvas.getContext('2d').drawImage(bitmap, 0, 0);
	bitmap.close();
	return canvas;
}

// Small pictures on the section cards, each drawn when its card comes near, and the large one
// for the preview. A small file is loaded at once; a large one, or with data saving, only when
// somebody opens a preview. Without pictures the cards keep their page numbers.
function showPages(form) {
	const peeks = [...form.querySelectorAll('[data-peek="canvas"]')];
	if (!peeks.length) {
		return;
	}
	const size = Number(form.dataset.publileafPdfBytes || 0);
	let automatic = size > 0 && size <= PICTURE_BYTES && !navigator.connection?.saveData;
	const waiting = new Set();
	const drawn = new WeakSet();
	let drawing = false;
	const draw = async () => {
		if (!automatic || drawing || busy.has(form) || !waiting.size) {
			return;
		}
		drawing = true;
		try {
			// Cards that come near meanwhile join this round; those that leave drop out.
			for (const peek of waiting) {
				const book = await storedBook(form);
				// A sample on its way goes first.
				if (busy.has(form)) {
					return;
				}
				waiting.delete(peek);
				observer?.unobserve(peek);
				if (drawn.has(peek)) {
					continue;
				}
				try {
					const canvas = await canvasOf(await book.renderPage(Number(peek.dataset.page), PICTURE_SIDE));
					canvas.setAttribute('aria-hidden', 'true');
					peek.querySelector('.pla-peek-picture').replaceChildren(canvas);
					drawn.add(peek);
				} catch (error) {
					// Only a stuck renderer needs a new copy. A save that is running looks after its own.
					if (error.message === 'timeout' && !busy.has(form)) {
						dropBook(form);
					}
				}
			}
		} catch {
			// The file cannot be loaded now; opening a preview tries again.
			automatic = false;
		} finally {
			drawing = false;
		}
	};
	const observer = 'IntersectionObserver' in globalThis ? new IntersectionObserver((entries) => {
		for (const entry of entries) {
			waiting[entry.isIntersecting ? 'add' : 'delete'](entry.target);
		}
		draw();
	}, { rootMargin: '200px' }) : null;
	form.publileafPage = async (page) => {
		try {
			const book = await storedBook(form);
			const canvas = await canvasOf(await book.renderPage(page, LONGER_SIDE));
			// The file is here now, so the small pictures cost nothing more.
			automatic = true;
			draw();
			return canvas;
		} catch (error) {
			if (error.message === 'timeout' && !busy.has(form)) {
				dropBook(form);
			}
			throw error;
		}
	};
	resume.set(form, draw);
	peeks.forEach((peek) => observer?.observe(peek));
}

function add(form, input) {
	input.dataset.publileafPdfAdded = '';
	input.hidden = true;
	form.append(input);
}

function addValue(form, name, value) {
	const input = document.createElement('input');
	input.type = 'hidden';
	input.name = name;
	input.value = value;
	add(form, input);
}

// A length-prefixed bundle uses one PHP upload slot.
// Each page is rendered once and retained as a Blob rather than a JavaScript byte array.
function addImages(form, parts) {
	const input = document.createElement('input');
	input.type = 'file';
	input.name = 'publileaf_pdf_bundle';
	const transfer = new DataTransfer();
	transfer.items.add(new File(parts, 'pages.bin', { type: 'application/octet-stream' }));
	input.files = transfer.files;
	add(form, input);
}

// Samples upload at most fifteen pages per request and respect the host's byte allowance.
async function sendBatch(form, token, number, parts) {
	const data = new FormData();
	data.set('batch_token', token);
	data.set('batch_number', String(number));
	data.set('publileaf_pdf_bundle', new Blob(parts), 'pages.bin');
	const response = await fetch(form.dataset.publileafPdfBatch, {
		method: 'POST', credentials: 'same-origin', body: data, signal: AbortSignal.timeout(LOAD_MILLISECONDS),
	});
	const result = await response.json();
	if (!response.ok || !result.success) {
		throw Object.assign(new Error('batch_failed'), { code: result.data?.code });
	}
}

// Without a chosen file the stored edition is prepared.
async function prepare(form, file) {
	// A load for the pictures may have failed; the second call tries once more.
	const book = file ? await inTime((await import('../Pdf/render.js')).openPdf(file), LOAD_MILLISECONDS) : await storedBook(form).catch(() => storedBook(form));
	try {
		// The first page serves as cover, also for an edition stored before the host lost its renderer.
		addValue(form, 'publileaf_pdf', JSON.stringify({ pages: book.pageCount, title: book.title, author: book.author }));
		const pages = new Set([1]);
		if (form.dataset.publileafPdf === 'sample') {
			addValue(form, 'publileaf_pdf_digest', form.dataset.publileafPdfDigest);
			// An unusable selection sends no more images; the server explains what is wrong with it.
			selectedPages(selection(form), book.pageCount).forEach((page) => pages.add(page));
		}
		const sample = form.dataset.publileafPdf === 'sample';
		const tokenBytes = new Uint8Array(16);
		crypto.getRandomValues(tokenBytes);
		const token = Array.from(tokenBytes, (b) => b.toString(16).padStart(2, '0')).join('');
		const allowance = Number(form.dataset.publileafPdfBatchBytes || 0);
		let parts = ['PLPDF001'];
		let bytes = 8;
		let count = 0;
		let batch = 0;
		const flush = async () => {
			await sendBatch(form, token, batch++, parts);
			parts = ['PLPDF001'];
			bytes = 8;
			count = 0;
		};
		for (const page of pages) {
			const blob = await inTime(book.renderPage(page), LOAD_MILLISECONDS);
			if (sample && blob.size + 16 > allowance) {
				throw new Error('page_too_large');
			}
			if (sample && count && (count === 15 || bytes + 8 + blob.size > allowance)) {
				await flush();
			}
			const header = new ArrayBuffer(8);
			const view = new DataView(header);
			view.setUint32(0, page);
			view.setUint32(4, blob.size);
			parts.push(header, blob);
			bytes += 8 + blob.size;
			count++;
		}
		if (sample) {
			await flush();
			addValue(form, 'publileaf_pdf_batch_token', token);
			addValue(form, 'publileaf_pdf_batch_count', String(batch));
		} else {
			addImages(form, parts);
		}
	} finally {
		// The stored copy stays open for the pictures on the cards.
		if (file) {
			// Not awaited: a renderer that died never says that it is closed.
			book.close().catch(() => {});
		}
	}
}

document.addEventListener('submit', async (event) => {
	const form = event.target;
	// Held back already, such as a second tap while the form is on its way: nothing to prepare.
	if (event.defaultPrevented || !form.matches('form[data-publileaf-pdf]') || prepared.has(form)) {
		return;
	}
	// Fields from an earlier attempt must not travel with another file. A second click while the
	// pages are prepared leaves them alone, because the form still waits for them.
	const forget = () => form.querySelectorAll('[data-publileaf-pdf-added]').forEach((input) => input.remove());
	// Buttons that leave the step without the file, such as "without a reading sample".
	if (event.submitter?.hasAttribute('data-publileaf-pdf-skip')) {
		forget();
		skipped.add(form);
		return;
	}
	const upload = form.dataset.publileafPdf === 'upload';
	const source = upload ? form.querySelector('input[type="file"][name="epub"]') : null;
	const chosen = source?.files[0];
	if (upload && !/\.pdf$/i.test(chosen?.name ?? '')) {
		forget();
		return;
	}
	// "Later" keeps a sample only when there is a choice to make it from.
	if (event.submitter?.hasAttribute('data-publileaf-pdf-later') && !selection(form)) {
		forget();
		skipped.add(form);
		return;
	}
	event.preventDefault();
	buttons.set(form, event.submitter);
	if (busy.has(form)) {
		return;
	}
	forget();
	const messages = JSON.parse(form.dataset.publileafPdfMessages);
	const status = form.querySelector('[data-publileaf-pdf-status]');
	const say = (key) => {
		if (status) {
			status.textContent = messages[key] ?? messages.pdf_processing_failed;
		}
		// Nothing is on its way while there is something to report.
		if (key !== 'working') {
			form.querySelector('.pla-busy')?.setAttribute('hidden', '');
		}
	};
	busy.add(form);
	skipped.delete(form);
	const units = selection(form);
	// The fields stay editable meanwhile; what is sent has to match what was prepared.
	const stale = () => selection(form) !== units
		|| (upload && source.files[0] !== undefined && source.files[0] !== chosen);
	let sent = false;
	try {
		say('working');
		await prepare(form, chosen);
		if (stale() || skipped.has(form)) {
			return;
		}
		sent = true;
		prepared.add(form);
		form.requestSubmit(buttons.get(form));
		prepared.delete(form);
	} catch (error) {
		if (!upload) {
			dropBook(form);
		}
		say(error.code ?? 'pdf_processing_failed');
		// Choosing the same file again has to count as a new choice.
		if (upload && source.files[0] === chosen) {
			source.value = '';
		}
	} finally {
		busy.delete(form);
		if (!sent) {
			resume.get(form)?.();
		}
		if (!sent && !skipped.has(form) && stale()) {
			form.requestSubmit(buttons.get(form));
		}
	}
});

document.querySelectorAll('form[data-publileaf-pdf="sample"]').forEach(showPages);
