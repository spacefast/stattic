// `<Live>` regions in the browser (targeted fragment patching). Each region carries its first
// answer (`data-sp-live-seed`: the URL it was asked for, its token and the kinds it read). The
// page's shared normalized `@spacepress/client` subscribes to each region with those kinds as its
// dependencies, so an SSE invalidation, `_sync` revision bump, or client mutation refreshes ONLY
// the affected region. Changed HTML is morphed directly into `[data-sp-live="<id>"]` in place —
// never cloning `document.documentElement` or running a full-document router navigation — while
// preserving hydrated `[data-wp-interactive]` island nodes and user-edited form inputs.
import { createClient, pageRead } from "@spacepress/client";

const PAGE_CLIENT = Symbol.for("sp/pageClient");

const client = (globalThis[PAGE_CLIENT] ??= createClient((() => {
  try {
    const nonce = JSON.parse(
      document.querySelector('script[type="application/json"][id="wp-script-module-data-@spacepress/client"]')?.textContent || "{}",
    ).nonce;
    return typeof nonce === "string" ? { nonce, wordpress: true } : {};
  } catch {
    return {};
  }
})()));

const html = new Map(); // region id -> last normalized HTML applied to the region
const islandSnapshots = new WeakMap(); // live interactive island root -> initial server-rendered data-wp-context
let islandEpoch = 0;

// Shared with client/router.js's form submit (the same object, whichever module runs first).
const forms = (globalThis[Symbol.for("sp/forms")] ??= {
  pending: 0,
  idle: Promise.resolve(),
  ticket: 0,
  last: 0,
  renders: 0,
  living: false,
  live: Promise.resolve(),
  navigations: 0,
});

function snapshotIslands(root, overwrite = false) {
  if (!root || typeof root.querySelectorAll !== "function") return;
  for (const el of root.querySelectorAll("[data-wp-interactive]")) {
    if (overwrite || !islandSnapshots.has(el)) {
      islandSnapshots.set(el, el.getAttribute("data-wp-context"));
    }
  }
}

function baseWpKey(el) {
  const raw = el.getAttribute("data-wp-key");
  if (!raw) return null;
  const cleaned = raw.replace(/(?:^|::)sp-live-\d+$/, "");
  return cleaned || null;
}

function islandIdentityKey(el, contextValue) {
  if (el.id) return `id:${el.id}`;
  const wpKey = baseWpKey(el);
  if (wpKey) return `wp:${wpKey}`;
  const ns = el.getAttribute("data-wp-interactive") ?? "";
  return `island:${el.tagName}:${ns}:${contextValue ?? ""}`;
}

/**
 * Inspect whether applying `incomingRoot` into `target` inserts a brand-new `[data-wp-interactive]`
 * island root or changes `data-wp-context` (or namespace) on an existing hydrated island root.
 * When false, targeted in-place DOM morphing handles the update with zero router overhead.
 */
export function needsIslandHydration(target, incomingRoot) {
  if (!target || !incomingRoot || typeof incomingRoot.querySelectorAll !== "function") return false;
  const incomingIslands = [...incomingRoot.querySelectorAll("[data-wp-interactive]")];
  if (incomingIslands.length === 0) return false;
  snapshotIslands(target);
  const existing = new Map();
  for (const el of target.querySelectorAll("[data-wp-interactive]")) {
    const ctx = islandSnapshots.has(el) ? islandSnapshots.get(el) : el.getAttribute("data-wp-context");
    const key = islandIdentityKey(el, ctx);
    const list = existing.get(key);
    const info = { ns: el.getAttribute("data-wp-interactive"), ctx, tagName: el.tagName };
    if (list) list.push(info);
    else existing.set(key, [info]);
  }
  for (const el of incomingIslands) {
    const nextCtx = el.getAttribute("data-wp-context");
    const nextNs = el.getAttribute("data-wp-interactive");
    const key = islandIdentityKey(el, nextCtx);
    const queue = existing.get(key);
    const match = queue && queue.length > 0 ? queue.shift() : null;
    if (!match) return true;
    if (match.tagName !== el.tagName || match.ns !== nextNs || match.ctx !== nextCtx) return true;
  }
  return false;
}

function nodeKey(node) {
  if (!node || node.nodeType !== 1) return null;
  if (node.id) return `id:${node.id}`;
  const liveId = node.getAttribute("data-sp-live");
  if (liveId) return `live:${liveId}`;
  const wpKey = baseWpKey(node);
  if (wpKey) return `wp:${wpKey}`;
  const interactive = node.getAttribute("data-wp-interactive");
  if (interactive) {
    const ctx = islandSnapshots.has(node) ? islandSnapshots.get(node) : node.getAttribute("data-wp-context");
    return `island:${node.tagName}:${interactive}:${ctx ?? ""}`;
  }
  return null;
}

function syncAttributes(current, incoming) {
  for (const attr of [...current.attributes]) {
    if (!incoming.hasAttribute(attr.name)) {
      // Preserve runtime-only markers like `data-sp-pending` when absent on server.
      if (attr.name === "data-sp-pending") continue;
      current.removeAttribute(attr.name);
    }
  }
  for (const attr of [...incoming.attributes]) {
    if (current.getAttribute(attr.name) !== attr.value) {
      current.setAttribute(attr.name, attr.value);
    }
  }
}

function morphElement(current, incoming) {
  // Hydrated Interactivity API island roots keep their live DOM node, signals, and context untouched
  // when the island namespace and initial SSR context are unchanged.
  if (
    current.hasAttribute("data-wp-interactive") &&
    current.getAttribute("data-wp-interactive") === incoming.getAttribute("data-wp-interactive")
  ) {
    const initialContext = islandSnapshots.has(current)
      ? islandSnapshots.get(current)
      : current.getAttribute("data-wp-context");
    const nextContext = incoming.getAttribute("data-wp-context");
    if (initialContext === nextContext) {
      return;
    }
    islandSnapshots.set(current, nextContext);
  }

  // Preserve user-typed text in <textarea> when the server rendered identical default content.
  if (current.tagName === "TEXTAREA" && incoming.tagName === "TEXTAREA") {
    const prevDefault = current.defaultValue;
    const nextDefault = incoming.textContent ?? "";
    syncAttributes(current, incoming);
    if (prevDefault !== nextDefault) {
      current.defaultValue = nextDefault;
      if (document.activeElement !== current) current.value = nextDefault;
    }
    return;
  }

  // Preserve user-typed text / checked state in <input> unless server changed default value/checked.
  if (current.tagName === "INPUT" && incoming.tagName === "INPUT") {
    const prevDefaultVal = current.getAttribute("value");
    const nextDefaultVal = incoming.getAttribute("value");
    const prevDefaultChecked = current.hasAttribute("checked");
    const nextDefaultChecked = incoming.hasAttribute("checked");
    syncAttributes(current, incoming);
    if (prevDefaultVal !== nextDefaultVal && nextDefaultVal !== null && document.activeElement !== current) {
      current.value = nextDefaultVal;
    }
    if (prevDefaultChecked !== nextDefaultChecked && document.activeElement !== current) {
      current.checked = nextDefaultChecked;
    }
    return;
  }

  syncAttributes(current, incoming);
  morphChildren(current, incoming);
}

function morphChildren(currentParent, incomingParent) {
  const incomingNodes = [...incomingParent.childNodes];
  const keyedExisting = new Map();
  for (const child of [...currentParent.childNodes]) {
    const key = nodeKey(child);
    if (key) {
      const list = keyedExisting.get(key);
      if (list) list.push(child);
      else keyedExisting.set(key, [child]);
    }
  }
  const incomingKeyCounts = new Map();
  for (const incoming of incomingNodes) {
    const key = nodeKey(incoming);
    if (key) incomingKeyCounts.set(key, (incomingKeyCounts.get(key) ?? 0) + 1);
  }

  let cursor = currentParent.firstChild;
  for (const incoming of incomingNodes) {
    const key = nodeKey(incoming);
    if (key) {
      const remaining = (incomingKeyCounts.get(key) ?? 1) - 1;
      if (remaining > 0) incomingKeyCounts.set(key, remaining);
      else incomingKeyCounts.delete(key);
    }
    const queue = key ? keyedExisting.get(key) : null;
    const match = queue && queue.length > 0 ? queue.shift() : null;

    if (match) {
      if (match.tagName === incoming.tagName && match.namespaceURI === incoming.namespaceURI) {
        if (match !== cursor) {
          currentParent.insertBefore(match, cursor);
        } else {
          cursor = cursor.nextSibling;
        }
        morphElement(match, incoming);
      } else {
        if (match === cursor) cursor = cursor.nextSibling;
        match.parentNode?.removeChild(match);
        const inserted = document.importNode ? document.importNode(incoming, true) : incoming;
        currentParent.insertBefore(inserted, cursor);
        if (inserted.nodeType === 1) snapshotIslands(inserted);
      }
      continue;
    }

    if (!key) {
      // Remove any dead keyed node at the cursor so it neither blocks unkeyed reuse nor leaks.
      while (cursor) {
        const cursorKey = nodeKey(cursor);
        if (!cursorKey || incomingKeyCounts.has(cursorKey)) break;
        const next = cursor.nextSibling;
        currentParent.removeChild(cursor);
        cursor = next;
      }

      const cursorKey = cursor ? nodeKey(cursor) : null;
      if (cursor && !cursorKey && cursor.nodeType === incoming.nodeType) {
        if (cursor.nodeType === 3 || cursor.nodeType === 8) {
          if (cursor.nodeValue !== incoming.nodeValue) cursor.nodeValue = incoming.nodeValue;
          cursor = cursor.nextSibling;
          continue;
        }
        if (cursor.nodeType === 1 && cursor.tagName === incoming.tagName && cursor.namespaceURI === incoming.namespaceURI) {
          const next = cursor.nextSibling;
          morphElement(cursor, incoming);
          cursor = next;
          continue;
        }
      }
    }

    // Insert a brand-new node from the fragment (only this node, never cloning the document).
    const inserted = document.importNode ? document.importNode(incoming, true) : incoming;
    currentParent.insertBefore(inserted, cursor);
    if (inserted.nodeType === 1) snapshotIslands(inserted);
  }

  // Remove trailing nodes that no longer exist in the new region HTML.
  while (cursor) {
    const next = cursor.nextSibling;
    currentParent.removeChild(cursor);
    cursor = next;
  }
}

/** Patch ONLY the targeted `[data-sp-live]` element in place with updated fragment HTML. */
export function patchRegion(target, regionHtml) {
  snapshotIslands(target);
  const template = document.createElement("template");
  template.innerHTML = regionHtml;
  const needsHydration = needsIslandHydration(target, template.content);
  morphChildren(target, template.content);
  snapshotIslands(target);
  return { needsHydration };
}

/**
 * Re-hydrate a `<Live>` update via `@wordpress/interactivity-router` when the update inserts a new
 * `[data-wp-interactive]` island root or changes `data-wp-context` on an existing island root.
 * Only top-level `[data-wp-router-region]` elements and `<head>` styles/data are serialized — never
 * cloning the whole document. Context-changed islands receive a fresh `data-wp-key`
 * so Preact unmounts the stale instance and hydrates a fresh one with the new server context.
 */
async function hydrateViaRouter(id, liveTarget, regionHtml) {
  const hostRegion = liveTarget.closest("[data-wp-router-region]");
  if (!hostRegion) return false;
  let router;
  try {
    router = await import("@wordpress/interactivity-router");
  } catch {
    return false;
  }
  if (!router?.actions?.navigate) return false;

  // Map existing hydrated island roots in the live target so context-changed islands get remounted.
  snapshotIslands(liveTarget);
  const existingIslands = new Map();
  for (const el of liveTarget.querySelectorAll("[data-wp-interactive]")) {
    const ctx = islandSnapshots.has(el) ? islandSnapshots.get(el) : el.getAttribute("data-wp-context");
    const key = islandIdentityKey(el, ctx);
    const list = existingIslands.get(key);
    const info = { ns: el.getAttribute("data-wp-interactive"), ctx, tagName: el.tagName };
    if (list) list.push(info);
    else existingIslands.set(key, [info]);
  }

  // Serialize only the `<head>` metadata the router inspects (title, stylesheets, interactivity data, router scripts).
  const headParts = [];
  for (const el of document.head?.querySelectorAll(
    'title, style, link[rel="stylesheet"], script[id="wp-script-module-data-@wordpress/interactivity"], script[type="module"][src][data-wp-router-options]',
  ) ?? []) {
    headParts.push(el.outerHTML);
  }

  // Clone only top-level `[data-wp-router-region]` containers so sibling regions stay intact.
  const topRegions = [...document.querySelectorAll("[data-wp-router-region]")].filter(
    (r) => !r.parentElement?.closest("[data-wp-router-region]"),
  );
  const bodyParts = [];
  for (const region of topRegions) {
    const copy = region.cloneNode(true);
    if (region === hostRegion) {
      const targetCopy = copy.querySelector(`[data-sp-live="${CSS.escape(id)}"]`);
      if (!targetCopy) return false;
      // Preserve live form values outside the updated `<Live>` region.
      const nowFields = [...region.querySelectorAll("input, textarea, option")];
      [...copy.querySelectorAll("input, textarea, option")].forEach((fieldCopy, i) => {
        const el = nowFields[i];
        if (!el || el.tagName !== fieldCopy.tagName || targetCopy.contains(fieldCopy) || liveTarget.contains(el)) return;
        if (el.tagName === "OPTION") fieldCopy.toggleAttribute("selected", el.selected);
        else if (el.tagName === "TEXTAREA") fieldCopy.textContent = el.value;
        else if (el.type === "checkbox" || el.type === "radio") fieldCopy.toggleAttribute("checked", el.checked);
        else if (el.type !== "file" && el.type !== "password") fieldCopy.setAttribute("value", el.value);
      });
      targetCopy.innerHTML = regionHtml;
      // Stamp a fresh `data-wp-key` on any inserted or context-changed island so Preact mounts a
      // fresh hydrated instance with the new server context rather than keeping stale client state.
      for (const el of targetCopy.querySelectorAll("[data-wp-interactive]")) {
        const nextCtx = el.getAttribute("data-wp-context");
        const nextNs = el.getAttribute("data-wp-interactive");
        const key = islandIdentityKey(el, nextCtx);
        const queue = existingIslands.get(key);
        const match = queue && queue.length > 0 ? queue.shift() : null;
        if (!match || match.ns !== nextNs || match.ctx !== nextCtx || match.tagName !== el.tagName) {
          const prevWpKey = baseWpKey(el);
          el.setAttribute("data-wp-key", `${prevWpKey ? `${prevWpKey}::` : ""}sp-live-${++islandEpoch}`);
        }
      }
      for (const el of copy.querySelectorAll("[data-sp-pending]")) {
        el.removeAttribute("data-sp-pending");
        if (el.tagName === "FORM") el.removeAttribute("aria-busy");
        else el.removeAttribute("disabled");
      }
      copy.querySelectorAll("[data-sp-form-error]").forEach((box) => box.remove());
    }
    bodyParts.push(copy.outerHTML);
  }

  const docHtml = `<!DOCTYPE html><html><head>${headParts.join("")}</head><body>${bodyParts.join("")}</body></html>`;
  await router.actions.navigate(window.location.href, {
    html: docHtml,
    force: true,
    replace: true,
    loadingAnimation: false,
    screenReaderAnnouncement: false,
  });
  const refreshed = document.querySelector(`[data-sp-live="${CSS.escape(id)}"]`);
  if (refreshed) snapshotIslands(refreshed, true);
  return true;
}

async function apply(id, region, again) {
  // Coordinate with in-flight form submits (client/router.js) so a stale region answer never
  // overwrites a form submit's fresher render.
  for (;;) {
    if (forms.pending > 0) {
      const seen = forms.renders;
      await forms.idle;
      if (forms.renders !== seen) {
        again();
        return;
      }
      continue;
    }
    if (forms.living) {
      await forms.live;
      continue;
    }
    break;
  }

  const target = document.querySelector(`[data-sp-live="${CSS.escape(id)}"]`);
  if (!target) return;

  forms.living = true;
  const run = (async () => {
    try {
      const template = document.createElement("template");
      template.innerHTML = region;
      if (needsIslandHydration(target, template.content)) {
        const hydrated = await hydrateViaRouter(id, target, region);
        if (hydrated) return;
      }
      patchRegion(target, region);
    } finally {
      forms.living = false;
    }
  })();
  forms.live = run.catch(() => {});
  await run;
}

function watch(element) {
  const id = element.dataset.spLive;
  let seed;
  try {
    seed = JSON.parse(element.dataset.spLiveSeed ?? "null");
  } catch {
    return;
  }
  if (!seed) return;
  snapshotIslands(element);
  html.set(id, element.innerHTML);
  let kinds = seed.kinds;
  let stop = () => {};
  const subscribe = (deps, initial) => {
    stop();
    stop = pageRead(client, seed.url, id, deps).subscribe((answer) => {
      // A region whose render now reads other kinds subscribes again with them as its dependencies.
      const next = answer.kinds ?? [];
      if (next.join("\n") !== kinds.join("\n")) {
        kinds = next;
        queueMicrotask(() => subscribe(kinds, undefined));
      }
      // Compare normalized inert fragment HTML so only a real change patches the DOM.
      const parsed = document.createElement("template");
      parsed.innerHTML = answer.html;
      if (parsed.innerHTML === html.get(id)) return;
      html.set(id, parsed.innerHTML);
      apply(id, answer.html, () => {
        const current = element.isConnected ? element : document.querySelector(`[data-sp-live="${CSS.escape(id)}"]`);
        html.set(id, current?.innerHTML ?? "");
        subscribe(kinds, undefined);
      });
    }, undefined, initial);
  };
  subscribe(kinds, seed.token ? { token: seed.token, data: { html: element.innerHTML, kinds } } : undefined);
}

if (typeof document !== "undefined" && typeof document.querySelectorAll === "function") {
  document.querySelectorAll("[data-sp-live][data-sp-live-seed]").forEach(watch);
}
