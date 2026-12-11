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
});

function setExpanded(toggle, expanded) {
    toggle.setAttribute('aria-expanded', String(expanded));
    document.getElementById(toggle.getAttribute('aria-controls')).hidden = !expanded;
}

// After a step form reloads the plan, show the step that was just worked on.
if (location.hash.startsWith('#step-')) {
    const step = document.querySelector(location.hash);

    if (step) {
        setExpanded(step.closest('[data-group]').querySelector('[data-group-toggle]'), true);
        step.scrollIntoView({ block: 'center' });
    }
}
