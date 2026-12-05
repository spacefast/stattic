// Core hydrates server HTML once. The component entry registers its getters and event bindings
// immediately. Only the action and lifecycle implementation is behind the dynamic import.
import { getContext, getElement, store, withScope } from "@wordpress/interactivity";

function schedule(root, policy, activate) {
  if (policy === "visible" && typeof IntersectionObserver === "function") {
    const observer = new IntersectionObserver((entries) => {
      if (entries.some((entry) => entry.isIntersecting)) activate();
    });
    observer.observe(root);
    return () => observer.disconnect();
  }
  if (policy === "idle" && typeof requestIdleCallback === "function") {
    const id = requestIdleCallback(activate, { timeout: 2000 });
    return () => cancelIdleCallback(id);
  }
  if (policy === "interaction") {
    root.addEventListener("pointerenter", activate, true);
    root.addEventListener("click", activate, true);
    return () => {
      root.removeEventListener("pointerenter", activate, true);
      root.removeEventListener("click", activate, true);
    };
  }
  if (policy.media && typeof matchMedia === "function") {
    const query = matchMedia(policy.media);
    if (!query.matches && query.addEventListener) {
      const change = () => { if (query.matches) activate(); };
      query.addEventListener("change", change);
      return () => query.removeEventListener("change", change);
    }
  }
  // A matching media query, or a browser without the requested scheduling API.
  const timer = setTimeout(activate, 0);
  return () => clearTimeout(timer);
}

export function deferredIsland(namespace, policy, load, actions, watches, mounts) {
  const roots = new WeakMap();
  const implementation = store(namespace);
  let loaded = false;
  let pending;
  function ensureLoaded() {
    return pending ??= load().then(() => { loaded = true; }, (error) => {
      pending = undefined;
      throw error;
    });
  }

  store(namespace, {
    deferred: {
      schedule() {
        const root = getElement().ref;
        let mounted = true;
        let active = false;
        const cleanups = [];
        const start = withScope(() => {
          if (!mounted || active || !root.isConnected) return;
          active = true;
          stopListening();
          for (const name of mounts) {
            const cleanup = implementation.callbacks[name]();
            if (typeof cleanup === "function") cleanups.push(cleanup);
          }
          if (watches.length) getContext("spacepress/defer").ready = true;
        });
        const activate = () => loaded ? start() : ensureLoaded().then(start);
        function wake() {
          // Report scheduled import failures even when there is no waiting event handler.
          Promise.resolve(activate()).catch((error) => console.error(error));
        }
        const cancel = schedule(root, policy, wake);
        function stopListening() {
          cancel();
          root.removeEventListener("focusin", wake, true);
          root.removeEventListener("pointerdown", wake, true);
        }
        roots.set(root, activate);
        root.addEventListener("focusin", wake, true);
        root.addEventListener("pointerdown", wake, true);
        if (root.contains(document.activeElement)) wake();
        return () => {
          mounted = false;
          roots.delete(root);
          stopListening();
          for (const cleanup of cleanups) cleanup();
        };
      },
      actions: Object.fromEntries(actions.map((name) => [name, function* (...args) {
        const element = getElement().ref;
        const root = element.closest("[data-wp-interactive]");
        const activate = roots.get(root);
        // Event directives can already be attached while core is still scheduling init hooks.
        if (activate) {
          const activation = activate();
          if (activation) yield activation;
        } else if (!loaded) {
          yield ensureLoaded();
        }
        if (activate && roots.get(root) !== activate) return;
        if (element.isConnected && element.closest("[data-wp-interactive]") === root) {
          return implementation.actions[name](...args);
        }
      }])),
      watch: Object.fromEntries(watches.map((name) => [name, () => {
        if (getContext("spacepress/defer").ready) return implementation.callbacks[name]();
      }])),
    },
  });
}
