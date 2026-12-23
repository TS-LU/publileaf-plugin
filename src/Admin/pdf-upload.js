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
const MAX_SAMPLE_PAGES = 12;
// Twice the height of a section card, for sharp pictures on phones.
const PICTURE_SIDE = 360;
// Above this size the file is only fetched when a sample is saved: phones may be on mobile data.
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
		if (from < 1 || to < from || to > pageCount || to - from >= MAX_SAMPLE_PAGES) {
			return [];
		}
		for (let page = from; page <= to; page++) {
			pages.add(page);
		}
	}
	return pages.size <= MAX_SAMPLE_PAGES ? [...pages] : [];
}

function selection(form) {
	const field = form.querySelector('[name="units"]');
	if (field) {
		return field.value;
	}
	return [...form.querySelectorAll('[name="publileaf_sections[]"]:checked')].map((box) => box.value).join(',');
}

// The stored edition is fetched again, so the person chooses the file only once.
async function storedPdf(url, limit) {
	try {
		const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout(LOAD_MILLISECONDS) });
		if (response.ok && response.headers.get('content-type')?.startsWith('application/pdf')) {
			// Without a stated length the size is unknown, so only a request without a limit takes the file.
			const length = response.headers.get('content-length');
			if (limit === Infinity || (length !== null && Number(length) <= limit)) {
				return await response.blob();
			}
			await response.body?.cancel();
		}
	} catch {
		// A dropped connection is reported like a refusal.
	}
	throw Object.assign(new Error('load_failed'), { code: 'load_failed' });
}

// A renderer that died, for lack of memory for example, must not leave the form waiting for good.
function inTime(promise, milliseconds = RENDER_MILLISECONDS) {
	let timer;
	const late = new Promise((resolve, reject) => {
		timer = setTimeout(() => reject(new Error('timeout')), milliseconds);
	});
	return Promise.race([promise, late]).finally(() => clearTimeout(timer));
}

async function openStored(url, limit) {
	const { openPdf } = await import('../Pdf/render.js');
	const book = await inTime(openPdf(await storedPdf(url, limit)), LOAD_MILLISECONDS);
	let last = Promise.resolve();
	// One page at a time keeps the memory use low on phones.
	const renderPage = (number, side) => {
		const next = last.then(() => inTime(book.renderPage(number, side)));
		last = next.catch(() => {});
		return next;
	};
	return { ...book, renderPage };
}

function storedBook(form, limit = Infinity) {
	let book = books.get(form);
	if (!book) {
		book = openStored(form.dataset.publileafPdfSource, limit);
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

// Small pictures on the section cards, each drawn when its card comes near.
// Without them the cards keep their page numbers.
function showPages(form) {
	const list = form.querySelector('.pla-sections');
	const boxes = [...(list?.querySelectorAll('[name="publileaf_sections[]"]') ?? [])];
	if (!boxes.length || !('IntersectionObserver' in globalThis) || navigator.connection?.saveData) {
		return;
	}
	const waiting = new Set();
	const drawn = new WeakSet();
	let drawing = false;
	const giveUp = () => {
		observer.disconnect();
		waiting.clear();
		list.querySelectorAll('img[data-page]').forEach((image) => image.remove());
		list.classList.remove('has-pictures');
	};
	// The cards only make room once the file is here, so a failed load moves nothing.
	const makeRoom = () => {
		if (list.classList.contains('has-pictures')) {
			return;
		}
		list.classList.add('has-pictures');
		for (const box of boxes) {
			const image = document.createElement('img');
			image.alt = '';
			image.dataset.page = box.value;
			box.after(image);
		}
	};
	const draw = async () => {
		if (drawing || busy.has(form) || !waiting.size) {
			return;
		}
		drawing = true;
		try {
			// Cards that come near meanwhile join this round; those that leave drop out.
			for (const card of waiting) {
				const book = await storedBook(form, PICTURE_BYTES);
				makeRoom();
				// A sample on its way goes first.
				if (busy.has(form)) {
					return;
				}
				waiting.delete(card);
				observer.unobserve(card);
				const image = card.querySelector('img[data-page]');
				if (!image || drawn.has(image)) {
					continue;
				}
				try {
					const url = URL.createObjectURL(await book.renderPage(Number(image.dataset.page), PICTURE_SIDE));
					drawn.add(image);
					image.addEventListener('load', () => URL.revokeObjectURL(url), { once: true });
					// A website whose security policy refuses such pictures keeps the page numbers.
					image.addEventListener('error', giveUp, { once: true });
					image.src = url;
				} catch (error) {
					image.remove();
					// Only a stuck renderer needs a new copy. A save that is running looks after its own.
					if (error.message === 'timeout' && !busy.has(form)) {
						dropBook(form);
					}
				}
			}
		} catch {
			giveUp();
		} finally {
			drawing = false;
		}
	};
	const observer = new IntersectionObserver((entries) => {
		for (const entry of entries) {
			waiting[entry.isIntersecting ? 'add' : 'delete'](entry.target);
		}
		draw();
	}, { rootMargin: '200px' });
	resume.set(form, draw);
	boxes.forEach((box) => observer.observe(box.closest('li')));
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

function addImage(form, page, blob) {
	const input = document.createElement('input');
	input.type = 'file';
	input.name = `publileaf_pdf_page[${page}]`;
	const transfer = new DataTransfer();
	transfer.items.add(new File([blob], `page-${page}.jpg`, { type: 'image/jpeg' }));
	input.files = transfer.files;
	add(form, input);
}

// Without a chosen file the stored edition is prepared.
async function prepare(form, file) {
	// A load for the pictures may have stopped at its size limit; the second call has none.
	const book = file ? await (await import('../Pdf/render.js')).openPdf(file) : await storedBook(form).catch(() => storedBook(form));
	try {
		// The first page serves as cover, also for an edition stored before the host lost its renderer.
		addValue(form, 'publileaf_pdf', JSON.stringify({ pages: book.pageCount, title: book.title, author: book.author }));
		const pages = new Set([1]);
		if (form.dataset.publileafPdf === 'sample') {
			addValue(form, 'publileaf_pdf_digest', form.dataset.publileafPdfDigest);
			// An unusable selection sends no more images; the server explains what is wrong with it.
			selectedPages(selection(form), book.pageCount).forEach((page) => pages.add(page));
		}
		for (const page of pages) {
			addImage(form, page, await book.renderPage(page));
		}
	} finally {
		// The stored copy stays open for the pictures on the cards.
		if (file) {
			await book.close();
		}
	}
}

document.addEventListener('submit', async (event) => {
	const form = event.target;
	// Held back already, such as a second tap while the form is on its way: nothing to prepare.
	if (event.defaultPrevented || !form.matches('form[data-publileaf-pdf]') || prepared.has(form)) {
		return;
	}
	// Fields from an earlier attempt must not travel with another file.
	form.querySelectorAll('[data-publileaf-pdf-added]').forEach((input) => input.remove());
	// Buttons that leave the step without the file, such as "without a reading sample".
	if (event.submitter?.hasAttribute('data-publileaf-pdf-skip')) {
		skipped.add(form);
		return;
	}
	const upload = form.dataset.publileafPdf === 'upload';
	const source = upload ? form.querySelector('input[type="file"][name="epub"]') : null;
	const chosen = source?.files[0];
	if (upload && !/\.pdf$/i.test(chosen?.name ?? '')) {
		return;
	}
	// "Later" keeps a sample only when there is a choice to make it from.
	if (event.submitter?.hasAttribute('data-publileaf-pdf-later') && !selection(form)) {
		skipped.add(form);
		return;
	}
	event.preventDefault();
	buttons.set(form, event.submitter);
	if (busy.has(form)) {
		return;
	}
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
