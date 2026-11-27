/*
 * Return items form: adds up the value of what is being returned as the quantities are typed,
 * and says how much comes off the utang and how much is refunded in cash. The server checks the
 * quantities again and works out the exact amounts when saving.
 */
(() => {
    'use strict';

    const form = document.querySelector('[data-return-form]');
    if (!form) {
        return;
    }
    const summary = form.querySelector('[data-return-summary]');
    const utangLeft = form.dataset.utangLeft === '' ? null : Number(form.dataset.utangLeft);
    const peso = (centavos) => '₱' + (centavos / 100).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    const refresh = () => {
        let total = 0;
        let units = 0;
        let problem = '';
        form.querySelectorAll('[data-return-line]').forEach((line) => {
            let lineQty = 0;
            line.querySelectorAll('[data-return-qty]').forEach((input) => {
                const text = input.value.trim();
                if (text === '') {
                    return;
                }
                if (!/^\d{1,6}$/.test(text)) {
                    problem = 'Enter whole numbers only.';
                    return;
                }
                lineQty += Number(text);
            });
            if (lineQty > Number(line.dataset.max)) {
                problem = `Only ${line.dataset.max} of an item can still be returned.`;
            }
            units += lineQty;
            total += lineQty * Number(line.dataset.price);
        });
        summary.classList.toggle('is-warning', problem !== '');
        if (problem !== '') {
            summary.textContent = problem;
            return;
        }
        if (units === 0) {
            summary.textContent = '';
            return;
        }
        let text = `${units} returned, worth ${peso(total)}. `;
        if (utangLeft === null) {
            text += `Refund ${peso(total)} in cash.`;
        } else {
            const credit = Math.min(total, utangLeft);
            text += `${peso(credit)} comes off the utang`;
            text += total > credit ? `, and ${peso(total - credit)} is refunded in cash.` : '.';
        }
        summary.textContent = text;
    };

    form.querySelectorAll('[data-return-qty]').forEach((input) => input.addEventListener('input', refresh));
    refresh();
})();
