/**
 * Render pages of a local PDF in the author's browser.
 *
 * Input: a File or Blob picked by the author. Output: the page count, title,
 * author and one JPEG per requested page. Nothing is uploaded here, and every
 * script, worker and font comes from this directory, so a same-origin Content
 * Security Policy is enough. The server must treat the results as untrusted.
 */

import * as pdfjs from './vendor/pdfjs/pdf.min.js';

const assets = new URL('./vendor/pdfjs/', import.meta.url);
pdfjs.GlobalWorkerOptions.workerSrc = new URL('pdf.worker.min.js', assets).href;

// The same bounds as the server-side PDF adapter.
export const MAX_BYTES = 128 * 1024 * 1024;
export const MAX_PAGES = 400;
export const LONGER_SIDE = 960;

export class PdfRenderError extends Error {
	/** @param {string} code invalid_pdf, protected_pdf, pdf_page_limit, invalid_selection or pdf_processing_failed. */
	constructor(code) {
		super(code);
		this.name = 'PdfRenderError';
		this.code = code;
	}
}

function metadata(value) {
	const text = typeof value === 'string' ? value.trim() : '';
	return text && [...text].length <= 200 ? text : null;
}

// PDF.js draws nothing for an image it cannot decode and only warns, so look for that.
// Asking for the operators decodes the images again, so their data has to be awaited.
async function imageMissing(page) {
	const { fnArray, argsArray } = await page.getOperatorList({ annotationMode: pdfjs.AnnotationMode.DISABLE });
	const images = fnArray.flatMap((operator, index) => {
		if (operator !== pdfjs.OPS.paintImageXObject && operator !== pdfjs.OPS.paintImageXObjectRepeat) {
			return [];
		}
		const id = argsArray[index][0];
		const store = id.startsWith('g_') ? page.commonObjs : page.objs;
		return [new Promise((resolve) => store.get(id, (data) => resolve(!data)))];
	});
	return (await Promise.all(images)).includes(true);
}

/**
 * @param {Blob} file
 * @return {Promise<{pageCount: number, title: ?string, author: ?string, renderPage: function(number, number=): Promise<Blob>, close: function(): Promise<void>}>}
 */
export async function openPdf(file) {
	if (!(file instanceof Blob) || file.size > MAX_BYTES || (await file.slice(0, 5).text()) !== '%PDF-') {
		throw new PdfRenderError('invalid_pdf');
	}
	const task = pdfjs.getDocument({
		data: new Uint8Array(await file.arrayBuffer()),
		standardFontDataUrl: new URL('standard_fonts/', assets).href,
		cMapUrl: new URL('cmaps/', assets).href,
		cMapPacked: true,
		wasmUrl: new URL('wasm/', assets).href,
		// WebAssembly and eval would need a weaker Content Security Policy.
		useWasm: false,
		isEvalSupported: false,
		enableXfa: false,
		// Missing fonts come from the bundled set, so every computer renders the same.
		useSystemFonts: false,
		verbosity: pdfjs.VerbosityLevel.ERRORS,
	});
	let document_;
	let info;
	try {
		document_ = await task.promise;
		info = (await document_.getMetadata()).info;
	} catch (error) {
		await task.destroy();
		throw new PdfRenderError(error?.name === 'PasswordException' ? 'protected_pdf' : 'invalid_pdf');
	}
	const refusal = info.EncryptFilterName ? 'protected_pdf' : document_.numPages > MAX_PAGES ? 'pdf_page_limit' : null;
	if (refusal) {
		await task.destroy();
		throw new PdfRenderError(refusal);
	}
	const pageCount = document_.numPages;
	return {
		pageCount,
		title: metadata(info.Title),
		author: metadata(info.Author),
		async renderPage(number, longerSide = LONGER_SIDE) {
			if (!Number.isInteger(number) || number < 1 || number > pageCount) {
				throw new PdfRenderError('invalid_selection');
			}
			const canvas = document.createElement('canvas');
			let page;
			try {
				page = await document_.getPage(number);
				const natural = page.getViewport({ scale: 1 });
				const viewport = page.getViewport({ scale: longerSide / Math.max(natural.width, natural.height) });
				canvas.width = Math.max(1, Math.round(viewport.width));
				canvas.height = Math.max(1, Math.round(viewport.height));
				// Annotations stay hidden, as with the server renderer.
				await page.render({ canvas, viewport, annotationMode: pdfjs.AnnotationMode.DISABLE }).promise;
				if (await imageMissing(page)) {
					throw new PdfRenderError('pdf_processing_failed');
				}
				const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.92));
				if (!blob) {
					throw new PdfRenderError('pdf_processing_failed');
				}
				return blob;
			} catch (error) {
				throw error instanceof PdfRenderError ? error : new PdfRenderError('pdf_processing_failed');
			} finally {
				page?.cleanup();
				canvas.width = 0;
				canvas.height = 0;
			}
		},
		close: () => task.destroy(),
	};
}
