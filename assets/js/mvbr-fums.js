/**
 * FUMS: the read report API.Bible requires on the web for the versions
 * licensed from it (ARA, ARC, NAA, NTLH, NVT, NLT, NTV, The Message).
 *
 * Each passage of those versions comes with a token. When a person sees it
 * (a tooltip opened, or a Bible Verse block on the page for 5 seconds), the
 * browser sends ONE small GET to fums.api.bible with the token and two random
 * ids kept in the browser. No user id, no cookie. Bots never report.
 *
 * @package Midvash_Bible_References
 */
(function() {
    'use strict';

    var DEVICE_KEY = 'mvbr-fums-device';
    var SESSION_KEY = 'mvbr-fums-session';
    var BOT_UA = /bot|crawl|spider|slurp|headless|lighthouse|preview|facebookexternalhit|embedly|pingdom|monitor/i;
    var MIN_VISIBLE_MS = 5000;
    var sent = {};

    function randomId() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }
        return Date.now().toString(36) + Math.random().toString(36).slice(2);
    }

    function storedId(storage, key) {
        try {
            var existing = storage && storage.getItem(key);
            if (existing) {
                return existing;
            }
            var id = randomId();
            if (storage) {
                storage.setItem(key, id);
            }
            return id;
        } catch (e) {
            return randomId();
        }
    }

    function isBot() {
        return !!navigator.webdriver || BOT_UA.test(navigator.userAgent || '');
    }

    function send(token) {
        var local = null;
        var session = null;
        try { local = window.localStorage; } catch (e) { /* blocked */ }
        try { session = window.sessionStorage; } catch (e) { /* blocked */ }
        var url = 'https://fums.api.bible/f3?t=' + encodeURIComponent(token) +
            '&dId=' + encodeURIComponent(storedId(local, DEVICE_KEY)) +
            '&sId=' + encodeURIComponent(storedId(session, SESSION_KEY));
        if (window.fetch) {
            window.fetch(url, { mode: 'no-cors', keepalive: true }).catch(function() {});
        } else {
            new Image().src = url;
        }
    }

    /**
     * Reports one view of a passage, once per token per page.
     *
     * @param {string}  token     FUMS token from the passage.
     * @param {boolean} immediate True when the person already looked at it (a tooltip they opened).
     */
    function report(token, immediate) {
        if (!token || sent[token] || isBot()) {
            return;
        }
        sent[token] = true;
        if (immediate) {
            send(token);
            return;
        }
        // Text already on the page counts after 5 seconds of the page visible.
        var visibleMs = 0;
        var since = document.visibilityState === 'visible' ? Date.now() : 0;
        var tick = window.setInterval(function() {
            var now = Date.now();
            if (since) {
                visibleMs += now - since;
            }
            since = document.visibilityState === 'visible' ? now : 0;
            if (visibleMs >= MIN_VISIBLE_MS) {
                window.clearInterval(tick);
                send(token);
            }
        }, 1000);
        window.addEventListener('pagehide', function() { window.clearInterval(tick); }, { once: true });
    }

    window.mvbrReportFums = report;

    function scan() {
        var nodes = document.querySelectorAll('[data-mvbr-fums]');
        for (var i = 0; i < nodes.length; i++) {
            report(nodes[i].getAttribute('data-mvbr-fums'), false);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', scan);
    } else {
        scan();
    }
})();
