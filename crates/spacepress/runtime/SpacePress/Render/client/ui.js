// Zero-React `@wordpress/interactivity` store for `@spacepress/ui` / `spacepress/ui` Server TSX primitives:
// Tabs, Disclosure, Modal, CopyButton, and ThemeToggle.
import { store, getContext, getElement, withSyncEvent } from "@wordpress/interactivity";

const copyTimers = new WeakMap();
const FOCUSABLE_SELECTOR =
  'a[href], area[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

const getFocusable = (container) => {
  if (!container) return [];
  return [...container.querySelectorAll(FOCUSABLE_SELECTOR)].filter(
    (el) => !el.hasAttribute("hidden") && el.getAttribute("aria-hidden") !== "true",
  );
};

const focusModal = (root) => {
  const dialog = root?.querySelector(".sp-modal-dialog");
  if (!dialog) return;
  const focusable = getFocusable(dialog);
  (focusable[0] ?? dialog).focus();
};

const applyTheme = (theme) => {
  const root = document.documentElement;
  root.dataset.theme = theme;
  root.classList.toggle("dark", theme === "dark");
};

const { actions } = store("spacepress/ui", {
  state: {
    get isTabSelected() {
      const ctx = getContext();
      const id = getElement().ref?.dataset.spTabId;
      return ctx.active === id ? "true" : "false";
    },
    get tabIndex() {
      const ctx = getContext();
      const id = getElement().ref?.dataset.spTabId;
      return ctx.active === id ? "0" : "-1";
    },
    get isTabHidden() {
      const ctx = getContext();
      const id = getElement().ref?.dataset.spTabPanel;
      return ctx.active !== id;
    },
    get disclosureExpanded() {
      return getContext().open ? "true" : "false";
    },
    get disclosureHidden() {
      return !getContext().open;
    },
    get modalExpanded() {
      return getContext().open ? "true" : "false";
    },
    get modalHidden() {
      return !getContext().open;
    },
    get copyLabel() {
      const ctx = getContext();
      return ctx.copied ? ctx.copiedLabel : ctx.label;
    },
    get isDarkAttr() {
      return getContext().theme === "dark" ? "true" : "false";
    },
    get themeLabel() {
      const ctx = getContext();
      return ctx.theme === "dark" ? ctx.darkLabel : ctx.lightLabel;
    },
  },
  actions: {
    selectTab() {
      const ctx = getContext();
      const id = getElement().ref?.dataset.spTabId;
      if (id !== undefined) ctx.active = id;
    },
    onTabKeyDown: withSyncEvent((event) => {
      const current = getElement().ref;
      const list = current?.closest('[role="tablist"]');
      if (!list) return;
      const tabs = [...list.querySelectorAll('[role="tab"]')];
      const index = tabs.indexOf(current);
      if (index < 0 || !tabs.length) return;
      let next = -1;
      if (event.key === "ArrowRight") next = (index + 1) % tabs.length;
      else if (event.key === "ArrowLeft") next = (index - 1 + tabs.length) % tabs.length;
      else if (event.key === "Home") next = 0;
      else if (event.key === "End") next = tabs.length - 1;
      if (next < 0) return;
      event.preventDefault();
      const target = tabs[next];
      const id = target?.dataset.spTabId;
      if (id !== undefined) {
        getContext().active = id;
        target.focus();
      }
    }),
    toggleDisclosure() {
      const ctx = getContext();
      ctx.open = !ctx.open;
    },
    openModal() {
      const ctx = getContext();
      ctx.open = true;
      const root = getElement().ref?.closest(".sp-modal");
      queueMicrotask(() => focusModal(root));
    },
    closeModal() {
      const ctx = getContext();
      ctx.open = false;
      const root = getElement().ref?.closest(".sp-modal");
      root?.querySelector(".sp-modal-trigger")?.focus();
    },
    onModalBackdropClick(event) {
      if (event.target === event.currentTarget) {
        actions.closeModal();
      }
    },
    onModalKeyDown: withSyncEvent((event) => {
      const ctx = getContext();
      if (!ctx.open) return;
      if (event.key === "Escape") {
        event.preventDefault();
        actions.closeModal();
        return;
      }
      if (event.key === "Tab") {
        const root = getElement().ref?.closest(".sp-modal");
        const dialog = root?.querySelector(".sp-modal-dialog");
        if (!dialog) return;
        const focusable = getFocusable(dialog);
        if (!focusable.length) {
          event.preventDefault();
          dialog.focus();
          return;
        }
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        const active = document.activeElement;
        if (event.shiftKey) {
          if (active === first || !dialog.contains(active)) {
            event.preventDefault();
            last.focus();
          }
        } else if (active === last || !dialog.contains(active)) {
          event.preventDefault();
          first.focus();
        }
      }
    }),
    *copy() {
      const ctx = getContext();
      const el = getElement().ref;
      try {
        if (navigator.clipboard?.writeText) {
          yield navigator.clipboard.writeText(ctx.text);
        } else {
          const area = document.createElement("textarea");
          area.value = ctx.text;
          area.style.position = "fixed";
          area.style.opacity = "0";
          document.body.appendChild(area);
          area.select();
          document.execCommand("copy");
          area.remove();
        }
        ctx.copied = true;
        if (el) {
          const prev = copyTimers.get(el);
          if (prev) clearTimeout(prev);
          const timer = setTimeout(() => {
            ctx.copied = false;
          }, ctx.timeout || 2000);
          copyTimers.set(el, timer);
        }
      } catch {
        ctx.copied = false;
      }
    },
    toggleTheme() {
      const ctx = getContext();
      const next = ctx.theme === "dark" ? "light" : "dark";
      ctx.theme = next;
      applyTheme(next);
      try {
        localStorage.setItem(ctx.storageKey || "sp-theme", next);
      } catch {
        // Ignore storage restrictions (private browsing, sandboxed iframes).
      }
    },
  },
  callbacks: {
    initModal() {
      const ctx = getContext();
      if (!ctx.open) return;
      const root = getElement().ref?.closest(".sp-modal");
      queueMicrotask(() => focusModal(root));
    },
    initTheme() {
      const ctx = getContext();
      let saved = null;
      try {
        saved = localStorage.getItem(ctx.storageKey || "sp-theme");
      } catch {
        saved = null;
      }
      if (saved === "light" || saved === "dark") {
        ctx.theme = saved;
      } else if (ctx.defaultTheme === "system") {
        ctx.theme = window.matchMedia?.("(prefers-color-scheme: dark)")?.matches ? "dark" : "light";
      } else {
        ctx.theme = ctx.defaultTheme === "dark" ? "dark" : "light";
      }
      applyTheme(ctx.theme);
    },
  },
});
