// The Close button on a page that is usually reached by scanning a code, such as Drivers Packages.
// A browser lets a script close only a tab that a script opened. The scanner opens the page in
// the same tab, so closing does nothing there: the button then goes back to where the user was.
(function (root) {
    'use strict';

    var KEY = 'closeTabReturn';

    // Remembers the page the user came from. A reload or a form sent from this page keeps it.
    function remember(win, doc) {
        try {
            var from = doc.referrer ? new URL(doc.referrer) : null;
            if (from && from.origin === win.location.origin && from.pathname !== win.location.pathname) {
                win.sessionStorage.setItem(KEY, from.pathname + from.search);
            }
        } catch (problem) {
            // No storage or an unreadable address: the fallback is used.
        }
    }

    function cameFrom(win) {
        try {
            return win.sessionStorage.getItem(KEY) || '';
        } catch (problem) {
            return '';
        }
    }

    // Closes the tab; when the browser refuses, goes to the remembered page or the fallback.
    function leave(win, fallback) {
        win.close();
        win.setTimeout(function () {
            if (!win.closed) {
                win.location.assign(cameFrom(win) || fallback || '/');
            }
        }, 150);
    }

    function start(win, doc) {
        remember(win, doc);
        doc.addEventListener('click', function (event) {
            var button = event.target && event.target.closest ? event.target.closest('[data-close-tab]') : null;
            if (button) {
                event.preventDefault();
                leave(win, button.getAttribute('data-close-tab'));
            }
        });
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { remember: remember, leave: leave, start: start };
    } else {
        start(root, root.document);
    }
})(this);
