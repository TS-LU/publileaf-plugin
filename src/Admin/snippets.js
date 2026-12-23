(function () {
	'use strict';

	// A list has one column, so it is not asked how many.
	const view = document.getElementById('publileaf-template-view');
	const columns = document.getElementById('publileaf-template-columns');
	if (view && columns) {
		const offerColumns = () => {
			columns.closest('p').hidden = 'list' === view.value;
		};
		view.addEventListener('change', offerColumns);
		offerColumns();
	}

	const copy = document.getElementById('publileaf-copy-shortcode');
	if (!copy) {
		return;
	}
	const input = document.getElementById('publileaf-template-shortcode');
	const status = document.getElementById('publileaf-copy-status');
	copy.parentElement.hidden = false;
	copy.addEventListener('click', async () => {
		try {
			await navigator.clipboard.writeText(input.value);
			status.textContent = status.dataset.copied;
		} catch {
			input.focus();
			input.select();
			status.textContent = status.dataset.fallback;
		}
	});
})();
