/* CaptchaPress settings screen. Everything here is progressive enhancement:
   without JavaScript every panel is shown and the form still saves. */
(function () {
    'use strict';

    var data = window.CaptchaPressAdmin || null;

    function each(list, fn) {
        Array.prototype.forEach.call(list, fn);
    }

    function store(key, value) {
        try {
            if (value === undefined) {
                return window.sessionStorage.getItem(key);
            }
            window.sessionStorage.setItem(key, value);
        } catch (e) {
            // Storage unavailable (privacy mode): the first panel is used.
        }
        return null;
    }

    /* POST to the "Test connection" endpoint. */
    function testApi(params) {
        var body = new URLSearchParams();
        body.append('action', data.action);
        body.append('nonce', data.nonce);
        Object.keys(params).forEach(function (k) {
            body.append(k, params[k]);
        });
        return fetch(data.ajaxUrl, {method: 'POST', credentials: 'same-origin', body: body})
            .then(function (r) {
                return r.json();
            });
    }

    function setTokens(text, title) {
        var el = document.getElementById('captchapress_stat_tokens');
        if (!el) {
            return;
        }
        el.classList.remove('is-loading');
        el.textContent = text;
        if (title) {
            el.setAttribute('title', title);
        } else {
            el.removeAttribute('title');
        }
    }

    /* General tab: Connection / Challenge / Advanced panels. */
    function initSubtabs() {
        var list = document.querySelector('.cp-subtabs');
        if (!list) {
            return;
        }
        var tabs = list.querySelectorAll('[role="tab"]');
        var key = 'captchapress.panel';

        function select(name, focus) {
            each(tabs, function (tab) {
                var on = tab.getAttribute('data-panel') === name;
                var panel = document.getElementById(tab.getAttribute('aria-controls'));
                tab.setAttribute('aria-selected', on ? 'true' : 'false');
                tab.tabIndex = on ? 0 : -1;
                if (panel) {
                    panel.hidden = !on;
                }
                if (on && focus) {
                    tab.focus();
                }
            });
            store(key, name);
        }

        list.hidden = false;
        each(tabs, function (tab, i) {
            tab.addEventListener('click', function () {
                select(tab.getAttribute('data-panel'), false);
            });
            tab.addEventListener('keydown', function (e) {
                var dir = document.documentElement.dir === 'rtl' ? -1 : 1;
                var step = e.key === 'ArrowRight' ? dir : (e.key === 'ArrowLeft' ? -dir : 0);
                if (!step) {
                    return;
                }
                e.preventDefault();
                var next = tabs[(i + step + tabs.length) % tabs.length];
                select(next.getAttribute('data-panel'), true);
            });
        });

        // A field that fails the browser's validation inside a hidden panel
        // would block saving silently: reveal its panel first.
        var form = list.closest('form');
        if (form) {
            form.addEventListener('invalid', function (e) {
                var panel = e.target.closest('.cp-panel');
                if (panel && panel.hidden) {
                    select(panel.id.replace('cp-panel-', ''), false);
                }
            }, true);
        }

        var saved = store(key);
        var known = saved && list.querySelector('[data-panel="' + saved + '"]');
        select(known ? saved : tabs[0].getAttribute('data-panel'), false);
    }

    /* Show / hide the API key. */
    function initReveal() {
        each(document.querySelectorAll('[data-cp-reveal]'), function (btn) {
            var input = document.getElementById(btn.getAttribute('data-cp-reveal'));
            if (!input) {
                return;
            }
            btn.hidden = false;
            btn.addEventListener('click', function () {
                var show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                btn.setAttribute('aria-pressed', show ? 'true' : 'false');
                if (data && data.i18n) {
                    btn.setAttribute('aria-label', show ? data.i18n.hide : data.i18n.show);
                }
            });
        });
    }

    /* Test connection with the key/address typed in the form (saved or not).
       Fetching a test challenge costs no token. */
    function initTest() {
        var btn = document.getElementById('captchapress_test_api');
        var out = document.getElementById('captchapress_test_result');
        if (!btn || !out || !data) {
            return;
        }
        btn.addEventListener('click', function () {
            var key = document.getElementById('captchapress_api_key');
            var endpoint = document.getElementById('captchapress_api_endpoint');

            btn.disabled = true;
            out.className = 'cp-api-test';
            out.textContent = data.i18n.testing;

            testApi({key: key ? key.value : '', endpoint: endpoint ? endpoint.value : ''})
                .then(function (res) {
                    var ok = !!(res && res.success);
                    out.className = 'cp-api-test ' + (ok ? 'is-ok' : 'is-error');
                    out.textContent = (res && res.data && res.data.message) ? res.data.message : data.i18n.failed;
                })
                .catch(function () {
                    out.className = 'cp-api-test is-error';
                    out.textContent = data.i18n.failed;
                })
                .then(function () {
                    btn.disabled = false;
                });
        });
    }

    /* Overview: tokens left on the saved key (a free challenge request). */
    function initTokens() {
        var el = document.getElementById('captchapress_stat_tokens');
        if (!el || !data || !data.configured || !el.hasAttribute('data-load')) {
            return;
        }
        el.classList.add('is-loading');
        testApi({saved: '1'})
            .then(function (res) {
                if (res && res.success && res.data && res.data.tokens) {
                    setTokens(res.data.tokens);
                } else {
                    setTokens('–', res && res.data && res.data.message ? res.data.message : '');
                }
            })
            .catch(function () {
                setTokens('–', data.i18n.failed);
            });
    }

    /* Integrations: dim a form's style picker while that form is off. */
    function initFormRows() {
        each(document.querySelectorAll('[data-cp-form-row]'), function (row) {
            var sw = row.querySelector('.cp-switch input');
            if (!sw) {
                return;
            }
            var sync = function () {
                row.classList.toggle('is-on', sw.checked);
            };
            sw.addEventListener('change', sync);
            sync();
        });
    }

    /* Style tab: live font preview. */
    function initFontPreview() {
        var select = document.getElementById('captchapress_font');
        var preview = document.getElementById('captchapress_font_preview');
        if (!select || !preview) {
            return;
        }
        var apply = function () {
            var opt = select.options[select.selectedIndex];
            var family = opt ? opt.getAttribute('data-family') : '';
            preview.style.fontFamily = family ? '"' + family + '", sans-serif' : '';
        };
        select.addEventListener('change', apply);
        apply();
    }

    document.addEventListener('DOMContentLoaded', function () {
        initSubtabs();
        initReveal();
        initTest();
        initTokens();
        initFormRows();
        initFontPreview();
    });
})();
