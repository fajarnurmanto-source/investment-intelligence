/* Progressive enhancement: native GET form remains usable without script. */
(() => {
    'use strict';
    const form = document.getElementById('ii-ai-provider-form');
    const select = document.getElementById('ii-ai-provider');
    const apply = document.getElementById('ii-ai-provider-apply');
    if (!form || !select || typeof form.requestSubmit !== 'function') return;
    select.addEventListener('change', () => form.requestSubmit());
    if (apply) apply.remove();
})();
