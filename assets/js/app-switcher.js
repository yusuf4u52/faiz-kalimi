(() => {
  "use strict";
  const nav = document.getElementById("kj-apps");
  if (!nav || !nav.hidden) return;
  const button = nav.querySelector("button");
  const panel = nav.querySelector("#kj-links");
  const links = Array.from(panel.querySelectorAll("a"));
  const current = links.find(link => link.pathname === "/" + location.pathname.split("/")[1] + "/");
  if (current) current.setAttribute("aria-current", "location");
  nav.hidden = false;

  function toggle(open, restore = false) {
    panel.hidden = !open;
    button.setAttribute("aria-expanded", String(open));
    if (open) (current || links[0]).focus({ preventScroll: true });
    else {
      if (restore) button.focus({ preventScroll: true });
      schedule();
    }
  }

  button.addEventListener("click", () => toggle(panel.hidden));
  document.addEventListener("click", event => {
    if (!panel.hidden && !nav.contains(event.target)) toggle(false);
  });
  nav.addEventListener("focusout", event => {
    if (event.relatedTarget && !nav.contains(event.relatedTarget)) toggle(false);
  });
  document.addEventListener("keydown", event => {
    if (panel.hidden) return;
    if (event.key === "Escape") return toggle(false, true);
    if (!nav.contains(event.target)) return;
    const index = links.indexOf(event.target);
    const next = {
      ArrowDown: (index + 1) % links.length,
      ArrowUp: (index + links.length - 1) % links.length,
      Home: 0,
      End: links.length - 1
    }[event.key];
    if (typeof next === "number") {
      event.preventDefault();
      links[next].focus();
    }
  });

  // Check only the pill's footprint, including controls underneath the fixed nav.
  let lift = 0;
  let queued = false;
  function place() {
    queued = false;
    if (!panel.hidden || !nav.getClientRects().length) return;
    const rect = button.getBoundingClientRect();
    const base = rect.bottom + lift;
    let bottom = base;
    for (let pass = 0; pass < 6; pass++) {
      let top = bottom;
      for (const x of [rect.left + 4, rect.left + rect.width / 2, rect.right - 4]) {
        for (const y of [bottom - 3, bottom - 22, bottom - 41]) {
          for (const el of document.elementsFromPoint(x, y)) {
            if (nav.contains(el)) continue;
            const control = el.closest("button, a, input, select, textarea, [role=button], .navbar-fixed-bottom, .fixed-bottom, #musaid-bar, .snackbar, .toast");
            if (control) top = Math.min(top, control.getBoundingClientRect().top - 8);
          }
        }
      }
      if (top === bottom || top < 64) break;
      bottom = top;
    }
    lift = Math.round(base - bottom);
    nav.classList.toggle("kj-down", bottom < 260 && lift > bottom - 44);
    nav.style.setProperty("--kj-lift", lift + "px");
  }
  function schedule() {
    if (!queued) requestAnimationFrame(place);
    queued = true;
  }
  window.addEventListener("scroll", schedule, { passive: true });
  window.addEventListener("resize", schedule);
  window.addEventListener("pageshow", schedule);
  document.addEventListener("transitionend", schedule);
  document.addEventListener("show.bs.modal", () => toggle(false));
  const bar = document.querySelector("#musaid-bar");
  if (bar && window.ResizeObserver) new ResizeObserver(schedule).observe(bar);
  // Receipt printing restores the body from HTML, which drops bound listeners.
  new MutationObserver(() => {
    if (nav.isConnected) return;
    const copy = document.getElementById("kj-apps");
    if (copy) copy.replaceWith(nav);
  }).observe(document.body, { childList: true });
  place();
})();
