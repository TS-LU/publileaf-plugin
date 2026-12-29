/* global FormData, URLSearchParams, fetch */
(function () {
	'use strict';

	document.querySelectorAll('form[data-publileaf-sample-stage]').forEach(function (form) {
		var busy = false;
		var complete = false;
		var status = document.createElement('p');
		status.setAttribute('role', 'status');
		status.setAttribute('aria-live', 'polite');
		status.dataset.sampleStatus = '';
		form.appendChild(status);

		form.addEventListener('submit', async function (event) {
			if (busy) {
				event.preventDefault();
				return;
			}
			if (complete) {
				complete = false;
				return;
			}
			if (event.defaultPrevented) {
				return;
			}
			var submitter = event.submitter;
			if (submitter && submitter.name === 'publileaf_do' && submitter.value === 'skip') {
				return;
			}
			var fields = new FormData(form);
			var assistant = fields.has('publileaf_book');
			var positions = assistant ? fields.getAll('publileaf_sections[]').join(',') : fields.get('units');
			if (assistant && !positions && submitter && submitter.name === 'publileaf_later') {
				return;
			}
			event.preventDefault();
			busy = true;
			form.setAttribute('aria-busy', 'true');
			var disabled = Array.from(form.elements).filter(function (field) { return !field.disabled; });
			disabled.forEach(function (field) { field.disabled = true; });
			var progress = function (done, total) {
				status.textContent = form.dataset.sampleProgress.replace('%1$d', done).replace('%2$d', total);
			};
			progress(0, assistant ? fields.getAll('publileaf_sections[]').length : '…');
			var parameters = new URLSearchParams({
				action: 'publileaf_generate_sample_stage',
				_wpnonce: form.dataset.sampleNonce,
				book_id: fields.get(assistant ? 'publileaf_book' : 'book_id'),
				edition: fields.get(assistant ? 'publileaf_edition' : 'edition'),
				positions: positions || '',
			});
			try {
				var finished = false;
				while (!finished) {
					var response = await fetch(form.dataset.publileafSampleStage, {
						method: 'POST', credentials: 'same-origin', body: parameters,
					});
					var result = await response.json();
					if (!response.ok || !result.success) {
						throw new Error(result.data && result.data.message || form.dataset.sampleFailed);
					}
					progress(result.data.done, result.data.total);
					finished = result.data.finished;
				}
				complete = true;
			} catch (error) {
				status.textContent = error.message || form.dataset.sampleFailed;
			} finally {
				disabled.forEach(function (field) { field.disabled = false; });
				busy = false;
				form.removeAttribute('aria-busy');
			}
			if (complete) {
				// The regular handler verifies the completed selection and preserves its navigation.
				form.requestSubmit(submitter || undefined);
			}
		});
	});
}());
