/* CaptchaPress - frontend bundle.
 *
 * The CaptchaPress API (karinaco.net) is the sole authority on pass/fail; this
 * site's server talks to it, so the API key never reaches the browser. Widgets
 * are rendered EMPTY and fetch their challenge (through this site) when the
 * visitor first uses the form. The script collects what the
 * user did (answer + mouse trajectory + honeypot) and, for comment forms
 * (core + wpDiscuz), asks the non-consuming verify endpoint BEFORE the form is
 * posted so a wrong/empty/expired answer is reported inline instead of on a
 * dead-end error page.
 *
 * Slider/puzzle answers are PERCENTAGES (0..100) so a wide render and a
 * narrow render validate identically.
 *
 * Page caches (LiteSpeed Cache, WP Rocket, ...): a cached page carries a
 * token minted for someone else, possibly long expired, plus possibly stale
 * nonces. Every widget therefore tracks its token's freshness and loads a new
 * challenge as soon as the visitor starts using the form; nonce failures are
 * healed through the session endpoint (see callEndpoint()).
 */
(function () {
    'use strict';

    var DEFAULTS = {
        ajaxUrl: '',
        refreshAct: 'captchapress_refresh',
        verifyAct: 'captchapress_verify',
        sessionAct: 'captchapress_session',
        ttl: 120,
        wpdiscuzActions: ['wpdAddComment'],
        i18n: {}
    };

    /* Read the localized config lazily: page optimizers (LiteSpeed Cache's
       deferred inline JS, Autoptimize, ...) can move the inline
       CaptchaPressData block after this bundle. */
    function cfg() {
        var d = window.CaptchaPressData;
        if (d && typeof d === 'object') {
            if (!d.i18n) {
                d.i18n = {};
            }
            return d;
        }
        return DEFAULTS;
    }

    function t(key, fallback) {
        var s = cfg().i18n[key];
        return (typeof s === 'string' && s) ? s : fallback;
    }

    function ready(fn) {
        if (document.readyState !== 'loading') {
            fn();
            return;
        }
        document.addEventListener('DOMContentLoaded', fn);
    }

    function $(sel, root) {
        return (root || document).querySelector(sel);
    }

    function $$(sel, root) {
        return Array.prototype.slice.call((root || document).querySelectorAll(sel));
    }

    function perfNow() {
        return (typeof performance !== 'undefined' && performance.now) ? performance.now() : Date.now();
    }

    function inDocument(el) {
        return !!(el && document.documentElement.contains(el));
    }

    function lock(widget) {
        widget.classList.add('is-locked');
    }

    function unlock(widget) {
        widget.classList.remove('is-locked');
    }

    function setField(widget, sel, val) {
        var f = $(sel, widget);
        if (!f) {
            return;
        }
        f.value = (val == null) ? '' : (typeof val === 'string' ? val : JSON.stringify(val));
    }

    function fieldValue(widget, sel) {
        var f = $(sel, widget);
        return f ? f.value : '';
    }

    function setStatus(widget, msg) {
        var el = $('.captchapress-status', widget);
        if (el) {
            el.textContent = msg || '';
        }
    }

    function readPublic(widget) {
        try {
            return JSON.parse(widget.getAttribute('data-public') || '{}');
        } catch (e) {
            return {};
        }
    }

    /* ===== Widget <-> sibling pairing =====
     * Markup per captcha: [.captchapress-imnotrobot] .captchapress-widget
     * .captchapress-error -- siblings, in that order (the prompt box is absent
     * for the text style). Pair by adjacency first so several captchas inside
     * one <form> never cross-talk; fall back to the form scope. */
    function promptFor(widget) {
        var prev = widget.previousElementSibling;
        if (prev && prev.classList && prev.classList.contains('captchapress-imnotrobot')) {
            return prev;
        }
        if (widget.getAttribute('data-style') === 'text') {
            return null;
        }
        var form = widget.closest('form');
        return form ? form.querySelector('.captchapress-imnotrobot') : null;
    }

    function widgetForPrompt(prompt) {
        var next = prompt.nextElementSibling;
        if (next && next.classList && next.classList.contains('captchapress-widget')) {
            return next;
        }
        var form = prompt.closest('form');
        return form ? form.querySelector('.captchapress-widget') : null;
    }

    function errorFor(widget) {
        var next = widget.nextElementSibling;
        return (next && next.classList && next.classList.contains('captchapress-error')) ? next : null;
    }

    function isBypassed(widget) {
        return widget.getAttribute('data-bypass') === '1';
    }

    function isSolved(widget) {
        if (isBypassed(widget)) {
            return true;
        }
        var prompt = promptFor(widget);
        return !!(prompt && prompt.classList.contains('success-status'));
    }

    /* ===== Inline error (beneath the captcha) ===== */
    function showError(widget, msg) {
        var el = errorFor(widget);
        if (!el) {
            setStatus(widget, msg);
            return;
        }
        el.textContent = msg;
        el.hidden = false;
        el.removeAttribute('data-server');
        try {
            var r = el.getBoundingClientRect();
            if (r.top < 0 || r.bottom > (window.innerHeight || document.documentElement.clientHeight)) {
                el.scrollIntoView({block: 'center', behavior: 'smooth'});
            }
        } catch (e) { /* old browsers: no scroll */ }
    }

    function clearError(widget) {
        var el = errorFor(widget);
        if (el && !el.hidden) {
            el.hidden = true;
            el.textContent = '';
        }
    }

    /* Some hosts/plugins prepend a UTF-8 BOM, a stray notice, or whitespace
       before the real JSON body -- a plain r.json() then rejects with a
       SyntaxError. Strip leading whitespace/BOM/nbsp, advance to the first {
       or [, and parse. On failure, log the raw body so the cause is visible
       in DevTools instead of silently surfacing the generic refresh error. */
    function parseJsonResilient(text, status, url) {
        var cleaned = text.replace(/^[\s﻿\xA0]+/, '');
        var brace = cleaned.indexOf('{');
        var bracket = cleaned.indexOf('[');
        var start = -1;
        if (brace >= 0 && bracket >= 0) {
            start = Math.min(brace, bracket);
        } else if (brace >= 0) {
            start = brace;
        } else if (bracket >= 0) {
            start = bracket;
        }
        if (start > 0) {
            cleaned = cleaned.substring(start);
        }
        try {
            return JSON.parse(cleaned);
        } catch (e) {
            if (typeof console !== 'undefined' && console.error) {
                console.error('[Karina Captcha] non-JSON response from ' + url + ' (status ' + status + '):', text);
            }
            throw e;
        }
    }

    function postForm(url, data) {
        var body = [];
        Object.keys(data).forEach(function (k) {
            body.push(encodeURIComponent(k) + '=' + encodeURIComponent(data[k]));
        });
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
            body: body.join('&')
        }).then(function (r) {
            return r.text().then(function (text) {
                return parseJsonResilient(text, r.status, url);
            });
        });
    }

    function postJson(url, data, nonce) {
        var headers = {'Content-Type': 'application/json'};
        if (nonce) {
            headers['X-WP-Nonce'] = nonce;
        }
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: headers,
            body: JSON.stringify(data || {})
        }).then(function (r) {
            return r.text().then(function (text) {
                return parseJsonResilient(text, r.status, url);
            });
        });
    }

    /* ===== Transport: REST first, admin-ajax fallback, nonce self-healing =====
     *
     * REST is primary because admin-ajax.php fires admin_init, where some
     * security plugins wp_die() for logged-out users. admin-ajax remains the
     * fallback for sites with the REST API disabled.
     *
     * A page served from a full-page cache can carry nonces that expired
     * long ago (LiteSpeed keeps pages for days). A nonce rejection triggers ONE
     * renewal through the session endpoint, then the request is retried. */
    function isNonceFailure(res) {
        if (res === -1 || res === '-1') {
            return true; // admin-ajax check_ajax_referer() failure.
        }
        return !!(res && typeof res === 'object' &&
            (res.code === 'rest_cookie_invalid_nonce' || res.code === 'captchapress_bad_nonce'));
    }

    var sessionPromise = null;

    function renewSession() {
        if (sessionPromise) {
            return sessionPromise;
        }
        var d = cfg();

        function unwrap(res) {
            if (res && res.success && res.data) {
                return res.data;
            }
            throw new Error('session renewal failed');
        }

        // admin-ajax first: it resolves a logged-in user from the auth cookie,
        // so the minted nonces match that user. REST (anonymous) second.
        var first = d.ajaxUrl
            ? postForm(d.ajaxUrl, {action: d.sessionAct || 'captchapress_session'}).then(unwrap)
            : Promise.reject(new Error('no admin-ajax url'));

        sessionPromise = first.catch(function () {
            if (!d.restSessionUrl) {
                throw new Error('no session endpoint');
            }
            return postJson(d.restSessionUrl, {}, null).then(unwrap);
        }).then(function (data) {
            if (data.restNonce) {
                d.restNonce = data.restNonce;
            }
            if (data.ajaxNonce) {
                d.ajaxNonce = data.ajaxNonce;
                $$('.captchapress-widget').forEach(function (w) {
                    w.setAttribute('data-nonce', data.ajaxNonce);
                });
            }
            return true;
        });

        // Allow a later renewal (e.g. a tab left open overnight).
        sessionPromise.then(function () {
            sessionPromise = null;
        }, function () {
            sessionPromise = null;
        });
        return sessionPromise;
    }

    /* kind: 'refresh' | 'verify'. payload keys are identical for both
       transports. Resolves with the parsed JSON envelope. */
    function callEndpoint(kind, widget, payload) {
        var d = cfg();
        var restUrl = kind === 'verify' ? d.restVerifyUrl : d.restUrl;
        var act = kind === 'verify' ? (d.verifyAct || 'captchapress_verify') : (d.refreshAct || 'captchapress_refresh');

        function viaRest() {
            return postJson(restUrl, payload, cfg().restNonce || '');
        }

        function viaAjax() {
            var body = {action: act, nonce: widget.getAttribute('data-nonce') || cfg().ajaxNonce || ''};
            Object.keys(payload).forEach(function (k) {
                body[k] = payload[k];
            });
            return postForm(cfg().ajaxUrl, body);
        }

        function withRenewal(fn) {
            return fn().then(function (res) {
                if (!isNonceFailure(res)) {
                    return res;
                }
                return renewSession().then(fn, function () {
                    return res;
                });
            });
        }

        if (!restUrl) {
            return withRenewal(viaAjax);
        }
        return withRenewal(viaRest).then(function (res) {
            // A core REST error (route missing, REST disabled/locked down by a
            // security plugin) -> try admin-ajax instead. Our own errors are
            // prefixed captchapress_ and are returned as-is.
            if (res && typeof res.code === 'string' && res.code.indexOf('rest_') === 0 && d.ajaxUrl) {
                return withRenewal(viaAjax);
            }
            return res;
        }, function (err) {
            if (!d.ajaxUrl) {
                throw err;
            }
            return withRenewal(viaAjax);
        });
    }

    /* ===== Token freshness =====
     * __cpExpires: perf-clock deadline of the current token.
     * __cpStale:   the token must not be trusted (page may come from a cache,
     *              duplicate of a cloned widget, or obviously expired).
     * __cpFetched: the token was fetched by this page (expiry is exact). */
    var claimed = {};

    function ttlOf(widget) {
        var v = parseInt(widget.getAttribute('data-ttl'), 10);
        if (!(v > 0)) {
            v = parseInt(cfg().ttl, 10);
        }
        return v > 0 ? v : 120;
    }

    function marginMs(widget) {
        return Math.min(20, Math.max(5, ttlOf(widget) / 6)) * 1000;
    }

    function initFreshness(widget) {
        var ttl = ttlOf(widget);
        var issued = parseInt(widget.getAttribute('data-issued'), 10);
        var age = issued > 0 ? (Date.now() / 1000 - issued) : 0;
        widget.__cpExpires = perfNow() + Math.max(0, ttl - Math.max(0, age)) * 1000;
        widget.__cpFetched = false;

        var token = widget.getAttribute('data-token') || '';
        var owner = token ? claimed[token] : null;
        // Same token as another live widget => this one is a clone (wpDiscuz
        // builds reply forms by copying a template form).
        var duplicate = !!(owner && owner !== widget && inDocument(owner));
        if (!duplicate && token) {
            claimed[token] = widget;
        }

        widget.__cpStale = widget.getAttribute('data-fresh') === 'lazy' ||
            duplicate ||
            age > ttl - marginMs(widget) / 1000 ||
            age < -300; // Client clock far behind the server: can't judge -> refresh once.
    }

    function markFresh(widget, token) {
        widget.__cpStale = false;
        widget.__cpFetched = true;
        widget.__cpExpires = perfNow() + ttlOf(widget) * 1000;
        if (token) {
            claimed[token] = widget;
        }
    }

    function needsRefresh(widget) {
        return !!widget.__cpStale || perfNow() > (widget.__cpExpires || 0) - marginMs(widget);
    }

    /* Load a new challenge if the current one can't be trusted. Solved
       widgets are left alone here -- the submit-time check handles them. */
    function ensureFresh(widget) {
        if (!needsRefresh(widget) || isSolved(widget)) {
            return Promise.resolve(true);
        }
        return refresh(widget);
    }

    /* Resolves true on success, false on failure. Concurrent calls for one
       widget share a single request. */
    function refresh(widget, opts) {
        opts = opts || {};
        if (widget.__cpRefreshing) {
            return widget.__cpRefreshing;
        }
        var active = document.activeElement;
        var hadTextFocus = !!(active && widget.contains(active) && active.classList.contains('captchapress-text-input'));

        lock(widget);
        setStatus(widget, '');

        var p = callEndpoint('refresh', widget, {style: widget.getAttribute('data-style') || ''}).then(function (res) {
            // The CaptchaPress API is down and this site fails open: let the
            // visitor submit without a challenge (the server agrees).
            if (res && res.success === false && res.data && res.data.bypass) {
                bypassWidget(widget);
                return true;
            }
            if (!res || !res.success || !res.data) {
                // Surface a descriptive, server-provided message when present --
                // e.g. the rate-limit 429 ("Too many requests...") or the
                // expired-nonce 403 -- instead of the generic refresh notice.
                // REST errors carry res.message; admin-ajax errors carry
                // res.data.message.
                var serverMsg = '';
                if (res) {
                    if (typeof res.message === 'string' && res.message) {
                        serverMsg = res.message;
                    } else if (res.data && typeof res.data.message === 'string') {
                        serverMsg = res.data.message;
                    }
                }
                var failure = new Error('refresh failed');
                failure.userMessage = serverMsg;
                throw failure;
            }
            widget.removeAttribute('data-bypass'); // The API is back.
            widget.setAttribute('data-token', res.data.token);
            widget.setAttribute('data-public', JSON.stringify(res.data.public || {}));
            widget.setAttribute('data-style', res.data.style);
            if (parseInt(res.data.ttl, 10) > 0) {
                // The API's lifetime for this challenge (it clamps the setting).
                widget.setAttribute('data-ttl', String(parseInt(res.data.ttl, 10)));
            }
            setField(widget, '.captchapress-token-field', res.data.token);
            setField(widget, '.captchapress-answer-field', '');
            setField(widget, '.captchapress-trajectory-field', '');

            // Server-rendered HTML keeps the reloaded challenge visually
            // identical to a fresh page load -- no parallel JS template to
            // keep in sync (which used to drop the text-captcha SVG etc).
            var stage = $('.captchapress-stage', widget);
            if (stage && typeof res.data.html === 'string') {
                stage.innerHTML = res.data.html;
            }
            markFresh(widget, res.data.token);
            attach(widget);
            if (hadTextFocus) {
                var input = $('.captchapress-text-input', widget);
                if (input) {
                    input.focus();
                }
            }
            return true;
        }).catch(function (err) {
            if (typeof console !== 'undefined' && console.error) {
                console.error('[Karina Captcha] refresh failed:', err);
            }
            // Callers can opt out of the default "Could not refresh." status
            // message and handle the failure themselves.
            if (typeof opts.onError === 'function') {
                opts.onError(err);
                return false;
            }
            var msg = (err && err.userMessage) ? err.userMessage : t('refreshError', 'Could not refresh.');
            var loading = $('.captchapress-loading', widget);
            if (loading) {
                loading.parentNode.removeChild(loading);
            }
            setStatus(widget, msg);
            return false;
        }).then(function (ok) {
            unlock(widget);
            widget.__cpRefreshing = null;
            return ok;
        });

        widget.__cpRefreshing = p;
        return p;
    }

    /* ===== Fail-open bypass =====
     * The CaptchaPress API could not serve a challenge and the site is set to
     * accept submissions meanwhile. Show a short notice in place of the
     * challenge and treat the widget as solved; the token fields stay empty,
     * which the server accepts only while the API is down. */
    function bypassWidget(widget, message) {
        widget.setAttribute('data-bypass', '1');
        widget.setAttribute('data-token', '');
        setField(widget, '.captchapress-token-field', '');
        setField(widget, '.captchapress-answer-field', '');
        setField(widget, '.captchapress-trajectory-field', '');
        widget.__cpStale = false;

        var stage = $('.captchapress-stage', widget);
        if (stage) {
            var note = document.createElement('div');
            note.className = 'captchapress-bypass';
            note.textContent = message || t('bypass', 'The security check is unavailable right now. You can submit the form.');
            stage.innerHTML = '';
            stage.appendChild(note);
        }
        clearError(widget);

        var prompt = promptFor(widget);
        if (prompt) {
            prompt.classList.add('success-status');
        }
    }

    /* ===== Mouse trajectory recorder =====
     * Keeps the newest MAX_POINTS samples: the shapes style records every move
     * over the widget, and the API only needs a recent window. */
    var MAX_POINTS = 1000;

    function Tracker() {
        this.points = [];
        this.start = 0;
    }

    Tracker.prototype.begin = function () {
        this.points = [];
        this.start = perfNow();
    };
    Tracker.prototype.push = function (clientX, clientY) {
        this.points.push({x: clientX, y: clientY, t: Math.round(perfNow() - this.start)});
        if (this.points.length > MAX_POINTS) {
            this.points.shift();
        }
    };
    Tracker.prototype.serialize = function () {
        return JSON.stringify(this.points);
    };

    function clamp(v, lo, hi) {
        return Math.max(lo, Math.min(hi, v));
    }

    function makeDragger(cfgDrag) {
        // Shared drag helper. cfgDrag = { target, onStart, onMove, onEnd }.
        var dragging = false;

        function start(ev) {
            ev.preventDefault();
            dragging = true;
            var p = pointer(ev);
            if (cfgDrag.onStart) {
                cfgDrag.onStart(p);
            }
            document.addEventListener('mousemove', move);
            document.addEventListener('mouseup', end);
            document.addEventListener('touchmove', move, {passive: false});
            document.addEventListener('touchend', end);
            document.addEventListener('touchcancel', end);
        }

        function move(ev) {
            if (!dragging) {
                return;
            }
            if (ev.cancelable) {
                ev.preventDefault();
            }
            var p = pointer(ev);
            if (cfgDrag.onMove) {
                cfgDrag.onMove(p);
            }
        }

        function end() {
            if (!dragging) {
                return;
            }
            dragging = false;
            document.removeEventListener('mousemove', move);
            document.removeEventListener('mouseup', end);
            document.removeEventListener('touchmove', move);
            document.removeEventListener('touchend', end);
            document.removeEventListener('touchcancel', end);
            if (cfgDrag.onEnd) {
                cfgDrag.onEnd();
            }
        }

        function pointer(ev) {
            if (ev.touches && ev.touches.length) {
                return {x: ev.touches[0].clientX, y: ev.touches[0].clientY};
            }
            if (ev.changedTouches && ev.changedTouches.length) {
                return {x: ev.changedTouches[0].clientX, y: ev.changedTouches[0].clientY};
            }
            return {x: ev.clientX, y: ev.clientY};
        }

        cfgDrag.target.addEventListener('mousedown', start);
        cfgDrag.target.addEventListener('touchstart', start, {passive: false});
    }

    /* ===== Slider =====
     *
     * The answer pct represents the HANDLE CENTER's position as a percentage
     * of the track width. The visual target highlight is positioned with
     * `left: target_pct%; transform: translateX(-50%)` so when pct === target_pct
     * the handle center sits exactly over the target. Server validates with a
     * ±tolerance_pct margin so small rendering differences don't bite.
     */
    function initSlider(widget) {
        var handle = $('.captchapress-slider-handle', widget);
        var track = $('.captchapress-slider-track', widget);
        var targetEl = $('.captchapress-slider-target', widget);
        if (!handle || !track) {
            return;
        }

        var tracker = new Tracker();
        var startClientX = 0;
        var startLeft = 0;
        var succeeded = false;
        var currentPct = 0;
        var successTimer = 0;
        // Target pct comes from the visible marker's inline `left:X%` style.
        // The server no longer puts target_pct in the JSON payload (see C1 in
        // the audit) -- this is the only place the JS can find it, and a bot
        // would have to do the same DOM read (or visual analysis) to bypass.
        var targetPct = 50;
        if (targetEl && targetEl.style && targetEl.style.left) {
            var parsed = parseFloat(targetEl.style.left);
            if (!isNaN(parsed)) {
                targetPct = parsed;
            }
        }
        // Mirrors the server tolerance for the slider (Challenge::slider).
        var tolerancePct = 2;

        function applyLeftPx(leftPx) {
            if (succeeded) {
                return;
            }
            var trackRect = track.getBoundingClientRect();
            var handleW = handle.offsetWidth || 36;
            leftPx = clamp(leftPx, 0, Math.max(0, trackRect.width - handleW));
            handle.style.left = leftPx + 'px';
            var centerPx = leftPx + handleW / 2;
            currentPct = trackRect.width > 0 ? (centerPx / trackRect.width) * 100 : 0;
            setField(widget, '.captchapress-answer-field', JSON.stringify({pct: Math.round(currentPct * 100) / 100}));
        }

        makeDragger({
            target: handle,
            onStart: function (p) {
                // Picking the handle back up cancels a pending success: if the
                // user is still fiddling, they haven't committed to their answer.
                if (successTimer) {
                    clearTimeout(successTimer);
                    successTimer = 0;
                }
                tracker.begin();
                tracker.push(p.x, p.y);
                startClientX = p.x;
                startLeft = parseFloat(handle.style.left || '0');
            },
            onMove: function (p) {
                tracker.push(p.x, p.y);
                applyLeftPx(startLeft + (p.x - startClientX));
            },
            onEnd: function () {
                setField(widget, '.captchapress-trajectory-field', tracker.serialize());
                // Success only fires after release, and only if the handle was
                // dropped inside the target window.
                if (!succeeded && Math.abs(currentPct - targetPct) <= tolerancePct) {
                    successTimer = setTimeout(function () {
                        successTimer = 0;
                        succeeded = true;
                        triggerCaptchaSuccess(widget);
                    }, 500);
                }
            }
        });
    }

    /* Visual-only success handler. The hidden answer/token/trajectory fields are
       already populated by the per-style handler -- we only flip presentation
       classes and animate the widget out of view. The server remains the sole
       authority on pass/fail. */
    function triggerCaptchaSuccess(widget) {
        var icon = $('.icon.key', widget);
        if (icon) {
            icon.classList.add('success-status');
        }
        clearError(widget);

        var prompt = promptFor(widget);
        if (prompt) {
            prompt.classList.add('success-status');
        }
        if (widget.getAttribute('data-style') !== 'text') {
            slideUpHide(widget);
        }
    }

    /* jQuery-style slideUp: collapse height + vertical padding/margin + opacity,
       then set display:none. Uses Web Animations API to match the existing
       show/hide handlers in this file. */
    function slideUpHide(el) {
        if (el.__cpHiding) {
            return;
        }
        el.__cpHiding = true;

        var cs = window.getComputedStyle(el);
        var startHeight = el.offsetHeight;
        var keyframesStart = {
            height: startHeight + 'px',
            opacity: 1,
            paddingTop: cs.paddingTop,
            paddingBottom: cs.paddingBottom,
            marginTop: cs.marginTop,
            marginBottom: cs.marginBottom,
            borderTopWidth: cs.borderTopWidth,
            borderBottomWidth: cs.borderBottomWidth
        };
        var keyframesEnd = {
            height: '0px',
            opacity: 0,
            paddingTop: '0px',
            paddingBottom: '0px',
            marginTop: '0px',
            marginBottom: '0px',
            borderTopWidth: '0px',
            borderBottomWidth: '0px'
        };

        var prevOverflow = el.style.overflow;
        el.style.overflow = 'hidden';

        if (typeof el.animate !== 'function') {
            el.style.display = 'none';
            el.style.overflow = prevOverflow;
            return;
        }

        var anim = el.animate([keyframesStart, keyframesEnd], {
            duration: 400,
            easing: 'ease-in-out',
            fill: 'forwards'
        });
        anim.onfinish = function () {
            el.style.display = 'none';
            el.style.overflow = prevOverflow;
        };
    }

    /* ===== Puzzle =====
     *
     * The piece is an SVG <g> positioned via `transform`; the SVG scales to the
     * container. The control track + handle below uses CSS pixels. The answer
     * pct represents how far along the handle's range (0..max travel) the
     * handle currently is - we mirror that fraction into the piece's SVG-space
     * range (0..boardW-pieceW).
     */
    function initPuzzle(widget) {
        var pub = readPublic(widget);
        var board = $('.captchapress-puzzle-board', widget);
        var piece = $('.captchapress-puzzle-piece', widget);
        var slot = $('.captchapress-puzzle-slot', widget);
        var track = $('.captchapress-puzzle-track', widget);
        var handle = $('.captchapress-puzzle-handle', widget);
        if (!board || !piece || !track || !handle) {
            return;
        }

        var boardW = pub.board_w || 320;
        var pieceW = pub.piece || 50;
        var targetY = (pub.target_y == null) ? 0 : parseFloat(pub.target_y);
        var maxXvb = Math.max(1, boardW - pieceW);

        // Target pct comes from the slot's `transform="translate(X Y)"` -- the
        // JSON payload no longer carries target_pct or slot_x (see C1 in the
        // audit).
        var targetPct = 50;
        if (slot) {
            var tr = slot.getAttribute('transform') || '';
            var m = tr.match(/translate\(\s*([+\-0-9.]+)/);
            if (m) {
                var slotX = parseFloat(m[1]);
                if (!isNaN(slotX)) {
                    targetPct = (slotX / maxXvb) * 100;
                }
            }
        }
        // Mirrors the server tolerance for the puzzle (Challenge::puzzle).
        var tolerancePct = 1.5;

        handle.style.left = '0px';
        piece.setAttribute('transform', 'translate(0 ' + targetY + ')');

        var tracker = new Tracker();
        var startClientX = 0;
        var startLeft = 0;
        var succeeded = false;
        var currentPct = 0;
        var widgetTimer = 0;

        function trackMaxLeft() {
            // If the track hasn't laid out yet (zero width during init), fall
            // back to the widget's own width so the handle can still move.
            var trackW = track.getBoundingClientRect().width;
            if (trackW < 60) {
                trackW = widget.getBoundingClientRect().width - 28; // minus widget padding
            }
            var handleW = handle.offsetWidth || 48;
            return Math.max(20, trackW - handleW);
        }

        function applyLeftPx(leftPx) {
            if (succeeded) {
                return;
            }
            var maxLeftPx = trackMaxLeft();
            leftPx = clamp(leftPx, 0, maxLeftPx);
            handle.style.left = leftPx + 'px';

            currentPct = (leftPx / maxLeftPx) * 100;
            var pieceX = currentPct / 100 * maxXvb;
            piece.setAttribute('transform', 'translate(' + pieceX + ' ' + targetY + ')');
            setField(widget, '.captchapress-answer-field', JSON.stringify({pct: Math.round(currentPct * 100) / 100}));
        }

        makeDragger({
            target: handle,
            onStart: function (p) {
                if (widgetTimer) {
                    clearTimeout(widgetTimer);
                    widgetTimer = 0;
                }
                tracker.begin();
                tracker.push(p.x, p.y);
                startClientX = p.x;
                startLeft = parseFloat(handle.style.left || '0');
            },
            onMove: function (p) {
                tracker.push(p.x, p.y);
                applyLeftPx(startLeft + (p.x - startClientX));
            },
            onEnd: function () {
                setField(widget, '.captchapress-trajectory-field', tracker.serialize());
                if (succeeded || Math.abs(currentPct - targetPct) > tolerancePct) {
                    return;
                }
                succeeded = true;

                // Timeline per UX spec:
                //   0ms   -> .icon.puzzle gets .success-status
                //   500ms -> prompt box gets .success-status AND the widget
                //            slides out of view.
                var icon = $('.icon.puzzle', widget);
                if (icon) {
                    icon.classList.add('success-status');
                }

                widgetTimer = setTimeout(function () {
                    widgetTimer = 0;
                    triggerCaptchaSuccess(widget);
                }, 500);
            }
        });
    }

    /* ===== Shapes =====
     *
     * The shapes captcha never ships colour info to the client (see C3), so the
     * JS cannot know the correct set on its own. The Confirm button asks the
     * SERVER through the non-consuming verify endpoint.
     *
     *   - correct   -> play the shared success animation.
     *   - incorrect -> show a warning and auto-refresh to a new set of shapes.
     *
     * On a wrong answer the server also invalidates that challenge, so the
     * endpoint can't be used to brute-force the answer; it's rate limited too.
     */
    function initShapes(widget) {
        var selected = {};
        var tracker = new Tracker();
        tracker.begin();

        widget.addEventListener('mousemove', function (ev) {
            tracker.push(ev.clientX, ev.clientY);
        });
        widget.addEventListener('touchmove', function (ev) {
            if (ev.touches && ev.touches.length) {
                tracker.push(ev.touches[0].clientX, ev.touches[0].clientY);
            }
        }, {passive: true});

        $$('.captchapress-shape', widget).forEach(function (btn) {
            btn.addEventListener('click', function () {
                var id = btn.getAttribute('data-id');
                var pressed = btn.getAttribute('aria-pressed') === 'true';
                btn.setAttribute('aria-pressed', pressed ? 'false' : 'true');
                if (pressed) {
                    delete selected[id];
                } else {
                    selected[id] = true;
                }
                writeAnswer();
            });
        });

        function writeAnswer() {
            var ids = Object.keys(selected).map(function (k) {
                return parseInt(k, 10);
            });
            setField(widget, '.captchapress-answer-field', JSON.stringify(ids));
            setField(widget, '.captchapress-trajectory-field', tracker.serialize());
        }

        var submit = $('.captchapress-shapes-submit', widget);
        if (submit) {
            submit.addEventListener('click', function (ev) {
                ev.preventDefault();
                writeAnswer();
                if (Object.keys(selected).length === 0) {
                    setStatus(widget, t('shapesEmpty', 'Please select at least one shape.'));
                    return;
                }
                verifyShapes(widget);
            });
        }
    }

    function verifyPayload(widget) {
        return {
            token: widget.getAttribute('data-token') || fieldValue(widget, '.captchapress-token-field'),
            answer: fieldValue(widget, '.captchapress-answer-field'),
            trajectory: fieldValue(widget, '.captchapress-trajectory-field') || '[]'
        };
    }

    /* Ask the server whether the committed shapes selection is correct, then
       drive the UI: success animation on a hit, warning + auto-refresh on a miss.
       Non-consuming on the server side, so the token survives for the host form's
       real submit. */
    function verifyShapes(widget) {
        lock(widget);
        setStatus(widget, '');

        return callEndpoint('verify', widget, verifyPayload(widget)).then(function (res) {
            if (res && res.success && res.data && res.data.correct) {
                unlock(widget);
                triggerCaptchaSuccess(widget);
                return;
            }
            // Incorrect / expired / rate-limited. Prefer a descriptive server
            // message (e.g. the rate-limit notice) over the generic warning.
            var msg = (res && typeof res.message === 'string' && res.message) ? res.message
                : (res && res.data && typeof res.data.message === 'string') ? res.data.message
                    : t('shapesError', 'That selection was not correct. Please try again.');
            unlock(widget);
            refresh(widget).then(function () {
                setStatus(widget, msg);
            });
        }).catch(function (err) {
            // Endpoint unreachable: don't trap the user in a loop. The selection
            // is already in the hidden answer field, so fall back to letting the
            // host form's submit validate it server-side.
            unlock(widget);
            if (typeof console !== 'undefined' && console.error) {
                console.error('[Karina Captcha] shapes verify failed:', err);
            }
        });
    }

    /* ===== Text ===== */
    function initText(widget) {
        var input = $('.captchapress-text-input', widget);
        if (!input) {
            return;
        }
        input.addEventListener('input', function () {
            setField(widget, '.captchapress-answer-field', input.value.toUpperCase());
            clearError(widget);
        });
    }

    function attach(widget) {
        var style = widget.getAttribute('data-style');
        if (style === 'slider') {
            initSlider(widget);
        } else if (style === 'puzzle') {
            initPuzzle(widget);
        } else if (style === 'shapes') {
            initShapes(widget);
        } else if (style === 'text') {
            initText(widget);
        }

        // Reload button lives outside the stage so it survives stage replaces;
        // guard with a binding flag to avoid double-binding.
        var reload = $('.captchapress-reload', widget);
        if (reload && !reload.__cpBound) {
            reload.__cpBound = true;
            reload.addEventListener('click', function (ev) {
                ev.preventDefault();
                refresh(widget);
            });
        }
    }

    /* On form submit, ensure the trajectory field has a valid shape (the
       server expects a JSON array; an empty string would be flagged). */
    function hookForm(widget) {
        var form = widget.closest('form');
        if (!form || form.__cpHooked) {
            return;
        }
        form.__cpHooked = true;
        form.addEventListener('submit', function () {
            $$('.captchapress-trajectory-field', form).forEach(function (tField) {
                if (!tField.value) {
                    tField.value = JSON.stringify([]);
                }
            });
        }, true);
    }

    /* Show the challenge under its "I am not a robot" box (non-text styles),
       loading a fresh one first when the current token can't be trusted. */
    function revealWidget(widget) {
        if (!widget || widget.getAttribute('data-style') === 'text') {
            return;
        }
        var prompt = promptFor(widget);
        // Once solved, the widget has been animated out and must stay out.
        if (prompt && (prompt.classList.contains('success-status') || prompt.classList.contains('success'))) {
            return;
        }
        ensureFresh(widget);
        if (widget.style.display === 'block') {
            return;
        }
        widget.style.display = 'block';
        if (typeof widget.animate === 'function') {
            widget.animate([
                {transform: 'translateY(-20px)', opacity: 0},
                {transform: 'translateY(0)', opacity: 1}
            ], {
                duration: 400,
                easing: 'ease-out'
            });
        }
    }

    /* Put a widget back into its fresh, unsolved state and load a new challenge.
       Needed whenever the server has spent the single-use token without the
       page reloading (AJAX form submissions, back/forward cache, a failed
       pre-validation). Resolves like refresh(). */
    function resetWidget(widget) {
        var prompt = promptFor(widget);
        if (prompt) {
            prompt.classList.remove('success-status');
        }

        // Undo the success slide-up (its fill:forwards would keep it collapsed).
        if (typeof widget.getAnimations === 'function') {
            widget.getAnimations().forEach(function (anim) {
                anim.cancel();
            });
        }
        widget.__cpHiding = false;
        widget.style.display = '';
        widget.style.overflow = '';
        clearError(widget);
        widget.__cpStale = true;

        return refresh(widget);
    }

    function resetWidgetsIn(root) {
        if (!root || typeof root.querySelectorAll !== 'function') {
            return;
        }
        $$('.captchapress-widget', root).forEach(resetWidget);
    }

    /* ===== Pre-submit validation (comment forms: core + wpDiscuz) =====
     * Resolves 'pass' (let the form submit) or 'fail' (error shown inline, a
     * fresh challenge loaded). Network trouble resolves 'pass': the server
     * still validates the real submission. */
    function prevalidate(widget) {
        if (isBypassed(widget)) {
            return Promise.resolve('pass'); // API down, site fails open.
        }
        clearError(widget);

        var answer = fieldValue(widget, '.captchapress-answer-field');
        if (!answer || answer === '[]') {
            showError(widget, t('required', 'Please complete the security check before submitting.'));
            if (widget.getAttribute('data-style') === 'text') {
                var input = $('.captchapress-text-input', widget);
                if (input) {
                    input.focus();
                }
            } else {
                revealWidget(widget);
            }
            return Promise.resolve('fail');
        }

        // A token fetched by this page has an exact expiry; tokens embedded in
        // the HTML are checked by the server below instead (the client clock
        // may be skewed).
        if (widget.__cpFetched && perfNow() > widget.__cpExpires) {
            return resetWidget(widget).then(function () {
                showError(widget, t('expired', 'The security check expired. Please solve the new challenge.'));
                return 'fail';
            });
        }

        return callEndpoint('verify', widget, verifyPayload(widget)).then(function (res) {
            if (res && res.success && res.data && res.data.correct) {
                return 'pass';
            }
            if (res && res.success && res.data && res.data.correct === false) {
                // The server has already burned this token -> new challenge.
                var msg = res.data.reason === 'expired'
                    ? t('expired', 'The security check expired. Please solve the new challenge.')
                    : t('retry', 'The security code was not correct. Please solve the new challenge and submit again.');
                return resetWidget(widget).then(function () {
                    showError(widget, msg);
                    return 'fail';
                });
            }
            return 'pass'; // Rate limited / unexpected: let the server decide.
        }, function () {
            return 'pass';
        });
    }

    function prevalidatedWidgetIn(form) {
        if (!form || typeof form.querySelector !== 'function') {
            return null;
        }
        return form.querySelector('.captchapress-widget[data-prevalidate="1"]');
    }

    function guardSubmission(form, widget, proceed) {
        if (form.__cpBusy) {
            return;
        }
        form.__cpBusy = true;
        prevalidate(widget).then(function (result) {
            form.__cpBusy = false;
            if (result !== 'pass') {
                return;
            }
            form.__cpPass = true;
            try {
                proceed();
            } finally {
                setTimeout(function () {
                    form.__cpPass = false;
                }, 0);
            }
        });
    }

    // Core comment form (and any non-wpDiscuz pre-validated form): intercept
    // the submit event before theme handlers, check, then re-submit.
    window.addEventListener('submit', function (ev) {
        var form = ev.target;
        var widget = prevalidatedWidgetIn(form);
        if (!widget || widget.getAttribute('data-context') === 'wpdiscuz' || form.__cpPass) {
            return;
        }
        ev.preventDefault();
        ev.stopImmediatePropagation();
        var submitter = ev.submitter || null;
        guardSubmission(form, widget, function () {
            if (typeof form.requestSubmit === 'function') {
                try {
                    if (submitter) {
                        form.requestSubmit(submitter);
                    } else {
                        form.requestSubmit();
                    }
                    return;
                } catch (e) { /* fall through */ }
            }
            // Comment forms have an input named "submit" that shadows
            // form.submit, so call the prototype method.
            HTMLFormElement.prototype.submit.call(form);
        });
    }, true);

    // wpDiscuz submits over AJAX from a click handler on its submit button
    // (Enter in a field fires the same click), so gate the click.
    window.addEventListener('click', function (ev) {
        var target = ev.target;
        var btn = (target && target.closest) ? target.closest('.wc_comm_submit') : null;
        if (!btn) {
            return;
        }
        var form = btn.closest('form');
        var widget = prevalidatedWidgetIn(form);
        if (!widget || widget.getAttribute('data-context') !== 'wpdiscuz' || form.__cpPass) {
            return;
        }
        ev.preventDefault();
        ev.stopImmediatePropagation();
        guardSubmission(form, widget, function () {
            btn.click();
        });
    }, true);

    /* ===== wpDiscuz: reload the challenge after every AJAX submission =====
       The token is spent by each attempt; wpDiscuz keeps (or clears) the form
       without a reload. Requests are matched by action, and mapped back to
       their form through wpDiscuz's wpdiscuz_unique_id field. */
    function parseQuery(str) {
        var out = {};
        String(str || '').replace(/^\?/, '').split('&').forEach(function (pair) {
            if (!pair) {
                return;
            }
            var i = pair.indexOf('=');
            var k = i >= 0 ? pair.slice(0, i) : pair;
            var v = i >= 0 ? pair.slice(i + 1) : '';
            try {
                out[decodeURIComponent(k.replace(/\+/g, ' '))] = decodeURIComponent(v.replace(/\+/g, ' '));
            } catch (e) { /* malformed pair */ }
        });
        return out;
    }

    function ajaxRequestInfo(settings) {
        var data = settings ? settings.data : null;
        var info = {action: '', uid: ''};
        try {
            if (data && typeof FormData !== 'undefined' && data instanceof FormData) {
                info.action = data.get('action') || '';
                info.uid = data.get('wpdiscuz_unique_id') || '';
                return info;
            }
        } catch (e) { /* FormData.get unsupported */ }
        if (typeof data === 'string') {
            var q = parseQuery(data);
            info.action = q.action || '';
            info.uid = q.wpdiscuz_unique_id || '';
        } else if (data && typeof data === 'object') {
            info.action = data.action || '';
            info.uid = data.wpdiscuz_unique_id || '';
        }
        if (!info.action && settings && settings.url && settings.url.indexOf('?') >= 0) {
            info.action = parseQuery(settings.url.split('?')[1]).action || '';
        }
        return info;
    }

    function wpdiscuzWidgetsFor(uid) {
        var found = [];
        if (uid) {
            $$('input[name="wpdiscuz_unique_id"]').forEach(function (input) {
                if (input.value !== uid) {
                    return;
                }
                var form = input.closest('form');
                if (form) {
                    found = found.concat($$('.captchapress-widget', form));
                }
            });
        }
        if (found.length) {
            return found;
        }
        // Unknown form: every wpDiscuz widget whose token was (probably) sent.
        return $$('.captchapress-widget[data-context="wpdiscuz"]').filter(function (w) {
            return !!fieldValue(w, '.captchapress-answer-field');
        });
    }

    function isCaptchaFailure(data) {
        return !!data && (
            (typeof data === 'object' && data.errorCode === 'captchapress_invalid') ||
            data === t('invalid', 'Error: The security code is incorrect.')
        );
    }

    function resetAfterWpdiscuz(widgets, captchaFailed) {
        widgets.forEach(function (w) {
            if (!inDocument(w)) {
                return;
            }
            resetWidget(w).then(function () {
                if (captchaFailed) {
                    showError(w, t('retry', 'The security code was not correct. Please solve the new challenge and submit again.'));
                }
            });
        });
    }

    // Primary: wpDiscuz's own jQuery events, triggered on document.body with
    // the submitted form (wpDiscuz 7.x).
    var wpdiscuzLastError = null;

    function onWpdiscuzPostError(event, wcForm, data, btn, resData) {
        wpdiscuzLastError = resData;
    }

    function onWpdiscuzPostComplete(event, wcForm) {
        var form = wcForm && wcForm.jquery ? wcForm[0] : wcForm;
        var failed = isCaptchaFailure(wpdiscuzLastError);
        wpdiscuzLastError = null;
        if (!form || typeof form.querySelectorAll !== 'function') {
            return;
        }
        form.__cpWpdHandled = true;
        resetAfterWpdiscuz($$('.captchapress-widget', form), failed);
    }

    // Fallback for wpDiscuz versions without those events: any completed
    // wpDiscuz comment request.
    function onWpdiscuzAjax(xhr, settings) {
        var actions = cfg().wpdiscuzActions || DEFAULTS.wpdiscuzActions;
        var info = ajaxRequestInfo(settings);
        if (!info.action || actions.indexOf(info.action) === -1) {
            return;
        }
        var widgets = wpdiscuzWidgetsFor(info.uid).filter(function (w) {
            var form = w.closest('form');
            if (form && form.__cpWpdHandled) {
                form.__cpWpdHandled = false; // Already handled by the event above.
                return false;
            }
            return true;
        });
        if (!widgets.length) {
            return;
        }
        var res = xhr ? xhr.responseJSON : null;
        if (!res && xhr && typeof xhr.responseText === 'string') {
            try {
                res = parseJsonResilient(xhr.responseText, xhr.status, 'wpdiscuz');
            } catch (e) {
                res = null;
            }
        }
        resetAfterWpdiscuz(widgets, !!(res && res.success === false && isCaptchaFailure(res.data)));
    }

    /* Color mode: elements set to "auto" follow the visitor's OS preference. We
       resolve that here by toggling the concrete `captchapress-theme-dark` class
       on them, so the stylesheet only needs a single dark rule set (no duplicate
       media-query block). Explicit Light/Dark are emitted server-side and need
       no JS. */
    function applyAutoTheme() {
        if (!window.matchMedia) {
            return;
        }
        var prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
        $$('.captchapress-theme-auto').forEach(function (el) {
            el.classList.toggle('captchapress-theme-dark', prefersDark);
        });
    }

    // Text challenges are visible immediately (no prompt box), so a stale one
    // is replaced as it scrolls into view rather than when the visitor is
    // already reading it.
    var visibilityObserver = ('IntersectionObserver' in window) ? new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
            if (!entry.isIntersecting) {
                return;
            }
            visibilityObserver.unobserve(entry.target);
            if (!fieldValue(entry.target, '.captchapress-answer-field')) {
                ensureFresh(entry.target);
            }
        });
    }, {rootMargin: '200px 0px'}) : null;

    // Initialize a widget once. Guarded so the page scan and the MutationObserver
    // below never double-bind the same widget. (refresh() calls attach() directly
    // to rebind a freshly swapped stage -- that path intentionally bypasses this.)
    function initWidget(widget) {
        if (widget.__cpAttached) {
            return;
        }
        widget.__cpAttached = true;
        initFreshness(widget);
        attach(widget);
        hookForm(widget);
        // Text challenges have no prompt box to click, so they load as they
        // scroll into view (or at once, without IntersectionObserver).
        if (widget.__cpStale && widget.getAttribute('data-style') === 'text') {
            if (visibilityObserver) {
                visibilityObserver.observe(widget);
            } else {
                ensureFresh(widget);
            }
        }
    }

    function scanAndInit(root) {
        $$('.captchapress-widget', root).forEach(initWidget);
        applyAutoTheme();
    }

    // Warm-up: as soon as the visitor focuses any field of a form that holds a
    // captcha (typically the comment textarea), replace an untrusted challenge
    // so it is fresh by the time they reach it.
    document.addEventListener('focusin', function (ev) {
        var target = ev.target;
        if (!target || !target.closest) {
            return;
        }
        var scope = target.closest('form') || target.closest('.captchapress-widget');
        if (!scope) {
            return;
        }
        var list = scope.classList.contains('captchapress-widget') ? [scope] : $$('.captchapress-widget', scope);
        list.forEach(function (w) {
            if (w.__cpAttached && !fieldValue(w, '.captchapress-answer-field')) {
                ensureFresh(w);
            }
        });
    });

    // Back/forward cache: a page restored from memory still shows a challenge
    // whose token was spent by the submission that navigated away.
    window.addEventListener('pageshow', function (ev) {
        if (!ev.persisted) {
            return;
        }
        $$('.captchapress-widget').forEach(function (w) {
            if (isSolved(w) || fieldValue(w, '.captchapress-answer-field')) {
                resetWidget(w);
            } else {
                w.__cpStale = true;
            }
        });
    });

    ready(function () {
        applyAutoTheme();
        if (window.matchMedia) {
            var mq = window.matchMedia('(prefers-color-scheme: dark)');
            if (mq.addEventListener) {
                mq.addEventListener('change', applyAutoTheme);
            } else if (mq.addListener) {
                mq.addListener(applyAutoTheme);
            }
        }

        scanAndInit(document);

        // Some hosts inject the captcha markup AFTER initial load -- the Digits
        // mobile-OTP modal, wpDiscuz reply forms, any AJAX-loaded form. Watch
        // the DOM and initialize widgets as they appear.
        if (window.MutationObserver && document.body) {
            var observer = new MutationObserver(function (mutations) {
                for (var i = 0; i < mutations.length; i++) {
                    var added = mutations[i].addedNodes;
                    for (var j = 0; j < added.length; j++) {
                        var node = added[j];
                        if (!node || node.nodeType !== 1) {
                            continue;
                        }
                        if (node.classList && node.classList.contains('captchapress-widget')) {
                            initWidget(node);
                            applyAutoTheme();
                        } else if (node.querySelector && node.querySelector('.captchapress-widget')) {
                            scanAndInit(node);
                        }
                    }
                }
            });
            observer.observe(document.body, {childList: true, subtree: true});
        }

        // Contact Form 7 submits over REST and dispatches a native, bubbling
        // `wpcf7submit` event once the server answered. The token is spent
        // either way -> load a fresh challenge.
        document.addEventListener('wpcf7submit', function (event) {
            resetWidgetsIn(event.target);
        });

        if (window.jQuery) {
            // WPForms AJAX submissions report through jQuery events triggered on
            // the <form>. On a failed submit the form stays on the page with a
            // spent token -> load a fresh challenge.
            window.jQuery(document).on('wpformsAjaxSubmitFailed wpformsAjaxSubmitError', function (event) {
                resetWidgetsIn(event.target);
            });
            // wpDiscuz comment / reply submissions.
            window.jQuery(document.body)
                .on('wpdiscuz_comment_post_error', onWpdiscuzPostError)
                .on('wpdiscuz_comment_post_complete', onWpdiscuzPostComplete);
            window.jQuery(document).on('ajaxComplete', function (event, xhr, settings) {
                onWpdiscuzAjax(xhr, settings);
            });
        }
    });


    document.addEventListener('click', function (event) {
        // The trademark label is a plain link (or plain text): let it work
        // without also toggling the challenge.
        if (event.target.closest('.captchapress-brand')) {
            return;
        }

        // 1. Click on the "I am not a robot" box: slide the widget in.
        var captchaButton = event.target.closest('.captchapress-imnotrobot');
        if (captchaButton) {
            revealWidget(widgetForPrompt(captchaButton));
            return; // Stop here so the outside-click handler below doesn't also run.
        }

        // 2. Click outside an open box: fade the widget out.
        var clickedInsideWidget = event.target.closest('.captchapress-widget');
        if (clickedInsideWidget) {
            return;
        }
        $$('.captchapress-widget').forEach(function (widget) {
            // Only act on widgets that are currently shown via the prompt box.
            if (widget.style.display !== 'none' && widget.style.display !== '') {
                var fadeAnimation = widget.animate([
                    {opacity: 1},
                    {opacity: 0}
                ], {
                    duration: 300,
                    easing: 'ease-in'
                });
                fadeAnimation.onfinish = function () {
                    widget.style.display = 'none';
                };
            }
        });
    });
})();
