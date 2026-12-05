// The editor half of components in Markdown (SpacePress\Content\Blocks): every component block is
// edited on its own live preview. The server renders the component with its props marked
// (Blocks::mark); spInline.annotate (inline.js) turns the marks into `data-sp-edit*` attributes,
// and a click on one edits that prop in place:
// - text: typed straight into the element that shows it, keeping the component's styles;
// - a picture: picked from the Media Library;
// - a link: its label typed in place, its URL in a popover;
// - a list item: moved, duplicated or removed from a popover, with "Add" after the last one.
// Choices and switches are in the block toolbar, and every prop, nested ones too, is a field in the
// sidebar: the fallback for props the preview doesn't show. A component that takes `children` holds
// inner blocks, edited where it places them. No build step: it uses the editor's own globals.
(function (wp, inline) {
	const { registerBlockType, getBlockType } = wp.blocks;
	const { createElement: el, Fragment, useEffect, useLayoutEffect, useRef, useState, createPortal } = wp.element;
	const { BlockControls, InnerBlocks, InspectorControls, MediaUpload, MediaUploadCheck, useBlockProps } = wp.blockEditor;
	const { BaseControl, Button, PanelBody, Popover, SelectControl, Spinner, TextControl, ToggleControl, ToolbarButton, ToolbarDropdownMenu, ToolbarGroup } = wp.components;
	const { select } = wp.data;
	const { __ } = wp.i18n;

	// ------------------------------------------------------------------ sidebar fields

	/**
	 * A sidebar field. `required`: the field is required inside its object, so clearing it stores its
	 * empty value (`""`, `0`) and the object keeps every field the component needs.
	 */
	function control(f, value, onChange, key, required) {
		const label = f.label || key;
		const empty = required ? inline.empty(f) : undefined;
		switch (f.kind) {
			case 'choice': {
				const options = [{ label: '', value: '' }].concat((f.options || []).map((v) => ({ label: v, value: v })));
				return el(SelectControl, { key, label, value: value ?? '', options, onChange: (v) => onChange(v === '' ? empty : v) });
			}
			case 'boolean':
				return el(ToggleControl, { key, label, checked: !!value, onChange: (v) => onChange(v) });
			case 'number':
				return el(TextControl, { key, label, type: 'number', value: value ?? '', onChange: (v) => onChange(v === '' ? empty : Number(v)) });
			case 'media':
				return el(
					BaseControl,
					{ key, label, id: 'sp-' + key },
					value ? el('img', { src: value, alt: '', style: { display: 'block', maxWidth: '100%', maxHeight: 120, marginBottom: 8 } }) : null,
					el(MediaUploadCheck, null, el(MediaUpload, { allowedTypes: ['image'], onSelect: (media) => onChange(media.url), render: ({ open }) => el(Button, { variant: 'secondary', onClick: open }, value ? __('Replace') : __('Choose image')) })),
					el(TextControl, { label: __('URL'), hideLabelFromVision: true, value: value ?? '', onChange: (v) => onChange(v === '' ? empty : v) })
				);
			case 'object':
				return el(
					'fieldset',
					{ key, className: 'sp-field-object', style: { border: '1px solid #ddd', padding: 8, marginBottom: 12 } },
					el('legend', null, label),
					Object.entries(f.fields || {}).map(([k, inner]) => control(inner, (value || {})[k], (v) => onChange(inline.set(value || {}, k, v)), k, (f.required || []).includes(k)))
				);
			case 'list': {
				const items = Array.isArray(value) ? value : [];
				return el(
					BaseControl,
					{ key, label, id: 'sp-' + key },
					items.map((item, i) =>
						el(
							'div',
							{ key: i, className: 'sp-field-item', style: { borderLeft: '2px solid #ddd', paddingLeft: 8, marginBottom: 8 } },
							control(f.item, item, (v) => onChange(inline.set(items, String(i), v)), label + ' ' + (i + 1)),
							el(
								'div',
								null,
								el(Button, { size: 'small', icon: 'arrow-up-alt2', label: __('Move up'), disabled: i === 0, onClick: () => onChange(inline.move(items, i, -1)) }),
								el(Button, { size: 'small', icon: 'arrow-down-alt2', label: __('Move down'), disabled: i === items.length - 1, onClick: () => onChange(inline.move(items, i, 1)) }),
								el(Button, { size: 'small', icon: 'trash', label: __('Remove'), isDestructive: true, onClick: () => onChange(inline.remove(items, i)) })
							)
						)
					),
					el(Button, { variant: 'secondary', icon: 'plus', onClick: () => onChange(inline.add(items, inline.empty(f.item))) }, __('Add'))
				);
			}
			default:
				return el(TextControl, { key, label, type: f.kind === 'url' ? 'url' : 'text', value: value ?? '', onChange: (v) => onChange(v === '' ? empty : v) });
		}
	}

	// ------------------------------------------------------------------ the preview

	/** The rendered, marked preview of a block, refetched (debounced) when its attributes change. */
	function usePreview(name, attributes, paused) {
		const [state, setState] = useState({ html: null, error: null });
		const key = JSON.stringify(attributes);
		useEffect(() => {
			if (paused) {
				return undefined;
			}
			let live = true;
			const timer = setTimeout(() => {
				const postId = select('core/editor') && select('core/editor').getCurrentPostId ? select('core/editor').getCurrentPostId() : undefined;
				wp.apiFetch({
					path: wp.url.addQueryArgs('/wp/v2/block-renderer/' + name, { context: 'edit', spEdit: 1, post_id: postId }),
					method: 'POST',
					data: { attributes },
				}).then(
					(r) => live && setState({ html: r.rendered, error: null }),
					(e) => live && setState((s) => ({ html: s.html, error: e.message || String(e) }))
				);
			}, state.html === null ? 0 : 300);
			return () => {
				live = false;
				clearTimeout(timer);
			};
		}, [name, key, paused]);
		return state;
	}

	function edit(name, spec) {
		const fields = spec.fields || {};
		return function Edit({ attributes, setAttributes, isSelected }) {
			const blockProps = useBlockProps({ className: 'sp-inline-block' });
			const container = useRef(null);
			const [editing, setEditing] = useState(null);
			const [link, setLink] = useState(null);
			const [item, setItem] = useState(null);
			const [slot, setSlot] = useState(null);
			const media = useRef({ open: null, path: null });
			const preview = usePreview(name, attributes, editing !== null);

			// Edits that finish later (typing, a picked image) apply to the attributes as they are then.
			const latest = useRef(attributes);
			latest.current = attributes;
			const update = (path, value) =>
				setAttributes(inline.change(latest.current, path, value === '' || value === undefined ? (inline.cleared(fields, path) ?? value) : value));

			// The preview's HTML is placed by hand, so React never re-renders over a prop being typed.
			useLayoutEffect(() => {
				const node = container.current;
				if (!node || preview.html === null) {
					return;
				}
				// Annotated in an inert template first, so no marked URL is ever fetched.
				const template = node.ownerDocument.createElement('template');
				template.innerHTML = preview.html;
				inline.annotate(template.content, fields, latest.current);
				node.replaceChildren(template.content);
				for (const target of node.querySelectorAll('[data-sp-edit]')) {
					target.setAttribute('tabindex', '0');
					target.setAttribute('role', 'textbox');
					target.setAttribute('aria-label', (inline.field(fields, target.getAttribute('data-sp-edit')) || {}).label || '');
				}
				setSlot(node.querySelector('[data-sp-children]'));
				setItem((current) => (current && node.querySelector('[data-sp-edit-item="' + current.path + '"]') ? { path: current.path, anchor: node.querySelector('[data-sp-edit-item="' + current.path + '"]') } : null));
				setLink((current) => (current && node.querySelector('[data-sp-edit-url="' + current.path + '"]') ? { path: current.path, anchor: node.querySelector('[data-sp-edit-url="' + current.path + '"]') } : null));
			}, [preview.html]);

			function startText(target) {
				const path = target.getAttribute('data-sp-edit');
				if (target.isContentEditable) {
					return;
				}
				target.setAttribute('contenteditable', 'plaintext-only');
				if (target.contentEditable !== 'plaintext-only') {
					target.setAttribute('contenteditable', 'true');
				}
				setEditing(path);
				target.focus();
				// Only typing changes the prop: focusing and leaving it stores nothing, so a preview
				// that shows the text differently from the stored value can never overwrite it.
				// Once typed, every change is stored, typing back to the start included.
				const start = target.textContent;
				let typedOnce = false;
				const end = () => {
					target.removeEventListener('blur', end);
					target.removeEventListener('input', typed);
					target.removeEventListener('keydown', key);
					target.removeAttribute('contenteditable');
					if (typedOnce || target.textContent !== start) {
						update(path, target.textContent);
					}
					setEditing(null);
				};
				const typed = () => {
					if (typedOnce || target.textContent !== start) {
						typedOnce = true;
						update(path, target.textContent);
					}
				};
				const key = (event) => {
					// One prop is one line of text: Enter and Escape finish the edit.
					if (event.key === 'Enter' || event.key === 'Escape') {
						event.preventDefault();
						target.blur();
					}
				};
				target.addEventListener('blur', end);
				target.addEventListener('input', typed);
				target.addEventListener('keydown', key);
			}

			function onClick(event) {
				const target = event.target;
				if (!target || !target.closest) {
					return;
				}
				const anchor = target.closest('a, [data-sp-edit-url]');
				if (anchor) {
					// A link in the editor never navigates.
					event.preventDefault();
				}
				const owner = target.closest('[data-sp-edit-item]');
				setItem(owner ? { path: owner.getAttribute('data-sp-edit-item'), anchor: owner } : null);
				const url = target.closest('[data-sp-edit-url]');
				setLink(url ? { path: url.getAttribute('data-sp-edit-url'), anchor: url } : null);
				const picture = target.closest('[data-sp-edit-media]');
				if (picture && media.current.open) {
					media.current.path = picture.getAttribute('data-sp-edit-media');
					media.current.open();
					return;
				}
				const text = target.closest('[data-sp-edit]');
				if (text) {
					startText(text);
				}
			}

			function onKeyDown(event) {
				if (event.key === 'Enter' && event.target.matches && event.target.matches('[data-sp-edit]') && !event.target.isContentEditable) {
					event.preventDefault();
					startText(event.target);
				}
			}

			const listPath = item && item.path.slice(0, item.path.lastIndexOf('.'));
			const index = item ? Number(item.path.slice(item.path.lastIndexOf('.') + 1)) : -1;
			const list = item ? inline.get(attributes, listPath) || [] : [];
			const listField = item ? inline.field(fields, listPath) : null;
			const setList = (next) => {
				update(listPath, next);
				setItem(null);
			};

			const toolbar = Object.entries(fields)
				.filter(([, f]) => f.kind === 'choice' || f.kind === 'boolean')
				.map(([key, f]) =>
					f.kind === 'boolean'
						? el(ToolbarButton, { key, label: f.label, isPressed: !!attributes[key], onClick: () => update(key, !attributes[key]) }, f.label)
						: el(ToolbarDropdownMenu, {
								key,
								icon: null,
								text: (f.label || key) + (attributes[key] ? ': ' + attributes[key] : ''),
								label: f.label || key,
								controls: (spec.required.includes(key) ? [] : ['']).concat(f.options || []).map((option) => ({
									title: option === '' ? __('Not set') : option,
									isActive: (attributes[key] ?? '') === option,
									onClick: () => update(key, option === '' ? undefined : option),
								})),
							})
				);

			return el(
				Fragment,
				null,
				toolbar.length > 0 ? el(BlockControls, null, el(ToolbarGroup, null, toolbar)) : null,
				el(InspectorControls, null, el(PanelBody, { title: spec.tag }, Object.entries(fields).map(([key, f]) => control(f, attributes[key], (v) => setAttributes({ [key]: v }), key)))),
				el(MediaUploadCheck, null, el(MediaUpload, {
					allowedTypes: ['image'],
					// A picked image fills the prop and, when there is one and it is empty, its alt text.
					onSelect: (picked) => {
						const path = media.current.path;
						let next = Object.assign({}, latest.current, inline.change(latest.current, path, picked.url));
						const altPath = inline.alt(fields, path);
						if (altPath && picked.alt && !inline.get(latest.current, altPath)) {
							next = Object.assign(next, inline.change(next, altPath, picked.alt));
						}
						setAttributes(next);
					},
					render: ({ open }) => {
						media.current.open = open;
						return null;
					},
				})),
				el(
					'div',
					blockProps,
					el('div', { ref: container, className: 'sp-inline-preview', onClick, onKeyDown }),
					preview.html === null ? el(Spinner) : null,
					preview.error ? el('p', { className: 'sp-inline-error', role: 'alert' }, preview.error) : null,
					spec.children ? (slot ? createPortal(el(InnerBlocks), slot) : preview.html === null ? null : el(InnerBlocks)) : null
				),
				isSelected && link && link.anchor && link.anchor.isConnected
					? el(
							Popover,
							{ anchor: link.anchor, placement: 'bottom-start', onClose: () => setLink(null), focusOnMount: false, className: 'sp-inline-link' },
							el('div', { style: { padding: 8, minWidth: 260 } }, el(TextControl, { label: __('Link'), type: 'url', value: inline.get(attributes, link.path) ?? '', onChange: (v) => update(link.path, v) }))
						)
					: null,
				isSelected && item && item.anchor && item.anchor.isConnected && listField
					? el(
							Popover,
							{ anchor: item.anchor, placement: 'top-end', onClose: () => setItem(null), focusOnMount: false, className: 'sp-inline-item' },
							el(
								'div',
								{ style: { display: 'flex' } },
								el(Button, { icon: 'arrow-up-alt2', label: __('Move up'), disabled: index === 0, onClick: () => setList(inline.move(list, index, -1)) }),
								el(Button, { icon: 'arrow-down-alt2', label: __('Move down'), disabled: index === list.length - 1, onClick: () => setList(inline.move(list, index, 1)) }),
								el(Button, { icon: 'admin-page', label: __('Duplicate'), onClick: () => setList(inline.add(list, JSON.parse(JSON.stringify(list[index] ?? null)), index)) }),
								el(Button, { icon: 'plus', label: __('Add after'), onClick: () => setList(inline.add(list, inline.empty(listField.item), index)) }),
								el(Button, { icon: 'trash', label: __('Remove'), isDestructive: true, onClick: () => setList(inline.remove(list, index)) })
							)
						)
					: null
			);
		};
	}

	function reactEdit(name, spec) {
		const fields = spec.fields || {};
		const fallbackEdit = edit(name, spec);
		return function ReactIslandEdit(props) {
			const { attributes, setAttributes } = props;
			const blockProps = useBlockProps({ className: 'sp-react-island-block' });
			const container = useRef(null);
			const mounted = useRef(null);
			const [slot, setSlot] = useState(null);
			const [ready, setReady] = useState(() => !!(window.spReactBlocks && window.spReactBlocks[name]));

			useEffect(() => {
				if (ready) {
					return undefined;
				}
				const onReady = (event) => {
					if (!event.detail || event.detail.name === name) {
						if (window.spReactBlocks && window.spReactBlocks[name]) {
							setReady(true);
						}
					}
				};
				window.addEventListener('sp:react-block-ready', onReady);
				return () => window.removeEventListener('sp:react-block-ready', onReady);
			}, [ready]);

			useLayoutEffect(() => {
				const adapter = window.spReactBlocks && window.spReactBlocks[name];
				const node = container.current;
				if (!ready || !adapter || !node) {
					return undefined;
				}
				const onSlot = spec.children ? (el) => setSlot(el) : undefined;
				const instance = adapter.mount(node, attributes, !!spec.children, onSlot);
				mounted.current = instance;
				return () => {
					mounted.current = null;
					instance.unmount();
					if (spec.children) {
						setSlot(null);
					}
				};
			}, [ready]);

			useLayoutEffect(() => {
				if (mounted.current) {
					mounted.current.update(attributes);
				}
			}, [JSON.stringify(attributes)]);

			if (!ready) {
				return el(fallbackEdit, props);
			}

			const toolbar = Object.entries(fields)
				.filter(([, f]) => f.kind === 'choice' || f.kind === 'boolean')
				.map(([key, f]) =>
					f.kind === 'boolean'
						? el(ToolbarButton, { key, label: f.label, isPressed: !!attributes[key], onClick: () => setAttributes({ [key]: !attributes[key] }) }, f.label)
						: el(ToolbarDropdownMenu, {
								key,
								icon: null,
								text: (f.label || key) + (attributes[key] ? ': ' + attributes[key] : ''),
								label: f.label || key,
								controls: (spec.required.includes(key) ? [] : ['']).concat(f.options || []).map((option) => ({
									title: option === '' ? __('Not set') : option,
									isActive: (attributes[key] ?? '') === option,
									onClick: () => setAttributes({ [key]: option === '' ? undefined : option }),
								})),
							})
				);

			return el(
				Fragment,
				null,
				toolbar.length > 0 ? el(BlockControls, null, el(ToolbarGroup, null, toolbar)) : null,
				el(InspectorControls, null, el(PanelBody, { title: spec.tag }, Object.entries(fields).map(([key, f]) => control(f, attributes[key], (v) => setAttributes({ [key]: v }), key)))),
				el(
					'div',
					blockProps,
					el('div', { ref: container, className: 'sp-react-island-canvas' }),
					spec.children ? (slot ? createPortal(el(InnerBlocks), slot) : null) : null
				)
			);
		};
	}

	function reactSave(name, spec) {
		return function ReactIslandSave({ attributes }) {
			const blockProps = useBlockProps.save();
			const propsJson = JSON.stringify(attributes || {});
			if (spec.children) {
				return el(
					'div',
					Object.assign({}, blockProps, {
						'data-sp-react-island': spec.reactIsland,
						'data-sp-props': propsJson,
						'data-sp-has-children': '1',
					}),
					el('sp-slot', { style: { display: 'contents' } }, el(InnerBlocks.Content))
				);
			}
			const adapter = window.spReactBlocks && window.spReactBlocks[name];
			if (adapter && typeof adapter.renderHtml === 'function') {
				try {
					const ssrHtml = adapter.renderHtml(attributes || {}, false);
					return el(
						'div',
						Object.assign({}, blockProps, {
							'data-sp-react-island': spec.reactIsland,
							'data-sp-props': propsJson,
							'data-sp-ssr': '1',
						}),
						el(wp.element.RawHTML, null, ssrHtml)
					);
				} catch {
					// Fall back to dynamic render if editor renderHtml fails.
				}
			}
			return null;
		};
	}

	for (const [name, spec] of Object.entries(window.spContentBlocks || {})) {
		if (getBlockType(name)) {
			continue;
		}
		registerBlockType(name, {
			apiVersion: 3,
			title: spec.tag,
			category: 'design',
			attributes: spec.attributes,
			edit: spec.reactIsland ? reactEdit(name, spec) : edit(name, spec),
			// Tier 3 React island blocks serialize static SSR HTML on save() for frontend hydrateRoot();
			// Server TSX dynamic blocks render on the server and save only inner blocks.
			save: spec.reactIsland ? reactSave(name, spec) : () => (spec.children ? el(InnerBlocks.Content) : null),
		});
	}
})(window.wp, window.spInline);
