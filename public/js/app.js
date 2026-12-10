'use strict';
const toggle = document.querySelector('#menu-toggle');
const sidebar = document.querySelector('#sidebar');
const mobile = window.matchMedia('(max-width: 760px)');
function setMenu(open) {
    document.body.classList.toggle('menu-open', open);
    toggle?.setAttribute('aria-expanded', String(open));
    if (sidebar) sidebar.inert = mobile.matches && !open;
}
mobile.addEventListener('change', () => setMenu(false));
setMenu(false);
toggle?.addEventListener('click', () => setMenu(!document.body.classList.contains('menu-open')));
document.querySelector('#sidebar-overlay')?.addEventListener('click', () => setMenu(false));
document.addEventListener('keydown', e => { if (e.key === 'Escape') setMenu(false); });
document.querySelector('#print-button')?.addEventListener('click', () => window.print());
document.querySelectorAll('form[data-confirm]').forEach(form => {
    form.addEventListener('submit', e => { if (!window.confirm(form.dataset.confirm)) e.preventDefault(); });
});
document.querySelectorAll('form[data-stock-count], form[data-stock-outflow]').forEach(form => {
    const product = form.elements.product_id;
    const quantity = form.elements.quantity;
    const expected = form.elements.expected_stock_qty;
    const preview = form.querySelector('#opname-preview');
    const submit = form.querySelector('[type="submit"]');
    const clear = form.querySelector('[data-stock-clear]');
    const defaultConfirmation = form.dataset.confirm;
    const format = new Intl.NumberFormat('id-ID', {maximumFractionDigits: 3});
    function updateStockForm() {
        const option = product.selectedOptions[0];
        const unit = option.dataset.unit;
        quantity.step = unit === 'pcs' ? '1' : '0.001';
        if (!expected) {
            quantity.min = quantity.step;
            return;
        }
        expected.value = option.dataset.stock ?? '';
        submit.disabled = !unit;
        preview.hidden = !unit;
        if (clear) {
            clear.disabled = !unit || Number(expected.value) <= 0;
            const emptyingStock = !clear.disabled && quantity.value !== '' && Number(quantity.value) === 0;
            form.dataset.confirm = emptyingStock
                ? 'Kosongkan stok ' + option.textContent.trim() + '? Jumlah dan nilai persediaan akan menjadi nol.'
                : defaultConfirmation;
        }
        if (unit) {
            const recorded = Number(expected.value) / 1000;
            const difference = Number(quantity.value) - recorded;
            preview.textContent = 'Stok tercatat: ' + format.format(recorded) + ' ' + unit
                + (quantity.value && quantity.validity.valid
                    ? ' · Selisih: ' + (difference > 0 ? '+' : '') + format.format(difference) + ' ' + unit
                    : '');
        }
    }
    product.addEventListener('change', updateStockForm);
    quantity.addEventListener('input', updateStockForm);
    clear?.addEventListener('click', () => {
        quantity.value = '0';
        updateStockForm();
        form.requestSubmit(submit);
    });
    updateStockForm();
});
