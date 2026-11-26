/*
 * Record utang screen (with pos.js, which builds the cart): choose an existing customer or add a
 * new one, and see the customer's balance now, this utang, and the balance after saving.
 * The server checks everything again when the utang is saved.
 */
(() => {
    'use strict';

    const form = document.querySelector('[data-utang-form]');
    if (!form) {
        return;
    }
    const customers = new Map(JSON.parse(document.getElementById('utang-customers').textContent)
        .map((c) => [c.name.trim().toLowerCase(), c]));
    const nameInput = form.querySelector('[data-customer-input]');
    const newName = form.querySelector('#new_name');
    const preview = form.querySelector('[data-balance-preview]');
    const currentText = form.querySelector('[data-balance-current]');
    const newText = form.querySelector('[data-balance-new]');
    const afterText = form.querySelector('[data-balance-after]');
    let cartTotal = Number(form.dataset.cartSum || 0); // pos.js ran first

    const peso = (cents) => '₱' + (cents / 100).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const who = () => (form.querySelector('[data-who]:checked') || {}).value || 'existing';

    // Only the chosen panel's fields are checked and sent.
    const showPanels = () => {
        form.querySelectorAll('[data-who-panel]').forEach((panel) => {
            const active = panel.dataset.whoPanel === who();
            panel.hidden = !active;
            panel.querySelectorAll('input').forEach((input) => {
                input.disabled = !active;
            });
        });
        update();
    };

    const update = () => {
        let current = null;
        if (who() === 'new') {
            current = 0;
        } else {
            const customer = customers.get(nameInput.value.trim().toLowerCase());
            current = customer ? customer.balance : null;
        }
        preview.hidden = current === null;
        // The review shown before saving, in app.js's confirmation dialog.
        delete form.dataset.confirm;
        if (current === null) {
            return;
        }
        currentText.textContent = peso(current);
        newText.textContent = peso(cartTotal);
        afterText.textContent = peso(current + cartTotal);
        const isNew = who() === 'new';
        const name = isNew ? (newName.value.trim() || 'the new customer') : nameInput.value.trim();
        if (cartTotal > 0) {
            form.dataset.confirm = (isNew ? `Add ${name} as a new customer and save` : 'Save')
                + ` an utang of ${peso(cartTotal)} for ${name}? Balance: ${peso(current)} → ${peso(current + cartTotal)}.`;
        }
    };

    form.querySelectorAll('[data-who]').forEach((radio) => radio.addEventListener('change', showPanels));
    nameInput.addEventListener('input', update);
    newName.addEventListener('input', update);
    form.addEventListener('cart-change', (event) => {
        cartTotal = event.detail.total;
        update();
    });
    showPanels();
})();
