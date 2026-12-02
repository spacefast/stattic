// Inline editing of component blocks on their own preview (SpacePress\Content\Blocks::mark): the
// server renders the component with each text, media and link prop carrying its path in invisible
// characters; annotate() finds the elements that show them, marks them with `data-sp-edit*`
// attributes, and removes every invisible mark, so the preview looks as the page will. The rest is
// the attribute plumbing blocks.js edits with: reading and writing a prop by path, list items, and
// the empty value of a new item. No build step and no WordPress globals, so tests load it in Node.
(function (root, factory) {
	const api = factory();
	if (typeof module === 'object' && module.exports) {
		module.exports = api;
	} else {
		root.spInline = api;
	}
})(typeof self !== 'undefined' ? self : this, function () {
	const START = '⁣';
	const TEXT = '⁢';
	const END = '⁤';
	const DIGITS = ['​', '‌', '‍', '⁠'];
	const MARK = new RegExp(START + '([' + DIGITS.join('') + ']*)(' + TEXT + ')?', 'g');
	const STRAY = new RegExp(START + '[' + DIGITS.join('') + ']*' + TEXT + '?|' + END, 'g');

	/** `title` → its mark, as Blocks::mark writes it: two bits at a time of each UTF-8 byte. */
	function code(path) {
		let out = '';
		for (const byte of new TextEncoder().encode(path)) {
			for (let shift = 6; shift >= 0; shift -= 2) {
				out += DIGITS[(byte >> shift) & 3];
			}
		}
		return out;
	}

	/** A mark's path: four digits per byte, the bytes UTF-8, as Blocks::mark encodes them. */
	function decode(digits) {
		const bytes = [];
		for (let i = 0; i + 4 <= digits.length; i += 4) {
			let byte = 0;
			for (let j = 0; j < 4; j++) {
				byte = (byte << 2) | DIGITS.indexOf(digits[i + j]);
			}
			bytes.push(byte);
		}
		return new TextDecoder().decode(new Uint8Array(bytes));
	}

	/** A text prop as the marked preview holds it; `url` marks a media or link prop instead. */
	function mark(path, value, url) {
		return url ? value + START + code(path) + END : START + code(path) + TEXT + value + END;
	}

	/**
	 * A string's marks, in order: text marks as `{ path, text, start, end }` (the text between them
	 * unmarked), URL marks as `{ path, url: true }`; and the string with every mark removed.
	 */
	function parse(value) {
		const marks = [];
		let clean = '';
		let at = 0;
		MARK.lastIndex = 0;
		for (let m; (m = MARK.exec(value)); ) {
			clean += value.slice(at, m.index);
			const path = decode(m[1]);
			if (m[2]) {
				const end = value.indexOf(END, MARK.lastIndex);
				const raw = value.slice(MARK.lastIndex, end === -1 ? undefined : end);
				const text = raw.replace(STRAY, '');
				// `whole`: the text ends in this string and holds no other mark, so it is all of the prop.
				marks.push({ path, text, start: clean.length, end: clean.length + text.length, whole: end !== -1 && text === raw });
				clean += text;
				at = end === -1 ? value.length : end + 1;
			} else {
				marks.push({ path, url: true });
				at = value[MARK.lastIndex] === END ? MARK.lastIndex + 1 : MARK.lastIndex;
			}
			MARK.lastIndex = at;
		}
		return { marks, clean: clean + value.slice(at).replace(STRAY, '') };
	}

	const MEDIA_ATTRIBUTES = ['src', 'srcset', 'poster', 'style'];

	/**
	 * Marks the elements of a rendered preview that show a prop, and removes the marks:
	 * - text: `data-sp-edit="title"` on the element whose text it is, or a `<span>` around it when
	 *   it shares its text node;
	 * - a picture: `data-sp-edit-media="image"` on the element whose `src` (or background) it is;
	 * - a link: `data-sp-edit-url="ctaHref"` on the element whose `href` it is, and, with its label,
	 *   `data-sp-edit-link="ctaLabel|ctaHref"`;
	 * - a list item: `data-sp-edit-item="tiers.0"` on the largest element that shows only that item,
	 *   and `data-sp-edit-list="tiers"` on the element that holds the items.
	 * `fields` are the block's fields (Rust `content_blocks::Block::fields`), for which paths are lists.
	 * With `stored` (the block's attributes), text is editable in place only where the preview shows the stored value as it
	 * is: a component that shortens or transforms it (`title.slice(0, 40)`, `toUpperCase()`) leaves that
	 * prop to the sidebar, so typing never stores the shown text over the real one.
	 */
	function annotate(container, fields, stored) {
		const shows = (m) => m.whole && (stored === undefined || String(get(stored, m.path) ?? '') === m.text);
		const doc = container.ownerDocument;
		const marked = [];
		(function walk(node) {
			for (const child of Array.from(node.childNodes)) {
				if (child.nodeType === 3) {
					text(child);
				} else if (child.nodeType === 1) {
					attributes(child);
					walk(child);
				}
			}
		})(container);

		function text(node) {
			const { marks, clean } = parse(node.nodeValue);
			if (marks.length === 0) {
				if (clean !== node.nodeValue) {
					node.nodeValue = clean;
				}
				return;
			}
			const parent = node.parentNode;
			const texts = marks.filter((m) => !m.url && shows(m));
			if (texts.length === 0) {
				node.nodeValue = clean;
				return;
			}
			const alone = texts.length === 1 && parent.childNodes.length === 1 && parent !== container && clean.trim() === texts[0].text.trim();
			if (alone) {
				node.nodeValue = clean;
				parent.setAttribute('data-sp-edit', texts[0].path);
				marked.push([parent, texts[0].path]);
				return;
			}
			const fragment = doc.createDocumentFragment();
			let at = 0;
			for (const m of texts) {
				fragment.appendChild(doc.createTextNode(clean.slice(at, m.start)));
				const span = doc.createElement('span');
				span.setAttribute('data-sp-edit', m.path);
				span.textContent = m.text;
				fragment.appendChild(span);
				marked.push([span, m.path]);
				at = m.end;
			}
			fragment.appendChild(doc.createTextNode(clean.slice(at)));
			parent.replaceChild(fragment, node);
		}

		function attributes(element) {
			for (const { name, value } of Array.from(element.attributes)) {
				if (value.indexOf(START) === -1 && value.indexOf(END) === -1) {
					continue;
				}
				const { marks, clean } = parse(value);
				element.setAttribute(name, clean);
				for (const m of marks.filter((m) => m.url)) {
					const kind = name === 'href' ? 'data-sp-edit-url' : MEDIA_ATTRIBUTES.includes(name) ? 'data-sp-edit-media' : null;
					if (kind) {
						element.setAttribute(kind, m.path);
						marked.push([element, m.path]);
					}
				}
			}
		}

		// A link and its label: the label marks the link itself or the one element inside it.
		for (const link of container.querySelectorAll('[data-sp-edit-url]')) {
			const label = link.hasAttribute('data-sp-edit') ? link : link.querySelectorAll('[data-sp-edit]').length === 1 ? link.querySelector('[data-sp-edit]') : null;
			if (label) {
				link.setAttribute('data-sp-edit-link', label.getAttribute('data-sp-edit') + '|' + link.getAttribute('data-sp-edit-url'));
			}
		}

		items(container, fields, marked);
	}

	/** The list paths a prop path sits in: `tiers.0.features.1` → `[["tiers", 0], ["tiers.0.features", 1]]`. */
	function lists(path, fields) {
		const out = [];
		const segments = path.split('.');
		let field = { kind: 'object', fields };
		for (let i = 0; i < segments.length && field; i++) {
			if (field.kind === 'list') {
				out.push([segments.slice(0, i).join('.'), Number(segments[i])]);
				field = field.item;
			} else if (field.kind === 'object') {
				field = (field.fields || {})[segments[i]];
			} else {
				break;
			}
		}
		return out;
	}

	function items(container, fields, marked) {
		const groups = new Map();
		for (const [element, path] of marked) {
			for (const [list, index] of lists(path, fields)) {
				if (!groups.has(list)) {
					groups.set(list, new Map());
				}
				const group = groups.get(list);
				group.set(index, (group.get(index) || []).concat([element]));
			}
		}
		const owner = (element) => marked.filter(([e]) => element === e || element.contains(e)).map(([, path]) => path);
		for (const [list, group] of groups) {
			const roots = [];
			for (const [index, elements] of group) {
				const prefix = list + '.' + index;
				const mine = (path) => path === prefix || path.startsWith(prefix + '.');
				let node = elements.reduce(common);
				while (node.parentNode && node.parentNode !== container && owner(node.parentNode).every(mine)) {
					node = node.parentNode;
				}
				if (node === container || !owner(node).every(mine)) {
					continue;
				}
				node.setAttribute('data-sp-edit-item', prefix);
				roots.push(node);
			}
			const parent = roots.length > 0 && roots.every((r) => r.parentNode === roots[0].parentNode) ? roots[0].parentNode : null;
			if (parent && parent !== container) {
				parent.setAttribute('data-sp-edit-list', list);
			}
		}
	}

	function common(a, b) {
		let node = a;
		while (node && !(node === b || node.contains(b))) {
			node = node.parentNode;
		}
		return node;
	}

	// ------------------------------------------------------------------ attributes by path

	function split(path) {
		return path === '' ? [] : path.split('.').map((s) => (/^\d+$/.test(s) ? Number(s) : s));
	}

	/** The value at `tiers.0.name`, or undefined. */
	function get(value, path) {
		return split(path).reduce((v, key) => (v == null ? undefined : v[key]), value);
	}

	/**
	 * A copy of `value` with `path` set to `next` (undefined removes it), each list and object on
	 * the way copied, so the editor sees a new attribute.
	 */
	function set(value, path, next) {
		const [key, ...rest] = split(path);
		if (key === undefined) {
			return next;
		}
		const copy = Array.isArray(value) ? value.slice() : Object.assign({}, value);
		const inner = rest.length === 0 ? next : set(copy[key] == null ? (typeof rest[0] === 'number' ? [] : {}) : copy[key], rest.join('.'), next);
		if (inner === undefined && !Array.isArray(copy)) {
			delete copy[key];
		} else {
			copy[key] = inner;
		}
		return copy;
	}

	/** The block attributes after one prop changes: `{ [top]: new value }` for `setAttributes`. */
	function change(attributes, path, next) {
		const [top, ...segments] = split(path);
		const rest = segments.join('.');
		const start = attributes[top] == null ? (typeof segments[0] === 'number' ? [] : {}) : attributes[top];
		// A cleared top-level text or choice is an unset prop, as the sidebar's fields store it.
		const value = rest === '' ? (next === '' ? undefined : next) : set(start, rest, next);
		return { [top]: value };
	}

	/** The field that describes `path`, or undefined. */
	function field(fields, path) {
		let f = { kind: 'object', fields };
		for (const key of split(path)) {
			if (!f) {
				return undefined;
			}
			f = f.kind === 'list' ? f.item : (f.fields || {})[key];
		}
		return f;
	}

	/** What a new list item starts as: an object with its required fields empty, or an empty text. */
	function empty(item) {
		switch (item && item.kind) {
			case 'object': {
				const out = {};
				for (const key of item.required || []) {
					out[key] = empty(item.fields[key]);
				}
				return out;
			}
			case 'list':
				return [];
			case 'number':
				return 0;
			case 'boolean':
				return false;
			case 'choice':
				return (item.options || [''])[0];
			default:
				return '';
		}
	}

	/**
	 * What a cleared prop becomes: a required field inside an object or list item keeps its empty
	 * value (`""`, `0`, …), so the stored object still has every field the component needs; anything
	 * else is unset.
	 */
	function cleared(fields, path) {
		const segments = split(path);
		const key = segments.pop();
		if (segments.length === 0) {
			return undefined;
		}
		const parent = field(fields, segments.join('.'));
		if (parent && parent.kind === 'object' && (parent.required || []).includes(String(key))) {
			return empty(parent.fields[key]);
		}
		return undefined;
	}

	/** List edits, each a new list: add (after `index`, or at the end), move by `by`, remove. */
	function add(list, item, index) {
		const out = (list || []).slice();
		out.splice(index === undefined ? out.length : index + 1, 0, item);
		return out;
	}

	function move(list, index, by) {
		const out = (list || []).slice();
		const to = index + by;
		if (to < 0 || to >= out.length) {
			return out;
		}
		const [item] = out.splice(index, 1);
		out.splice(to, 0, item);
		return out;
	}

	function remove(list, index) {
		const out = (list || []).slice();
		out.splice(index, 1);
		return out;
	}

	/** The alt-text path that goes with a picture's: `image.url` → `image.alt`, `heroImage` → `heroImageAlt`. */
	function alt(fields, path) {
		const segments = split(path);
		const last = String(segments.pop());
		const sibling = /^(url|src)$/i.test(last) ? 'alt' : last + 'Alt';
		const candidate = segments.concat([sibling]).join('.');
		const f = field(fields, candidate);
		return f && f.kind === 'text' ? candidate : null;
	}

	/** Every invisible mark removed: what a visitor would see. */
	function strip(value) {
		return parse(value).clean;
	}

	return { mark, parse, strip, annotate, lists, get, set, change, field, empty, cleared, add, move, remove, alt };
});
