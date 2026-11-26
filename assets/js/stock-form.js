/*
 * Stock out and Adjust count forms: shows the chosen product's stock and what it will be after
 * saving. The adjust form also keeps the system stock the count is compared with; the server
 * refuses the save if the stock changed in the meantime.
 */
(() => {
    'use strict';

    const form = document.querySelector('[data-stock-form]');
    const products = window.SariProducts;
    if (!form || !products) {
        return;
    }

    const isAdjust = form.dataset.stockForm === 'adjust';
    const productInput = form.querySelector('[data-product-input]');
    const info = form.querySelector('[data-product-info]');
    const qtyInput = form.querySelector('[data-qty]');
    const result = form.querySelector('[data-result]');
    const systemStock = form.querySelector('[data-system-stock]');
    const defaultQuestion = form.dataset.confirm || '';

    const show = (element, text, warning = false) => {
        element.textContent = text;
        element.classList.toggle('is-warning', warning);
    };

    const refresh = () => {
        const product = products.find(productInput.value);
        // Not found: say so, unless the server's message already does.
        const warn = !product && productInput.value.trim() !== '' && !products.hasServerError(productInput);
        if (product) {
            show(info, `${products.number(product.stock)} in stock (sold per ${product.unit})`);
        } else {
            show(info, warn ? 'No product has this name or barcode.' : '', warn);
        }
        if (systemStock) {
            systemStock.value = product ? String(product.stock) : '';
        }

        const qtyText = qtyInput.value.trim();
        const counted = window.SariNumber.clean(qtyText);
        const qty = isAdjust ? (counted !== null && /^\d{1,7}$/.test(counted) ? Number(counted) : null) : products.quantity(qtyText);
        if (!product || qty === null) {
            show(result, '');
            form.dataset.confirm = defaultQuestion;
            return;
        }
        if (isAdjust) {
            const difference = qty - product.stock;
            show(result, difference === 0
                ? 'The count matches the system. Nothing will change.'
                : `Change: ${difference > 0 ? '+' : '-'}${products.number(Math.abs(difference))} (from ${products.number(product.stock)} to ${products.number(qty)})`);
            // The question in the confirmation dialog (app.js) names the product and the change.
            form.dataset.confirm = difference === 0
                ? defaultQuestion
                : `Change the stock of ${product.name} from ${products.number(product.stock)} to ${products.number(qty)} (${difference > 0 ? '+' : '-'}${products.number(Math.abs(difference))})?`;
        } else {
            const after = product.stock - qty;
            show(result, after < 0 ? `Only ${products.number(product.stock)} in stock.` : `Stock after: ${products.number(after)}`, after < 0);
            form.dataset.confirm = after < 0
                ? defaultQuestion
                : `Take ${products.number(qty)} ${product.unit} of ${product.name} out of stock? Stock goes from ${products.number(product.stock)} to ${products.number(after)}.`;
        }
    };

    productInput.addEventListener('input', () => {
        products.clearServerError(productInput);
        refresh();
    });
    productInput.addEventListener('change', refresh);
    qtyInput.addEventListener('input', refresh);
    refresh();
})();
