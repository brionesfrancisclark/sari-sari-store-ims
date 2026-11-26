/*
 * Product lookup for the stock forms: finds the product whose name or barcode is typed into a
 * product field, using the list the page includes (product_picker_data() in PHP).
 */
(() => {
    'use strict';

    const source = document.getElementById('product-data');
    const products = source ? JSON.parse(source.textContent) : [];
    const byName = new Map(products.map((product) => [product.name.toLowerCase(), product]));
    const byBarcode = new Map(products.filter((product) => product.barcode).map((product) => [product.barcode, product]));

    window.SariProducts = {
        /** The product with this name (any letter case) or barcode, or null. */
        find(text) {
            const key = String(text).trim();
            return byName.get(key.toLowerCase()) || byBarcode.get(key) || null;
        },

        /** A quantity typed as "48", "1,000" (not "1,00") or boxes × pieces like "2x24"; null if it is not one. */
        quantity(text) {
            const factors = String(text).trim().toLowerCase().replace(/\s*([x*×])\s*/g, '$1').split(/[x*×]/).map(window.SariNumber.clean);
            const match = factors.length <= 2 && !factors.includes(null) ? factors.join('x').match(/^(\d{1,7})(?:x(\d{1,7}))?$/) : null;
            return match ? Number(match[1]) * Number(match[2] || 1) : null;
        },

        number(value) {
            return value.toLocaleString('en-PH');
        },

        /** True while the server's error message for this field is still shown. */
        hasServerError(input) {
            return input.getAttribute('aria-invalid') === 'true';
        },

        /** Removes the server's error message for this field once the admin starts correcting it. */
        clearServerError(input) {
            if (this.hasServerError(input)) {
                input.removeAttribute('aria-invalid');
                const message = document.getElementById(`${input.id}-error`);
                if (message) {
                    message.remove();
                }
            }
        },
    };
})();
