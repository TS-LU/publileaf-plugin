/*
 * Real-browser check of the PDF page renderer under a same-origin Content Security Policy.
 *
 * Usage: node tests/browser/pdf-render.cjs
 * Needs the `playwright` package (NODE_PATH) and Chromium, or CHROME_EXECUTABLE.
 */
'use strict';

const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const { chromium } = require('playwright');

const root = path.resolve(__dirname, '../..');
const requested = new Set();
const CSP = "default-src 'self'";

// A synthetic PDF. `password` of '' encrypts without asking for one, as "restricted" exports do.
function pdf(pageCount, password = null) {
	const pad = Buffer.from('28bf4e5e4e758a4164004e56fffa01082e2e00b6d0683e802f0ca9fe6453697a', 'hex');
	const md5 = (...parts) => crypto.createHash('md5').update(Buffer.concat(parts)).digest();
	const rc4 = (key, data) => {
		const s = [...Array(256).keys()];
		for (let i = 0, j = 0; i < 256; i++) {
			j = (j + s[i] + key[i % key.length]) & 255;
			[s[i], s[j]] = [s[j], s[i]];
		}
		const out = Buffer.from(data);
		for (let k = 0, i = 0, j = 0; k < out.length; k++) {
			i = (i + 1) & 255;
			j = (j + s[i]) & 255;
			[s[i], s[j]] = [s[j], s[i]];
			out[k] ^= s[(s[i] + s[j]) & 255];
		}
		return out;
	};

	const id = md5(Buffer.from('publileaf-fixture'));
	let fileKey = null;
	let encrypt = '';
	if (password !== null) {
		const padded = Buffer.concat([Buffer.from(password), pad]).subarray(0, 32);
		const permissions = Buffer.alloc(4);
		permissions.writeInt32LE(-44);
		const owner = rc4(md5(padded).subarray(0, 5), padded);
		fileKey = md5(padded, owner, permissions, id).subarray(0, 5);
		encrypt = `<< /Filter /Standard /V 1 /R 2 /Length 40 /P -44 /O <${owner.toString('hex')}> /U <${rc4(fileKey, pad).toString('hex')}> >>`;
	}
	const protect = (number, text) => {
		if (!fileKey) {
			return Buffer.from(text, 'latin1');
		}
		const salt = Buffer.from([number & 255, (number >> 8) & 255, (number >> 16) & 255, 0, 0]);
		return rc4(md5(fileKey, salt).subarray(0, fileKey.length + 5), Buffer.from(text, 'latin1'));
	};

	const objects = [
		'<< /Type /Catalog /Pages 2 0 R >>',
		'',
		'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
		null, // Info.
	];
	const kids = [];
	for (let page = 1; page <= pageCount; page++) {
		const number = objects.length + 1;
		kids.push(`${number} 0 R`);
		objects.push(
			`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 420 595] /Resources << /Font << /F1 3 0 R >> >> /Contents ${number + 1} 0 R >>`
		);
		const stream = protect(number + 1, `BT /F1 ${20 + page * 6} Tf 40 ${560 - page * 40} Td (Synthetic page ${page}) Tj ET`);
		objects.push(Buffer.concat([Buffer.from(`<< /Length ${stream.length} >>\nstream\n`), stream, Buffer.from('\nendstream')]));
	}
	objects[1] = `<< /Type /Pages /Kids [${kids.join(' ')}] /Count ${pageCount} >>`;
	const info = (text) => `<${protect(4, text).toString('hex')}>`;
	objects[3] = `<< /Title ${info('Synthetic PDF')} /Author ${info('Fictional Creator')} >>`;

	const chunks = [Buffer.from('%PDF-1.4\n')];
	const offsets = [];
	let length = chunks[0].length;
	const add = (chunk) => {
		chunks.push(chunk);
		length += chunk.length;
	};
	const all = encrypt ? [...objects, encrypt] : objects;
	all.forEach((object, index) => {
		offsets.push(length);
		add(Buffer.concat([Buffer.from(`${index + 1} 0 obj\n`), Buffer.from(object), Buffer.from('\nendobj\n')]));
	});
	const xref = length;
	add(Buffer.from(`xref\n0 ${all.length + 1}\n0000000000 65535 f \n`));
	offsets.forEach((offset) => add(Buffer.from(`${String(offset).padStart(10, '0')} 00000 n \n`)));
	const security = encrypt ? ` /Encrypt ${all.length} 0 R` : '';
	add(Buffer.from(`trailer\n<< /Size ${all.length + 1} /Root 1 0 R /Info 4 0 R /ID [<${id.toString('hex')}> <${id.toString('hex')}>]${security} >>\nstartxref\n${xref}\n%%EOF\n`));
	return Buffer.concat(chunks);
}

// One page that is a single scanned image, in the two formats that need their own decoder.
function scan(filter, image) {
	const stream = Buffer.concat([Buffer.from('q 420 0 0 595 0 0 cm /Im1 Do Q')]);
	const colour = { JPXDecode: '', DCTDecode: ' /ColorSpace /DeviceRGB /BitsPerComponent 8' }[filter] ?? ' /ColorSpace /DeviceGray /BitsPerComponent 1';
	const objects = [
		Buffer.from('<< /Type /Catalog /Pages 2 0 R >>'),
		Buffer.from('<< /Type /Pages /Kids [3 0 R] /Count 1 >>'),
		Buffer.from('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 420 595] /Resources << /XObject << /Im1 5 0 R >> >> /Contents 4 0 R >>'),
		Buffer.concat([Buffer.from(`<< /Length ${stream.length} >>\nstream\n`), stream, Buffer.from('\nendstream')]),
		Buffer.concat([
			Buffer.from(`<< /Type /XObject /Subtype /Image ${filter === 'DCTDecode' ? '/Width 600 /Height 840' : '/Width 200 /Height 280'} /Filter /${filter}${colour} /Length ${image.length} >>\nstream\n`),
			image,
			Buffer.from('\nendstream'),
		]),
	];
	const chunks = [Buffer.from('%PDF-1.5\n')];
	const offsets = [];
	objects.forEach((object, index) => {
		offsets.push(Buffer.concat(chunks).length);
		chunks.push(Buffer.from(`${index + 1} 0 obj\n`), object, Buffer.from('\nendobj\n'));
	});
	const xref = Buffer.concat(chunks).length;
	chunks.push(Buffer.from(`xref\n0 ${objects.length + 1}\n0000000000 65535 f \n`));
	offsets.forEach((offset) => chunks.push(Buffer.from(`${String(offset).padStart(10, '0')} 00000 n \n`)));
	chunks.push(Buffer.from(`trailer\n<< /Size ${objects.length + 1} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`));
	return Buffer.concat(chunks);
}

// Ordinary pictures: a compressed colour image, on one page and shared by two.
function pictures(pageCount) {
	const pixels = require('node:zlib').deflateSync(Buffer.alloc(200 * 280 * 3, 40));
	const content = Buffer.from('q 420 0 0 595 0 0 cm /Im1 Do Q');
	const kids = Array.from({ length: pageCount }, (_, index) => `${5 + index} 0 R`).join(' ');
	const objects = [
		Buffer.from('<< /Type /Catalog /Pages 2 0 R >>'),
		Buffer.from(`<< /Type /Pages /Kids [${kids}] /Count ${pageCount} >>`),
		Buffer.concat([Buffer.from(`<< /Length ${content.length} >>\nstream\n`), content, Buffer.from('\nendstream')]),
		Buffer.concat([
			Buffer.from(`<< /Type /XObject /Subtype /Image /Width 200 /Height 280 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode /Length ${pixels.length} >>\nstream\n`),
			pixels,
			Buffer.from('\nendstream'),
		]),
		...Array.from({ length: pageCount }, () => Buffer.from('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 420 595] /Resources << /XObject << /Im1 4 0 R >> >> /Contents 3 0 R >>')),
	];
	const chunks = [Buffer.from('%PDF-1.5\n')];
	const offsets = [];
	objects.forEach((object, index) => {
		offsets.push(Buffer.concat(chunks).length);
		chunks.push(Buffer.from(`${index + 1} 0 obj\n`), object, Buffer.from('\nendobj\n'));
	});
	const xref = Buffer.concat(chunks).length;
	chunks.push(Buffer.from(`xref\n0 ${objects.length + 1}\n0000000000 65535 f \n`));
	offsets.forEach((offset) => chunks.push(Buffer.from(`${String(offset).padStart(10, '0')} 00000 n \n`)));
	chunks.push(Buffer.from(`trailer\n<< /Size ${objects.length + 1} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`));
	return Buffer.concat(chunks);
}

const images = require('../fixtures/pdf-images.json');
const garbage = Buffer.from('not an image at all, only words'.repeat(4));

const files = {
	'/picture.pdf': pictures(1),
	'/shared.pdf': pictures(2),
	'/jpeg.pdf': scan('DCTDecode', Buffer.from(require('../fixtures/pdf-images.json').jpeg, 'base64')),
	'/jpx.pdf': scan('JPXDecode', Buffer.from(images.jpx, 'base64')),
	'/jbig2.pdf': scan('JBIG2Decode', Buffer.from(images.jbig2, 'base64')),
	'/bad-jpx.pdf': scan('JPXDecode', garbage),
	'/bad-jbig2.pdf': scan('JBIG2Decode', garbage),
	'/book.pdf': pdf(6),
	'/restricted.pdf': pdf(3, ''),
	'/locked.pdf': pdf(3, 'secret'),
	'/long.pdf': pdf(401),
	'/broken.pdf': Buffer.from('%PDF-1.4\nnot really a document'),
	'/text.pdf': Buffer.from('plain text'),
};

function serve(request, response) {
	const url = new URL(request.url, 'http://127.0.0.1');
	let body = files[url.pathname];
	let type = 'application/pdf';
	requested.add(url.pathname);
	if (url.pathname === '/') {
		body = '<!doctype html><meta charset="utf-8"><title>Renderer check</title>';
		type = 'text/html';
	} else if (url.pathname.startsWith('/Pdf/')) {
		const file = path.join(root, 'src', path.normalize(url.pathname));
		if (file.startsWith(path.join(root, 'src/Pdf/')) && fs.existsSync(file)) {
			body = fs.readFileSync(file);
			type = file.endsWith('.js') ? 'text/javascript' : 'application/octet-stream';
		}
	}
	if (url.pathname === '/favicon.ico') {
		response.writeHead(204).end();
		return;
	}
	response.writeHead(body === undefined ? 404 : 200, { 'Content-Type': type, 'Content-Security-Policy': CSP });
	response.end(body);
}

async function run() {
	const server = http.createServer(serve);
	await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
	const origin = `http://127.0.0.1:${server.address().port}`;
	let browser;
	try {
		browser = await chromium.launch({ executablePath: process.env.CHROME_EXECUTABLE || undefined });
		const page = await browser.newPage();
		const problems = [];
		const foreign = [];
		page.on('pageerror', (error) => problems.push(error.message));
		page.on('console', (message) => {
			if (message.type() === 'error' || /Content Security Policy|fake worker/i.test(message.text())) {
				problems.push(message.text());
			}
		});
		page.on('request', (request) => {
			if (!request.url().startsWith(origin) && !/^(blob|data):/.test(request.url())) {
				foreign.push(request.url());
			}
		});
		page.on('response', (response) => {
			if (response.status() >= 400) {
				problems.push(response.url());
			}
		});
		await page.goto(origin);

		const result = await page.evaluate(async () => {
			const { openPdf } = await import('/Pdf/render.js');
			const load = async (name) => new File([await (await fetch(name)).arrayBuffer()], name.slice(1));
			const book = await openPdf(await load('/book.pdf'));
			const images = [];
			for (const number of [1, 2]) {
				const blob = await book.renderPage(number);
				const bitmap = await createImageBitmap(blob);
				const canvas = document.createElement('canvas');
				canvas.width = bitmap.width;
				canvas.height = bitmap.height;
				const context = canvas.getContext('2d');
				context.drawImage(bitmap, 0, 0);
				const pixels = context.getImageData(0, 0, bitmap.width, bitmap.height).data;
				let ink = 0;
				for (let i = 0; i < pixels.length; i += 4) {
					ink += pixels[i] < 128 ? 1 : 0;
				}
				images.push({ type: blob.type, width: bitmap.width, height: bitmap.height, ink });
			}
			const codes = {};
			const code = async (label, action) => {
				try {
					await action();
					codes[label] = 'accepted';
				} catch (error) {
					codes[label] = error.code || String(error);
				}
			};
			await code('outside', () => book.renderPage(7));
			await code('fraction', () => book.renderPage(1.5));
			for (const name of ['restricted', 'locked', 'long', 'broken', 'text']) {
				await code(name, async () => openPdf(await load(`/${name}.pdf`)));
			}
			const scans = {};
			for (const name of ['picture', 'shared', 'jpeg', 'jpx', 'jbig2', 'bad-jpx', 'bad-jbig2']) {
				await code(name, async () => {
					const document_ = await openPdf(await load(`/${name}.pdf`));
					try {
						const bitmap = await createImageBitmap(await document_.renderPage(1));
						const canvas = new OffscreenCanvas(bitmap.width, bitmap.height);
						const context = canvas.getContext('2d');
						context.drawImage(bitmap, 0, 0);
						const pixels = context.getImageData(0, 0, bitmap.width, bitmap.height).data;
						let dark = 0;
						for (let i = 0; i < pixels.length; i += 4) {
							dark += pixels[i] < 128 ? 1 : 0;
						}
						scans[name] = dark / (bitmap.width * bitmap.height);
					} finally {
						await document_.close();
					}
				});
			}
			const summary = { pageCount: book.pageCount, title: book.title, author: book.author };
			await book.close();
			return { summary, images, codes, scans };
		});

		assert.deepEqual(result.summary, { pageCount: 6, title: 'Synthetic PDF', author: 'Fictional Creator' });
		for (const image of result.images) {
			assert.equal(image.type, 'image/jpeg');
			assert.equal(image.height, 960);
			assert.equal(image.width, 678);
			assert.ok(image.ink > 200, 'The page text was not drawn.');
		}
		assert.notEqual(result.images[0].ink, result.images[1].ink);
		assert.deepEqual(result.codes, {
			outside: 'invalid_selection',
			fraction: 'invalid_selection',
			restricted: 'protected_pdf',
			locked: 'protected_pdf',
			long: 'pdf_page_limit',
			broken: 'invalid_pdf',
			text: 'invalid_pdf',
			picture: 'accepted',
			shared: 'accepted',
			jpeg: 'accepted',
			jpx: 'accepted',
			jbig2: 'accepted',
			// A scan that cannot be decoded is reported; it never becomes a blank sample page.
			'bad-jpx': 'pdf_processing_failed',
			'bad-jbig2': 'pdf_processing_failed',
		});
		// The black rectangle and circle cover a bit more than a third of the page.
		for (const name of ['jpx', 'jbig2']) {
			assert.ok(result.scans[name] > 0.25 && result.scans[name] < 0.45, `${name} drew ${result.scans[name]} of the page dark`);
		}
		// The fixtures name Helvetica without embedding it.
		assert.ok(requested.has('/Pdf/vendor/pdfjs/standard_fonts/LiberationSans-Regular.ttf'), 'The bundled substitute font was not used.');
		assert.deepEqual(problems, []);
		assert.deepEqual(foreign, []);
		console.log('PASS PDF pages render in the browser under a same-origin policy without foreign requests');
	} finally {
		await browser?.close();
		server.closeAllConnections();
		server.close();
	}
}

run().catch((error) => {
	console.error(error);
	process.exitCode = 1;
});
