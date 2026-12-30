if ("serviceWorker" in navigator) {
  window.addEventListener("load", async function () {
    const snackbarTimeToHide = 5000;
    let isOffline = false;
    let snackbarTimeoutHide = null;
    subOnlineOfflineIndicator();
    const registration = await window.kalimiRegistration;
    if (registration && typeof firebase !== "undefined" &&
        typeof pushnotification_load_messaging === "function") {
      firebase.messaging().useServiceWorker(registration);
      pushnotification_load_messaging();
    }

    /* -------------------------------
       ONLINE OFFLINE INDICATOR
    -------------------------------- */

    function subOnlineOfflineIndicator() {
      injectSnackbarHtml();
      injectSnackbarCss();
      runOnlineOfflineIndicator();
    }

    function injectSnackbarHtml() {
      if (document.querySelector(".snackbar")) return;

      const container = document.createElement("div");
      container.className = "snackbar";

      const parag = document.createElement("p");
      parag.id = "snackbar-msg";

      container.appendChild(parag);

      document.body.appendChild(container);

      window.addEventListener("online", runOnlineOfflineIndicator);
      window.addEventListener("offline", runOnlineOfflineIndicator);
    }

    function injectSnackbarCss() {
      const css = `
body.snackbar--show .snackbar {
transform: translateY(0);
}

.snackbar {
background:#121213;
color:#fff;
padding:10px;
position:fixed;
bottom:15px;
left:15px;
border-radius:5px;
transform:translateY(150%);
transition:transform 0.2s ease-in-out;
z-index:9999;
}
`;

      const style = document.createElement("style");
      style.appendChild(document.createTextNode(css));
      document.head.appendChild(style);
    }

    function runOnlineOfflineIndicator() {
      if (navigator.onLine) {
        if (isOffline === true) {
          showSnackbar("You're back online");
        }

        isOffline = false;
      } else {
        showSnackbar("You are currently offline");
        isOffline = true;
      }
    }

    function showSnackbar(msg) {
      document.getElementById("snackbar-msg").innerHTML = msg;

      document.body.classList.add("snackbar--show");

      clearTimeout(snackbarTimeoutHide);

      snackbarTimeoutHide = setTimeout(() => {
        document.body.classList.remove("snackbar--show");
      }, snackbarTimeToHide);
    }
  });
}
