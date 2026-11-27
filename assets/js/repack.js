/*
 * Repack (tingi) form: shows the stock of both products, suggests the same repack as last time
 * for the product being opened, and shows roughly what each new unit will cost. The server works
 * out the exact cost and refuses a repack larger than the stock on hand.
 */
(() => {
    'use strict';

    const form = document.querySelector('[data-repack-form]');
    const products = window.SariProducts;
    if (!form || !products) {
        return;
    }

    const suggestionsSource = document.getElementById('repack-suggestions');
    const suggestions = suggestionsSource ? JSON.parse(suggestionsSource.textContent) : {};
    const source = form.querySelector('[data-source]');
    const sourceQty = form.querySelector('[data-source-qty]');
    const target = form.querySelector('[data-target]');
    const targetQty = form.querySelector('[data-target-qty]');
    const sourceInfo = form.querySelector('[data-source-info]');
    const targetInfo = form.querySelector('[data-target-info]');
    const result = form.querySelector('[data-result]');

    const show = (element, text, warning = false) => {
        element.textContent = text;
        element.classList.toggle('is-warning', warning);
    };
    const peso = (value) => '₱' + value.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    const describe = (input, info) => {
        const product = products.find(input.value);
        const warn = !product && input.value.trim() !== '' && !products.hasServerError(input);
        show(info, product ? `${products.number(product.stock)} in stock (per ${product.unit})` : (warn ? 'No product has this name or barcode.' : ''), warn);
        return product;
    };

    const refresh = () => {
        const from = describe(source, sourceInfo);
        const into = describe(target, targetInfo);
        const opened = products.quantity(sourceQty.value);
        const made = products.quantity(targetQty.value);
        if (!from || !into || opened === null || made === null || opened === 0 || made === 0) {
            show(result, '');
            return;
        }
        if (from.id === into.id) {
            show(result, 'Choose a different product from the one opened.', true);
            return;
        }
        if (opened > from.stock) {
            show(result, `Only ${products.number(from.stock)} ${from.unit} of “${from.name}” in stock.`, true);
            return;
        }
        const each = Number(from.cost) * opened / made;
        show(result, `${products.number(from.stock - opened)} ${from.unit} left · ${products.number(into.stock + made)} ${into.unit} after · `
            + `about ${peso(each)} cost per ${into.unit}`);
    };

    // The same repack as last time for this product, if the other fields are still empty.
    source.addEventListener('change', () => {
        const last = suggestions[(products.find(source.value) || {}).name];
        if (last && target.value.trim() === '') {
            target.value = last.target;
            if (targetQty.value.trim() === '') {
                const opened = products.quantity(sourceQty.value) || last.source_qty;
                targetQty.value = String(Math.round(last.target_qty * opened / last.source_qty));
            }
        }
        refresh();
    });
    [source, sourceQty, target, targetQty].forEach((input) => input.addEventListener('input', () => {
        products.clearServerError(input);
        refresh();
    }));
    refresh();
})();
