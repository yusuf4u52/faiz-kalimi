(function () {
    'use strict';

    var menuButton = document.getElementById('accountMenuButton');
    var menu = document.getElementById('accountMenu');

    function closeMenu(restoreFocus) {
        if (!menu || !menuButton || menu.hidden) {
            return;
        }
        menu.hidden = true;
        menuButton.setAttribute('aria-expanded', 'false');
        if (restoreFocus) {
            menuButton.focus();
        }
    }

    if (menuButton && menu) {
        menuButton.addEventListener('click', function () {
            var opening = menu.hidden;
            menu.hidden = !opening;
            menuButton.setAttribute('aria-expanded', opening ? 'true' : 'false');
        });

        document.addEventListener('click', function (event) {
            if (menu.hidden) {
                return;
            }
            if (!menu.contains(event.target) && !menuButton.contains(event.target)) {
                closeMenu(false);
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !menu.hidden) {
                event.preventDefault();
                closeMenu(true);
            }
        });
    }

    var printFrame = document.getElementById('printFrame');
    var printButton = document.getElementById('printButton');

    function printReport() {
        if (!printFrame || !printFrame.contentWindow) {
            return;
        }

        function invokePrint() {
            try {
                printFrame.contentWindow.focus();
                printFrame.contentWindow.print();
            } catch (error) {
                // Printing is still available from the browser menu.
            }
        }

        var ready = false;
        try {
            ready = !!printFrame.contentDocument
                && printFrame.contentDocument.readyState === 'complete'
                && !!printFrame.contentDocument.body
                && printFrame.contentDocument.body.children.length > 0;
        } catch (error) {
            ready = false;
        }

        if (ready) {
            invokePrint();
        } else {
            printFrame.addEventListener('load', invokePrint, { once: true });
        }
    }

    if (printButton) {
        printButton.addEventListener('click', function () {
            closeMenu(false);
            printReport();
        });
    }

    var refreshForm = document.getElementById('refreshForm');
    var refreshStatus = document.getElementById('refreshStatus');
    if (refreshForm) {
        refreshForm.addEventListener('submit', function () {
            closeMenu(false);
            if (refreshStatus) {
                refreshStatus.hidden = false;
            }

            var refreshButton = document.getElementById('refreshButton');
            if (refreshButton) {
                refreshButton.disabled = true;
                var label = refreshButton.querySelector('.menu-item-label');
                if (label) {
                    label.textContent = 'Checking for updates\u2026';
                }
            }
        });
    }

    var dialog = document.getElementById('payDialog');
    if (!dialog) {
        return;
    }

    var listView = dialog.querySelector('[data-pay-view="list"]');
    var qrView = dialog.querySelector('[data-pay-view="qr"]');
    var dialogTitle = document.getElementById('payDialogTitle');
    var dialogBody = dialog.querySelector('.pay-dialog-body');
    var qrTitle = document.getElementById('qrTitle');
    var qrKind = document.getElementById('qrKind');
    var qrAmount = document.getElementById('qrAmount');
    var qrCode = document.getElementById('qrCode');
    var qrPayee = document.getElementById('qrPayee');
    var closeButton = dialog.querySelector('[data-dialog-close]');
    var backButton = dialog.querySelector('[data-qr-back]');
    var items = Array.prototype.slice.call(dialog.querySelectorAll('.pay-item'));
    var qrTriggers = Array.prototype.slice.call(dialog.querySelectorAll('[data-qr-trigger]'));
    var lastTrigger = null;
    var lastQrTrigger = null;
    var defaultTitle = 'Choose what to pay';

    if (!listView || !qrView) {
        return;
    }

    if (typeof qrcode !== 'undefined' && qrcode.stringToBytesFuncs && qrcode.stringToBytesFuncs['UTF-8']) {
        qrcode.stringToBytes = qrcode.stringToBytesFuncs['UTF-8'];
    }

    function updatePointerMode() {
        var coarse = false;
        if (window.matchMedia) {
            coarse = window.matchMedia('(pointer: coarse)').matches;
        }
        dialog.classList.toggle('is-touch', coarse);
        dialog.classList.toggle('is-pointer', !coarse);
    }

    function scrollDialogTop() {
        if (dialogBody) {
            dialogBody.scrollTop = 0;
        }
    }

    function showList(focusTarget) {
        if (dialogTitle) {
            dialogTitle.textContent = defaultTitle;
        }
        qrView.hidden = true;
        listView.hidden = false;
        scrollDialogTop();
        if (focusTarget) {
            focusTarget.focus();
        }
    }

    function showQr(trigger) {
        if (typeof qrcode === 'undefined' || !qrCode || !qrView) {
            return;
        }

        var href = trigger.getAttribute('data-upi') || '';
        var qr;
        try {
            qr = qrcode(0, 'M');
            qr.addData(href);
            qr.make();
        } catch (error) {
            return;
        }

        lastQrTrigger = trigger;
        qrCode.innerHTML = qr.createSvgTag(4, 8);
        var svg = qrCode.querySelector('svg');
        if (svg) {
            svg.setAttribute('role', 'img');
            svg.setAttribute('aria-label', 'UPI payment QR code');
            svg.removeAttribute('width');
            svg.removeAttribute('height');
        }

        if (dialogTitle) {
            dialogTitle.textContent = 'Scan to pay';
        }
        if (qrTitle) {
            qrTitle.textContent = trigger.getAttribute('data-title') || '';
        }
        if (qrKind) {
            qrKind.textContent = trigger.getAttribute('data-detail') || '';
        }
        if (qrAmount) {
            qrAmount.textContent = trigger.getAttribute('data-amount') || '';
        }
        if (qrPayee) {
            qrPayee.textContent = trigger.getAttribute('data-payee') ? 'UPI ID: ' + trigger.getAttribute('data-payee') : '';
        }

        listView.hidden = true;
        qrView.hidden = false;
        scrollDialogTop();
        qrView.focus();
    }

    function openDialog(section, sectionLabel, trigger) {
        lastTrigger = trigger;
        lastQrTrigger = null;
        defaultTitle = section ? 'Pay ' + sectionLabel : 'Choose what to pay';

        items.forEach(function (item) {
            item.hidden = !!section && item.getAttribute('data-section') !== section;
        });

        if (dialogTitle) {
            dialogTitle.textContent = defaultTitle;
        }

        qrCode.innerHTML = '';
        updatePointerMode();
        qrView.hidden = true;
        listView.hidden = false;
        scrollDialogTop();

        if (typeof dialog.showModal === 'function') {
            dialog.showModal();
        } else {
            dialog.setAttribute('open', '');
        }
        document.documentElement.classList.add('dialog-open');
    }

    function closeDialog() {
        if (typeof dialog.close === 'function') {
            dialog.close();
        } else {
            dialog.removeAttribute('open');
            cleanupDialog();
        }
    }

    function cleanupDialog() {
        document.documentElement.classList.remove('dialog-open');
        qrCode.innerHTML = '';
        qrView.hidden = true;
        listView.hidden = false;
        if (lastTrigger && document.contains(lastTrigger)) {
            lastTrigger.focus();
        }
    }

    Array.prototype.forEach.call(document.querySelectorAll('[data-pay-open]'), function (trigger) {
        trigger.addEventListener('click', function () {
            openDialog(
                trigger.getAttribute('data-section') || '',
                trigger.getAttribute('data-section-label') || '',
                trigger
            );
        });
    });

    qrTriggers.forEach(function (trigger) {
        trigger.addEventListener('click', function () {
            showQr(trigger);
        });
    });

    if (closeButton) {
        closeButton.addEventListener('click', closeDialog);
    }

    if (backButton) {
        backButton.addEventListener('click', function () {
            showList(lastQrTrigger);
        });
    }

    dialog.addEventListener('click', function (event) {
        if (event.target === dialog) {
            closeDialog();
        }
    });

    dialog.addEventListener('close', cleanupDialog);
})();
