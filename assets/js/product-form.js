/*
 * Product form:
 * - shows only the fields for the chosen image option (upload or link)
 * - previews the image; large photos are shrunk before uploading so they upload fast and
 *   take little space (the server still checks every file it receives)
 * - shows the profit per unit while the prices are typed
 * - for the Cigarettes category, shows brand, variant and packaging (pack or carton) in place of the
 *   unit, and keeps the unit equal to the packaging
 */
(() => {
    'use strict';

    const form = document.querySelector('[data-product-form]');
    if (!form) {
        return;
    }

    const MAX_SIDE = 1000;            // pixels on the longest side after shrinking
    const SMALL_ENOUGH = 400 * 1024;  // files this small are uploaded as they are

    const fileInput = form.querySelector('[data-image-file]');
    const urlInput = form.querySelector('[data-image-url]');
    const preview = form.querySelector('[data-image-preview]');
    const urlStatus = document.createElement('p');
    urlStatus.className = 'url-status';
    urlStatus.hidden = true;
    urlInput.closest('.field').append(urlStatus);
    let previewUrl = null;
    let busy = false;

    const chosenMode = () => {
        const checked = form.querySelector('[data-image-mode]:checked');
        return checked ? checked.value : 'none';
    };

    const showPreview = (src) => {
        if (previewUrl) {
            URL.revokeObjectURL(previewUrl);
            previewUrl = null;
        }
        if (src && src.startsWith('blob:')) {
            previewUrl = src;
        }
        if (src) {
            preview.src = src;
            preview.hidden = false;
        } else {
            preview.hidden = true;
            preview.removeAttribute('src');
        }
    };

    const refreshImageFields = () => {
        const mode = chosenMode();
        form.querySelectorAll('[data-image-panel]').forEach((panel) => {
            panel.hidden = panel.dataset.imagePanel !== mode;
        });
        urlStatus.hidden = true;
        if (mode === 'upload' && fileInput.files.length > 0) {
            showPreview(URL.createObjectURL(fileInput.files[0]));
        } else if (mode === 'url' && urlInput.value.trim() !== '') {
            showPreview(urlInput.value.trim());
        } else {
            showPreview(null);
        }
    };

    // Shrinks a photo in the browser. Returns the original file if it cannot or need not be shrunk.
    const shrink = async (file) => {
        if (!/^image\/(jpeg|png|webp)$/.test(file.type)) {
            return file;  // GIFs may be animated: leave them as they are
        }
        const source = URL.createObjectURL(file);
        try {
            const img = new Image();
            img.src = source;
            await img.decode();
            const scale = Math.min(1, MAX_SIDE / Math.max(img.naturalWidth, img.naturalHeight));
            if (scale === 1 && file.size <= SMALL_ENOUGH) {
                return file;
            }
            const canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.round(img.naturalWidth * scale));
            canvas.height = Math.max(1, Math.round(img.naturalHeight * scale));
            canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
            const type = file.type === 'image/jpeg' ? 'image/jpeg' : 'image/png';  // PNG keeps transparency
            const blob = await new Promise((resolve) => canvas.toBlob(resolve, type, 0.85));
            if (!blob || blob.size >= file.size) {
                return file;
            }
            const name = file.name.replace(/\.[^.]+$/, '') + (type === 'image/jpeg' ? '.jpg' : '.png');
            return new File([blob], name, { type, lastModified: Date.now() });
        } finally {
            URL.revokeObjectURL(source);
        }
    };

    fileInput.addEventListener('change', async () => {
        const original = fileInput.files[0];
        if (!original) {
            showPreview(null);
            return;
        }
        busy = true;
        let file = original;
        try {
            file = await shrink(original);
            if (file !== original && typeof DataTransfer === 'function') {
                const transfer = new DataTransfer();
                transfer.items.add(file);
                fileInput.files = transfer.files;
            }
        } catch (error) {
            file = original;  // upload the original; the server checks it either way
        } finally {
            busy = false;
        }
        showPreview(URL.createObjectURL(file));
    });

    let urlTimer = null;
    urlInput.addEventListener('input', () => {
        clearTimeout(urlTimer);
        urlTimer = setTimeout(refreshImageFields, 400);
    });
    preview.addEventListener('load', () => {
        urlStatus.hidden = true;
    });
    preview.addEventListener('error', () => {
        if (chosenMode() === 'url' && !preview.hidden) {
            preview.hidden = true;
            urlStatus.textContent = 'No image could be loaded from this link. Check that it is the address of the image itself.';
            urlStatus.hidden = false;
        }
    });

    form.querySelectorAll('[data-image-mode]').forEach((radio) => radio.addEventListener('change', refreshImageFields));

    form.addEventListener('submit', (event) => {
        if (busy) {
            event.preventDefault();  // the photo is still being prepared; try again in a moment
        }
    });

    // Profit per unit while prices are typed (display only: the server does the real math).
    const costInput = form.querySelector('[data-cost]');
    const priceInput = form.querySelector('[data-price]');
    const unitInput = form.querySelector('[data-unit]');
    const marginOutput = form.querySelector('[data-margin-preview]');
    const toNumber = (text) => {
        const clean = window.SariNumber.clean(text);
        return clean !== null && /^(\d+\.?\d*|\.\d+)$/.test(clean) ? Number(clean) : null;
    };
    const peso = (amount) => (amount < 0 ? '-' : '') + '₱'
        + Math.abs(amount).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    const refreshMargin = () => {
        const cost = toNumber(costInput.value);
        const price = toNumber(priceInput.value);
        if (cost === null || price === null) {
            marginOutput.textContent = '';
            return;
        }
        const profit = price - cost;
        const unit = unitInput.value.trim() || 'unit';
        const share = price > 0 ? ` (${(profit / price * 100).toFixed(1)}% of the selling price)` : '';
        marginOutput.textContent = (profit < 0 ? `Loss per ${unit}: ` : `Profit per ${unit}: `) + peso(profit) + share;
        marginOutput.classList.toggle('is-loss', profit < 0);
    };
    [costInput, priceInput, unitInput].forEach((input) => input.addEventListener('input', refreshMargin));

    // Cigarettes: brand, variant and packaging instead of the unit field.
    const categorySelect = form.querySelector('#category_id');
    const cigarettePanel = form.querySelector('[data-cigarette-panel]');
    const unitField = form.querySelector('[data-unit-field]');
    const packaging = form.querySelector('[data-packaging]');
    const cigarettesId = form.dataset.cigarettesCategory;
    const showCigaretteFields = () => {
        const isCigarettes = cigarettesId !== '0' && categorySelect.value === cigarettesId;
        cigarettePanel.hidden = !isCigarettes;
        unitField.hidden = isCigarettes;
        if (isCigarettes) {
            unitInput.value = packaging.value;
        }
        refreshMargin();
    };
    categorySelect.addEventListener('change', showCigaretteFields);
    packaging.addEventListener('change', showCigaretteFields);
    showCigaretteFields();

    refreshImageFields();
    refreshMargin();
})();
