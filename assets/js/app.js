/*
 * Shared behaviour for every page:
 * - the menu button opens and closes the sidebar on small screens
 * - the theme button switches light/dark at once and saves the choice in the background
 * - forms are checked before sending, with the problem shown under each field
 * - forms with data-confirm ask first, in a dialog (data-confirm-button names the button,
 *   data-confirm-title the question); a "danger" submit button makes the dialog red
 * - a form is sent only once, so a double-click cannot save something twice, and the button
 *   that sent it shows a spinner until the next page arrives
 * - messages can be closed; an image that fails to load shows its placeholder
 * - forms with data-autosubmit (e.g. "Rows per page") apply a choice at once; their button is hidden
 * - on phones, a table too wide for the screen is shown as one card per row
 * - the service worker is registered (so the system can be installed as an app), and without a
 *   connection a notice is shown and forms are not sent (nothing could be saved)
 * Everything still works without this script: the server checks every form again.
 */
(() => {
    'use strict';

    const body = document.body;
    const root = document.documentElement;

    // ---------- Typed numbers (same rule as Money::ungroup on the server) ----------

    window.SariNumber = {
        /** "₱1,234.50" → "1234.50"; null when a comma is out of place ("1,00"), which is a typing mistake. */
        clean(text) {
            const value = String(text).trim().replace(/^₱\s*/, '');
            if (!value.includes(',')) {
                return value;
            }
            return /^-?\d{1,3}(,\d{3})+(\.\d*)?$/.test(value) ? value.replace(/,/g, '') : null;
        },
    };

    // ---------- Sidebar ----------

    // The menu button in the top bar, and "Menu" in the bottom navigation on phones.
    const menuButtons = document.querySelectorAll('[data-sidebar-toggle]');
    const setMenuOpen = (open) => {
        body.classList.toggle('sidebar-open', open);
        menuButtons.forEach((button) => button.setAttribute('aria-expanded', String(open)));
    };
    menuButtons.forEach((button) => {
        button.addEventListener('click', () => setMenuOpen(!body.classList.contains('sidebar-open')));
    });
    document.querySelectorAll('[data-sidebar-close]').forEach((element) => {
        element.addEventListener('click', () => setMenuOpen(false));
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            setMenuOpen(false);
        }
    });

    // ---------- Light / dark theme ----------

    const deviceDark = window.matchMedia('(prefers-color-scheme: dark)');
    const currentTheme = () => root.dataset.theme || (deviceDark.matches ? 'dark' : 'light');
    const syncThemeButtons = () => {
        const dark = currentTheme() === 'dark';
        document.querySelectorAll('[data-theme-toggle] button').forEach((button) => {
            button.setAttribute('aria-pressed', String(dark));
            button.value = dark ? 'light' : 'dark';
        });
    };
    syncThemeButtons();
    deviceDark.addEventListener('change', syncThemeButtons);

    document.querySelectorAll('[data-theme-toggle]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            const next = currentTheme() === 'dark' ? 'light' : 'dark';
            root.dataset.theme = next;
            syncThemeButtons();
            const data = new FormData(form);
            data.set('theme', next);
            fetch(form.action, {
                method: 'POST',
                body: data,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'fetch' },
            }).catch(() => {
                // Offline: the page has switched anyway; the choice is saved next time.
            });
        });
    });

    // ---------- Form checks before sending ----------

    const labelFor = (field) => {
        const label = field.id ? document.querySelector(`label[for="${CSS.escape(field.id)}"]`) : null;
        return label ? label.textContent.replace(/\s+/g, ' ').trim() : '';
    };

    const messageFor = (field) => {
        const v = field.validity;
        if (v.customError) {
            return field.validationMessage;
        }
        if (v.valueMissing) {
            if (field.type === 'file') {
                return 'Please choose a file.';
            }
            if (field.tagName === 'SELECT' || field.type === 'radio' || field.type === 'checkbox') {
                return 'Please choose one.';
            }
            const label = labelFor(field);
            return label ? `${label} is required.` : 'This field is required.';
        }
        if (v.tooShort) {
            return `Use at least ${field.minLength} characters (now ${field.value.length}).`;
        }
        if (v.tooLong) {
            return `Use at most ${field.maxLength} characters.`;
        }
        if (v.badInput) {
            return field.type === 'date' ? 'Please enter a complete date.' : 'Please enter a number.';
        }
        if (v.rangeUnderflow) {
            return `Please enter ${field.min} or more.`;
        }
        if (v.rangeOverflow) {
            return `Please enter ${field.max} or less.`;
        }
        if (v.stepMismatch) {
            return field.step === '1' ? 'Please enter a whole number.' : 'Please use at most 2 decimal places.';
        }
        if (v.typeMismatch) {
            return field.type === 'url' ? 'Please enter a full web address, starting with http:// or https://.' : field.validationMessage;
        }
        if (v.patternMismatch) {
            return field.dataset.patternMessage || field.title || 'Please check the format.';
        }
        return field.validationMessage;
    };

    // "Confirm password" fields: data-match names the field they must equal.
    const checkMatch = (field) => {
        const other = field.form && field.dataset.match ? field.form.elements.namedItem(field.dataset.match) : null;
        if (other) {
            field.setCustomValidity(field.value !== '' && field.value !== other.value ? 'The passwords do not match.' : '');
        }
    };

    // A field's message: the one it already points to (from the server, or shown before), else none yet.
    const errorElementFor = (field) => {
        const key = field.type === 'radio' ? field.name : (field.id || field.name);
        const described = (field.getAttribute('aria-describedby') || '').split(' ')
            .map((id) => (id ? document.getElementById(id) : null))
            .find((element) => element && element.classList.contains('field-error'));
        return { key, element: described || document.getElementById(`${key}-error`) };
    };

    const showError = (field, message) => {
        const { key, element } = errorElementFor(field);
        let error = element;
        if (!error) {
            error = document.createElement('p');
            error.className = 'field-error';
            error.id = `${key}-error`;
            const anchor = field.type === 'radio' ? (field.closest('fieldset') || field.parentElement) : field;
            const wrapper = anchor.closest('.input-prefix') || anchor;
            if (field.type === 'radio') {
                wrapper.append(error);
            } else {
                wrapper.after(error);
            }
        }
        error.textContent = message;
        error.hidden = false;
        field.setAttribute('aria-invalid', 'true');
        const described = new Set((field.getAttribute('aria-describedby') || '').split(' ').filter(Boolean));
        described.add(error.id);
        field.setAttribute('aria-describedby', [...described].join(' '));
    };

    const clearError = (field) => {
        if (field.getAttribute('aria-invalid') !== 'true') {
            return;
        }
        field.removeAttribute('aria-invalid');
        const { element } = errorElementFor(field);
        if (element) {
            element.hidden = true;
        }
    };

    const validate = (form) => {
        const invalid = [];
        const seenGroups = new Set();
        Array.from(form.elements).forEach((field) => {
            if (!field.willValidate || field.closest('[hidden]')) {
                return;
            }
            checkMatch(field);
            if (field.checkValidity()) {
                if (field.type !== 'radio') {
                    clearError(field);
                }
                return;
            }
            if (field.type === 'radio') {
                if (seenGroups.has(field.name)) {
                    return;
                }
                seenGroups.add(field.name);
            }
            showError(field, messageFor(field));
            invalid.push(field);
        });
        if (invalid.length > 0) {
            invalid[0].focus();
        }
        return invalid.length === 0;
    };

    // The browser's own bubbles are replaced by the messages above.
    document.querySelectorAll('form').forEach((form) => {
        form.noValidate = true;
    });

    // Fixing a field clears its message (and the server's, which was about the old value).
    const recheck = (event) => {
        const field = event.target;
        if (!(field instanceof HTMLElement) || !('validity' in field) || !field.form) {
            return;
        }
        if (field.dataset.match !== undefined) {
            checkMatch(field);
        }
        const matching = field.form.querySelector(`[data-match="${CSS.escape(field.name || '')}"]`);
        if (matching && matching.value !== '') {
            checkMatch(matching);
            if (matching.checkValidity()) {
                clearError(matching);
            }
        }
        if (field.getAttribute('aria-invalid') === 'true') {
            if (field.checkValidity()) {
                clearError(field);
            } else if (field.form.dataset.checked === '1') {
                showError(field, messageFor(field));
            }
        }
    };
    document.addEventListener('input', recheck);
    document.addEventListener('change', recheck);

    // ---------- Confirmation dialog ----------

    let dialog = null;
    const buildDialog = () => {
        dialog = document.createElement('dialog');
        dialog.className = 'confirm-dialog';
        dialog.setAttribute('aria-labelledby', 'confirm-title');
        dialog.setAttribute('aria-describedby', 'confirm-message');
        dialog.innerHTML = '<form method="dialog">'
            + '<div class="confirm-body"><span class="confirm-icon" aria-hidden="true">'
            + '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
            + '<path d="M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/></svg></span>'
            + '<div><h2 class="confirm-title" id="confirm-title"></h2><p class="confirm-message" id="confirm-message"></p></div></div>'
            + '<div class="confirm-actions"><button class="btn btn-secondary" value="cancel">Cancel</button>'
            + '<button class="btn" value="ok" data-confirm-ok></button></div></form>';
        body.append(dialog);
    };

    const askToConfirm = (message, options) => new Promise((resolve) => {
        if (typeof HTMLDialogElement !== 'function' || typeof HTMLDialogElement.prototype.showModal !== 'function') {
            resolve(window.confirm(message));
            return;
        }
        if (!dialog) {
            buildDialog();
        }
        dialog.classList.toggle('is-danger', options.danger);
        dialog.querySelector('.confirm-title').textContent = options.title;
        dialog.querySelector('.confirm-message').textContent = message;
        const ok = dialog.querySelector('[data-confirm-ok]');
        ok.textContent = options.button;
        ok.className = `btn ${options.danger ? 'btn-danger' : 'btn-primary'}`;
        dialog.returnValue = '';

        // The answer comes from the button pressed (the dialog's own form), from Escape (cancel),
        // or from the dialog closing some other way, whichever happens first.
        const answerForm = dialog.querySelector('form');
        const finish = (answer) => {
            answerForm.removeEventListener('submit', onAnswer);
            dialog.removeEventListener('cancel', onCancel);
            dialog.removeEventListener('close', onClose);
            resolve(answer);
        };
        const onAnswer = (event) => finish(Boolean(event.submitter && event.submitter.value === 'ok'));
        const onCancel = () => finish(false);
        const onClose = () => finish(dialog.returnValue === 'ok');
        answerForm.addEventListener('submit', onAnswer);
        dialog.addEventListener('cancel', onCancel);
        dialog.addEventListener('close', onClose);

        dialog.showModal();
        dialog.querySelector('[value="cancel"]').focus();
    });

    // ---------- Sending forms ----------

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || event.defaultPrevented || form.method === 'dialog') {
            return;
        }
        if (form.classList.contains('is-submitting')) {
            event.preventDefault();
            return;
        }

        form.dataset.checked = '1';
        if (!validate(form)) {
            event.preventDefault();
            return;
        }

        const question = form.dataset.confirm;
        const submitter = event.submitter || null;
        if (question && form.dataset.confirmed !== '1') {
            event.preventDefault();
            const danger = Boolean(submitter && /\bbtn-(danger|link-danger|danger-outline)\b/.test(submitter.className));
            askToConfirm(question, {
                danger,
                title: form.dataset.confirmTitle || (danger ? 'Are you sure?' : 'Please confirm'),
                button: form.dataset.confirmButton || (submitter && submitter.textContent.trim()) || 'Continue',
            }).then((confirmed) => {
                if (!confirmed) {
                    return;
                }
                form.dataset.confirmed = '1';
                if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit(submitter && submitter.form === form ? submitter : undefined);
                } else {
                    form.submit();
                }
                delete form.dataset.confirmed;
            });
            return;
        }

        form.classList.add('is-submitting');
        form.setAttribute('aria-busy', 'true');
        const button = submitter || form.querySelector('[type="submit"]');
        if (button && button.classList.contains('btn')) {
            button.classList.add('is-loading');
        }
    });

    // Coming back with the browser's Back button: let forms be sent again.
    window.addEventListener('pageshow', () => {
        document.querySelectorAll('form.is-submitting').forEach((form) => {
            form.classList.remove('is-submitting');
            form.removeAttribute('aria-busy');
        });
        document.querySelectorAll('.is-loading').forEach((button) => button.classList.remove('is-loading'));
    });

    // ---------- Messages, printing, report periods, images ----------

    document.querySelectorAll('[data-dismiss]').forEach((button) => {
        button.hidden = false;
        button.addEventListener('click', () => {
            const alert = button.closest('.alert');
            if (alert) {
                alert.remove();
            }
        });
    });

    document.querySelectorAll('[data-print]').forEach((button) => {
        button.addEventListener('click', () => window.print());
    });

    // Report periods: picking a date switches the period to "Custom dates".
    document.querySelectorAll('[data-period-form]').forEach((form) => {
        const select = form.querySelector('[data-period-select]');
        form.querySelectorAll('[data-period-date]').forEach((input) => {
            input.addEventListener('change', () => {
                if (input.value !== '' && select) {
                    select.value = 'custom';
                }
            });
        });
    });

    const showPlaceholder = (img) => {
        const placeholder = img.dataset.fallback;
        if (placeholder && img.getAttribute('src') !== placeholder) {
            img.src = placeholder;
        }
    };
    document.addEventListener('error', (event) => {
        if (event.target instanceof HTMLImageElement) {
            showPlaceholder(event.target);
        }
    }, true);
    // Images that already failed before this script ran.
    document.querySelectorAll('img[data-fallback]').forEach((img) => {
        if (img.complete && img.naturalWidth === 0) {
            showPlaceholder(img);
        }
    });

    // ---------- Choices that apply at once ----------

    document.querySelectorAll('form[data-autosubmit]').forEach((form) => {
        form.querySelectorAll('[data-autosubmit-button]').forEach((button) => {
            button.hidden = true;
        });
        form.addEventListener('change', () => form.requestSubmit());
    });

    // ---------- Tables on phones ----------
    // A table that does not fit the screen becomes one card per row (CSS: .table.is-stacked), each
    // value labelled with its column heading. Tables that fit stay tables; wider screens are unchanged.

    const phone = window.matchMedia('(max-width: 639px)');
    const labelCells = (table) => {
        const headings = [...table.querySelectorAll('thead th')].map((th) => th.textContent.replace(/\s+/g, ' ').trim());
        table.querySelectorAll('tbody tr, tfoot tr').forEach((row) => {
            let column = 0;
            [...row.children].forEach((cell) => {
                if (!cell.hasAttribute('data-label')) {
                    cell.setAttribute('data-label', headings[column] || '');
                }
                column += Number(cell.getAttribute('colspan') || 1);
            });
        });
    };
    const stackTables = () => {
        document.querySelectorAll('.table-wrap > .table').forEach((table) => {
            if (table.closest('[data-no-stack]')) {
                return;
            }
            table.classList.remove('is-stacked');
            const wrap = table.parentElement;
            if (phone.matches && wrap.offsetParent !== null && wrap.scrollWidth > wrap.clientWidth + 1) {
                labelCells(table);
                table.classList.add('is-stacked');
            }
        });
    };
    stackTables();
    phone.addEventListener('change', stackTables);
    let resizeTimer = null;
    window.addEventListener('resize', () => {
        window.clearTimeout(resizeTimer);
        resizeTimer = window.setTimeout(stackTables, 150);
    });
    // Tables inside "Show as a table" open later: check them when they are opened.
    document.querySelectorAll('details').forEach((details) => details.addEventListener('toggle', stackTables));

    // ---------- On-screen keyboard (phones) ----------
    // The keyboard is open when a text field has focus and the visible area has become clearly
    // shorter than the tallest it has been at this width (turning the phone changes the width; the
    // keyboard never does). Then the bottom bars step aside (CSS: .keyboard-open), and the field
    // being typed in is scrolled into view, so the keyboard never covers it.

    if (window.visualViewport) {
        const viewport = window.visualViewport;
        const tallest = {};   // width (px) => tallest visible height seen at that width
        const isTyping = () => {
            const field = document.activeElement;
            return field !== null && field.matches('input:not([type="checkbox"]):not([type="radio"]):not([type="button"]):not([type="submit"]), select, textarea');
        };
        const checkKeyboard = () => {
            const width = Math.round(viewport.width);
            tallest[width] = Math.max(tallest[width] || 0, viewport.height);
            const open = isTyping() && viewport.height < tallest[width] * 0.8;
            const wasOpen = body.classList.contains('keyboard-open');
            body.classList.toggle('keyboard-open', open);
            if (open && !wasOpen) {
                // Let the layout settle (bars hidden), then bring the field to the middle of what is visible.
                window.requestAnimationFrame(() => document.activeElement.scrollIntoView({ block: 'center' }));
            }
        };
        checkKeyboard();
        viewport.addEventListener('resize', checkKeyboard);
        document.addEventListener('focusin', checkKeyboard);
        document.addEventListener('focusout', () => window.setTimeout(checkKeyboard, 50));
    }

    // ---------- Installable app (service worker) ----------
    // Only static files (styles, scripts, icons) are kept on the phone; every page and every figure
    // always comes from the store's database. Browsers allow this only over HTTPS (or on the computer itself).

    if ('serviceWorker' in navigator && window.isSecureContext && body.dataset.sw) {
        window.addEventListener('load', () => {
            navigator.serviceWorker.register(body.dataset.sw, { scope: body.dataset.base }).catch(() => {
                // Not installable here (e.g. an old browser): the system works the same in the browser.
            });
        });
    }

    // ---------- No connection ----------

    const offlineBanner = document.querySelector('[data-offline-banner]');
    const showConnection = () => {
        if (offlineBanner) {
            offlineBanner.hidden = navigator.onLine !== false;
        }
    };
    window.addEventListener('online', showConnection);
    window.addEventListener('offline', showConnection);
    showConnection();
    // A form sent without a connection would be lost: stop it and say why. (Capture phase, before the
    // other submit handlers, so the form is not marked as sent and can be sent again once online.)
    document.addEventListener('submit', (event) => {
        if (navigator.onLine === false && !event.target.matches('[data-theme-toggle]')) {
            event.preventDefault();
            event.stopImmediatePropagation();
            showConnection();
            window.alert('No connection to the store system. Nothing was sent or saved. Try again when the connection is back.');
        }
    }, true);
})();
