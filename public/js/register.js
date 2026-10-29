'use strict';
(() => {
    const data = JSON.parse(document.querySelector('#register-data').textContent);
    const products = new Map(data.products.map(p => [Number(p.id), p]));
    const cart = new Map();
    const money = value => 'Rp ' + new Intl.NumberFormat('id-ID').format(value);
    const items = document.querySelector('#cart-items');
    const discount = document.querySelector('#discount');
    const paid = document.querySelector('#paid');
    const payment = document.querySelector('#payment');
    const button = document.querySelector('#checkout-button');
    const sale = data.type === 'sale';
    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }
    function amount(line) { return Math.round(Number(line.quantity || 0) * Number(line.price || 0)); }
    function totals() {
        const subtotal = [...cart.values()].reduce((sum, line) => sum + amount(line), 0);
        const total = Math.max(0, subtotal - Number(discount?.value || 0));
        document.querySelector('#subtotal').textContent = money(subtotal);
        document.querySelector('#total').textContent = money(total);
        if (paid) {
            const cash = payment.value === 'cash';
            document.querySelector('#paid-field').hidden = !cash;
            paid.required = cash;
            paid.min = cash ? total : 0;
            document.querySelector('#change').textContent = cash ? money(Math.max(0, Number(paid.value || 0) - total)) : money(0);
        }
        if (discount) discount.max = subtotal;
        document.querySelector('#cart-count').textContent = cart.size;
        document.querySelector('#cart-empty').hidden = cart.size > 0;
        button.disabled = cart.size === 0;
        for (const [id, line] of cart) {
            document.querySelector(`[data-line-total="${id}"]`).textContent = money(amount(line));
        }
    }
    function render() {
        items.replaceChildren();
        let index = 0;
        for (const [id, line] of cart) {
            const product = products.get(id);
            const row = el('div', 'cart-item');
            const header = el('div', 'cart-item-heading');
            header.append(el('strong', '', product.name));
            const remove = el('button', 'remove-item', '×'); remove.type = 'button'; remove.setAttribute('aria-label', 'Hapus ' + product.name);
            remove.addEventListener('click', () => { cart.delete(id); render(); }); header.append(remove);
            row.append(header);
            const hidden = el('input'); hidden.type = 'hidden'; hidden.name = `items[${index}][product_id]`; hidden.value = id; row.append(hidden);
            const fields = el('div', 'cart-item-fields');
            const quantityLabel = el('label', '', 'Jumlah (' + product.unit + ')');
            const quantity = el('input'); quantity.type = 'number'; quantity.inputMode = 'decimal'; quantity.min = product.unit === 'pcs' ? '1' : '0.001';
            quantity.step = product.unit === 'pcs' ? '1' : '0.001'; quantity.max = sale ? Number(product.stock_qty) / 1000 : 9999999;
            quantity.name = `items[${index}][quantity]`; quantity.value = line.quantity; quantity.required = true;
            quantity.addEventListener('input', () => { line.quantity = quantity.value; totals(); }); quantityLabel.append(quantity); fields.append(quantityLabel);
            if (!sale) {
                const priceLabel = el('label', '', 'Harga beli / ' + product.unit + ' (Rp)');
                const price = el('input'); price.type = 'number'; price.min = '1'; price.max = '100000000'; price.step = '1'; price.required = true;
                price.name = `items[${index}][price]`; price.value = line.price;
                price.addEventListener('input', () => { line.price = price.value; totals(); }); priceLabel.append(price); fields.append(priceLabel);
            } else {
                const price = el('span', 'cart-unit-price', money(product.price) + ' / ' + product.unit); fields.append(price);
            }
            row.append(fields); const lineTotal = el('strong', 'cart-line-total'); lineTotal.dataset.lineTotal = id; row.append(lineTotal); items.append(row); index++;
        }
        totals();
    }
    document.querySelectorAll('[data-product]').forEach(tile => tile.addEventListener('click', () => {
        const id = Number(tile.dataset.product); const p = products.get(id);
        if (!cart.has(id)) {
            cart.set(id, {quantity: sale ? Math.min(1, p.stock_qty / 1000) : 1, price: sale ? p.price : ''});
        } else {
            const line = cart.get(id);
            line.quantity = Math.min(Number(line.quantity || 0) + 1, sale ? p.stock_qty / 1000 : 9999999);
        }
        render();
        const field = items.querySelector(`input[value="${id}"]`)?.parentElement.querySelector('input[type="number"]');
        if (field && window.innerWidth > 800) { field.focus(); field.select(); }
    }));
    document.querySelector('#product-search').addEventListener('input', e => {
        const query = e.target.value.toLocaleLowerCase('id-ID').trim(); let visible = 0;
        document.querySelectorAll('[data-product]').forEach(tile => { tile.hidden = !tile.dataset.search.includes(query); if (!tile.hidden) visible++; });
        document.querySelector('#no-results').hidden = visible > 0 || products.size === 0;
    });
    [discount, paid, payment].forEach(node => node?.addEventListener('input', totals));
    for (const item of Array.isArray(data.old) ? data.old : Object.values(data.old)) {
        const p = products.get(Number(item.product_id));
        if (p) cart.set(Number(p.id), {quantity: item.quantity, price: sale ? p.price : item.price});
    }
    document.querySelector('#checkout-form').addEventListener('submit', e => {
        if (cart.size === 0) { e.preventDefault(); return; }
        button.disabled = true; button.textContent = 'Menyimpan transaksi…';
    });
    window.addEventListener('pageshow', () => totals());
    render();
})();
