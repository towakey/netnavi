(() => {
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    // data-confirm付きフォームは送信前に確認ダイアログを出す（CSPによりインラインhandlerは使えない）
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.dataset.confirm) {
            return;
        }
        if (!window.confirm(form.dataset.confirm)) {
            event.preventDefault();
        }
    });

    // PWAインストール用の最小Service Worker（キャッシュなし・認証画面を汚染しない）
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('sw.js').catch(() => {});
    }

    setupSidebar();
    setupFlash();
    setupSettingsNav();
    setupModelSettings();
    setupChat();
    setupAgentMarkdown();
    setupAgentForms();
    setupSettingsForms();
    setupThemeSettings();
    document.querySelector('.main-nav a.active')?.scrollIntoView({block: 'nearest', inline: 'center'});

    // assistant/Agent結果をMarkdownとして描画する。生テキストは要素のrawMarkdownに保持できる。
    function renderMarkdownElement(body) {
        const raw = typeof body.rawMarkdown === 'string' ? body.rawMarkdown : body.textContent;
        if (!raw || !raw.trim() || typeof window.marked === 'undefined' || typeof window.DOMPurify === 'undefined') {
            return;
        }
        const html = window.DOMPurify.sanitize(window.marked.parse(raw, {breaks: true, gfm: true}));
        body.innerHTML = html;
        body.classList.add('markdown-body');
        body.querySelectorAll('a[href]').forEach((link) => {
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
        });
    }

    function setupAgentMarkdown() {
        document.querySelectorAll('[data-markdown]').forEach((body) => renderMarkdownElement(body));
    }

    function showFlash(message, type) {
        const main = document.querySelector('.main-panel');
        if (!main || !message) {
            return;
        }
        main.querySelectorAll(':scope > .flash[data-autohide]').forEach((flash) => flash.remove());
        const flash = document.createElement('div');
        flash.className = `flash ${type === 'error' ? 'error' : 'success'}`;
        flash.dataset.autohide = '1';
        flash.textContent = message;
        const scanline = main.querySelector(':scope > .scanline');
        if (scanline) {
            scanline.insertAdjacentElement('afterend', flash);
        } else {
            main.prepend(flash);
        }
        window.setTimeout(() => {
            flash.classList.add('flash-hidden');
            window.setTimeout(() => flash.remove(), 200);
        }, 4000);
    }

    function formDataWithSubmitter(form, submitter) {
        const data = new FormData(form);
        if (submitter && submitter.name) {
            data.append(submitter.name, submitter.value);
        }
        return data;
    }

    function setFormBusy(form, busy) {
        form.classList.toggle('form-busy', busy);
        form.querySelectorAll('button[type="submit"]').forEach((button) => {
            button.disabled = busy;
        });
    }

    async function postFormJson(form, submitter) {
        const actionUrl = new URL(form.getAttribute('action') || window.location.href, window.location.href);
        const response = await fetch(actionUrl, {
            method: 'POST',
            body: formDataWithSubmitter(form, submitter),
            headers: {'Accept': 'application/json'},
            credentials: 'same-origin',
        });
        const payload = await response.json().catch(() => null);
        if (!payload) {
            throw new Error('サーバー応答を読み取れませんでした。');
        }
        return payload;
    }

    async function refreshAgentResults(runId) {
        const response = await fetch(`agent.php?run=${encodeURIComponent(runId)}`, {cache: 'no-store', credentials: 'same-origin'});
        if (!response.ok) {
            throw new Error('実行結果を再読み込みできませんでした。');
        }
        const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
        const fresh = doc.querySelector('#agent-results');
        const current = document.querySelector('#agent-results');
        if (!fresh || !current) {
            throw new Error('実行結果の表示領域が見つかりません。');
        }
        current.replaceWith(fresh);
        window.history.replaceState(null, '', `agent.php?run=${encodeURIComponent(runId)}`);
        setupAgentMarkdown();
    }

    function setupAgentForms() {
        if (!document.getElementById('agent-results')) {
            return;
        }
        document.addEventListener('submit', async (event) => {
            const form = event.target;
            if (!(form instanceof HTMLFormElement) || !(form.getAttribute('action') || '').includes('agent.php') || event.defaultPrevented) {
                return;
            }
            event.preventDefault();
            const status = document.getElementById('agent-async-status');
            const submitter = event.submitter;
            const action = submitter && submitter.name === 'action' ? submitter.value : new FormData(form).get('action');
            setFormBusy(form, true);
            if (status) {
                status.hidden = false;
                status.textContent = action === 'start' ? 'Agentを実行しています。ページはこのまま操作できます…' : '処理しています…';
            }
            try {
                const payload = await postFormJson(form, submitter);
                showFlash(payload.message, payload.type);
                const runId = Number(payload.run_id || 0);
                if (runId > 0) {
                    try {
                        await refreshAgentResults(runId);
                    } catch (_) {
                        showFlash('操作は完了しましたが、表示の更新に失敗しました。ページを再読み込みしてください。', 'error');
                    }
                }
                if (payload.ok && action === 'start') {
                    const objective = form.querySelector('textarea[name="objective"]');
                    if (objective) {
                        objective.value = '';
                    }
                }
            } catch (_) {
                showFlash('通信に失敗しました。結果はページ再読み込みで確認してください。', 'error');
            } finally {
                if (status) {
                    status.hidden = true;
                    status.textContent = '';
                }
                setFormBusy(form, false);
            }
        });
    }

    async function refreshSettingsCard(action) {
        const selectors = {
            openrouter: '#settings-openrouter',
            search: '#settings-search',
            apply_update: '#settings-update',
        };
        const selector = selectors[action];
        if (!selector) {
            return;
        }
        const response = await fetch('settings.php', {cache: 'no-store', credentials: 'same-origin'});
        if (!response.ok) {
            return;
        }
        const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
        const fresh = doc.querySelector(selector);
        const current = document.querySelector(selector);
        if (fresh && current) {
            current.replaceWith(fresh);
        }
    }

    function setupSettingsForms() {
        const root = document.querySelector('.settings-layout');
        if (!root) {
            return;
        }
        document.addEventListener('submit', async (event) => {
            const form = event.target;
            if (!(form instanceof HTMLFormElement) || !root.contains(form) || event.defaultPrevented) {
                return;
            }
            event.preventDefault();
            const submitter = event.submitter;
            const action = new FormData(form).get('action');
            const status = document.createElement('span');
            status.className = 'form-status muted';
            status.setAttribute('role', 'status');
            status.textContent = '保存中…';
            if (submitter) {
                submitter.insertAdjacentElement('afterend', status);
            }
            setFormBusy(form, true);
            try {
                const payload = await postFormJson(form, submitter);
                showFlash(payload.message, payload.type);
                if (payload.ok) {
                    form.querySelectorAll('input[type="password"]').forEach((input) => {
                        input.value = '';
                    });
                    if (action === 'theme') {
                        reloadThemeStylesheet();
                    }
                    await refreshSettingsCard(String(action || '')).catch(() => {});
                }
            } catch (_) {
                showFlash('設定の保存に失敗しました。', 'error');
            } finally {
                status.remove();
                setFormBusy(form, false);
            }
        });
    }

    function reloadThemeStylesheet() {
        const link = document.getElementById('theme-css');
        if (!link) {
            return;
        }
        const url = new URL(link.href, window.location.href);
        url.searchParams.set('v', String(Date.now()));
        link.href = url.toString();
        const bgInput = document.querySelector('#settings-theme [data-theme-color="bg"]');
        const meta = document.querySelector('meta[name="theme-color"]');
        if (bgInput && meta) {
            meta.setAttribute('content', bgInput.value);
        }
    }

    function setupThemeSettings() {
        const form = document.getElementById('settings-theme');
        const preset = document.getElementById('theme-preset');
        if (!form || !preset) {
            return;
        }
        const inputs = Array.from(form.querySelectorAll('[data-theme-color]'));
        preset.addEventListener('change', () => {
            if (preset.value === 'custom') {
                return;
            }
            const option = preset.selectedOptions[0];
            inputs.forEach((input) => {
                const color = option.dataset[input.dataset.themeColor];
                if (color) {
                    input.value = color;
                }
            });
        });
        inputs.forEach((input) => {
            input.addEventListener('input', () => {
                preset.value = 'custom';
            });
        });
    }

    function setupSidebar() {
        const toggle = document.querySelector('.nav-collapse-toggle');
        if (!toggle) {
            return;
        }

        const storageKey = 'netnavi.navCollapsed';
        let collapsed = false;
        try {
            collapsed = window.localStorage.getItem(storageKey) === '1';
        } catch (_) {
            // localStorageが使えない環境では状態を保持しない
        }

        const apply = () => {
            document.body.classList.toggle('nav-collapsed', collapsed);
            const label = collapsed ? 'メニューを展開' : 'メニューを畳む';
            toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            toggle.setAttribute('aria-label', label);
            toggle.setAttribute('title', label);
        };

        toggle.addEventListener('click', () => {
            collapsed = !collapsed;
            try {
                window.localStorage.setItem(storageKey, collapsed ? '1' : '0');
            } catch (_) {
                // localStorageが使えない環境では状態を保持しない
            }
            apply();
        });

        apply();
    }

    function setupFlash() {
        document.querySelectorAll('.flash[data-autohide]').forEach((flash) => {
            window.setTimeout(() => {
                flash.classList.add('flash-hidden');
                window.setTimeout(() => flash.remove(), 200);
            }, 4000);
        });
    }

    function setupSettingsNav() {
        const links = Array.from(document.querySelectorAll('.settings-nav a[href^="#"]'));
        if (links.length === 0) {
            return;
        }

        const activate = (hash) => {
            const current = links.some((link) => link.getAttribute('href') === hash)
                ? hash
                : links[0].getAttribute('href');
            links.forEach((link) => {
                const active = link.getAttribute('href') === current;
                link.classList.toggle('active', active);
                if (active) {
                    link.setAttribute('aria-current', 'location');
                } else {
                    link.removeAttribute('aria-current');
                }
            });
        };

        links.forEach((link) => {
            link.addEventListener('click', () => activate(link.getAttribute('href')));
        });
        window.addEventListener('hashchange', () => activate(window.location.hash));
        activate(window.location.hash);
    }

    function setupModelSettings() {
        const template = document.getElementById('model-options-template');
        const templateOptions = template ? Array.from(template.content.querySelectorAll('option')) : [];
        const combos = Array.from(document.querySelectorAll('.model-combo'));
        if (combos.length === 0) {
            return;
        }

        const optionCost = (data) => (parseFloat(data.inputCost || '0') || 0) + (parseFloat(data.outputCost || '0') || 0);
        // カタログのモデル情報を配列化（パネル描画用）
        const catalog = templateOptions.map((option) => ({
            id: option.value,
            label: option.textContent.trim(),
            displayName: option.dataset.displayName || '',
            inputCost: option.dataset.inputCost || '0',
            outputCost: option.dataset.outputCost || '0',
            isFree: option.dataset.isFree || '0',
            supportsTools: option.dataset.supportsTools,
        }));

        let openState = null;
        let lastSort = 'default';

        const closePanel = () => {
            if (openState) {
                openState.panel.remove();
                openState = null;
            }
        };

        const updateToolBadge = (combo) => {
            const badge = combo.querySelector('[data-tool-badge]');
            const input = combo.querySelector('.model-select');
            if (!badge || !input) {
                return;
            }
            if (input.dataset.supportsTools === '1') {
                badge.textContent = 'ツール対応';
                badge.className = 'tool-support-badge supported';
            } else if (input.dataset.supportsTools === '0') {
                badge.textContent = 'ツール非対応（通常応答のみ）';
                badge.className = 'tool-support-badge unsupported';
            } else {
                badge.textContent = '';
                badge.className = 'tool-support-badge';
            }
        };

        const choose = (combo, item) => {
            const input = combo.querySelector('.model-select');
            input.value = item.id;
            input.dataset.displayName = item.displayName;
            input.dataset.inputCost = item.inputCost;
            input.dataset.outputCost = item.outputCost;
            input.dataset.isFree = item.isFree;
            if (item.supportsTools !== undefined) {
                input.dataset.supportsTools = item.supportsTools;
            } else {
                delete input.dataset.supportsTools;
            }
            combo.querySelector('.model-combo-label').textContent = item.label;
            updateToolBadge(combo);

            // 表示名・単価・無料フラグを自動入力する（従来のselectと同じ挙動）
            const row = combo.closest('tr');
            if (row && item.displayName) {
                const displayName = row.querySelector('[name$="[display_name]"]');
                const inputCost = row.querySelector('[name$="[input_cost_per_1m]"]');
                const outputCost = row.querySelector('[name$="[output_cost_per_1m]"]');
                const isFree = row.querySelector('[name$="[is_free]"]');
                if (displayName) {
                    displayName.value = item.displayName;
                }
                if (inputCost) {
                    inputCost.value = item.inputCost || '0';
                }
                if (outputCost) {
                    outputCost.value = item.outputCost || '0';
                }
                if (isFree) {
                    isFree.checked = item.isFree === '1';
                }
            }
            closePanel();
        };

        const filteredItems = (keyword, sort) => {
            const needle = keyword.trim().toLowerCase();
            const items = catalog.filter((item) => !needle || (item.id + ' ' + item.displayName + ' ' + item.label).toLowerCase().includes(needle));
            if (sort === 'cost-asc' || sort === 'cost-desc') {
                const direction = sort === 'cost-asc' ? 1 : -1;
                return items.slice().sort((a, b) => (optionCost(a) - optionCost(b)) * direction || a.id.localeCompare(b.id));
            }
            return items;
        };

        const costLabel = (item) => {
            if (item.isFree === '1') {
                return '無料';
            }
            const inputCost = parseFloat(item.inputCost || '0');
            const outputCost = parseFloat(item.outputCost || '0');
            if (!inputCost && !outputCost) {
                return '';
            }
            return '$' + inputCost + '/$' + outputCost;
        };

        const openPanel = (combo) => {
            closePanel();
            const toggle = combo.querySelector('.model-combo-toggle');
            const input = combo.querySelector('.model-select');
            const panel = document.createElement('div');
            panel.className = 'model-combo-panel';

            const search = document.createElement('input');
            search.type = 'text';
            search.className = 'model-combo-search';
            search.placeholder = '検索（名前・ID）';
            search.autocomplete = 'off';

            const toolbar = document.createElement('div');
            toolbar.className = 'model-combo-toolbar';
            const sort = document.createElement('select');
            sort.className = 'model-combo-sort';
            sort.setAttribute('aria-label', '並び替え');
            [['default', '並び: デフォルト'], ['cost-asc', 'コスト安い順'], ['cost-desc', 'コスト高い順']].forEach(([value, text]) => {
                const opt = document.createElement('option');
                opt.value = value;
                opt.textContent = text;
                sort.appendChild(opt);
            });
            const count = document.createElement('span');
            count.className = 'muted model-combo-count';
            toolbar.appendChild(sort);
            toolbar.appendChild(count);

            const list = document.createElement('div');
            list.className = 'model-combo-list';
            list.setAttribute('role', 'listbox');

            panel.appendChild(search);
            panel.appendChild(toolbar);
            panel.appendChild(list);
            document.body.appendChild(panel);

            const rect = toggle.getBoundingClientRect();
            const width = Math.min(Math.max(rect.width, 400), window.innerWidth - 16);
            panel.style.width = width + 'px';
            panel.style.left = Math.max(8, Math.min(rect.left, window.innerWidth - width - 8)) + 'px';
            panel.style.top = Math.min(rect.bottom + 4, window.innerHeight - 360) + 'px';

            sort.value = lastSort;
            let highlightIndex = -1;

            const renderList = () => {
                const items = filteredItems(search.value, sort.value);
                count.textContent = search.value.trim() ? items.length + '件' : '';
                list.replaceChildren();
                highlightIndex = items.length > 0 ? 0 : -1;
                items.slice(0, 200).forEach((item, index) => {
                    const row = document.createElement('div');
                    row.className = 'model-combo-item' + (index === highlightIndex ? ' highlighted' : '') + (item.id === input.value ? ' current' : '');
                    row.setAttribute('role', 'option');
                    const name = document.createElement('span');
                    name.className = 'model-combo-item-label';
                    name.textContent = item.label;
                    row.appendChild(name);
                    const cost = costLabel(item);
                    if (cost) {
                        const costEl = document.createElement('span');
                        costEl.className = 'model-combo-item-cost' + (item.isFree === '1' ? ' free' : '');
                        costEl.textContent = cost;
                        row.appendChild(costEl);
                    }
                    row.addEventListener('click', () => choose(combo, item));
                    row.addEventListener('mouseenter', () => {
                        highlightIndex = index;
                        list.querySelectorAll('.model-combo-item').forEach((el, i) => el.classList.toggle('highlighted', i === index));
                    });
                    row._item = item;
                    list.appendChild(row);
                });
                if (items.length > 200) {
                    const more = document.createElement('div');
                    more.className = 'model-combo-more muted';
                    more.textContent = '他 ' + (items.length - 200) + ' 件（検索で絞り込んでください）';
                    list.appendChild(more);
                }
            };

            const moveHighlight = (delta) => {
                const rows = Array.from(list.querySelectorAll('.model-combo-item'));
                if (rows.length === 0) {
                    return;
                }
                highlightIndex = (highlightIndex + delta + rows.length) % rows.length;
                rows.forEach((el, i) => el.classList.toggle('highlighted', i === highlightIndex));
                rows[highlightIndex].scrollIntoView({block: 'nearest'});
            };

            search.addEventListener('input', renderList);
            sort.addEventListener('change', () => {
                lastSort = sort.value;
                renderList();
            });
            search.addEventListener('keydown', (event) => {
                if (event.key === 'ArrowDown') {
                    event.preventDefault();
                    moveHighlight(1);
                } else if (event.key === 'ArrowUp') {
                    event.preventDefault();
                    moveHighlight(-1);
                } else if (event.key === 'Enter') {
                    event.preventDefault();
                    const rows = list.querySelectorAll('.model-combo-item');
                    if (rows[highlightIndex] && rows[highlightIndex]._item) {
                        choose(combo, rows[highlightIndex]._item);
                    }
                } else if (event.key === 'Escape') {
                    closePanel();
                    toggle.focus();
                }
            });

            renderList();
            openState = {panel, combo, width: window.innerWidth};
            // タッチデバイスで自動フォーカスすると仮想キーボードの表示でviewportが変わりパネルが閉じるため、PCのみフォーカスする
            if (!window.matchMedia('(pointer: coarse)').matches) {
                search.focus({preventScroll: true});
            }
        };

        // パネル外クリック・スクロール・リサイズで閉じる
        document.addEventListener('click', (event) => {
            if (openState && !openState.panel.contains(event.target) && !openState.combo.contains(event.target)) {
                closePanel();
            }
        });
        window.addEventListener('scroll', (event) => {
            // パネル内のリストスクロールでは閉じず、ページ側のスクロールでのみ閉じる
            if (openState && (!(event.target instanceof Node) || !openState.panel.contains(event.target))) {
                closePanel();
            }
        }, true);
        window.addEventListener('resize', () => {
            // 仮想キーボードの開閉は高さだけ変わるため、幅が変わった時（回転等）だけ閉じる
            if (openState && window.innerWidth !== openState.width) {
                closePanel();
            }
        });

        combos.forEach((combo) => {
            updateToolBadge(combo);
            combo.querySelector('.model-combo-toggle').addEventListener('click', () => {
                if (openState && openState.combo === combo) {
                    closePanel();
                } else {
                    openPanel(combo);
                }
            });
        });
    }

    function setupChat() {
        const messageList = document.getElementById('message-list');
        if (messageList) {
            messageList.scrollTop = messageList.scrollHeight;
        }

        const form = document.getElementById('chat-form');
        if (!form) {
            return;
        }

        const input = document.getElementById('chat-input');
        const submit = document.getElementById('chat-submit');
        const errorBox = document.getElementById('chat-error');
        const conversationInput = document.getElementById('conversation-id');
        let toolStatusQueue = [];
        let busy = false;

        input.addEventListener('keydown', (event) => {
            if ((event.ctrlKey || event.metaKey) && event.key === 'Enter') {
                form.requestSubmit();
            }
        });

        const scrollToEnd = () => {
            messageList.scrollTop = messageList.scrollHeight;
        };

        const appendMessage = (role, content) => {
            const empty = messageList.querySelector('.empty-chat');
            if (empty) {
                empty.remove();
            }

            const article = document.createElement('article');
            article.className = `message ${role}`;

            const meta = document.createElement('div');
            meta.className = 'message-meta';
            const name = document.createElement('span');
            name.textContent = role === 'user' ? 'You' : 'NETNAVI';
            const time = document.createElement('time');
            time.textContent = new Date().toLocaleString('ja-JP');
            meta.append(name, time);

            const body = document.createElement('div');
            body.className = 'message-body';
            body.textContent = content;

            article.append(meta, body);
            messageList.appendChild(article);
            scrollToEnd();
            return body;
        };

        const summarizeInput = (inputValue) => {
            if (!inputValue || typeof inputValue !== 'object') {
                return '';
            }
            return Object.entries(inputValue)
                .slice(0, 3)
                .map(([key, value]) => `${key}: ${String(value).slice(0, 60)}`)
                .join(' / ');
        };

        const authzLabels = {
            always: '常時許可',
            session: 'セッション許可',
            default_allow: '自動実行',
        };

        let runToolEvents = [];

        const appendToolStatus = (event) => {
            const el = document.createElement('div');
            el.className = 'tool-event running';
            const label = document.createElement('span');
            label.className = 'tool-event-label';
            label.textContent = `ツール実行中: ${event.name || event.tool}`;
            // 承認なしで自動実行された場合はその理由を表示する
            if (!event.approved && event.authz && authzLabels[event.authz]) {
                label.textContent += `（${authzLabels[event.authz]}）`;
                label.dataset.authzSuffix = `（${authzLabels[event.authz]}）`;
            }
            const detail = document.createElement('small');
            detail.className = 'tool-event-detail';
            detail.textContent = summarizeInput(event.input);
            el.append(label, detail);
            messageList.appendChild(el);
            toolStatusQueue.push(el);
            runToolEvents.push(el);
            scrollToEnd();
        };

        // リトライやモデル切替を一時的なステータス行として表示する
        const appendNotice = (text, cls) => {
            const el = document.createElement('div');
            el.className = `tool-event ${cls || 'notice'}`;
            const label = document.createElement('span');
            label.className = 'tool-event-label';
            label.textContent = text;
            el.append(label);
            messageList.appendChild(el);
            scrollToEnd();
            return el;
        };

        const updateToolStatus = (event) => {
            const el = toolStatusQueue.shift();
            if (!el) {
                return;
            }
            el.classList.remove('running');
            el.classList.add(event.status === 'success' ? 'success' : 'failed');
            const label = el.querySelector('.tool-event-label');
            if (label) {
                // 自動実行の理由（常時許可等）が付いていれば完了表示にも引き継ぐ
                const suffix = label.dataset.authzSuffix || '';
                label.textContent = `${event.name || event.tool}: ${event.status === 'success' ? '完了' : '失敗'}${suffix}`;
            }
        };

        // 完了したツール通知を折りたたみ、回答が読みやすいようにする
        const collapseToolEvents = () => {
            const events = runToolEvents.filter((el) => el.isConnected && !el.closest('.tool-run-details'));
            runToolEvents = [];
            if (events.length === 0) {
                return;
            }
            const details = document.createElement('details');
            details.className = 'tool-run-details';
            const failures = events.filter((el) => el.classList.contains('failed')).length;
            const summary = document.createElement('summary');
            summary.textContent = `ツール実行記録（${events.length}件${failures > 0 ? `・失敗${failures}件` : ''}）`;
            details.appendChild(summary);
            events[0].before(details);
            events.forEach((el) => details.appendChild(el));
        };

        const setInputEnabled = (enabled) => {
            input.disabled = !enabled;
            submit.disabled = !enabled;
            submit.textContent = enabled ? '送信' : '処理中…';
            if (enabled) {
                input.focus();
            }
        };

        const readStream = async (response, onEvent) => {
            if (!response.ok || !response.body) {
                let messageText = `HTTP ${response.status}`;
                try {
                    const data = await response.json();
                    if (data.error) {
                        messageText = data.error;
                    }
                } catch (_) {
                    // JSONでないエラー応答はHTTPステータスのみ表示する。
                }
                throw new Error(messageText);
            }

            const reader = response.body.getReader();
            const decoder = new TextDecoder('utf-8');
            let buffer = '';
            while (true) {
                const {value, done} = await reader.read();
                if (done) {
                    break;
                }
                buffer += decoder.decode(value, {stream: true});
                const lines = buffer.split('\n');
                buffer = lines.pop() || '';
                for (const line of lines) {
                    if (line.trim()) {
                        onEvent(JSON.parse(line));
                    }
                }
            }
            buffer += decoder.decode();
            if (buffer.trim()) {
                onEvent(JSON.parse(buffer));
            }
        };

        const postJson = (url, body) => fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken,
            },
            body: JSON.stringify(body),
            credentials: 'same-origin',
        });

        const removeApprovalCard = () => {
            document.getElementById('approval-card')?.remove();
        };

        // 承認カードのボタンを有効化する。getBodyは応答テキストの出力先を返す関数。
        const bindApprovalCard = (card, getBody) => {
            const runId = card.dataset.runId;
            card.querySelectorAll('button[data-decision]').forEach((button) => {
                button.addEventListener('click', async () => {
                    const assistantBody = typeof getBody === 'function' ? getBody() : getBody;
                    const decision = button.dataset.decision;
                    card.querySelectorAll('button').forEach((b) => {
                        b.disabled = true;
                    });
                    errorBox.textContent = '';
                    // 再開後にさらに承認待ちが発生したかどうかを追跡する。
                    // 発生した場合は新しいカードを消さず、入力も再有効化しない。
                    let furtherApproval = false;
                    try {
                        const response = await postJson('api/chat_resume.php', {
                            run_id: Number(runId),
                            decision,
                        });
                        await readStream(response, (event) => {
                            if (event.type === 'approval_wait') {
                                furtherApproval = true;
                            }
                            processEvent(event, assistantBody);
                        });
                        if (!furtherApproval) {
                            removeApprovalCard();
                            setInputEnabled(true);
                        }
                    } catch (error) {
                        errorBox.textContent = error.message || '通信エラーが発生しました。';
                        removeApprovalCard();
                        setInputEnabled(true);
                    } finally {
                        scrollToEnd();
                    }
                });
            });
        };

        const showApprovalCard = (event, assistantBody) => {
            removeApprovalCard();
            const card = document.createElement('div');
            card.id = 'approval-card';
            card.className = 'approval-card chat-approval';
            card.dataset.runId = event.run_id;

            const title = document.createElement('h3');
            title.textContent = 'ツール実行の承認待ち';
            const description = document.createElement('p');
            description.textContent = event.dangerous
                ? 'これは取り消しが困難または重大な副作用を持つ可能性のある操作です（強制確認）。内容を十分に確認してください。'
                : 'NETNAVIが以下の操作を実行しようとしています。内容を確認してください。';
            const toolLine = document.createElement('p');
            const toolCode = document.createElement('code');
            toolCode.textContent = event.tool;
            toolLine.append('ツール: ', toolCode);
            const inputPre = document.createElement('pre');
            inputPre.className = 'approval-input';
            inputPre.textContent = JSON.stringify(event.input || {}, null, 2);

            const actions = document.createElement('div');
            actions.className = 'skill-actions';
            const buttons = [
                ['approve', '承認して実行', 'primary-button'],
                ['reject', '拒否（実行しないで続行）', 'secondary-button'],
                ['cancel', 'キャンセル', 'secondary-button'],
            ];
            for (const [decision, label, cls] of buttons) {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = cls;
                btn.dataset.decision = decision;
                btn.textContent = label;
                actions.appendChild(btn);
            }

            card.append(title, description, toolLine, inputPre, actions);
            form.before(card);
            bindApprovalCard(card, assistantBody);
            setInputEnabled(false);
            scrollToEnd();
        };

        // ストリーミング中の再描画は高頻度になりうるので間引く
        const scheduleMarkdownRender = (body) => {
            if (body._mdTimer) {
                return;
            }
            body._mdTimer = setTimeout(() => {
                body._mdTimer = null;
                renderMarkdownElement(body);
                scrollToEnd();
            }, 250);
        };

        const processEvent = (event, assistantBody) => {
            if (event.type === 'delta') {
                // ツール通知より回答が後に来る自然な順序にするため、回答バブルを末尾へ移す
                const bubble = assistantBody.closest('.message');
                if (bubble && messageList.lastElementChild !== bubble) {
                    messageList.appendChild(bubble);
                }
                assistantBody.rawMarkdown = (assistantBody.rawMarkdown || '') + (event.content || '');
                scheduleMarkdownRender(assistantBody);
                scrollToEnd();
                return;
            }
            if (event.type === 'tool_start') {
                appendToolStatus(event);
                return;
            }
            if (event.type === 'tool_end') {
                updateToolStatus(event);
                return;
            }
            if (event.type === 'approval_wait') {
                showApprovalCard(event, assistantBody);
                return;
            }
            if (event.type === 'llm_retry') {
                appendNotice(`LLMリトライ中…（${event.attempt || '?'}回目）`);
                return;
            }
            if (event.type === 'model_switch') {
                appendNotice(`モデルを切り替えました: ${event.from || ''} → ${event.to || ''}（料金体系が異なる場合があります）`);
                return;
            }
            if (event.type === 'done') {
                collapseToolEvents();
                if (assistantBody._mdTimer) {
                    clearTimeout(assistantBody._mdTimer);
                    assistantBody._mdTimer = null;
                }
                renderMarkdownElement(assistantBody);
                if (event.result && event.result.conversation_id) {
                    conversationInput.value = event.result.conversation_id;
                }
                return;
            }
            if (event.type === 'error') {
                throw new Error(event.error || '通信エラーが発生しました。');
            }
        };

        // 履歴のassistantメッセージをMarkdown描画する。ユーザー発言は平文のまま。
        messageList.querySelectorAll('.message.assistant .message-body').forEach((body) => {
            renderMarkdownElement(body);
        });

        // ページ表示時点で承認待ちがある場合は入力を止める。応答メッセージは承認操作時に作る。
        const initialCard = document.getElementById('approval-card');
        if (initialCard) {
            bindApprovalCard(initialCard, () => appendMessage('assistant', ''));
            setInputEnabled(false);
        }

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (busy) {
                return;
            }
            const message = input.value.trim();
            if (!message) {
                return;
            }

            errorBox.textContent = '';
            runToolEvents = [];
            appendMessage('user', message);
            const assistantBody = appendMessage('assistant', '');
            input.value = '';
            busy = true;
            setInputEnabled(false);

            try {
                const response = await postJson('api/chat_stream.php', {
                    conversation_id: conversationInput.value || null,
                    message,
                });
                await readStream(response, (streamEvent) => processEvent(streamEvent, assistantBody));

                if (!assistantBody.textContent.trim() && !document.getElementById('approval-card')) {
                    assistantBody.textContent = '（応答を取得できませんでした）';
                }
            } catch (error) {
                errorBox.textContent = error.message || '通信エラーが発生しました。';
                if (!assistantBody.textContent.trim()) {
                    assistantBody.textContent = 'エラーのため応答を完了できませんでした。';
                }
            } finally {
                busy = false;
                // 承認待ちカードが出ている間は入力を再開しない。
                if (!document.getElementById('approval-card')) {
                    setInputEnabled(true);
                    collapseToolEvents();
                }
                scrollToEnd();
            }
        });
    }

})();
