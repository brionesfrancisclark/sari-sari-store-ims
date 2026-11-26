/*
 * The sale screen (and the Record utang screen, which has no cash field): tap products (or search /
 * scan a barcode) to build the cart, change quantities, see the total and the change. Each change
 * announces the total with a "cart-change" event on the form (used by utang.js). Money is handled in whole centavos. The server
 * checks prices and stock again when the sale is saved.
 */
(() => {
    'use strict';

    const root = document.querySelector('[data-pos]');
    if (!root) {
        return;
    }

    const products = new Map(JSON.parse(document.getElementById('pos-products').textContent).map((p) => [p.id, p]));
    const cart = new Map(); // product id → quantity
    const form = root.querySelector('[data-pos-form]');
    const search = root.querySelector('[data-pos-search]');
    const grid = root.querySelector('[data-pos-grid]');
    const none = root.querySelector('[data-pos-none]');
    const lines = form.querySelector('[data-cart-lines]');
    const empty = form.querySelector('[data-cart-empty]');
    const totalText = form.querySelector('[data-cart-total]');
    const cash = form.querySelector('[data-cash]');
    const changeText = form.querySelector('[data-cart-change]');
    const inputs = form.querySelector('[data-cart-inputs]');
    const submit = form.querySelector('[data-cart-submit]');
    const bar = document.querySelector('[data-pos-bar]');
    const barText = document.querySelector('[data-pos-bar-text]');
    let category = '';
    let submitting = false;

    const peso = (cents) => '₱' + (cents / 100).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const decimal = (cents) => `${Math.floor(cents / 100)}.${String(cents % 100).padStart(2, '0')}`;
    const centsOf = (text) => {
        const clean = window.SariNumber.clean(text);
        if (clean === null || !/^(\d+\.?\d{0,2}|\.\d{1,2})$/.test(clean)) {
            return null;
        }
        const [whole, fraction = ''] = clean.split('.');
        return Number(whole || 0) * 100 + Number((fraction + '00').slice(0, 2));
    };
    const element = (tag, className, text) => {
        const node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    };

    const total = () => [...cart].reduce((sum, [id, qty]) => sum + products.get(id).price * qty, 0);

    const setQty = (id, qty) => {
        const product = products.get(id);
        if (!product) {
            return;
        }
        const wanted = Math.max(0, Math.floor(qty));
        if (wanted === 0) {
            cart.delete(id);
        } else {
            cart.set(id, Math.min(wanted, product.stock));
        }
        render();
    };
    const add = (id) => setQty(id, (cart.get(id) || 0) + 1);

    const lineFor = (id, qty) => {
        const product = products.get(id);
        const li = element('li', 'cart-line');
        const info = element('div', 'cart-line-info');
        info.append(element('span', 'cart-line-name', product.name), element('span', 'cart-line-price', `${peso(product.price)} each`));

        const stepper = element('div', 'stepper');
        const less = element('button', 'icon-btn', '−');
        less.type = 'button';
        less.setAttribute('aria-label', `One less ${product.name}`);
        less.addEventListener('click', () => setQty(id, qty - 1));
        const amount = element('input', 'input stepper-input');
        amount.value = String(qty);
        amount.inputMode = 'numeric';
        amount.setAttribute('aria-label', `Quantity of ${product.name}`);
        amount.addEventListener('change', () => setQty(id, /^\d+$/.test(amount.value) ? Number(amount.value) : qty));
        const more = element('button', 'icon-btn', '+');
        more.type = 'button';
        more.setAttribute('aria-label', `One more ${product.name}`);
        more.disabled = qty >= product.stock;
        more.addEventListener('click', () => setQty(id, qty + 1));
        stepper.append(less, amount, more);

        const remove = element('button', 'icon-btn cart-line-remove', '×');
        remove.type = 'button';
        remove.setAttribute('aria-label', `Remove ${product.name}`);
        remove.addEventListener('click', () => setQty(id, 0));

        li.append(info, stepper, element('strong', 'cart-line-total', peso(product.price * qty)), remove);
        if (qty >= product.stock) {
            li.append(element('span', 'cart-line-note', `All ${product.stock} in stock are in the cart.`));
        }
        return li;
    };

    const render = () => {
        lines.replaceChildren(...[...cart].map(([id, qty]) => lineFor(id, qty)));
        inputs.replaceChildren();
        [...cart].forEach(([id, qty], i) => {
            [['product_id', id], ['quantity', qty], ['price', decimal(products.get(id).price)]].forEach(([field, value]) => {
                const hidden = element('input');
                hidden.type = 'hidden';
                hidden.name = `items[${i}][${field}]`;
                hidden.value = String(value);
                inputs.append(hidden);
            });
        });

        const sum = total();
        const count = [...cart.values()].reduce((a, b) => a + b, 0);
        totalText.textContent = peso(sum);
        empty.hidden = cart.size > 0;
        submit.disabled = cart.size === 0;
        bar.hidden = cart.size === 0;
        barText.textContent = `${count} item${count === 1 ? '' : 's'} · ${peso(sum)}`;

        form.dataset.cartSum = String(sum);
        form.dispatchEvent(new CustomEvent('cart-change', { detail: { total: sum, count } }));
        if (!cash) {
            return;
        }
        const paid = cash.value.trim() === '' ? null : centsOf(cash.value);
        changeText.classList.remove('is-warning');
        if (cash.value.trim() === '' || cart.size === 0) {
            changeText.textContent = '';
        } else if (paid === null) {
            changeText.textContent = 'Enter an amount like 100 or 100.50.';
            changeText.classList.add('is-warning');
        } else if (paid < sum) {
            changeText.textContent = `Not enough: ${peso(sum - paid)} short.`;
            changeText.classList.add('is-warning');
        } else {
            changeText.textContent = `Change: ${peso(paid - sum)}`;
        }
    };

    const filter = () => {
        const query = search.value.trim().toLowerCase();
        let shown = 0;
        grid.querySelectorAll('[data-product]').forEach((card) => {
            const visible = (category === '' || card.dataset.category === category) && card.dataset.search.includes(query);
            card.hidden = !visible;
            shown += visible ? 1 : 0;
        });
        none.hidden = shown > 0;
    };

    grid.addEventListener('click', (event) => {
        const card = event.target.closest('[data-product]');
        if (card && !card.disabled) {
            add(Number(card.dataset.product));
        }
    });
    root.querySelectorAll('[data-category]').forEach((chip) => {
        if (!chip.classList.contains('chip')) {
            return;
        }
        chip.addEventListener('click', () => {
            category = chip.dataset.category;
            root.querySelectorAll('.chip').forEach((other) => {
                other.classList.toggle('is-active', other === chip);
                other.setAttribute('aria-pressed', String(other === chip));
            });
            filter();
        });
    });
    search.addEventListener('input', filter);
    // Enter adds the product whose barcode or name was typed (a barcode scanner types and presses Enter),
    // or the only product left in view.
    search.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') {
            return;
        }
        event.preventDefault();
        const query = search.value.trim().toLowerCase();
        const exact = [...products.values()].find((p) => (p.barcode || '').toLowerCase() === query || p.name.toLowerCase() === query);
        const visible = [...grid.querySelectorAll('[data-product]:not([hidden]):not([disabled])')];
        const pick = exact ? exact.id : (visible.length === 1 ? Number(visible[0].dataset.product) : null);
        if (pick !== null && products.get(pick).stock > 0) {
            add(pick);
            search.value = '';
            filter();
        }
    });

    if (cash) {
        cash.addEventListener('input', render);
    }
    form.querySelector('[data-cart-clear]').addEventListener('click', () => {
        cart.clear();
        if (cash) {
            cash.value = '';
        }
        render();
        search.focus();
    });
    form.addEventListener('submit', (event) => {
        if (cart.size === 0) {
            event.preventDefault();
            return;
        }
        submitting = true;
    });
    window.addEventListener('beforeunload', (event) => {
        if (cart.size > 0 && !submitting) {
            event.preventDefault();
            event.returnValue = '';
        }
    });

    // After a refused sale, the server sends the cart back so nothing has to be added again.
    JSON.parse(document.getElementById('pos-cart').textContent).forEach(({ id, qty }) => {
        const product = products.get(id);
        if (product && product.stock > 0) {
            cart.set(id, Math.min(qty, product.stock));
        }
    });
    filter();
    render();
})();
