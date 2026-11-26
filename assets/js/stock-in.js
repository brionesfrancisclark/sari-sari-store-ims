/*
 * Stock in form: add and remove item rows, show each product's stock and purchase price, turn
 * "2x24" into 48, keep the cost per unit and the total cost in step, and show the grand total.
 * Display only: the server checks and calculates everything again when saving.
 */
(() => {
    'use strict';

    const form = document.querySelector('[data-stock-in]');
    const products = window.SariProducts;
    if (!form || !products) {
        return;
    }

    const lines = form.querySelector('[data-lines]');
    const template = form.querySelector('[data-line-template]');
    const grandTotal = form.querySelector('[data-grand-total]');
    let nextIndex = lines.querySelectorAll('[data-line]').length;

    const money = (text) => {
        const clean = window.SariNumber.clean(text);
        return clean !== null && /^(\d+\.?\d*|\.\d+)$/.test(clean) ? Number(clean) : null;
    };
    const peso = (amount) => '₱' + amount.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    // A cost per unit with up to 4 decimals, but at least 2: "8.3333", "20.00".
    const costText = (amount) => amount.toFixed(4).replace(/(\.\d{2}\d*?)0+$/, '$1');

    const refreshTotal = () => {
        let sum = 0;
        let items = 0;
        lines.querySelectorAll('[data-line]').forEach((line) => {
            const total = money(line.querySelector('[data-line-total]').value);
            if (total !== null && line.querySelector('[data-line-product]').value.trim() !== '') {
                sum += total;
                items += 1;
            }
        });
        grandTotal.textContent = items === 0 ? '' : `Total: ${peso(sum)} for ${items} item${items === 1 ? '' : 's'}`;
    };

    const wire = (line) => {
        const product = line.querySelector('[data-line-product]');
        const info = line.querySelector('[data-line-info]');
        const qty = line.querySelector('[data-line-qty]');
        const cost = line.querySelector('[data-line-cost]');
        const total = line.querySelector('[data-line-total]');

        const fromCost = () => {
            const q = products.quantity(qty.value);
            const c = money(cost.value);
            if (q !== null && c !== null) {
                total.value = (Math.round(q * c * 100) / 100).toFixed(2);
            }
            refreshTotal();
        };
        const fromTotal = () => {
            const q = products.quantity(qty.value);
            const t = money(total.value);
            if (q && t !== null) {
                cost.value = costText(t / q);
            }
            refreshTotal();
        };
        const showProduct = () => {
            const found = products.find(product.value);
            // Not found: say so, unless the server's message already does.
            const warn = !found && product.value.trim() !== '' && !products.hasServerError(product);
            info.textContent = found
                ? `${products.number(found.stock)} in stock · purchase price ₱${found.cost} per ${found.unit}`
                : (warn ? 'No product has this name or barcode.' : '');
            info.classList.toggle('is-warning', warn);
            // Start from the current purchase price; change it if you paid something else.
            if (found && cost.value.trim() === '' && total.value.trim() === '') {
                cost.value = found.cost;
                line.dataset.last = 'cost';
                fromCost();
            }
            refreshTotal();
        };

        product.addEventListener('input', () => {
            products.clearServerError(product);
            showProduct();
        });
        product.addEventListener('change', showProduct);
        qty.addEventListener('input', () => (line.dataset.last === 'total' ? fromTotal() : fromCost()));
        qty.addEventListener('blur', () => {
            const q = products.quantity(qty.value);
            if (q !== null && /[x*×]/i.test(qty.value)) {
                qty.value = String(q);
            }
        });
        cost.addEventListener('input', () => {
            line.dataset.last = 'cost';
            fromCost();
        });
        total.addEventListener('input', () => {
            line.dataset.last = 'total';
            fromTotal();
        });
        line.querySelector('[data-remove-line]').addEventListener('click', () => {
            if (lines.querySelectorAll('[data-line]').length > 1) {
                line.remove();
            } else {
                [product, qty, cost, total].forEach((input) => { input.value = ''; });
                info.textContent = '';
            }
            refreshTotal();
        });

        showProduct();
        // A form shown again after an error: fill in whichever of cost and total is missing.
        if (total.value.trim() === '' && cost.value.trim() !== '') {
            fromCost();
        } else if (cost.value.trim() === '' && total.value.trim() !== '') {
            line.dataset.last = 'total';
            fromTotal();
        }
    };

    lines.querySelectorAll('[data-line]').forEach(wire);

    form.querySelector('[data-add-line]').addEventListener('click', () => {
        const holder = document.createElement('div');
        holder.innerHTML = template.innerHTML.replaceAll('__INDEX__', String(nextIndex));
        nextIndex += 1;
        const line = holder.firstElementChild;
        lines.append(line);
        wire(line);
        line.querySelector('[data-line-product]').focus();
    });

    refreshTotal();
})();
