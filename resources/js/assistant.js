// The conversation with the local Claude Code: the page asks for what happened every second while Claude works,
// puts each tool's output into its tool call, and passes the answers to permission prompts and new messages on.

const root = document.querySelector('[data-assistant]');

if (root) {
    const transcript = root.querySelector('[data-transcript]');
    const composer = document.querySelector('[data-composer]');
    const textarea = composer.querySelector('textarea');
    const csrf = composer.querySelector('input[name="_token"]').value;
    let last = Number(root.dataset.last || 0);
    let status = root.dataset.status;
    let timer = null;

    // The box grows with what is typed into it.
    function grow() {
        textarea.style.height = 'auto';
        textarea.style.height = `${Math.min(textarea.scrollHeight, 256)}px`;
    }

    const headers = { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf };

    const fragment = (html) => {
        const template = document.createElement('template');
        template.innerHTML = html.trim();

        return template.content.firstElementChild;
    };

    // A tool's result belongs into its call: it shows when the call is opened, and colours its dot.
    const attachResults = () => {
        transcript.querySelectorAll('[data-kind="tool_result"]').forEach((result) => {
            const call = transcript.querySelector(`[data-tool="${result.dataset.toolUse}"]`);

            if (!call) {
                return;
            }

            const output = result.querySelector('[data-result]');
            call.querySelector('[data-tool-output]').replaceChildren(output);
            call.querySelector('[data-tool-dot]').className = `size-1.5 shrink-0 rounded-full ${output.dataset.error === '1' ? 'bg-red-500' : 'bg-emerald-500'}`;
            result.remove();
        });
    };

    const nearBottom = () => window.innerHeight + window.scrollY > document.body.scrollHeight - 160;

    // The uncommitted changes of the repository, next to the conversation: on load and after every turn.
    const changesSlot = document.querySelector('[data-changes-slot]');

    const loadChanges = async () => {
        if (!changesSlot) {
            return;
        }

        try {
            const response = await fetch(changesSlot.dataset.url, { headers });
            changesSlot.innerHTML = (await response.json()).html;
        } catch {
            // Shown again on the next turn.
        }
    };

    const dialog = document.querySelector('[data-diff-dialog]');

    changesSlot?.addEventListener('click', (event) => {
        const button = event.target.closest('[data-diff-toggle]');

        if (button && dialog) {
            const diff = button.nextElementSibling.cloneNode(true);
            diff.hidden = false;
            dialog.querySelector('[data-diff-title]').textContent = diff.dataset.path;
            dialog.querySelector('[data-diff-body]').replaceChildren(diff);
            dialog.showModal();
        }
    });

    dialog?.querySelector('[data-diff-close]').addEventListener('click', () => dialog.close());
    // A click beside the window closes it.
    dialog?.addEventListener('click', (event) => {
        if (event.target === dialog) {
            dialog.close();
        }
    });

    const setStatus = (next, cost) => {
        if (status === 'running' && next !== 'running') {
            loadChanges();
        }

        status = next;
        const running = status === 'running';

        root.querySelector('[data-status-dot]').className = `size-2 rounded-full ${running ? 'bg-amber-500' : 'bg-emerald-500'}`;
        root.querySelector('[data-status-text]').textContent = running ? 'Working' : 'Ready';
        composer.querySelector('[data-working]').classList.toggle('hidden', !running);
        composer.querySelector('[data-hint]').classList.toggle('hidden', running);
        composer.querySelector('[data-stop]').classList.toggle('hidden', !running);
        composer.querySelector('[data-send]').classList.toggle('ml-auto', !running);

        if (cost !== undefined && root.querySelector('[data-cost]')) {
            root.querySelector('[data-cost]').textContent = `$${Number(cost).toFixed(2)}`;
        }
    };

    const poll = async () => {
        clearTimeout(timer);

        if (!root.dataset.eventsUrl) {
            return;
        }

        try {
            const response = await fetch(`${root.dataset.eventsUrl}?after=${last}`, { headers });
            const data = await response.json();
            const follow = nearBottom();

            transcript.querySelector(':scope > .max-w-xl')?.remove();

            if (data.events.some((event) => event.kind === 'user' && !document.getElementById(`event-${event.id}`))) {
                transcript.querySelectorAll('[data-optimistic]').forEach((element) => element.remove());
            }

            for (const event of data.events) {
                const existing = document.getElementById(`event-${event.id}`);

                if (existing) {
                    // Only permission prompts change once they are on the page.
                    if (event.kind === 'permission' && existing.outerHTML !== event.html) {
                        existing.replaceWith(fragment(event.html));
                    }
                } else {
                    transcript.append(fragment(event.html));
                }

                last = Math.max(last, event.id);
            }

            attachResults();
            setStatus(data.status, data.cost);

            if (data.model && root.querySelector('[data-model]')) {
                root.querySelector('[data-model]').textContent = data.model;
            }

            if (follow && data.events.length) {
                window.scrollTo({ top: document.body.scrollHeight });
            }
        } catch {
            // The next look tries again.
        }

        timer = setTimeout(poll, status === 'running' ? 1000 : 8000);
    };

    // Answers to permission prompts, and opening a tool call.
    transcript.addEventListener('click', async (event) => {
        const toggle = event.target.closest('[data-tool-toggle]');

        if (toggle) {
            const open = toggle.getAttribute('aria-expanded') !== 'true';
            toggle.setAttribute('aria-expanded', String(open));
            toggle.parentElement.querySelector('[data-tool-body]').hidden = !open;
            toggle.querySelector('[data-tool-chevron]').classList.toggle('rotate-90', open);

            return;
        }

        const button = event.target.closest('[data-answer]');

        if (!button) {
            return;
        }

        button.closest('[data-event]').querySelectorAll('button').forEach((b) => (b.disabled = true));

        const response = await fetch(button.dataset.url, { method: 'POST', headers, body: JSON.stringify({ answer: button.dataset.answer }) });

        if (response.ok) {
            button.closest('[data-event]').replaceWith(fragment((await response.json()).html));
        }

        poll();
    });

    const errorBox = (message) => {
        composer.querySelector('[data-error]')?.remove();

        if (message) {
            const box = document.createElement('p');
            box.dataset.error = '';
            box.className = 'px-2 pb-1 text-sm text-red-700';
            box.textContent = message;
            composer.prepend(box);
        }
    };

    const send = async () => {
        const message = textarea.value.trim();

        if (!message) {
            return;
        }

        if (status === 'running') {
            errorBox('Claude is still working on the last message. Wait for it, or press Stop.');

            return;
        }

        const conversation = composer.querySelector('input[name="conversation"]')?.value;
        const model = composer.querySelector('select[name="model"]')?.value;

        // The message shows at once and the box is empty again; if it cannot be sent, the text comes back.
        errorBox(null);
        textarea.value = '';
        grow();
        const pending = fragment('<div data-optimistic><div class="ml-auto max-w-[85%] rounded-2xl bg-stone-900/[0.04] px-4 py-3 text-[15px] whitespace-pre-wrap text-stone-900"></div></div>');
        pending.firstElementChild.textContent = message;
        transcript.querySelector(':scope > .max-w-xl')?.remove();
        transcript.append(pending);
        window.scrollTo({ top: document.body.scrollHeight });

        let data = {};
        let ok = false;

        try {
            const response = await fetch(composer.action, { method: 'POST', headers, body: JSON.stringify({ message, conversation, model, permission_mode: composer.querySelector('[data-permissions]')?.value }) });
            data = await response.json();
            ok = response.ok;
        } catch {
            data = { error: 'The message could not be sent. Is the tool still running?' };
        }

        if (!ok) {
            pending.remove();
            textarea.value = message;
            grow();
            errorBox(data.error || data.message || 'The message could not be sent.');

            return;
        }

        // A new conversation gets its own page.
        if (!conversation) {
            window.location = data.url;

            return;
        }

        setStatus('running');
        poll();
    };

    composer.addEventListener('submit', (event) => {
        event.preventDefault();
        send();
    });

    // Enter sends, Shift+Enter starts a new line; Cmd+Enter sends too. Not while a word is being composed (accents,
    // Japanese input).
    textarea.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
            event.preventDefault();
            send();
        }
    });

    textarea.addEventListener('input', grow);
    grow();

    // Switching how it asks takes effect at once, also for a prompt that is waiting.
    composer.querySelector('[data-permissions]')?.addEventListener('change', async (event) => {
        if (event.target.dataset.url) {
            await fetch(event.target.dataset.url, { method: 'PATCH', headers, body: JSON.stringify({ permission_mode: event.target.value }) });
            poll();
        }
    });

    composer.querySelector('[data-stop]').addEventListener('click', async () => {
        await fetch(root.dataset.stopUrl, { method: 'POST', headers });
        poll();
    });

    attachResults();
    loadChanges();
    window.scrollTo({ top: document.body.scrollHeight });

    if (textarea.value) {
        textarea.focus();
        textarea.setSelectionRange(textarea.value.length, textarea.value.length);
    }

    poll();
}
