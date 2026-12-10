'use strict';
(() => {
    const find = id => document.getElementById(id);
    const data = JSON.parse(find('register-data').textContent);
    const products = new Map(data.products.map(product => [String(product.id), product]));
    const cart = new Map();
    const sale = data.type === 'sale';
    const moneyFormat = new Intl.NumberFormat('id-ID');
    const quantityFormat = new Intl.NumberFormat('id-ID', {maximumFractionDigits: 3});
    const money = amount => 'Rp ' + moneyFormat.format(amount);
    const quantityLabel = amount => quantityFormat.format(Number(amount) / 1000);
    const maxPrice = 100000000n;
    const maxAcquisition = 1000000000000000n;
    const maxQuantity = 9999999000n;
    const form = find('checkout-form');
    const items = find('cart-items');
    const discount = find('discount');
    const paid = find('paid');
    const payment = find('payment');
    const button = find('checkout-button');
    const editor = find('line-editor');
    const editorFields = editor.querySelectorAll('input, select');
    const gradeInput = find('line-grade');
    const customInput = find('line-custom');
    const quantityInput = find('line-quantity');
    const priceInput = find('line-price');
    const reasonInput = find('line-reason');
    const purchaseMode = find('line-purchase-mode');
    const lineError = find('line-error');
    let nextId = 0;
    let draft = null;

    function element(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function integer(value) {
        const text = String(value ?? '');
        return /^\d{1,18}$/.test(text) ? BigInt(text) : 0n;
    }

    function quantity(value) {
        const text = String(value ?? '');
        if (!/^\d{1,7}([.,]\d{1,3})?$/.test(text)) return 0n;
        const [whole, fraction = ''] = text.split(/[.,]/);
        return BigInt(whole) * 1000n + BigInt(fraction.padEnd(3, '0'));
    }

    function ratio(amount, multiplier, divisor) {
        return divisor > 0n ? (amount * multiplier + divisor / 2n) / divisor : 0n;
    }

    function gradeFor(product, gradeId) {
        return product.grades?.find(grade => String(grade.id) === String(gradeId));
    }

    function basePrice(product, line) {
        return integer(line.gradeId ? gradeFor(product, line.gradeId)?.price : product.price);
    }

    function unitPrice(product, line) {
        return sale && !line.custom ? basePrice(product, line) : integer(line.price);
    }

    function amount(product, line) {
        return !sale && line.bulk ? integer(line.price) : ratio(unitPrice(product, line), quantity(line.quantity), 1000n);
    }

    function available(product, id) {
        const reserved = [...cart].reduce((sum, [key, line]) =>
            key !== id && line.productId === String(product.id) ? sum + quantity(line.quantity) : sum, 0n);
        const remaining = integer(product.stock_qty) - reserved;
        return remaining > 0n ? remaining : 0n;
    }

    function belowMinimum(product, line) {
        return sale && line.custom && integer(line.price) > 0n && integer(line.price) < integer(product.minimum_sale_price);
    }

    function lineIssue(line, id) {
        const product = products.get(line.productId);
        if (!product) return 'Produk sudah tidak tersedia.';
        const units = quantity(line.quantity);
        if (units === 0n || units > maxQuantity || (product.unit === 'pcs' && units % 1000n !== 0n)) {
            return 'Masukkan jumlah yang valid.';
        }
        if (sale && units > available(product, id)) {
            return 'Stok tersedia ' + quantityLabel(available(product, id)) + ' ' + product.unit + ' setelah memperhitungkan baris lain.';
        }
        if (sale && line.gradeId && !gradeFor(product, line.gradeId)) {
            return 'Grade sudah tidak tersedia. Pilih grade lain atau gunakan harga produk.';
        }
        const price = unitPrice(product, line);
        if (price <= 0n || price > (!sale && line.bulk ? maxAcquisition : maxPrice)) {
            return 'Masukkan harga yang valid.';
        }
        if (belowMinimum(product, line) && [...line.reason.trim()].length < 5) {
            return 'Isi alasan minimal 5 karakter untuk harga di bawah batas produk.';
        }
        const duplicate = [...cart].some(([key, other]) => key !== id && other.productId === line.productId
            && (!sale || (other.gradeId === line.gradeId && other.custom === line.custom
                && (!line.custom || integer(other.price) === integer(line.price)))));
        return duplicate ? 'Pilihan ini sudah ada. Ubah jumlah pada baris yang sama.' : '';
    }

    function totals() {
        const subtotal = [...cart.values()].reduce((sum, line) => sum + amount(products.get(line.productId), line), 0n);
        const balance = subtotal - integer(discount?.value);
        const total = balance > 0n ? balance : 0n;
        find('subtotal').textContent = money(subtotal);
        find('total').textContent = money(total);
        if (paid) {
            const cash = payment.value === 'cash';
            find('paid-field').hidden = !cash;
            paid.required = cash;
            paid.min = cash ? total.toString() : '0';
            const change = integer(paid.value) - total;
            find('change').textContent = money(cash && change > 0n ? change : 0n);
        }
        if (discount) discount.max = (subtotal < 1000000000n ? subtotal : 1000000000n).toString();
        find('cart-count').textContent = cart.size;
        find('cart-empty').hidden = cart.size > 0 || Boolean(draft);
        button.disabled = cart.size === 0 || Boolean(draft) || [...cart].some(([id, line]) => Boolean(lineIssue(line, id)));
    }

    function hiddenField(row, index, name, value) {
        const field = element('input');
        field.type = 'hidden';
        field.name = 'items[' + index + '][' + name + ']';
        field.value = value;
        row.append(field);
    }

    function render() {
        items.replaceChildren();
        let index = 0;
        for (const [id, line] of cart) {
            const product = products.get(line.productId);
            const row = element('div', 'cart-item');
            const header = element('div', 'cart-item-heading');
            const grade = gradeFor(product, line.gradeId);
            header.append(element('strong', '', product.name + (grade ? ' · ' + grade.name : '')));
            const actions = element('div', 'cart-item-actions');
            const edit = element('button', 'btn small', 'Ubah');
            edit.type = 'button';
            edit.setAttribute('aria-label', 'Ubah ' + product.name);
            edit.addEventListener('click', () => openEditor(product, id));
            const remove = element('button', 'remove-item', '×');
            remove.type = 'button';
            remove.setAttribute('aria-label', 'Hapus ' + product.name);
            remove.addEventListener('click', () => {
                if (draft?.id === id) closeEditor();
                cart.delete(id);
                render();
                if (draft) updateEditor();
            });
            actions.append(edit, remove);
            header.append(actions);
            row.append(header);

            hiddenField(row, index, 'product_id', product.id);
            hiddenField(row, index, 'quantity', line.quantity);
            if (sale) {
                if (line.gradeId) hiddenField(row, index, 'grade_id', line.gradeId);
                if (line.custom) {
                    hiddenField(row, index, 'custom_price', line.price);
                    if (line.reason) hiddenField(row, index, 'price_override_reason', line.reason);
                } else {
                    hiddenField(row, index, 'expected_price', String(basePrice(product, line)));
                }
            } else {
                hiddenField(row, index, line.bulk ? 'acquisition_cost' : 'price', line.price);
            }

            const units = quantity(line.quantity);
            const price = line.bulk ? ratio(integer(line.price), 1000n, units) : unitPrice(product, line);
            row.append(element('p', 'hint', quantityLabel(units) + ' ' + product.unit + ' · '
                + (line.bulk ? 'HPP borongan ≈ ' : '') + money(price) + ' / ' + product.unit
                + (line.custom ? ' · Harga custom' : '')));
            if (line.reason) row.append(element('p', 'hint', 'Alasan: ' + line.reason));
            const issue = lineIssue(line, id);
            if (issue) row.append(element('p', 'hint negative', issue));
            row.append(element('strong', 'cart-line-total', money(amount(product, line))));
            items.append(row);
            index++;
        }
        totals();
    }

    function currentLine() {
        const custom = customInput?.checked ?? false;
        return {
            productId: String(draft.product.id),
            quantity: quantityInput.value,
            gradeId: gradeInput?.value || '',
            custom,
            reason: custom ? reasonInput.value.trim() : '',
            bulk: purchaseMode?.value === 'bulk',
            price: priceInput.value,
        };
    }

    function updateEditor() {
        const product = draft.product;
        const line = currentLine();
        const stock = available(product, draft.id);
        const max = sale && stock < maxQuantity ? stock : maxQuantity;
        quantityInput.max = String(Number(max) / 1000);
        find('line-stock').hidden = !sale;
        find('line-stock').textContent = 'Stok tersedia: ' + quantityLabel(stock) + ' ' + product.unit;
        const units = quantity(line.quantity);
        priceInput.disabled = find('line-price-field').hidden = sale && !line.custom;
        find('line-price-label').textContent = line.bulk ? 'Total biaya perolehan (Rp)'
            : (sale ? 'Harga custom' : 'Harga beli') + ' per ' + product.unit + ' (Rp)';
        priceInput.max = String(line.bulk ? maxAcquisition : maxPrice);
        if (sale) {
            find('line-catalogue-price').textContent = 'Harga ' + (line.gradeId ? 'grade' : 'produk') + ': ' + money(basePrice(product, line)) + ' / ' + product.unit;
            find('line-reason-field').hidden = !line.custom;
            find('line-reason-label').textContent = belowMinimum(product, line)
                ? 'Alasan min. 5 karakter (di bawah batas ' + money(integer(product.minimum_sale_price)) + ')'
                : 'Alasan harga custom (opsional)';
        }
        const showHpp = line.bulk && units > 0n && integer(line.price) > 0n;
        find('line-bulk-help').hidden = !line.bulk;
        find('line-hpp').hidden = !showHpp;
        find('line-hpp').textContent = showHpp ? 'HPP borongan ≈ ' + money(ratio(integer(line.price), 1000n, units)) + ' / ' + product.unit : '';
        find('line-subtotal').textContent = money(amount(product, line));
        lineError.hidden = true;
    }

    function openEditor(product, id = null) {
        if (draft) {
            lineError.textContent = 'Simpan atau batalkan item yang sedang diisi.';
            lineError.hidden = false;
            editor.scrollIntoView({block: 'nearest'});
            return;
        }
        const line = cart.get(id);
        draft = {product, id};
        const availableUnits = sale ? available(product, id) : 1000n;
        find('line-title').textContent = product.name;
        find('line-save').textContent = line ? 'Simpan item' : (sale ? 'Tambah ke keranjang' : 'Tambah ke daftar');
        quantityInput.min = quantityInput.step = product.unit === 'pcs' ? '1' : '0.001';
        quantityInput.value = line?.quantity ?? String(Number(availableUnits < 1000n ? availableUnits : 1000n) / 1000);
        find('line-quantity-label').textContent = (product.unit === 'kg' ? 'Berat' : 'Jumlah') + ' (' + product.unit + ')';
        if (gradeInput) {
            const fallback = element('option', '', 'Harga produk');
            fallback.value = '';
            gradeInput.replaceChildren(fallback);
            for (const grade of product.grades ?? []) {
                const option = element('option', '', grade.name + ' · ' + money(integer(grade.price)));
                option.value = grade.id;
                gradeInput.append(option);
            }
            gradeInput.value = gradeFor(product, line?.gradeId) ? line.gradeId : '';
            find('line-grade-field').hidden = !product.grades?.length;
        }
        if (customInput) customInput.checked = Boolean(line?.custom);
        if (reasonInput) reasonInput.value = line?.reason ?? '';
        if (purchaseMode) purchaseMode.value = line && !line.bulk ? 'unit' : 'bulk';
        priceInput.value = line && (!sale || line.custom) ? line.price : '';
        editorFields.forEach(field => { field.disabled = false; });
        editor.hidden = false;
        updateEditor();
        totals();
        editor.scrollIntoView({block: 'nearest'});
        if (window.innerWidth > 800) (gradeInput && product.grades?.length ? gradeInput : quantityInput).focus({preventScroll: true});
    }

    function closeEditor() {
        draft = null;
        editor.hidden = true;
        editorFields.forEach(field => { field.disabled = true; });
        totals();
    }

    function saveLine() {
        if (!draft) return;
        const line = currentLine();
        const issue = lineIssue(line, draft.id);
        if (issue || (cart.size >= 100 && draft.id === null)) {
            lineError.textContent = issue || 'Maksimal 100 baris per transaksi.';
            lineError.hidden = false;
            return;
        }
        cart.set(draft.id ?? nextId++, line);
        closeEditor();
        render();
    }

    document.querySelectorAll('[data-product]').forEach(tile => tile.addEventListener('click', () => {
        const product = products.get(tile.dataset.product);
        const existing = !sale ? [...cart].find(([, line]) => line.productId === tile.dataset.product) : null;
        openEditor(product, existing?.[0] ?? null);
    }));
    [quantityInput, priceInput, reasonInput, gradeInput].forEach(field => field?.addEventListener('input', updateEditor));
    purchaseMode?.addEventListener('change', () => {
        priceInput.value = '';
        updateEditor();
    });
    customInput?.addEventListener('change', () => {
        if (customInput.checked && !priceInput.value) priceInput.value = String(basePrice(draft.product, currentLine()));
        updateEditor();
        if (customInput.checked) priceInput.focus();
    });
    find('line-save').addEventListener('click', saveLine);
    find('line-cancel').addEventListener('click', closeEditor);
    editor.addEventListener('keydown', event => {
        if (event.key === 'Enter' && event.target.matches('input') && !event.target.matches('[type="checkbox"]')) {
            event.preventDefault();
            saveLine();
        }
    });
    find('product-search').addEventListener('input', event => {
        const query = event.target.value.toLocaleLowerCase('id-ID').trim();
        let visible = 0;
        document.querySelectorAll('[data-product]').forEach(tile => {
            tile.hidden = !tile.dataset.search.includes(query);
            if (!tile.hidden) visible++;
        });
        find('no-results').hidden = visible > 0 || products.size === 0;
    });
    [discount, paid, payment].forEach(node => node?.addEventListener('input', totals));
    for (const item of Object.values(data.old ?? {})) {
        const productId = String(item?.product_id ?? '');
        if (!products.has(productId)) continue;
        const bulk = !sale && data.pricingEnabled && Boolean(item.acquisition_cost);
        const custom = sale && data.pricingEnabled && Boolean(item.custom_price);
        cart.set(nextId++, {
            productId,
            quantity: item.quantity,
            gradeId: sale && data.pricingEnabled && item.grade_id ? String(item.grade_id) : '',
            custom,
            bulk,
            price: bulk ? item.acquisition_cost : (custom ? item.custom_price : item.price),
            reason: custom && typeof item.price_override_reason === 'string' ? item.price_override_reason : '',
        });
    }
    form.addEventListener('submit', event => {
        if (button.disabled) {
            event.preventDefault();
            return;
        }
        button.disabled = true;
        button.textContent = 'Menyimpan transaksi…';
    });
    const buttonText = button.textContent;
    window.addEventListener('pageshow', event => {
        if (event.persisted) button.textContent = buttonText;
        totals();
    });
    closeEditor();
    render();
})();
