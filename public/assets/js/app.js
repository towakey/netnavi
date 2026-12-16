(() => {
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    setupModelSettings();
    setupChat();
    document.querySelector('.main-nav a.active')?.scrollIntoView({block: 'nearest', inline: 'center'});

    function setupModelSettings() {
        const template = document.getElementById('model-options-template');
        document.querySelectorAll('.model-select').forEach((select) => {
            if (template) {
                const currentValue = select.value;
                const customOption = select.querySelector('option[data-custom="1"]');
                select.replaceChildren();
                select.appendChild(template.content.cloneNode(true));
                if (customOption && !Array.from(select.options).some((option) => option.value === customOption.value)) {
                    select.appendChild(customOption.cloneNode(true));
                }
                select.value = currentValue;
            }

            select.addEventListener('change', () => {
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

        input.addEventListener('keydown', (event) => {
            if ((event.ctrlKey || event.metaKey) && event.key === 'Enter') {
                form.requestSubmit();
            }
        });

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
            messageList.scrollTop = messageList.scrollHeight;
            return body;
        };

        const processEvent = (event, assistantBody) => {
            if (event.type === 'delta') {
                assistantBody.textContent += event.content || '';
                messageList.scrollTop = messageList.scrollHeight;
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

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const message = input.value.trim();
            if (!message) {
                return;
            }

            errorBox.textContent = '';
            appendMessage('user', message);
            const assistantBody = appendMessage('assistant', '');
            input.value = '';
            input.disabled = true;
            submit.disabled = true;
            submit.textContent = '送信中…';

            try {
                const response = await fetch('api/chat_stream.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': csrfToken,
                    },
                    body: JSON.stringify({
                        conversation_id: conversationInput.value || null,
                        message,
                    }),
                    credentials: 'same-origin',
                });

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
                        if (!line.trim()) {
                            continue;
                        }
                        processEvent(JSON.parse(line), assistantBody);
                    }
                }

                buffer += decoder.decode();
                if (buffer.trim()) {
                    processEvent(JSON.parse(buffer), assistantBody);
                }

                if (!assistantBody.textContent.trim()) {
                    assistantBody.textContent = '（応答を取得できませんでした）';
                }
            } catch (error) {
                errorBox.textContent = error.message || '通信エラーが発生しました。';
                if (!assistantBody.textContent.trim()) {
                    assistantBody.textContent = 'エラーのため応答を完了できませんでした。';
                }
            } finally {
                input.disabled = false;
                submit.disabled = false;
                submit.textContent = '送信';
                input.focus();
                messageList.scrollTop = messageList.scrollHeight;
            }
        });
    }
})();
