(() => {
    'use strict';

    const doc = document;
    const i18n = window.zohoPaymentsEddAdmin || {};
    const copiedLabel = i18n.copied || 'Copied!';

    function showCopied(btn) {
        if (!btn.dataset.origLabel) {
            btn.dataset.origLabel = btn.textContent;
        }
        if (btn.dataset.copyTimer) {
            window.clearTimeout(Number(btn.dataset.copyTimer));
        }
        btn.textContent = copiedLabel;
        btn.setAttribute('aria-live', 'polite');
        const timerId = window.setTimeout(() => {
            btn.textContent = btn.dataset.origLabel || '';
            delete btn.dataset.copyTimer;
        }, 1500);
        btn.dataset.copyTimer = String(timerId);
    }

    function fallbackCopy(text, btn) {
        const textarea = doc.createElement('textarea');
        textarea.value = text;
        textarea.setAttribute('readonly', '');
        textarea.style.cssText = 'position:fixed;opacity:0;pointer-events:none';
        doc.body.appendChild(textarea);
        textarea.select();
        try {
            if (doc.execCommand('copy')) {
                showCopied(btn);
            }
        } catch (err) {
            // Ignore clipboard errors in restricted browsers.
        }
        textarea.remove();
    }

    doc.addEventListener('click', (event) => {
        const copyBtn = event.target && event.target.closest ? event.target.closest('.zoho-edd-copy-btn') : null;
        if (copyBtn) {
            const targetId = copyBtn.dataset.copyTarget || '';
            const targetEl = targetId ? doc.getElementById(targetId) : null;
            const text = targetEl && targetEl.textContent ? targetEl.textContent.trim() : '';
            if (!text) {
                return;
            }
            if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                navigator.clipboard.writeText(text)
                    .then(() => showCopied(copyBtn))
                    .catch(() => fallbackCopy(text, copyBtn));
            } else {
                fallbackCopy(text, copyBtn);
            }
            return;
        }

        const editionCard = event.target && event.target.closest ? event.target.closest('#zp-edition-cards .zp-ed-card') : null;
        if (editionCard) {
            const edition = editionCard.dataset.edition === 'us' ? 'us' : 'in';
            const input = doc.getElementById('zp-edition-input');
            if (input) {
                input.value = edition;
            }
            doc.querySelectorAll('#zp-edition-cards .zp-ed-card').forEach((card) => {
                const isActive = card.dataset.edition === edition;
                card.classList.toggle('is-active', isActive);
                card.setAttribute('aria-checked', isActive ? 'true' : 'false');
            });
        }
    });
})();
