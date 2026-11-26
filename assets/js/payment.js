/*
 * Collect payment: as the amount is typed it is applied to the oldest utang first. Typing in an
 * "Apply now" box switches to your own split, and the total applied is checked against the
 * payment. The server checks everything again and refuses a payment above the balance.
 */
(() => {
    'use strict';

    const form = document.querySelector('[data-payment-form]');
    if (!form) {
        return;
    }
    const balance = Number(form.dataset.balance);
    const amountInput = form.querySelector('[data-payment-amount]');
    const parts = [...form.querySelectorAll('[data-alloc]')];
    const totalText = form.querySelector('[data-alloc-total]');
    const checkText = form.querySelector('[data-alloc-check]');
    const leftText = form.querySelector('[data-payment-left]');
    let automatic = parts.every((input) => input.value.trim() === '');

    const peso = (cents) => '₱' + (cents / 100).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const decimal = (cents) => `${Math.floor(cents / 100)}.${String(cents % 100).padStart(2, '0')}`;
    const centsOf = (text) => {
        const clean = window.SariNumber.clean(text);
        if (clean === '') {
            return 0;
        }
        if (clean === null || !/^(\d+\.?\d{0,2}|\.\d{1,2})$/.test(clean)) {
            return null;
        }
        const [whole, fraction = ''] = clean.split('.');
        return Number(whole || 0) * 100 + Number((fraction + '00').slice(0, 2));
    };

    const fillOldestFirst = () => {
        let left = centsOf(amountInput.value) || 0;
        parts.forEach((input) => {
            const part = Math.min(left, Number(input.dataset.remaining));
            input.value = part > 0 ? decimal(part) : '';
            left -= part;
        });
    };

    const update = () => {
        if (automatic) {
            fillOldestFirst();
        }
        const amount = centsOf(amountInput.value);
        const applied = parts.reduce((sum, input) => sum + (centsOf(input.value) || 0), 0);
        totalText.textContent = peso(applied);
        checkText.textContent = '';
        checkText.classList.remove('text-danger');
        if (amount === null) {
            checkText.textContent = 'Enter an amount like 100 or 100.50.';
        } else if (amount > balance) {
            checkText.textContent = `More than the balance of ${peso(balance)}.`;
        } else if (amount > 0 && applied !== amount) {
            checkText.textContent = `Must add up to ${peso(amount)}.`;
        } else if (parts.some((input) => (centsOf(input.value) || 0) > Number(input.dataset.remaining))) {
            checkText.textContent = 'An amount is more than that utang’s balance.';
        }
        if (checkText.textContent !== '') {
            checkText.classList.add('text-danger');
        }
        leftText.textContent = amount === null || amount > balance ? '—' : peso(balance - amount);
    };

    amountInput.addEventListener('input', update);
    parts.forEach((input) => input.addEventListener('input', () => {
        automatic = false;
        update();
    }));
    form.querySelector('[data-payment-full]').addEventListener('click', () => {
        amountInput.value = decimal(balance);
        automatic = true;
        update();
    });
    form.querySelector('[data-alloc-reset]').addEventListener('click', () => {
        automatic = true;
        update();
    });
    update();
})();
