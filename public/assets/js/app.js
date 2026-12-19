(() => {
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    setupModelSettings();
    setupChat();
    document.querySelector('.main-nav a.active')?.scrollIntoView({block: 'nearest', inline: 'center'});

    function setupModelSettings() {
        const template = document.getElementById('model-options-template');
        const templateOptions = template ? Array.from(template.content.querySelectorAll('option')) : [];
        const filterInput = document.getElementById('model-filter');
        const sortSelect = document.getElementById('model-sort');
        const filterCount = document.getElementById('model-filter-count');

        const optionCost = (option) => (parseFloat(option.dataset.inputCost || '0') || 0) + (parseFloat(option.dataset.outputCost || '0') || 0);

        const filteredOptions = () => {
            const keyword = (filterInput?.value || '').trim().toLowerCase();
            const options = templateOptions.filter((option) => {
                if (!keyword) {
                    return true;
                }
                return (option.value + ' ' + (option.dataset.displayName || '') + ' ' + option.textContent).toLowerCase().includes(keyword);
            });
            const sort = sortSelect?.value || 'default';
            if (sort === 'cost-asc' || sort === 'cost-desc') {
                const direction = sort === 'cost-asc' ? 1 : -1;
                return options.slice().sort((a, b) => (optionCost(a) - optionCost(b)) * direction || a.value.localeCompare(b.value));
            }
            return options;
        };

        const updateToolBadge = (select) => {
            const badge = select.closest('td')?.querySelector('[data-tool-badge]');
            const option = select.selectedOptions[0];
            if (!badge) {
                return;
            }
            if (option && option.dataset.supportsTools === '1') {
                badge.textContent = 'ツール対応';
                badge.className = 'tool-support-badge supported';
            } else if (option && option.dataset.supportsTools === '0') {
                badge.textContent = 'ツール非対応（通常応答のみ）';
                badge.className = 'tool-support-badge unsupported';
            } else {
                badge.textContent = '';
                badge.className = 'tool-support-badge';
            }
        };

        // フィルタ・並び替えを全セレクトへ反映する。選択中の値はフィルタで隠れても必ず残す
        const rebuildSelects = () => {
            const options = filteredOptions();
            document.querySelectorAll('.model-select').forEach((select) => {
                const currentValue = select.value;
                const customOption = select.querySelector('option[data-custom="1"]');
                select.replaceChildren();
                options.forEach((option) => select.appendChild(option.cloneNode(true)));
                if (customOption && !Array.from(select.options).some((option) => option.value === customOption.value)) {
                    select.appendChild(customOption.cloneNode(true));
                }
                if (currentValue && !Array.from(select.options).some((option) => option.value === currentValue)) {
                    const source = templateOptions.find((option) => option.value === currentValue);
                    const restored = source ? source.cloneNode(true) : new Option(currentValue + '（現在値）', currentValue);
                    if (!source) {
                        restored.dataset.custom = '1';
                    }
                    select.appendChild(restored);
                }
                select.value = currentValue;
                updateToolBadge(select);
            });
            if (filterCount) {
                const keyword = (filterInput?.value || '').trim();
                filterCount.textContent = keyword ? `${options.length}件` : '';
            }
        };

        document.querySelectorAll('.model-select').forEach((select) => {
            select.addEventListener('change', () => {
                updateToolBadge(select);
                const option = select.selectedOptions[0];
                const row = select.closest('tr');
                if (!option || !row || !option.dataset.displayName) {
                    return;
                }

                const displayName = row.querySelector('[name$="[display_name]"]');
                const inputCost = row.querySelector('[name$="[input_cost_per_1m]"]');
                const outputCost = row.querySelector('[name$="[output_cost_per_1m]"]');
                const isFree = row.querySelector('[name$="[is_free]"]');

                if (displayName) {
                    displayName.value = option.dataset.displayName;
                }
                if (inputCost) {
                    inputCost.value = option.dataset.inputCost || '0';
                }
                if (outputCost) {
                    outputCost.value = option.dataset.outputCost || '0';
                }
                if (isFree) {
                    isFree.checked = option.dataset.isFree === '1';
                }
            });
        });

        if (templateOptions.length > 0) {
            rebuildSelects();
            let filterTimer = null;
            filterInput?.addEventListener('input', () => {
                clearTimeout(filterTimer);
                filterTimer = setTimeout(rebuildSelects, 150);
            });
            sortSelect?.addEventListener('change', rebuildSelects);
        }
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

        const processEvent = (event, assistantBody) => {
            if (event.type === 'delta') {
                assistantBody.textContent += event.content || '';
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
                if (event.result && event.result.conversation_id) {
                    conversationInput.value = event.result.conversation_id;
                }
                return;
            }
            if (event.type === 'error') {
                throw new Error(event.error || '通信エラーが発生しました。');
            }
        };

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
                }
                scrollToEnd();
            }
        });
    }

})();
