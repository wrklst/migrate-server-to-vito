import './assistant';

// Copy the command next to a "Copy" button to the clipboard.
document.addEventListener('click', async (event) => {
    const copy = event.target.closest('[data-copy]');

    if (copy) {
        await navigator.clipboard.writeText(copy.previousElementSibling.textContent);

        copy.textContent = 'Copied';
        setTimeout(() => (copy.textContent = 'Copy'), 1500);

        return;
    }

    // Expand or collapse a block of plan steps.
    const toggle = event.target.closest('[data-group-toggle]');

    if (toggle) {
        setExpanded(toggle, toggle.getAttribute('aria-expanded') !== 'true');
    }

    // The "…" menu opens on its button and closes on any click outside it.
    document.querySelectorAll('[data-menu]').forEach((menu) => {
        const button = menu.querySelector('[data-menu-button]');
        const open = button.contains(event.target) ? button.getAttribute('aria-expanded') !== 'true' : menu.contains(event.target);

        button.setAttribute('aria-expanded', String(open));
        menu.querySelector('[data-menu-panel]').hidden = !open;
    });
});

document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') {
        return;
    }

    document.querySelectorAll('[data-menu-button][aria-expanded="true"]').forEach((button) => {
        button.setAttribute('aria-expanded', 'false');
        button.closest('[data-menu]').querySelector('[data-menu-panel]').hidden = true;
        button.focus();
    });
});
