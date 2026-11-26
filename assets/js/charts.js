/*
 * Chart tooltips (see column_chart() and bar_list() in app/Views/components.php).
 * Hovering, tapping or focusing a column or bar shows its figures. In a column chart the arrow
 * keys, Home and End move between columns. Every figure is also printed on the page or in a
 * table, so nothing depends on this script.
 */
(() => {
    'use strict';

    const tip = document.createElement('div');
    tip.className = 'chart-tip';
    tip.hidden = true;
    tip.setAttribute('aria-hidden', 'true'); // screen readers get the same text from each column's label
    document.body.append(tip);

    let current = null;
    let lastPointer = 'mouse';

    const itemFrom = (target) => (target instanceof Element ? target.closest('[data-tip]') : null);

    const place = (item) => {
        const box = item.getBoundingClientRect();
        const bar = item.querySelector('.vchart-bar');
        const fill = item.querySelector('.hbar-fill');
        let x = box.left + box.width / 2;
        let y = box.top;
        if (bar) {
            const rect = bar.getBoundingClientRect();
            y = rect.height > 0 ? rect.top : box.bottom;
        } else if (fill) {
            x = fill.getBoundingClientRect().right;
        } else if (item.classList.contains('hbar')) {
            x = box.left + 24;
        }
        const size = tip.getBoundingClientRect();
        const pageWidth = document.documentElement.clientWidth;
        const left = Math.max(8, Math.min(x - size.width / 2, pageWidth - size.width - 8));
        let top = y - size.height - 8;
        if (top < 8) {
            top = y + 8;
        }
        tip.style.left = `${left + window.scrollX}px`;
        tip.style.top = `${top + window.scrollY}px`;
    };

    const hide = () => {
        tip.hidden = true;
        if (current) {
            current.classList.remove('is-hover');
        }
        current = null;
    };

    const show = (item) => {
        const lines = (item.dataset.tip || '').split('\n').filter((line) => line !== '');
        if (lines.length === 0) {
            hide();
            return;
        }
        if (current && current !== item) {
            current.classList.remove('is-hover');
        }
        tip.replaceChildren(...lines.map((line, index) => {
            const element = document.createElement(index === 0 ? 'strong' : 'span');
            element.textContent = line;
            return element;
        }));
        tip.hidden = false;
        current = item;
        item.classList.add('is-hover');
        place(item);
    };

    document.addEventListener('pointerdown', (event) => {
        lastPointer = event.pointerType;
    });

    document.addEventListener('pointerover', (event) => {
        if (event.pointerType === 'touch') {
            return;
        }
        const item = itemFrom(event.target);
        if (item && item !== current) {
            show(item);
        }
    });

    document.addEventListener('pointerout', (event) => {
        if (event.pointerType === 'touch' || !current) {
            return;
        }
        const focused = itemFrom(document.activeElement);
        if (itemFrom(event.relatedTarget) !== current && focused !== current) {
            hide();
        }
    });

    // On a touch screen a tap shows the figures; tapping it again or elsewhere hides them.
    document.addEventListener('click', (event) => {
        if (lastPointer !== 'touch') {
            return;
        }
        const item = itemFrom(event.target);
        if (item && !event.target.closest('a')) {
            if (item === current) {
                hide();
            } else {
                show(item);
            }
        } else if (!item) {
            hide();
        }
    });

    document.addEventListener('focusin', (event) => {
        const item = itemFrom(event.target);
        if (item) {
            show(item);
        }
    });

    document.addEventListener('focusout', (event) => {
        if (current && !itemFrom(event.relatedTarget)) {
            hide();
        }
    });

    document.addEventListener('keydown', (event) => {
        const item = itemFrom(event.target);
        const chart = item ? item.closest('[data-chart-keys]') : null;
        if (!chart) {
            return;
        }
        const items = [...chart.querySelectorAll('[data-tip]')];
        let index = items.indexOf(item);
        switch (event.key) {
            case 'ArrowRight':
            case 'ArrowDown':
                index = Math.min(items.length - 1, index + 1);
                break;
            case 'ArrowLeft':
            case 'ArrowUp':
                index = Math.max(0, index - 1);
                break;
            case 'Home':
                index = 0;
                break;
            case 'End':
                index = items.length - 1;
                break;
            case 'Escape':
                hide();
                return;
            default:
                return;
        }
        event.preventDefault();
        items.forEach((element, position) => {
            element.tabIndex = position === index ? 0 : -1;
        });
        items[index].focus();
    });

    // The layout moves only when the width changes (a phone's address bar hiding changes the height).
    let width = window.innerWidth;
    window.addEventListener('resize', () => {
        if (window.innerWidth !== width) {
            width = window.innerWidth;
            hide();
        }
    });
})();
