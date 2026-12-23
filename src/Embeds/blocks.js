/* global wp, publileafBlockOptions */
(function () {
	'use strict';

	const { createElement, useEffect, useState } = wp.element;
	const { Button, Disabled, Notice, PanelBody, Placeholder, SelectControl, Spinner, TextControl, ToggleControl } = wp.components;
	const { InspectorControls, useBlockProps } = wp.blockEditor;
	const { __ } = wp.i18n;
	const labels = {
		book: __('PubliLeaf Book', 'publileaf'),
		catalog: __('PubliLeaf Catalogue', 'publileaf'),
		sample: __('PubliLeaf Reading Sample', 'publileaf'),
		snippet: __('PubliLeaf Embed Template', 'publileaf'),
		chooseTemplate: __('Choose active template', 'publileaf'),
		noTemplate: __('No template selected', 'publileaf'),
		loadingTemplates: __('Loading active templates…', 'publileaf'),
		templateFailure: __('Active templates could not be loaded.', 'publileaf'),
		moreTemplates: __('More templates', 'publileaf'),
		editTemplate: __('Edit template settings', 'publileaf'),
		picker: __('Find an approved book by title', 'publileaf'),
		selectBook: __('Choose book', 'publileaf'),
		noBook: __('No book selected', 'publileaf'),
		loading: __('Loading approved titles…', 'publileaf'),
		failure: __('Approved titles could not be loaded.', 'publileaf'),
		emptyCatalogue: __('No approved books in the catalogue.', 'publileaf'),
		emptyEmbed: __('This book has no approved content for this block.', 'publileaf'),
		view: __('Layout', 'publileaf'),
		style: __('Style', 'publileaf'),
		columns: __('Maximum columns', 'publileaf'),
		showDescription: __('Show description', 'publileaf'),
		showSample: __('Show reading sample link', 'publileaf'),
	};
	const renderPackage = wp.serverSideRender;
	const ServerSideRender = renderPackage.ServerSideRender || renderPackage.default || renderPackage;

	function BookPicker({ bookId, onSelect }) {
		const [search, setSearch] = useState('');
		const [books, setBooks] = useState([]);
		const [busy, setBusy] = useState(true);
		const [failed, setFailed] = useState(false);

		useEffect(() => {
			let active = true;
			const controller = new AbortController();
			setBusy(true);
			setFailed(false);
			const timer = setTimeout(() => {
				const query = new URLSearchParams({ search, selected: String(bookId || 0) });
				wp.apiFetch({ path: '/publileaf/v1/approved-books?' + query, signal: controller.signal })
					.then((items) => {
						if (active) {
							setBooks(items);
						}
					})
					.catch(() => {
						if (active) {
							setBooks([]);
							setFailed(true);
						}
					})
					.finally(() => {
						if (active) {
							setBusy(false);
						}
					});
			}, 250);

			return () => {
				active = false;
				clearTimeout(timer);
				controller.abort();
			};
		}, [bookId, search]);

		return createElement(
			'div',
			null,
			createElement(TextControl, {
				label: labels.picker,
				value: search,
				onChange: setSearch,
			}),
			createElement(SelectControl, {
				label: labels.selectBook,
				value: bookId ? String(bookId) : '',
				options: [{ value: '', label: labels.noBook }].concat(
					books.map(({ id, title }) => ({ value: String(id), label: title })),
				),
				onChange: (value) => onSelect(value ? Number(value) : 0),
			}),
			busy && createElement('div', { role: 'status' }, createElement(Spinner), labels.loading),
			failed && createElement(Notice, { status: 'error', isDismissible: false }, labels.failure),
		);
	}

	function AppearanceControls({ type, attributes, setAttributes }) {
		const select = (name, label, options, fallback, order = Object.keys(options)) => createElement(SelectControl, {
			label,
			value: order.includes(attributes[name]) ? attributes[name] : fallback,
			options: order.map((value) => ({ value, label: options[value] })),
			onChange: (value) => setAttributes({ [name]: value }),
		});
		const toggle = (name) => createElement(ToggleControl, {
			label: labels[name],
			checked: attributes[name],
			onChange: (value) => setAttributes({ [name]: value }),
		});
		return createElement(
			InspectorControls,
			null,
			createElement(
				PanelBody,
				{ title: labels.style },
				select('view', labels.view, publileafBlockOptions[type], Object.keys(publileafBlockOptions[type])[0]),
				select('preset', labels.style, publileafBlockOptions.styles, 'theme'),
				type === 'catalog' && attributes.view !== 'list' &&
					select('columns', labels.columns, publileafBlockOptions.columns, 'auto', ['auto', '1', '2', '3', '4']),
				type !== 'sample' && toggle('showDescription'),
				type !== 'sample' && toggle('showSample'),
			),
		);
	}

	function register(type, icon) {
		const name = 'publileaf/' + type;
		const isCatalogue = type === 'catalog';
		const attributes = isCatalogue ? { columns: { type: 'string' } } : { bookId: { type: 'integer', default: 0 } };
		Object.assign(attributes, { view: { type: 'string' }, preset: { type: 'string' } });
		if (type !== 'sample') {
			Object.assign(attributes, {
				showDescription: { type: 'boolean', default: true },
				showSample: { type: 'boolean', default: true },
			});
		}
		wp.blocks.registerBlockType(name, {
			apiVersion: 3,
			title: labels[type],
			icon,
			category: 'widgets',
			supports: { html: false },
			attributes,
			edit({ attributes, setAttributes }) {
				const emptyMessage = isCatalogue ? labels.emptyCatalogue : labels.emptyEmbed;
				return createElement(
					'div',
					useBlockProps(),
					createElement(AppearanceControls, { type, attributes, setAttributes }),
					!isCatalogue && createElement(BookPicker, {
						bookId: attributes.bookId,
						onSelect: (bookId) => setAttributes({ bookId }),
					}),
					(isCatalogue || Boolean(attributes.bookId)) && createElement(
						Disabled,
						null,
						createElement(ServerSideRender, {
							block: name,
							attributes,
							EmptyResponsePlaceholder: () => createElement(Placeholder, { label: emptyMessage }),
						}),
					),
				);
			},
			save() {
				return null;
			},
		});
	}

	function SnippetPicker({ snippetId, onSelect }) {
		const [page, setPage] = useState(1);
		const [items, setItems] = useState([]);
		const [busy, setBusy] = useState(true);
		const [failed, setFailed] = useState(false);
		const [more, setMore] = useState(false);

		useEffect(() => {
			const controller = new AbortController();
			setBusy(true);
			setFailed(false);
			const query = new URLSearchParams({ page, selected: snippetId });
			wp.apiFetch({ path: '/publileaf/v1/active-snippets?' + query, signal: controller.signal })
				.then((result) => {
					if (!controller.signal.aborted) {
						setItems((previous) => {
							const combined = new Map((page === 1 ? [] : previous).map((item) => [item.id, item]));
							result.items.forEach((item) => combined.set(item.id, item));
							return Array.from(combined.values());
						});
						setMore(result.more);
					}
				})
				.catch(() => {
					if (!controller.signal.aborted) {
						setFailed(true);
					}
				})
				.finally(() => {
					if (!controller.signal.aborted) {
						setBusy(false);
					}
				});
			return () => controller.abort();
		}, [page, snippetId]);

		const selected = items.find((item) => item.id === snippetId);
		return createElement(
			'div',
			null,
			createElement(SelectControl, {
				label: labels.chooseTemplate,
				value: selected ? String(snippetId) : '',
				options: [{ value: '', label: labels.noTemplate }].concat(
					items.map(({ id, title, type }) => ({ value: String(id), label: title + ' (' + type + ')' })),
				),
				onChange: (value) => onSelect(value ? Number(value) : 0),
			}),
			busy && createElement('div', { role: 'status' }, createElement(Spinner), labels.loadingTemplates),
			failed && createElement(Notice, { status: 'error', isDismissible: false }, labels.templateFailure),
			more && createElement(Button, { variant: 'secondary', disabled: busy, onClick: () => setPage(page + 1) }, labels.moreTemplates),
			selected?.edit && createElement('p', null, createElement('a', { href: selected.edit }, labels.editTemplate)),
		);
	}

	register('book', 'book');
	register('catalog', 'index-card');
	register('sample', 'book-alt');
	wp.blocks.registerBlockType('publileaf/snippet', {
		apiVersion: 3,
		title: labels.snippet,
		icon: 'layout',
		category: 'widgets',
		supports: { html: false },
		attributes: { snippetId: { type: 'integer', default: 0 } },
		edit({ attributes, setAttributes }) {
			return createElement(
				'div',
				useBlockProps(),
				createElement(SnippetPicker, { snippetId: attributes.snippetId, onSelect: (snippetId) => setAttributes({ snippetId }) }),
				Boolean(attributes.snippetId) && createElement(
					Disabled,
					null,
					createElement(ServerSideRender, {
						block: 'publileaf/snippet',
						attributes,
						EmptyResponsePlaceholder: () => createElement(Placeholder, { label: labels.emptyEmbed }),
					}),
				),
			);
		},
		save() {
			return null;
		},
	});
})();
