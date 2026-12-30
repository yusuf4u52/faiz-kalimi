(() => {
  "use strict";
  const banner = document.getElementById("install");
  const standalone = matchMedia("(display-mode: standalone)").matches || navigator.standalone;
  const key = "fmb_install_dismissed_at";
  let promptEvent;
  let dismissed = false;
  try {
    dismissed = Date.now() - Number(localStorage.getItem(key)) < 14 * 86400000;
  } catch {}

  function dismiss() {
    dismissed = true;
    banner.hidden = true;
    promptEvent = null;
    try { localStorage.setItem(key, String(Date.now())); } catch {}
  }

  window.addEventListener("beforeinstallprompt", event => {
    event.preventDefault();
    if (!banner || standalone || dismissed) return;
    promptEvent = event;
    banner.hidden = false;
  });

  if (banner && !standalone) {
    const ios = /iPhone|iPad|iPod/.test(navigator.userAgent) ||
      (navigator.platform === "MacIntel" && navigator.maxTouchPoints > 1);
    if (ios && !dismissed && /Version\/.*Safari/.test(navigator.userAgent)) banner.hidden = false;
    window.addEventListener("appinstalled", dismiss);
    banner.querySelector("#dismiss").onclick = dismiss;
    banner.querySelector("#install-action").onclick = async event => {
      if (!promptEvent) {
        banner.querySelector("p").hidden = false;
        event.currentTarget.hidden = true;
        return;
      }
      const pending = promptEvent;
      dismiss();
      try { await pending.prompt(); } catch (error) { console.warn(error); }
    };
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
