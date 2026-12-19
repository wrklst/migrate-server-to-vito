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

    // The "…" menu opens by itself (it is a <details>) and closes on any click outside it.
    document.querySelectorAll('details[data-menu][open]').forEach((menu) => {
        if (!menu.contains(event.target)) {
            menu.open = false;
        }
    });
});

document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') {
        return;
    }

    document.querySelectorAll('details[data-menu][open]').forEach((menu) => {
        menu.open = false;
        menu.querySelector('summary').focus();
    });
});
