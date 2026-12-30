(() => {
  "use strict";
  const mode = window.matchMedia("(display-mode: standalone)");
  const ios = /iPhone|iPad|iPod/.test(navigator.userAgent) ||
    (navigator.platform === "MacIntel" && navigator.maxTouchPoints > 1);
  let banner, action, instructions;
  let promptEvent = null;
  let hidden = false;

  // Older releases saved a dismissal even after a successful installation.
  try { localStorage.removeItem("fmb_install_dismissed_at"); } catch {}

  function render() {
    if (!banner) return;
    banner.hidden = hidden || mode.matches || navigator.standalone === true;
    action.textContent = promptEvent ? "Install App" : "Install help";
    if (promptEvent) instructions.hidden = true;
    action.hidden = !instructions.hidden;
  }

  function hide() {
    hidden = true;
    promptEvent = null;
    render();
  }

  // Capture eligibility before the portal markup finishes loading.
  window.addEventListener("beforeinstallprompt", event => {
    event.preventDefault();
    promptEvent = event;
    hidden = false;
    render();
  });
  window.addEventListener("appinstalled", hide);

  async function install() {
    if (!promptEvent) {
      instructions.hidden = false;
      render();
      return;
    }
    const pending = promptEvent;
    // Each prompt is single-use. A fresh event can reopen either outcome.
    hide();
    try {
      await pending.prompt();
      await pending.userChoice;
    } catch (error) {
      console.warn("Install prompt unavailable", error);
      if (!promptEvent) {
        hidden = false;
        instructions.hidden = false;
        render();
      }
    }
  }

  function setupBanner() {
    banner = document.querySelector("body.portal #install");
    if (!banner) return;
    action = banner.querySelector("#install-action");
    instructions = banner.querySelector("p");
    if (!ios) {
      instructions.textContent = "Open your browser menu and choose Install app or Add to Home screen if available. If already installed, open Kalimi Jamaat from your apps.";
    }
    action.addEventListener("click", install);
    banner.querySelector("#dismiss").addEventListener("click", hide);
    window.addEventListener("pageshow", render);
    document.addEventListener("visibilitychange", render);
    if (mode.addEventListener) mode.addEventListener("change", render);
    else if (mode.addListener) mode.addListener(render);
    render();
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", setupBanner, { once: true });
  } else {
    setupBanner();
  }


  async function register() {
    const workers = navigator.serviceWorker;
    const root = await workers.register("/sw.js", { scope: "/", updateViaCache: "none" });
    const old = await workers.getRegistration("/fmb/");
    if (old?.scope !== location.origin + "/fmb/" ||
        old.active?.scriptURL !== location.origin + "/fmb/sw.js") return root;

    // Never discard an existing subscription or an unknown worker.
    if (old.pushManager && await old.pushManager.getSubscription()) {
      old.update().catch(console.warn);
      return old;
    }
    if (root.active && !old.installing && !old.waiting) await old.unregister();
    return root;
  }
  if ("serviceWorker" in navigator) {
    window.kalimiRegistration = register().catch(error => {
      console.warn("Kalimi service worker unavailable", error);
      return null;
    });
  }
})();
