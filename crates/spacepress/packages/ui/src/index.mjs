// React 19 adapter for `@spacepress/ui` / `spacepress/ui` primitives:
// Tabs, Disclosure, Modal, CopyButton, ThemeToggle.
// Matches the exact DOM structure, CSS classes, and ARIA semantics emitted by
// `SpacePress\Render\Ui` in Server TSX.
import { createElement as h, useEffect, useId, useRef, useState } from "react";

const join = (base, extra) => (extra ? `${base} ${extra}` : base);

export function Tabs({ items = [], defaultTab, label, id, className }) {
  const generatedId = useId();
  const baseId = id || `sp-tabs-${generatedId}`;
  const firstId = items[0]?.id ?? "";
  const initial = defaultTab && items.some((item) => item.id === defaultTab) ? defaultTab : firstId;
  const [active, setActive] = useState(initial);
  const tabRefs = useRef([]);

  const onKeyDown = (index) => (event) => {
    if (!items.length) return;
    let next = -1;
    if (event.key === "ArrowRight") next = (index + 1) % items.length;
    else if (event.key === "ArrowLeft") next = (index - 1 + items.length) % items.length;
    else if (event.key === "Home") next = 0;
    else if (event.key === "End") next = items.length - 1;
    if (next < 0) return;
    event.preventDefault();
    setActive(items[next].id);
    tabRefs.current[next]?.focus();
  };

  return h(
    "div",
    { id: baseId, className: join("sp-tabs", className) },
    h(
      "div",
      { className: "sp-tabs-list", role: "tablist", "aria-label": label || undefined },
      items.map((item, index) => {
        const selected = item.id === active;
        return h(
          "button",
          {
            key: item.id,
            ref: (el) => { tabRefs.current[index] = el; },
            type: "button",
            className: "sp-tabs-tab",
            role: "tab",
            id: `${baseId}-tab-${item.id}`,
            "aria-controls": `${baseId}-panel-${item.id}`,
            "aria-selected": selected ? "true" : "false",
            tabIndex: selected ? 0 : -1,
            "data-sp-tab-id": item.id,
            onClick: () => setActive(item.id),
            onKeyDown: onKeyDown(index),
          },
          item.label,
        );
      }),
    ),
    items.map((item) => {
      const selected = item.id === active;
      return h(
        "div",
        {
          key: item.id,
          className: "sp-tabs-panel",
          role: "tabpanel",
          id: `${baseId}-panel-${item.id}`,
          "aria-labelledby": `${baseId}-tab-${item.id}`,
          "data-sp-tab-panel": item.id,
          hidden: !selected,
        },
        item.content,
      );
    }),
  );
}

export function Disclosure({ summary, defaultOpen = false, id, className, children }) {
  const generatedId = useId();
  const baseId = id || `sp-disclosure-${generatedId}`;
  const panelId = `${baseId}-panel`;
  const [open, setOpen] = useState(Boolean(defaultOpen));

  return h(
    "div",
    { id: baseId, className: join("sp-disclosure", className) },
    h(
      "button",
      {
        type: "button",
        className: "sp-disclosure-trigger",
        "aria-expanded": open ? "true" : "false",
        "aria-controls": panelId,
        onClick: () => setOpen((prev) => !prev),
      },
      summary,
    ),
    h(
      "div",
      {
        id: panelId,
        className: "sp-disclosure-panel",
        hidden: !open,
      },
      children,
    ),
  );
}

const FOCUSABLE_SELECTOR =
  'a[href], area[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

function getFocusable(container) {
  if (!container) return [];
  return Array.from(container.querySelectorAll(FOCUSABLE_SELECTOR)).filter(
    (el) => !el.hasAttribute("hidden") && el.getAttribute("aria-hidden") !== "true",
  );
}

export function Modal({ trigger, title, defaultOpen = false, closeLabel = "Close", id, className, children }) {
  const generatedId = useId();
  const baseId = id || `sp-modal-${generatedId}`;
  const titleId = `${baseId}-title`;
  const [open, setOpen] = useState(Boolean(defaultOpen));
  const triggerRef = useRef(null);
  const dialogRef = useRef(null);

  const close = () => {
    setOpen(false);
    triggerRef.current?.focus();
  };

  useEffect(() => {
    if (!open || typeof document === "undefined") return;
    const dialog = dialogRef.current;
    if (dialog) {
      const focusable = getFocusable(dialog);
      (focusable[0] ?? dialog).focus();
    }
    const onKeyDown = (event) => {
      if (event.key === "Escape") {
        event.preventDefault();
        close();
        return;
      }
      if (event.key === "Tab" && dialog) {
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
    };
    document.addEventListener("keydown", onKeyDown);
    return () => document.removeEventListener("keydown", onKeyDown);
  }, [open]);

  return h(
    "div",
    { id: baseId, className: join("sp-modal", className) },
    h(
      "button",
      {
        ref: triggerRef,
        type: "button",
        className: "sp-modal-trigger",
        "aria-haspopup": "dialog",
        "aria-expanded": open ? "true" : "false",
        onClick: () => setOpen(true),
      },
      trigger,
    ),
    h(
      "div",
      {
        className: "sp-modal-backdrop",
        role: "dialog",
        "aria-modal": "true",
        "aria-labelledby": title ? titleId : undefined,
        "aria-label": title ? undefined : "Dialog",
        hidden: !open,
        onClick: (event) => {
          if (event.target === event.currentTarget) close();
        },
      },
      h(
        "div",
        { ref: dialogRef, className: "sp-modal-dialog", tabIndex: -1 },
        h(
          "div",
          { className: "sp-modal-header" },
          title ? h("h2", { id: titleId, className: "sp-modal-title" }, title) : null,
          h(
            "button",
            {
              type: "button",
              className: "sp-modal-close",
              "aria-label": closeLabel,
              onClick: close,
            },
            "\u00D7",
          ),
        ),
        h("div", { className: "sp-modal-body" }, children),
      ),
    ),
  );
}

export function CopyButton({ text, label = "Copy", copiedLabel = "Copied", timeout = 2000, id, className, children }) {
  const generatedId = useId();
  const baseId = id || `sp-copy-${generatedId}`;
  const [copied, setCopied] = useState(false);
  const timerRef = useRef(null);

  useEffect(() => () => {
    if (timerRef.current) clearTimeout(timerRef.current);
  }, []);

  const onClick = async () => {
    try {
      if (typeof navigator !== "undefined" && navigator.clipboard?.writeText) {
        await navigator.clipboard.writeText(text);
      } else if (typeof document !== "undefined") {
        const area = document.createElement("textarea");
        area.value = text;
        area.style.position = "fixed";
        area.style.opacity = "0";
        document.body.appendChild(area);
        area.select();
        document.execCommand("copy");
        area.remove();
      } else {
        return;
      }
      setCopied(true);
      if (timerRef.current) clearTimeout(timerRef.current);
      timerRef.current = setTimeout(() => setCopied(false), Math.max(100, Number(timeout) || 2000));
    } catch {
      setCopied(false);
    }
  };

  const currentLabel = copied ? copiedLabel : label;
  return h(
    "button",
    {
      id: baseId,
      type: "button",
      className: join(copied ? "sp-copy-button is-copied" : "sp-copy-button", className),
      "aria-label": currentLabel,
      onClick,
    },
    children ?? h("span", { className: "sp-copy-button-label" }, currentLabel),
  );
}

export function ThemeToggle({
  defaultTheme = "system",
  storageKey = "sp-theme",
  lightLabel = "Light",
  darkLabel = "Dark",
  label = "Toggle theme",
  id,
  className,
}) {
  const generatedId = useId();
  const baseId = id || `sp-theme-${generatedId}`;
  const initial = defaultTheme === "dark" ? "dark" : "light";
  const [theme, setTheme] = useState(initial);

  const apply = (next) => {
    if (typeof document === "undefined") return;
    document.documentElement.dataset.theme = next;
    document.documentElement.classList.toggle("dark", next === "dark");
  };

  useEffect(() => {
    let resolved = initial;
    try {
      const saved = typeof localStorage !== "undefined" ? localStorage.getItem(storageKey) : null;
      if (saved === "light" || saved === "dark") {
        resolved = saved;
      } else if (defaultTheme === "system" && typeof window !== "undefined") {
        resolved = window.matchMedia?.("(prefers-color-scheme: dark)")?.matches ? "dark" : "light";
      }
    } catch {
      // Ignore storage access failures.
    }
    setTheme(resolved);
    apply(resolved);
  }, [defaultTheme, initial, storageKey]);

  const toggle = () => {
    const next = theme === "dark" ? "light" : "dark";
    setTheme(next);
    apply(next);
    try {
      localStorage.setItem(storageKey, next);
    } catch {
      // Ignore storage access failures.
    }
  };

  const isDark = theme === "dark";
  return h(
    "button",
    {
      id: baseId,
      type: "button",
      className: join("sp-theme-toggle", className),
      "aria-label": label,
      "aria-pressed": isDark ? "true" : "false",
      "data-theme": theme,
      onClick: toggle,
    },
    h("span", { className: "sp-theme-toggle-label" }, isDark ? darkLabel : lightLabel),
  );
}
