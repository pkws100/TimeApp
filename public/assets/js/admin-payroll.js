(() => {
    'use strict';

    function syncAmount(form) {
        const draft = form.querySelector('input[name="decision"]:checked');
        const useAmount = draft?.value !== 'carry';
        for (const name of ['hours', 'minutes']) {
            form.elements.namedItem(name).disabled = !useAmount;
        }
    }

    function markChanged(event) {
        const form = event.target.closest('[data-payroll-editor]');
        if (!form) {
            return;
        }
        const page = form.closest('[data-payroll-page]');
        page.dataset.payrollDirty = '1';
        if (form.dataset.payrollIntent === 'treatment' && event.target.name === 'decision') {
            syncAmount(form);
        }
        const approval = page.querySelector('[data-payroll-approval]');
        if (approval) {
            approval.querySelector('[data-payroll-expired]').hidden = false;
            approval.querySelector('button[type="submit"]').disabled = true;
        }
    }

    function initializePage(page) {
        const treatment = page.querySelector('[data-payroll-intent="treatment"]');
        if (treatment) {
            syncAmount(treatment);
        }
    }

    function reportError(form, message) {
        let error = form.querySelector('[data-payroll-network-error]');
        if (!error) {
            error = document.createElement('p');
            error.className = 'notice error full-span';
            error.dataset.payrollNetworkError = '';
            error.setAttribute('role', 'alert');
            error.tabIndex = -1;
            form.prepend(error);
        }
        error.textContent = message;
        error.focus();
    }

    document.addEventListener('input', markChanged);
    document.addEventListener('change', markChanged);
    document.addEventListener('click', (event) => {
        const link = event.target.closest('[data-payroll-resolve]');
        if (link?.closest('[data-payroll-page]')?.dataset.payrollDirty === '1') {
            link.target = '_blank';
            link.rel = 'noopener';
        }
    });

    document.addEventListener('submit', async (event) => {
        const form = event.target.closest('[data-payroll-submit]');
        if (!form) {
            return;
        }
        event.preventDefault();
        const page = form.closest('[data-payroll-page]');
        if (page.dataset.payrollBusy === '1') {
            return;
        }
        const button = event.submitter;
        const target = button?.hasAttribute('formaction') ? button.formAction : form.action;
        const fields = new FormData(form);
        if (button?.name) {
            fields.append(button.name, button.value);
        }
        const activeButtons = [...form.querySelectorAll('button[type="submit"]:enabled')];
        const priorError = form.querySelector('[data-payroll-network-error]');
        priorError?.remove();
        page.dataset.payrollBusy = '1';
        form.setAttribute('aria-busy', 'true');
        activeButtons.forEach((element) => { element.disabled = true; });
        try {
            const response = await fetch(target, { method: 'POST', body: fields, credentials: 'same-origin' });
            const documentFromServer = new DOMParser().parseFromString(await response.text(), 'text/html');
            const replacement = documentFromServer.querySelector('[data-payroll-page]');
            if (!replacement || response.status >= 500) {
                throw new Error('Das Formular konnte nicht aktualisiert werden.');
            }
            if (response.redirected) {
                const url = new URL(response.url);
                if (url.origin === location.origin && url.pathname.startsWith('/admin/accounting/payroll/')) {
                    history.replaceState(null, '', url.pathname + url.search);
                }
            }
            page.replaceWith(replacement);
            initializePage(replacement);
            replacement.querySelector('[data-payroll-focus]')?.focus();
        } catch {
            reportError(form, 'Die Antwort konnte nicht geladen werden. Ihre Eingaben sind erhalten. Sie können den Vorgang mit denselben Daten erneut versuchen.');
        } finally {
            delete page.dataset.payrollBusy;
            form.removeAttribute('aria-busy');
            activeButtons.forEach((element) => { element.disabled = false; });
        }
    });

    const page = document.querySelector('[data-payroll-page]');
    if (page) {
        initializePage(page);
    }
})();
