/* Modified 2026-12-03 for SE AI Chatbot Local 3.9.2.3. */
/**
 * SE AI Chatbot — Chat Widget
 */
(function() {
    'use strict';
    if (window.SE_CHAT_LOADED) return;
    window.SE_CHAT_LOADED = true;
    var config = window.SE_CHAT_CONFIG || {};
    if (!config.enabled) return;

    var defaults = {
        status_online: 'Online',
        chat_with_ai: 'Chat with AI',
        new_conversation: 'New conversation',
        close: 'Close',
        send: 'Send',
        gdpr_title: 'Data Privacy Notice',
        privacy_policy: 'Privacy policy',
        gdpr_accept: 'Accept',
        gdpr_decline: 'Decline',
        gdpr_unavailable_title: 'Chat Unavailable',
        gdpr_unavailable_msg: 'You have declined the data privacy notice. The chat is not available without your consent. You can refresh the chat above to try again.',
        error_prefix: 'Sorry:',
        error_generic: 'Sorry, something went wrong.',
        sources_label: 'Read more',
        external_sources_label: 'External resources you may find useful',
        suggested_label: 'Suggested',
        followup_label: 'You might want to ask',
        recent_label: 'Continue where you left off',
        finding_suggestions: 'Finding suggestions for you…'
    };

    var SE = {
        key: null, count: 0, open: false, loading: false, config: config,
        started: false, isInline: !!config.inline,
        isIOS: (function(){ try { return /iP(hone|od|ad)/.test(navigator.platform) || /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1); } catch(e){ return false; } })(),
        _vvHandler: null,

        str: function(key) {
            return (this.config.strings && this.config.strings[key]) || defaults[key] || key;
        },

        // v3.9.0: the page's language tag, sent with every request. The AJAX
        // URL has no language prefix, so without it the server cannot tell
        // which language the visitor is browsing in.
        lang: function() {
            var l = this.config.lang;
            return (typeof l === 'string' && /^[a-z]{2,3}-[A-Z]{2}$/.test(l)) ? l : '';
        },

        url: function(task) {
            var l = this.lang();
            return this.config.base_url + 'index.php?option=com_seaichat&task=' + task + '&format=raw'
                + (l ? '&se_lang=' + encodeURIComponent(l) : '');
        },

        avatarHtml: function() {
            var avatarUrl = this.escUrl(this.config.avatar_url, true);
            if (avatarUrl) {
                return '<img src="' + avatarUrl + '" alt="" class="se-chat-avatar-img" style="width:100%;height:100%;object-fit:cover;border-radius:50%" />';
            }
            return '<i class="fa-solid fa-robot"></i>';
        },

        // v3.7.0: apply configured message-bubble colours as CSS variables.
        // Only exact #rrggbb values are used; anything else keeps the default.
        applyBubbleColours: function() {
            var b = (this.config && this.config.bubbles) || {};
            var map = { user_bg: '--se-chat-user-bg', user_text: '--se-chat-user-text', bot_bg: '--se-chat-bot-bg', bot_text: '--se-chat-bot-text' };
            var root = document.documentElement;
            Object.keys(map).forEach(function(k) {
                var v = typeof b[k] === 'string' ? b[k].trim() : '';
                if (/^#[0-9a-fA-F]{6}$/.test(v)) root.style.setProperty(map[k], v);
            });
        },

        init: function() {
            this.applyBubbleColours();
            this.key = sessionStorage.getItem('se_cs') || this.genKey();
            sessionStorage.setItem('se_cs', this.key);
            var s = this;
            this.refreshToken(function() {
                if (s.isInline) {
                    s.bindInline();
                    s.showWelcome();
                } else {
                    s.render();
                }
            });
        },

        // Fetches a live CSRF token via the token-less config() endpoint and
        // updates this.config.token in place. The token embedded in the page's
        // own HTML at render time can be stale if the page was served from a
        // full-page cache (LiteSpeed, Joomla System Page Cache, etc.) — this
        // call always hits the server fresh, so it reflects the current
        // visitor's actual session regardless of what was cached.
        // Best-effort: on failure, cb still runs so the widget falls back to
        // whatever token it already has rather than getting stuck.
        refreshToken: function(cb) {
            var s = this;
            fetch(this.url('chat.config'), {
                method: 'GET', credentials: 'same-origin'
            }).then(function(r) { return r.json(); }).then(function(d) {
                if (d && d.token) { s.config.token = d.token; }
                if (d && typeof d.consent_accepted === 'boolean' && !d.consent_accepted) {
                    sessionStorage.removeItem('se_gdpr_accepted');
                }
                if (cb) cb();
            }).catch(function() {
                if (cb) cb();
            });
        },

        genKey: function() {
            var a = new Uint8Array(16); crypto.getRandomValues(a);
            return Array.from(a, function(b) { return b.toString(16).padStart(2,'0'); }).join('');
        },

        render: function() {
            var w = document.createElement('div');
            w.id = 'se-chat-widget';
            var pos = (this.config.position || 'bottom-right');
            if (pos === 'bottom-left')   w.classList.add('se-chat-left');
            if (pos === 'bottom-center') w.classList.add('se-chat-bottom-center');
            if (pos === 'top-right')     w.classList.add('se-chat-top');
            if (pos === 'top-left')      w.classList.add('se-chat-top', 'se-chat-left');
            if (pos === 'top-center')    w.classList.add('se-chat-top', 'se-chat-bottom-center');
            if (pos === 'middle-right')  w.classList.add('se-chat-middle');
            if (pos === 'middle-left')   w.classList.add('se-chat-middle', 'se-chat-left');

            var contactUrl = this.escUrl(this.config.contact_url);
            var fullpageUrl = this.escUrl(this.config.fullpage_url, true);
            w.innerHTML =
                '<div id="se-chat-bubble" title="' + this.escAttr(this.str('chat_with_ai')) + '"><i class="fa-solid fa-comments"></i></div>' +
                '<div id="se-chat-panel" style="display:none">' +
                    '<div id="se-chat-header">' +
                        '<div class="se-chat-header-info"><div class="se-chat-avatar">' + this.avatarHtml() + '</div>' +
                        '<div><div class="se-chat-header-title">' + this.esc(this.config.header_title || 'AI Assistant') + '</div>' +
                        '<div class="se-chat-header-status"><span class="se-chat-status-dot"></span> ' + this.esc(this.str('status_online')) + '</div></div></div>' +
                        '<div style="display:flex;gap:6px">' +
                        '<button id="se-chat-reset" title="' + this.escAttr(this.str('new_conversation')) + '" style="background:rgba(255,255,255,0.15);border:none;color:#fff;width:32px;height:32px;border-radius:50%;cursor:pointer;display:flex;align-items:center;justify-content:center;font-size:12px;transition:background 0.2s"><i class="fa-solid fa-rotate-right"></i></button>' +
                        '<button id="se-chat-close" title="' + this.escAttr(this.str('close')) + '"><i class="fa-solid fa-xmark"></i></button>' +
                        '</div>' +
                    '</div>' +
                    '<div id="se-chat-messages"></div>' +
                    '<div id="se-chat-input-area" style="display:none">' +
                        '<div class="se-chat-input-wrap">' +
                            '<textarea id="se-chat-input" placeholder="' + this.escAttr(this.config.placeholder_text || 'Type your question...') + '" rows="1"></textarea>' +
                            '<button id="se-chat-send" title="' + this.escAttr(this.str('send')) + '"><i class="fa-solid fa-paper-plane"></i></button>' +
                        '</div>' +
                        (contactUrl ? '<div class="se-chat-footer"><a href="' + contactUrl + '" target="' + (this.config.contact_target === '_self' ? '_self' : '_blank') + '" rel="noopener noreferrer" class="se-chat-footer-link"><i class="fa-solid fa-headset"></i> ' + this.esc(this.config.contact_text || 'Contact Support') + '</a></div>' : '') +
                    (this.config.fullpage_enabled && fullpageUrl ? '<div class="se-chat-fullpage-wrap"><a id="se-chat-fullpage" href="' + fullpageUrl + '" class="se-chat-fullpage-btn"><i class="fa-solid fa-up-right-and-down-left-from-center"></i> ' + this.esc(this.config.fullpage_text || 'Open full page') + '</a></div>' : '') +
                    '</div>' +
                '</div>';
            document.body.appendChild(w);
            if (this.isIOS && !this.isInline) document.body.classList.add('se-chat-ios');
            this.bind();

            // Auto-open if configured — must run after the widget exists in
            // the DOM, otherwise toggle() dereferences null and the whole
            // render aborts (v3.2.5 fix: bubble disappeared with auto-open on)
            if (this.config.auto_open) {
                this.toggle();
            }
        },

        bind: function() {
            var s = this;
            document.getElementById('se-chat-bubble').onclick = function() { s.toggle(); };
            document.getElementById('se-chat-close').onclick = function() { s.toggle(); };
            document.getElementById('se-chat-send').onclick = function() { s.send(); };
            document.getElementById('se-chat-reset').onclick = function() { s.resetChat(); };
            var inp = document.getElementById('se-chat-input');
            inp.onkeydown = function(e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); s.send(); } };
            inp.oninput = function() { this.style.height = 'auto'; this.style.height = Math.min(this.scrollHeight,100)+'px'; };
        },

        bindInline: function() {
            var s = this;
            document.getElementById('se-chat-send').onclick = function() { s.send(); };
            var resetBtn = document.getElementById('se-chat-reset');
            if (resetBtn) resetBtn.onclick = function() { s.resetChat(); };
            var inp = document.getElementById('se-chat-input');
            inp.onkeydown = function(e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); s.send(); } };
            inp.oninput = function() { this.style.height = 'auto'; this.style.height = Math.min(this.scrollHeight,100)+'px'; };
        },

        toggle: function() {
            var p = document.getElementById('se-chat-panel'), b = document.getElementById('se-chat-bubble');
            if (!p || !b) return; // widget not rendered yet
            var s = this;
            this.open = !this.open;
            if (this.open) {
                p.style.display = 'flex'; b.classList.add('se-chat-bubble-hidden');
                setTimeout(function() { p.classList.add('se-chat-panel-open'); }, 10);
                if (this.isIOS) {
                    document.documentElement.classList.add('se-chat-locked');
                    document.body.classList.add('se-chat-locked');
                    if (window.visualViewport) {
                        this._vvHandler = function() { s.pinViewport(); };
                        window.visualViewport.addEventListener('resize', this._vvHandler);
                        window.visualViewport.addEventListener('scroll', this._vvHandler);
                    }
                    setTimeout(function() { s.pinViewport(); }, 20);
                }
                if (!this.started) this.showWelcome();
            } else {
                p.classList.remove('se-chat-panel-open');
                setTimeout(function() { p.style.display = 'none'; }, 250);
                b.classList.remove('se-chat-bubble-hidden');
                if (this.isIOS) {
                    document.documentElement.classList.remove('se-chat-locked');
                    document.body.classList.remove('se-chat-locked');
                    if (window.visualViewport && this._vvHandler) {
                        window.visualViewport.removeEventListener('resize', this._vvHandler);
                        window.visualViewport.removeEventListener('scroll', this._vvHandler);
                        this._vvHandler = null;
                    }
                    p.style.height = ''; p.style.top = '';
                }
            }
        },

        // iOS only: pin the panel to the visual viewport so the input/send
        // bar tracks the keyboard instead of being pushed off-screen.
        pinViewport: function() {
            if (!this.isIOS) return;
            var p = document.getElementById('se-chat-panel');
            if (!p || !window.visualViewport) return;
            var vv = window.visualViewport;
            p.style.height = vv.height + 'px';
            p.style.top = (vv.offsetTop || 0) + 'px';
        },

        // iOS: re-sync the panel to the visual viewport after a deferred reveal
        // (e.g. GDPR Accept) where the keyboard is summoned outside the open
        // sequence. Re-pins across the keyboard animation frames so the final
        // settled viewport is captured even if the resize event mis-fires.
        resyncViewport: function() {
            if (!this.isIOS) return;
            var s = this;
            s.pinViewport();
            setTimeout(function() { s.pinViewport(); }, 60);
            setTimeout(function() { s.pinViewport(); }, 300);
            setTimeout(function() { s.pinViewport(); }, 600);
        },

        showWelcome: function() {
            this.started = true;
            var gdpr = this.config.gdpr_enabled;
            if (gdpr) {
                if (sessionStorage.getItem('se_gdpr_declined')) {
                    this.showDeclinedState();
                    return;
                }
                if (!sessionStorage.getItem('se_gdpr_accepted')) {
                    this.showGdprConsent();
                    return;
                }
            }
            // GDPR not enabled, or already accepted — restore any in-progress
            // conversation for this browser tab's session before showing a
            // fresh welcome (e.g. the visitor sent a message, then navigated
            // to another page — the session_key persists via sessionStorage).
            this.loadSessionHistory();
        },

        loadSessionHistory: function() {
            var s = this;
            var fd = new FormData();
            fd.append('session_key', this.key);
            fd.append(this.config.token, '1');

            fetch(this.url('chat.getsession'), {
                method: 'POST', body: fd, credentials: 'same-origin'
            })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (data.success && data.messages && data.messages.length) {
                    s.restoreMessages(data.messages);
                } else {
                    s.freshWelcome();
                }
            })
            .catch(function() { s.freshWelcome(); });
        },

        restoreMessages: function(messages) {
            var inputArea = document.getElementById('se-chat-input-area');
            inputArea.style.display = 'block';
            inputArea.classList.add('se-gdpr-passed');
            messages.forEach(function(m) {
                if (m && (m.role === 'user' || m.role === 'assistant')) this.msg(m.role, m.content);
            }, this);
            document.getElementById('se-chat-input').focus();
            this.resyncViewport();
        },

        freshWelcome: function() {
            this.msg('assistant', this.config.welcome_message || 'Hi! How can I help you today?');
            var inputArea = document.getElementById('se-chat-input-area');
            inputArea.style.display = 'block';
            inputArea.classList.add('se-gdpr-passed');
            this.showSuggestedPrompts();
            if (this.config.logged_in) this.fetchRecentPrompts();
            document.getElementById('se-chat-input').focus();
            this.resyncViewport();
        },

        fetchRecentPrompts: function() {
            var s = this;

            // If AI suggestions enabled, use those — they replace the simple "last questions" chips
            if (s.config.ai_suggestions_enabled) {
                s.fetchAiSuggestions();
                return;
            }

            // Show "continue where you left off" chips only if enabled in settings
            if (!s.config.recent_prompts_enabled) return;

            var fd = new FormData();
            fd.append(this.config.token, '1');

            fetch(this.url('chat.recentprompts'), {
                method: 'POST', body: fd, credentials: 'same-origin'
            })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (data.success && data.prompts && data.prompts.length) {
                    s.showRecentPrompts(data.prompts);
                }
            })
            .catch(function() {});
        },

        fetchAiSuggestions: function() {
            var s = this;
            // Use stable cache key based on session key, not the CSRF token which changes every page load
            var cacheKey = 'se_ai_suggestions_' + (s.key || 'default') + '_' + s.lang();

            // Check sessionStorage cache first — avoids an API call on every widget open
            try {
                var cached = sessionStorage.getItem(cacheKey);
                if (cached) {
                    var parsed = JSON.parse(cached);
                    if (parsed && parsed.prompts && parsed.prompts.length) {
                        s.showAiSuggestions(parsed.prompts);
                        return;
                    }
                }
            } catch (e) {}

            // Show a subtle loading indicator in the chips area while waiting
            var loadingEl = document.createElement('div');
            loadingEl.id = 'se-ai-suggestions-loading';
            loadingEl.style.cssText = 'padding:6px 16px 2px;font-size:11px;color:#94a3b8';
            loadingEl.innerHTML = '<i class="fa-solid fa-spinner fa-spin" style="margin-right:5px"></i>' + s.esc(s.str('finding_suggestions'));
            var inputArea = document.getElementById('se-chat-input-area');
            if (inputArea && inputArea.parentNode) {
                inputArea.parentNode.insertBefore(loadingEl, inputArea);
            }

            var fd = new FormData();
            fd.append(s.config.token, '1');

            fetch(s.url('chat.aisuggestions'), {
                method: 'POST', body: fd, credentials: 'same-origin'
            })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                // Remove loading indicator
                var loading = document.getElementById('se-ai-suggestions-loading');
                if (loading) loading.remove();

                if (!data.success || !data.prompts || !data.prompts.length) return;

                // Cache in sessionStorage
                try {
                    sessionStorage.setItem(cacheKey, JSON.stringify({ prompts: data.prompts }));
                } catch (e) {}

                s.showAiSuggestions(data.prompts);
            })
            .catch(function() {
                var loading = document.getElementById('se-ai-suggestions-loading');
                if (loading) loading.remove();
            });
        },

        showAiSuggestions: function(prompts) {
            if (!prompts || !prompts.length) return;

            var existing = document.getElementById('se-ai-suggestions');
            if (existing) existing.remove();

            var s    = this;
            var wrap = document.createElement('div');
            wrap.id  = 'se-ai-suggestions';
            wrap.style.cssText = 'padding:4px 16px 8px';

            var label = document.createElement('div');
            label.style.cssText = 'font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;color:#94a3b8;margin-bottom:6px';
            label.innerHTML = '<i class="fa-solid fa-brain" style="margin-right:4px;color:#a78bfa"></i>' + this.esc(this.str('followup_label'));
            wrap.appendChild(label);

            var row = document.createElement('div');
            row.style.cssText = 'display:flex;flex-wrap:wrap;gap:6px';

            prompts.forEach(function(text) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.title = text;
                btn.style.cssText = 'padding:5px 11px;border:1px solid #ede9fe;border-radius:20px;background:#faf5ff;color:#6d28d9;font-size:11px;cursor:pointer;transition:all 0.15s;white-space:nowrap;font-family:inherit;max-width:200px;overflow:hidden;text-overflow:ellipsis';
                btn.textContent = text;

                btn.addEventListener('mouseover', function() {
                    this.style.background = '#ede9fe';
                    this.style.borderColor = '#c4b5fd';
                });
                btn.addEventListener('mouseout', function() {
                    this.style.background = '#faf5ff';
                    this.style.borderColor = '#ede9fe';
                });
                btn.addEventListener('click', function() {
                    var input = document.getElementById('se-chat-input');
                    if (input) {
                        input.value = text;
                        // AI suggestions are always one-time — remove after click
                        var el = document.getElementById('se-ai-suggestions');
                        if (el) el.remove();
                        s.send();
                    }
                });
                row.appendChild(btn);
            });

            wrap.appendChild(row);

            var inputArea = document.getElementById('se-chat-input-area');
            if (inputArea && inputArea.parentNode) {
                inputArea.parentNode.insertBefore(wrap, inputArea);
            }
        },

        showRecentPrompts: function(prompts) {
            if (!prompts || !prompts.length) return;

            // Remove any existing recent prompts strip
            var existing = document.getElementById('se-recent-prompts');
            if (existing) existing.remove();

            var s    = this;
            var wrap = document.createElement('div');
            wrap.id  = 'se-recent-prompts';
            wrap.style.cssText = 'padding:4px 16px 8px';

            // Label
            var label = document.createElement('div');
            label.style.cssText = 'font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;color:#94a3b8;margin-bottom:6px';
            label.textContent = this.str('recent_label');
            wrap.appendChild(label);

            // Chips row
            var row = document.createElement('div');
            row.style.cssText = 'display:flex;flex-wrap:wrap;gap:6px';

            prompts.forEach(function(p) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.title = p.label; // Full text on hover if truncated
                btn.style.cssText = 'padding:5px 11px;border:1px solid #e2e8f0;border-radius:20px;background:#f8fafc;color:#374151;font-size:11px;cursor:pointer;transition:all 0.15s;white-space:nowrap;font-family:inherit;max-width:180px;overflow:hidden;text-overflow:ellipsis';

                // Clock icon + label
                btn.innerHTML = '<i class="fa-solid fa-clock-rotate-left" style="font-size:9px;margin-right:4px;opacity:0.6"></i>' + s.esc(p.label);

                btn.addEventListener('mouseover', function() {
                    this.style.background = '#f1f5f9';
                    this.style.borderColor = '#cbd5e1';
                });
                btn.addEventListener('mouseout', function() {
                    this.style.background = '#f8fafc';
                    this.style.borderColor = '#e2e8f0';
                });
                btn.addEventListener('click', function() {
                    var input = document.getElementById('se-chat-input');
                    if (input) {
                        input.value = p.label;
                        // Remove recent chips — they're one-time navigation aids
                        var recent = document.getElementById('se-recent-prompts');
                        if (recent) recent.remove();
                        s.send();
                    }
                });
                row.appendChild(btn);
            });

            wrap.appendChild(row);

            // Insert before the input area
            var inputArea = document.getElementById('se-chat-input-area');
            if (inputArea && inputArea.parentNode) {
                inputArea.parentNode.insertBefore(wrap, inputArea);
            }
        },

        showSuggestedPrompts: function() {
            var prompts = this.config.suggested_prompts;
            if (!prompts || !prompts.length) return;

            // Remove any existing chips
            var existing = document.getElementById('se-suggested-prompts');
            if (existing) existing.remove();

            var s = this;
            var wrap = document.createElement('div');
            wrap.id = 'se-suggested-prompts';
            wrap.style.cssText = 'padding:8px 16px 4px';

            var label = document.createElement('div');
            label.style.cssText = 'font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;color:#94a3b8;margin-bottom:6px';
            label.innerHTML = '<i class="fa-solid fa-lightbulb" style="margin-right:4px"></i>' + this.esc(this.str('suggested_label'));
            wrap.appendChild(label);

            var row = document.createElement('div');
            row.style.cssText = 'display:flex;flex-wrap:wrap;gap:6px';

            prompts.forEach(function(text) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.textContent = text;
                btn.style.cssText = 'padding:6px 12px;border:1px solid var(--se-chat-color,#2E486B);border-radius:20px;background:#fff;color:var(--se-chat-color,#2E486B);font-size:12px;cursor:pointer;transition:all 0.15s;white-space:nowrap;font-family:inherit';
                btn.addEventListener('mouseover', function() { this.style.background = 'var(--se-chat-color,#2E486B)'; this.style.color = '#fff'; });
                btn.addEventListener('mouseout',  function() { this.style.background = '#fff'; this.style.color = 'var(--se-chat-color,#2E486B)'; });
                btn.addEventListener('click', function() {
                    var input = document.getElementById('se-chat-input');
                    if (input) {
                        input.value = text;
                        s.send();
                    }
                });
                row.appendChild(btn);
            });

            wrap.appendChild(row);

            // Insert before the input area
            var inputArea = document.getElementById('se-chat-input-area');
            if (inputArea && inputArea.parentNode) {
                inputArea.parentNode.insertBefore(wrap, inputArea);
            }
        },

        showDeclinedState: function() {
            var box = document.getElementById('se-chat-messages');
            box.innerHTML = '';
            var inputArea = document.getElementById('se-chat-input-area');
            inputArea.style.display = 'none';
            inputArea.classList.remove('se-gdpr-passed');
            var declineMsg = document.createElement('div');
            declineMsg.style.cssText = 'background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:24px 20px;text-align:center;margin:auto 0;';
            declineMsg.innerHTML = '<div style="width:48px;height:48px;border-radius:50%;background:#dc2626;color:#fff;display:flex;align-items:center;justify-content:center;font-size:20px;margin:0 auto 14px"><i class="fa-solid fa-ban"></i></div>' +
                '<div style="font-size:15px;font-weight:700;color:#1a1d26;margin-bottom:10px">' + this.esc(this.str('gdpr_unavailable_title')) + '</div>' +
                '<div style="font-size:13px;line-height:1.6;color:#4b5563">' + this.esc(this.str('gdpr_unavailable_msg')) + '</div>';
            box.appendChild(declineMsg);
        },

        showGdprConsent: function() {
            var box = document.getElementById('se-chat-messages');
            var d = document.createElement('div');
            d.id = 'se-gdpr-consent';
            d.style.cssText = 'background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:24px 20px;text-align:center;margin:auto 0;font-family:inherit;';
            var text = this.config.gdpr_text || '';
            var privacyUrl = this.escUrl(this.config.gdpr_privacy_url, true);
            var displayText = this.esc(text);
            var linkStyle = 'color:var(--se-chat-color,#2E486B);text-decoration:underline;font-weight:500';
            var s2 = this;

            // 1. Re-hydrate simple anchors typed into the consent text by the
            //    site admin (esc() turned them into literal text). Only
            //    http(s) URLs are allowed; target is forced to _blank.
            displayText = displayText.replace(
                /&lt;a\s+href=["']?(https?:\/\/[^"'\s&]*(?:&amp;[^"'\s&]*)*)["']?[^&]*&gt;([\s\S]*?)&lt;\/a&gt;/gi,
                function(m, url, label) {
                    var safe = s2.escUrl(url.replace(/&amp;/g, '&'), true);
                    return safe ? '<a href="' + safe + '" target="_blank" rel="noopener" style="' + linkStyle + '">' + label + '</a>' : label;
                }
            );

            // 2. {privacy_link} / {privacy_link:Link text} placeholder —
            //    language-independent link to the configured Privacy Policy URL.
            displayText = displayText.replace(/\{privacy_link(?::([^{}]+?))?\}/gi, function(m, label) {
                label = (label || s2.esc(s2.str('privacy_policy'))).trim();
                if (!privacyUrl) return label;
                return '<a href="' + privacyUrl + '" target="_blank" rel="noopener" style="' + linkStyle + '">' + label + '</a>';
            });

            // 3. Legacy behaviour: auto-link the English phrase "privacy
            //    policy" when a URL is set and no link was produced above.
            if (privacyUrl && displayText.indexOf('<a ') === -1) {
                displayText = displayText.replace(/privacy policy/gi, '<a href="' + privacyUrl + '" target="_blank" rel="noopener" style="' + linkStyle + '">privacy policy</a>');
            }
            var color = /^#[0-9a-f]{6}$/i.test(this.config.color) ? this.config.color : '#2E486B';
            d.innerHTML =
                '<div style="width:48px;height:48px;border-radius:50%;background:' + color + ';color:#fff;display:flex;align-items:center;justify-content:center;font-size:20px;margin:0 auto 14px"><i class="fa-solid fa-shield-halved"></i></div>' +
                '<div style="font-size:15px;font-weight:700;color:#1a1d26;margin-bottom:10px">' + this.esc(this.str('gdpr_title')) + '</div>' +
                '<div style="font-size:13px;line-height:1.6;color:#4b5563;margin-bottom:18px">' + displayText + '</div>' +
                '<div style="display:flex;gap:10px;justify-content:center">' +
                    '<button type="button" id="se-gdpr-accept" style="display:inline-flex;align-items:center;gap:6px;padding:10px 22px;border:none;border-radius:10px;font-family:inherit;font-size:13px;font-weight:600;cursor:pointer;background:' + color + ';color:#fff"><i class="fa-solid fa-check"></i> ' + this.esc(this.str('gdpr_accept')) + '</button>' +
                    '<button type="button" id="se-gdpr-decline" style="display:inline-flex;align-items:center;gap:6px;padding:10px 22px;border:1px solid #e5e7eb;border-radius:10px;font-family:inherit;font-size:13px;font-weight:600;cursor:pointer;background:#f3f4f6;color:#6b7280"><i class="fa-solid fa-xmark"></i> ' + this.esc(this.str('gdpr_decline')) + '</button>' +
                '</div>';
            box.appendChild(d);
            box.scrollTop = box.scrollHeight;

            var s = this;
            var accept = document.getElementById('se-gdpr-accept');
            accept.onclick = function() {
                accept.disabled = true;
                s.saveConsent(false).then(function(accepted) {
                    if (!d.isConnected) return;
                    if (!accepted) {
                        accept.disabled = false;
                        if (!d.querySelector('[role="alert"]')) {
                            var notice = document.createElement('p');
                            notice.setAttribute('role', 'alert');
                            notice.textContent = s.str('error_generic');
                            d.appendChild(notice);
                        }
                        return;
                    }
                    sessionStorage.setItem('se_gdpr_accepted', '1');
                    sessionStorage.removeItem('se_gdpr_declined');
                    d.remove();
                    s.loadSessionHistory();
                });
            };
            document.getElementById('se-gdpr-decline').onclick = function() {
                sessionStorage.setItem('se_gdpr_declined', '1');
                d.remove();
                s.showDeclinedState();
            };
        },

        saveConsent: function(retry) {
            var s = this;
            var data = new FormData();
            data.append('accepted', '1');
            data.append(this.config.token, '1');
            return fetch(this.url('chat.consent'), { method:'POST', body:data, credentials:'same-origin' })
                .then(function(r) { return r.json(); })
                .then(function(d) {
                    if (d.code === 'token_expired' && !retry) {
                        return new Promise(function(resolve) {
                            s.refreshToken(function() { resolve(s.saveConsent(true)); });
                        });
                    }
                    return d.accepted === true;
                })
                .catch(function() { return false; });
        },

        send: function() {
            if (this.loading) return;
            if (this.config.gdpr_enabled && !sessionStorage.getItem('se_gdpr_accepted')) return;
            var inp = document.getElementById('se-chat-input'), m = inp.value.trim();
            if (!m) return;
            inp.value = ''; inp.style.height = 'auto';
            // Remove chips on send unless persist mode is on
            if (!this.config.prompts_persist) {
                var chips = document.getElementById('se-suggested-prompts');
                if (chips) chips.remove();
            }
            // Remove previous follow-up suggestion chips
            document.querySelectorAll('.se-followup-suggestions').forEach(function(el) { el.remove(); });
            this.msg('user', m); this.count++; this.typing(true); this.loading = true;
            this._doSend(m, false);
        },

        _doSend: function(m, isRetry) {
            var s = this, fd = new FormData();
            fd.append('message', m); fd.append('session_key', this.key); fd.append(this.config.token, '1');

            fetch(this.url('chat.send'), {
                method:'POST', body:fd, credentials:'same-origin'
            }).then(function(r){return r.json()}).then(function(d) {
                // A stale/expired token: refresh it and retry silently, once.
                if (d && d.code === 'token_expired' && !isRetry) {
                    s.refreshToken(function() { s._doSend(m, true); });
                    return;
                }
                s.typing(false); s.loading = false;
                if (d.code === 'consent_required') {
                    sessionStorage.removeItem('se_gdpr_accepted');
                    s.config.gdpr_enabled = true;
                    s.showWelcome();
                    return;
                }
                if (d.error) s.msg('assistant', s.str('error_prefix') + ' ' + d.error);
                else { s.msg('assistant', d.message, d.actions, d.sources, d.cta_style, d.suggestions); }
            }).catch(function(){s.typing(false);s.loading=false;s.msg('assistant', s.str('error_generic'));});
        },

        resetChat: function() {
            var s = this;

            // Clear any GDPR declined/accepted state so showWelcome re-presents the consent
            if (this.config.gdpr_enabled) {
                sessionStorage.removeItem('se_gdpr_declined');
                sessionStorage.removeItem('se_gdpr_accepted');
            }

            // Clear the UI
            var box = document.getElementById('se-chat-messages');
            box.innerHTML = '';
            var inputArea = document.getElementById('se-chat-input-area');
            inputArea.style.display = 'none';
            inputArea.classList.remove('se-gdpr-passed');
            this.count = 0;

            // Reset session on the server
            var fd = new FormData();
            fd.append('session_key', this.key); fd.append(this.config.token, '1');

            var afterReset = function() {
                // Only now, once s.key reflects the new session (or we've given
                // up trying), route through showWelcome — otherwise a history
                // fetch could read back the just-closed old session instead of
                // starting fresh.
                s.showWelcome();
            };

            fetch(this.url('chat.reset'), {
                method:'POST', body:fd, credentials:'same-origin'
            }).then(function(r){return r.json()}).then(function(d) {
                if (d.success) {
                    s.key = d.new_session_key || s.genKey();
                    sessionStorage.setItem('se_cs', s.key);
                    // Clear AI suggestion cache so fresh suggestions are fetched next time
                    try {
                        var cacheKey = 'se_ai_suggestions_' + (s.key || 'default') + '_' + s.lang();
                        sessionStorage.removeItem(cacheKey);
                    } catch(e) {}
                }
                afterReset();
            }).catch(function(){ afterReset(); });
        },

        msg: function(role, text, actions, sources, ctaStyle, suggestions) {
            var box = document.getElementById('se-chat-messages'), d = document.createElement('div');
            d.className = 'se-chat-msg se-chat-msg-'+role;
            var f = this.fmt(text);
            var extraHtml = '';
            if (role === 'assistant') {
                // Source documentation links — split into internal and external
                if (sources && sources.length) {
                    var internalSources = sources.filter(function(s) { return s.type !== 'external'; });
                    var externalSources = sources.filter(function(s) { return s.type === 'external'; });

                    extraHtml += '<div class="se-chat-sources">';

                    if (internalSources.length) {
                        extraHtml += '<div class="se-chat-sources-label"><i class="fa-solid fa-book-open"></i> ' + this.esc(this.str('sources_label')) + '</div>';
                        for (var i = 0; i < internalSources.length; i++) {
                            var src = internalSources[i];
                            var sourceUrl = this.escUrl(src.url, true);
                            if (!sourceUrl) continue;
                            extraHtml += '<a href="' + sourceUrl + '" class="se-chat-source-link" target="_blank" rel="noopener noreferrer">';
                            extraHtml += '<i class="fa-solid fa-file-lines"></i> ' + this.esc(src.title) + '</a>';
                        }
                    }

                    if (externalSources.length) {
                        extraHtml += '<div class="se-chat-sources-label" style="margin-top:' + (internalSources.length ? '8px' : '0') + '"><i class="fa-solid fa-arrow-up-right-from-square"></i> ' + this.esc(this.str('external_sources_label')) + '</div>';
                        for (var j = 0; j < externalSources.length; j++) {
                            var ext = externalSources[j];
                            var externalUrl = this.escUrl(ext.url, true);
                            if (!externalUrl) continue;
                            extraHtml += '<a href="' + externalUrl + '" class="se-chat-source-link se-chat-source-external" target="_blank" rel="noopener noreferrer">';
                            extraHtml += '<i class="fa-solid fa-globe"></i> ' + this.esc(ext.title) + '</a>';
                        }
                    }

                    extraHtml += '</div>';
                }
                // CTA action buttons
                if (actions && actions.length) {
                    var btnStyle = '';
                    if (ctaStyle) {
                        if (/^#[0-9a-f]{6}$/i.test(ctaStyle.bg)) btnStyle += 'background:' + ctaStyle.bg + ';';
                        if (/^#[0-9a-f]{6}$/i.test(ctaStyle.text)) btnStyle += 'color:' + ctaStyle.text + ';';
                    }
                    extraHtml += '<div class="se-chat-actions">';
                    for (var j = 0; j < actions.length; j++) {
                        var a = actions[j];
                        var actionUrl = this.escUrl(a.url);
                        if (!actionUrl) continue;
                        extraHtml += '<a href="' + actionUrl + '" class="se-chat-action-btn"' + (btnStyle ? ' style="' + btnStyle + '"' : '') + ' target="' + (a.target === '_blank' ? '_blank' : '_self') + '" rel="noopener noreferrer">';
                        if (a.icon) extraHtml += '<i class="fa-solid ' + this.escAttr(a.icon) + '"></i> ';
                        extraHtml += this.esc(a.label) + '</a>';
                    }
                    extraHtml += '</div>';
                }
                // Follow-up suggestion chips
                if (suggestions && suggestions.length) {
                    extraHtml += '<div class="se-followup-suggestions">';
                    for (var k = 0; k < suggestions.length; k++) {
                        extraHtml += '<button type="button" class="se-followup-chip" data-q="' + this.escAttr(suggestions[k]) + '">'
                            + '<i class="fa-solid fa-arrow-turn-down-right" style="font-size:10px;margin-right:5px;opacity:0.6"></i>'
                            + this.esc(suggestions[k])
                            + '</button>';
                    }
                    extraHtml += '</div>';
                }
                d.innerHTML = '<div class="se-chat-msg-avatar">' + this.avatarHtml() + '</div><div class="se-chat-msg-content">'+f+extraHtml+'</div>';
            } else {
                d.innerHTML = '<div class="se-chat-msg-content">'+f+'</div>';
            }
            box.appendChild(d); if (role === 'assistant') { box.scrollTo({ top: d.offsetTop, behavior: 'smooth' }); } else { box.scrollTop = box.scrollHeight; }

            // Wire up follow-up chip click handlers
            if (role === 'assistant') {
                var s = this;
                d.querySelectorAll('.se-followup-chip').forEach(function(chip) {
                    chip.addEventListener('click', function() {
                        var q = this.dataset.q;
                        if (!q) return;
                        var input = document.getElementById('se-chat-input');
                        if (input) { input.value = q; s.send(); }
                    });
                });
            }
        },

        fmt: function(t) {
            // Step 1: HTML-escape the raw text to prevent XSS
            var e = this.esc(String(t).replace(/\u0001/g, ''));

            // Step 2: Convert Markdown to safe HTML, pattern by pattern.
            // All href/src values are checked and encoded for HTML attributes.
            var self = this;

            // --- Block elements (process before inline) ---

            // Headings: ### text  →  <strong>text</strong> (h3/h4 flattened for chat)
            e = e.replace(/^#{1,6}\s+(.+)$/gm, '<strong>$1</strong>');

            // Horizontal rule: --- or ***
            e = e.replace(/^[-*]{3,}$/gm, '<hr style="border:none;border-top:1px solid #e5e7eb;margin:8px 0">');

            // Unordered lists: lines starting with - or * or +
            // Group consecutive list lines into a <ul>
            e = e.replace(/((?:^[ \t]*[-*+] .+\n?)+)/gm, function(block) {
                var items = block.replace(/^[ \t]*[-*+] (.+)$/gm, '<li>$1</li>');
                return '<ul style="margin:6px 0 6px 18px;padding:0">' + items + '</ul>';
            });

            // Ordered lists: lines starting with 1. 2. etc.
            e = e.replace(/((?:^[ \t]*\d+\. .+\n?)+)/gm, function(block) {
                var items = block.replace(/^[ \t]*\d+\. (.+)$/gm, '<li>$1</li>');
                return '<ol style="margin:6px 0 6px 18px;padding:0">' + items + '</ol>';
            });

            // --- Inline elements ---
            //
            // v3.8.2: code spans, links and URLs are swapped out for placeholders
            // BEFORE bold/italic run, then restored at the end. Previously the
            // emphasis patterns ran first and broke any URL containing "_" (e.g.
            // option=com_virtuemart&...&virtuemart_product_id=) into <em> tags.

            var slots = [];
            var hold = function(html) {
                slots.push(html);
                return '\u0001' + (slots.length - 1) + '\u0001';
            };
            var linkStyle = 'color:var(--se-chat-color,#2E486B);text-decoration:underline';
            var anchor = function(safeUrl, label) {
                return '<a href="' + safeUrl + '" target="_blank" rel="noopener noreferrer" style="' + linkStyle + '">' + label + '</a>';
            };
            var emphasis = function(s) {
                // Bold+italic: ***text***
                s = s.replace(/\*\*\*(?=\S)([^*\n]*?\S)\*\*\*/g, '<strong><em>$1</em></strong>');
                // Bold: **text** or __text__ (underscores only at word boundaries)
                s = s.replace(/\*\*(?=\S)([^*\n]*?\S)\*\*/g, '<strong>$1</strong>');
                s = s.replace(/(^|[^\w\u0001])__(?=\S)([^_\n]*?\S)__(?![\w\u0001])/g, '$1<strong>$2</strong>');
                // Italic: *text* or _text_ — never inside a word (snake_case, com_virtuemart)
                s = s.replace(/\*(?=\S)([^*\n]*?\S)\*/g, '<em>$1</em>');
                s = s.replace(/(^|[^\w\u0001])_(?=\S)([^_\n]*?\S)_(?![\w\u0001])/g, '$1<em>$2</em>');
                return s;
            };

            // Inline code: `code` — contents are never formatted or linked
            e = e.replace(/`([^`\n]+)`/g, function(m, code) {
                return hold('<code style="background:#f1f5f9;padding:1px 5px;border-radius:4px;font-size:0.9em;font-family:monospace">' + code + '</code>');
            });

            // Markdown links: [text](url) — sanitise the URL
            e = e.replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, function(match, linkText, url) {
                // Decode the HTML-escaped URL (esc() encoded it), then re-sanitise
                var decodedUrl = url.replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"');
                var safeUrl = self.escUrl(decodedUrl);
                if (!safeUrl) return linkText;
                return hold(anchor(safeUrl, emphasis(linkText)));
            });

            // Auto-link full URLs: http(s)://...
            e = e.replace(/https?:\/\/[^\s<>"')\]\u0001]+/g, function(url) {
                var trail = '';
                var tm = url.match(/[.,;:!?]+$/);
                if (tm) { trail = tm[0]; url = url.slice(0, -trail.length); }
                var safeUrl = self.escUrl(url.replace(/&amp;/g, '&'));
                if (!safeUrl) return url + trail;
                return hold(anchor(safeUrl, url)) + trail;
            });

            // Auto-link site-relative links the AI sometimes writes: /index.php?option=...
            e = e.replace(/(^|[\s(])(\/index\.php\?[^\s<>"')\]\u0001]+)/g, function(match, lead, path) {
                var trail = '';
                var tm = path.match(/[.,;:!?]+$/);
                if (tm) { trail = tm[0]; path = path.slice(0, -trail.length); }
                var safeUrl = self.escUrl(path.replace(/&amp;/g, '&'));
                if (!safeUrl) return match;
                return lead + hold(anchor(safeUrl, path)) + trail;
            });

            // Auto-link bare domains: e.g. se24media.co.uk
            e = e.replace(/(^|[^="'\/\w\u0001@.])([a-zA-Z0-9](?:[a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?(?:\.[a-zA-Z]{2,})(?:\.[a-zA-Z]{2,})?(?:\/[^\s<>"')\]\u0001]*)?)/g, function(match, lead, bare) {
                if (/^[\d.]+$/.test(bare)) return match;
                var safeUrl = self.escUrl('https://' + bare.replace(/&amp;/g, '&'));
                if (!safeUrl) return match;
                return lead + hold(anchor(safeUrl, bare));
            });

            // Bold / italic on what's left (no URLs or code in it any more)
            e = emphasis(e);

            // Restore the protected code spans and links
            e = e.replace(/\u0001(\d+)\u0001/g, function(m, i) { return slots[+i]; });

            // Line breaks: double newline → paragraph break, single → <br>
            e = e.replace(/\n\n+/g, '</p><p style="margin:6px 0">');
            e = e.replace(/\n/g, '<br>');

            // Wrap in a paragraph if it contains block-level tags
            if (e.indexOf('</p>') !== -1 || e.indexOf('<ul') !== -1 || e.indexOf('<ol') !== -1) {
                e = '<p style="margin:0 0 6px">' + e + '</p>';
            }

            return e;
        },

        escAttr: function(value) {
            return this.esc(value).replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        },

        escUrl: function(value, webOnly) {
            if (typeof value !== 'string' || /[\u0000-\u0020\u007f\\]/.test(value.trim())) return '';
            var trimmed = value.trim();
            if (!trimmed) return '';
            try {
                var url = new URL(trimmed, window.location.href);
                if (url.protocol === 'http:' || url.protocol === 'https:') {
                    if (url.username || url.password) return '';
                } else if (webOnly || (url.protocol !== 'mailto:' && url.protocol !== 'tel:')) {
                    return '';
                }
                return this.escAttr(url.href);
            } catch (e) {
                return '';
            }
        },

        typing: function(on) {
            var el = document.getElementById('se-chat-typing');
            if (!on) { if (el) el.remove(); return; }
            var box = document.getElementById('se-chat-messages'), d = document.createElement('div');
            d.id = 'se-chat-typing'; d.className = 'se-chat-msg se-chat-msg-assistant';
            d.innerHTML = '<div class="se-chat-msg-avatar">' + this.avatarHtml() + '</div><div class="se-chat-msg-content"><div class="se-chat-typing-dots"><span></span><span></span><span></span></div></div>';
            box.appendChild(d); box.scrollTop = box.scrollHeight;
        },

        esc: function(t) { var d=document.createElement('div'); d.textContent=t; return d.innerHTML; }
    };

    if (document.readyState==='loading') document.addEventListener('DOMContentLoaded',function(){SE.init();});
    else SE.init();
})();
