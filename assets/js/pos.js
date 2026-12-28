// assets/js/pos.js - Point of Sale Fast Billing Engine

let cart = [];
let customersList = [];
let categoriesList = [];
let selectedCustomer = null;
let currentPricingTier = 'retail'; // 'retail' or 'wholesale'
let currentGridProducts = [];
let highlightedGridIndex = -1;

document.addEventListener("DOMContentLoaded", function () {
    initPOS();
    setupHotkeys();
    loadCustomers();
    searchProducts(''); // initial load of items
});

// Initialize POS listeners
function initPOS() {
    const searchInput = document.getElementById('posProductSearch');
    if (searchInput) {
        searchInput.focus();

        // Barcode scanner, fast typing, and arrow-key product grid navigation
        searchInput.addEventListener('keydown', function (e) {
            if (['ArrowDown', 'ArrowUp', 'ArrowLeft', 'ArrowRight'].includes(e.key)) {
                if (currentGridProducts.length > 0) {
                    e.preventDefault();
                    moveGridSelection(e.key);
                }
                return;
            }
            if (e.key === 'Enter') {
                e.preventDefault();
                const query = this.value.trim();
                // If user navigated with arrow keys or has a highlighted card, check exact barcode first
                if (query) {
                    const exact = currentGridProducts.find(p => p.barcode === query || p.code === query);
                    if (exact) {
                        addToCart(exact);
                        this.value = '';
                        searchProducts('');
                        return;
                    }
                    if (highlightedGridIndex >= 0 && currentGridProducts[highlightedGridIndex]) {
                        addToCart(currentGridProducts[highlightedGridIndex]);
                        this.value = '';
                        searchProducts('');
                        return;
                    }
                    handleBarcodeInput(query);
                } else if (highlightedGridIndex >= 0 && currentGridProducts[highlightedGridIndex]) {
                    addToCart(currentGridProducts[highlightedGridIndex]);
                }
            }
        });

        // Live typing search with debounce
        let searchTimer;
        searchInput.addEventListener('input', function () {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => {
                searchProducts(this.value.trim());
            }, 250);
        });
    }

    // Customer Select Change
    const customerSelect = document.getElementById('posCustomerSelect');
    if (customerSelect) {
        customerSelect.addEventListener('change', function () {
            const cid = parseInt(this.value);
            if (cid > 0) {
                selectedCustomer = customersList.find(c => c.id == cid) || null;
                updateCustomerBadge();
            } else {
                selectedCustomer = null;
                updateCustomerBadge();
            }
        });
    }

    // Pricing Tier Toggle
    const tierRadios = document.querySelectorAll('input[name="pricing_tier"]');
    tierRadios.forEach(radio => {
        radio.addEventListener('change', function () {
            currentPricingTier = this.value;
            // update prices in current cart
            refreshCartPrices();
            searchProducts(document.getElementById('posProductSearch').value.trim());
        });
    });

    // Discount input listener
    const billDiscount = document.getElementById('billDiscountInput');
    if (billDiscount) {
        billDiscount.addEventListener('input', calculateCartTotals);
    }

    // Cash Tendered listener
    const cashTendered = document.getElementById('cashTenderedInput');
    if (cashTendered) {
        cashTendered.addEventListener('input', calculateChange);
        cashTendered.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                triggerCheckout();
            }
        });
    }

    // Modal Payment Method change listener (Block credit for walk-in)
    const modalPaymentMethod = document.getElementById('modalPaymentMethod');
    if (modalPaymentMethod) {
        modalPaymentMethod.addEventListener('change', function () {
            const isWalkIn = !selectedCustomer || selectedCustomer.id <= 0;
            if (isWalkIn && this.value === 'Customer Credit') {
                showToast("عام خریدار کے لیے ادھار ممکن نہیں! برائے مہربانی کھاتہ سے گاہک منتخب کریں۔", "error");
                this.value = 'Cash';
            }
            updateModalChange();
        });
    }

    // Modal Deposit Account change listener (Auto-sync Payment Method with selected account)
    const modalPaymentAccount = document.getElementById('modalPaymentAccount');
    if (modalPaymentAccount) {
        modalPaymentAccount.addEventListener('change', function () {
            syncPaymentMethodWithAccount(true);
        });
    }
}

// Setup Keyboard Hotkeys (F2, F4, F8, F9)
function setupHotkeys() {
    window.addEventListener('keydown', function (e) {
        if (e.key === 'F2') {
            e.preventDefault();
            const search = document.getElementById('posProductSearch');
            if (search) {
                search.focus();
                search.select();
            }
        } else if (e.key === 'F4') {
            e.preventDefault();
            const checkoutModalEl = document.getElementById('checkoutModal');
            if (checkoutModalEl && checkoutModalEl.classList.contains('show')) {
                const submitBtn = document.getElementById('btnSubmitSale');
                if (!submitBtn || !submitBtn.disabled) {
                    processSale(null, false);
                }
            } else {
                triggerCheckout();
            }
        } else if (e.key === 'F6') {
            e.preventDefault();
            const tendered = document.getElementById('cashTenderedInput');
            if (tendered) {
                tendered.scrollIntoView({ block: 'nearest' });
                tendered.focus();
                try { tendered.select(); } catch (err) {}
            }
        } else if (e.key === 'F7') {
            e.preventDefault();
            const checkoutModalEl = document.getElementById('checkoutModal');
            if (checkoutModalEl && checkoutModalEl.classList.contains('show')) {
                const submitPrintBtn = document.getElementById('btnSubmitAndPrintSale');
                if (!submitPrintBtn || !submitPrintBtn.disabled) {
                    processSale(null, true);
                }
            } else if (cart.length > 0) {
                triggerCheckout();
            } else if (lastSavedSaleId) {
                openReceiptPrint(lastSavedSaleId);
            } else {
                showToast("پرنٹ کرنے کے لیے کوئی بل موجود نہیں ہے۔", "error");
            }
        } else if (e.key === 'F8') {
            e.preventDefault();
            holdCurrentBill();
        } else if (e.key === 'F9') {
            e.preventDefault();
            resetBill();
        } else if (e.key === 'Escape') {
            // Close any open modals
            const modals = document.querySelectorAll('.modal.show');
            modals.forEach(m => {
                const bsModal = bootstrap.Modal.getInstance(m);
                if (bsModal) bsModal.hide();
            });
        }
    });
}

// Search products via AJAX
function searchProducts(query, categoryId = 0) {
    const grid = document.getElementById('posProductGrid');
    if (!grid) return;

    fetch(`ajax/pos_actions.php?action=search_products&q=${encodeURIComponent(query)}&category_id=${categoryId}&price_tier=${currentPricingTier}`)
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                renderProductGrid(data.products);
            }
        })
        .catch(err => console.error("Error searching products:", err));
}

// Handle Barcode Scanner Immediate Hit
function handleBarcodeInput(query) {
    fetch(`ajax/pos_actions.php?action=search_products&q=${encodeURIComponent(query)}&price_tier=${currentPricingTier}`)
        .then(res => res.json())
        .then(data => {
            if (data.success && data.products.length > 0) {
                // If exact barcode match or single item, add directly to cart
                const exact = data.products.find(p => p.barcode === query || p.code === query);
                const itemToAdd = exact || data.products[0];
                addToCart(itemToAdd);

                // clear search input for next scan
                const search = document.getElementById('posProductSearch');
                search.value = '';
            } else {
                showToast("Product not found! پراڈکٹ موجود نہیں ہے۔", "error");
            }
        });
}

// Render product cards on left side
function renderProductGrid(products) {
    const grid = document.getElementById('posProductGrid');
    if (!grid) return;

    currentGridProducts = products || [];
    highlightedGridIndex = currentGridProducts.length > 0 ? 0 : -1;

    if (currentGridProducts.length === 0) {
        grid.innerHTML = `<div class="col-12 text-center text-muted py-5"><i class="bi bi-search fs-2"></i><br>کوئی پراڈکٹ نہیں ملی</div>`;
        return;
    }

    grid.innerHTML = currentGridProducts.map((p, idx) => {
        const hasBase = p.base_unit_symbol && parseFloat(p.conversion_factor) > 1;
        const baseStockVal = hasBase ? (parseFloat(p.current_stock) * parseFloat(p.conversion_factor)) : 0;
        const baseStockFmt = hasBase ? (Math.round(baseStockVal * 100) / 100) : 0;
        return `
        <div class="product-pos-card shadow-sm ${idx === highlightedGridIndex ? 'pos-card-selected' : ''}" data-grid-index="${idx}" onclick="selectGridProduct(${idx})">
            <div class="pos-card-name" title="${p.name}">${p.name}</div>
            <div class="pos-card-price">Rs. ${parseFloat(p.current_price).toFixed(2)}</div>
            <div class="pos-card-stock">
                اسٹاک: <span class="${p.current_stock <= 0 ? 'text-danger fw-bold' : 'text-success'}">${p.current_stock} ${p.unit_symbol}</span>
                ${hasBase ? `<div class="text-muted" style="font-size: 0.7rem;">(${baseStockFmt} ${p.base_unit_symbol})</div>` : ''}
            </div>
        </div>
    `;}).join('');
}

function selectGridProduct(idx) {
    if (currentGridProducts[idx]) {
        highlightedGridIndex = idx;
        updateGridHighlight();
        addToCart(currentGridProducts[idx]);
    }
}

function getGridColumnCount() {
    const grid = document.getElementById('posProductGrid');
    if (!grid) return 1;
    const cols = getComputedStyle(grid).gridTemplateColumns.trim();
    if (!cols) return 1;
    return cols.split(/\s+/).length || 1;
}

function moveGridSelection(key) {
    if (!currentGridProducts.length) return;
    if (highlightedGridIndex < 0) highlightedGridIndex = 0;

    const cols = getGridColumnCount();
    const isRtl = document.body.getAttribute('dir') === 'rtl';
    let next = highlightedGridIndex;

    if (key === 'ArrowDown') {
        next = Math.min(currentGridProducts.length - 1, highlightedGridIndex + cols);
    } else if (key === 'ArrowUp') {
        next = Math.max(0, highlightedGridIndex - cols);
    } else if (key === 'ArrowRight') {
        next = isRtl ? Math.max(0, highlightedGridIndex - 1) : Math.min(currentGridProducts.length - 1, highlightedGridIndex + 1);
    } else if (key === 'ArrowLeft') {
        next = isRtl ? Math.min(currentGridProducts.length - 1, highlightedGridIndex + 1) : Math.max(0, highlightedGridIndex - 1);
    }

    highlightedGridIndex = next;
    updateGridHighlight();
}

function updateGridHighlight() {
    const grid = document.getElementById('posProductGrid');
    if (!grid) return;
    grid.querySelectorAll('.product-pos-card').forEach((card, idx) => {
        if (idx === highlightedGridIndex) {
            card.classList.add('pos-card-selected');
            card.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        } else {
            card.classList.remove('pos-card-selected');
        }
    });
}

function getItemMainQty(item, qtyVal) {
    const conv = parseFloat(item.conversion_factor) || 1;
    if (item.unit_mode === 'base' && conv > 1) {
        return qtyVal / conv;
    }
    return qtyVal;
}

// Add Item to Cart
function addToCart(product) {
    const allowNeg = (typeof ALLOW_NEGATIVE_STOCK !== 'undefined' && ALLOW_NEGATIVE_STOCK);
    const availStock = parseFloat(product.current_stock) || 0;

    if (!allowNeg && availStock <= 0) {
        showToast(`${product.name}: اسٹاک ختم ہے! (0 stock)`, "error");
        return;
    }

    const existingIndex = cart.findIndex(item => item.product_id === product.id && (item.unit_mode || 'main') === 'main');
    let targetIndex;

    if (existingIndex > -1) {
        const nextQty = cart[existingIndex].qty + 1;
        if (!allowNeg && getItemMainQty(cart[existingIndex], nextQty) > availStock + 0.0001) {
            showToast(`${product.name}: موجودہ اسٹاک (${availStock} ${product.unit_symbol}) سے زیادہ مقدار ممکن نہیں!`, "error");
            return;
        }
        cart[existingIndex].qty = nextQty;
        cart[existingIndex].stock = availStock;
        cart[existingIndex].subtotal = (cart[existingIndex].qty * cart[existingIndex].price) - cart[existingIndex].discount;
        targetIndex = existingIndex;
    } else {
        const price = parseFloat(product.current_price);
        const initQty = (!allowNeg && availStock < 1) ? availStock : 1;
        const conv = parseFloat(product.conversion_factor) || 1;
        cart.push({
            product_id: product.id,
            code: product.code,
            barcode: product.barcode,
            name: product.name,
            price: price,
            retail_price: parseFloat(product.retail_price),
            wholesale_price: parseFloat(product.wholesale_price),
            min_sale_price: parseFloat(product.min_sale_price) || 0,
            cost_price: parseFloat(product.purchase_price),
            main_price: price,
            main_retail_price: parseFloat(product.retail_price),
            main_wholesale_price: parseFloat(product.wholesale_price),
            main_min_sale_price: parseFloat(product.min_sale_price) || 0,
            main_cost_price: parseFloat(product.purchase_price),
            main_allow_decimal: product.allow_decimal,
            main_unit_symbol: product.unit_symbol,
            base_unit_symbol: product.base_unit_symbol || '',
            base_allow_decimal: product.base_allow_decimal || 1,
            unit_mode: 'main',
            stock: availStock,
            qty: initQty,
            unit_id: product.unit_id,
            unit_symbol: product.unit_symbol,
            allow_decimal: product.allow_decimal,
            conversion_factor: conv,
            discount: 0,
            subtotal: initQty * price
        });
        targetIndex = cart.length - 1;
    }

    renderCartTable();
    playBeep();
    const addedItem = cart[targetIndex];
    const hasUnitChoice = addedItem && addedItem.base_unit_symbol && addedItem.conversion_factor > 1;
    focusCartField(targetIndex, hasUnitChoice ? 'unit' : 'qty');
}

function focusCartField(index, type) {
    setTimeout(() => {
        const cls = type === 'unit' ? '.unit-select' : (type === 'rate' ? '.rate-input' : '.qty-input');
        const el = document.querySelector(`#cartTableBody ${cls}[data-index="${index}"]`);
        if (el) {
            el.scrollIntoView({ block: 'nearest' });
            el.focus();
            if (typeof el.select === 'function') {
                try { el.select(); } catch (err) {}
            }
        }
    }, 10);
}

// Render Cart Table
function renderCartTable() {
    const tbody = document.getElementById('cartTableBody');
    const emptyNotice = document.getElementById('emptyCartNotice');
    if (!tbody) return;

    if (cart.length === 0) {
        tbody.innerHTML = '';
        if (emptyNotice) emptyNotice.style.display = 'block';
        calculateCartTotals();
        return;
    }

    if (emptyNotice) emptyNotice.style.display = 'none';

    tbody.innerHTML = cart.map((item, index) => `
        <tr>
            <td>
                <div class="fw-bold small text-truncate" style="max-width: 145px;">${item.name}</div>
                <div class="d-flex align-items-center gap-1 mt-1" style="font-size: 0.74rem;">
                    ${item.base_unit_symbol && item.conversion_factor > 1 ? `
                        <select data-index="${index}" class="form-select form-select-sm fw-bold text-center unit-select" style="width: auto; min-width: 48px; padding: 2px 8px !important; font-size: 0.74rem; background-image: none !important; appearance: none; -webkit-appearance: none;" data-searchable="false" onchange="switchCartUnit(${index}, this.value)" onkeydown="handleUnitKeydown(event, ${index})" title="اکائی تبدیل کریں">
                            <option value="main" ${item.unit_mode !== 'base' ? 'selected' : ''}>${item.main_unit_symbol}</option>
                            <option value="base" ${item.unit_mode === 'base' ? 'selected' : ''}>${item.base_unit_symbol}</option>
                        </select>
                    ` : `<span class="text-secondary">${item.unit_symbol}</span>`}
                    <span class="text-secondary">| Rs.</span>
                    <input type="number" step="0.01" min="${item.min_sale_price > 0 ? item.min_sale_price : 0}"
                           data-index="${index}"
                           class="form-control form-control-sm py-1 px-2 fw-bold text-primary rate-input"
                           style="width: 92px; min-height: 28px; font-size: 0.88rem;"
                           value="${item.price}"
                           onchange="setItemPrice(${index}, this.value, this)"
                           onkeydown="handleRateKeydown(event, ${index})"
                           title="ریٹ تبدیل کریں${item.min_sale_price > 0 ? ' (کم از کم: Rs. ' + item.min_sale_price.toFixed(2) + ')' : ''}">
                </div>
                ${item.min_sale_price > 0 ? `<div class="text-muted" style="font-size: 0.66rem;">کم از کم ریٹ: Rs. ${item.min_sale_price.toFixed(2)}</div>` : ''}
            </td>
            <td>
                <div class="d-flex align-items-center">
                    <button class="btn btn-sm btn-outline-secondary px-1 py-0 me-1" onclick="changeQty(${index}, -1)" aria-label="Decrease quantity">-</button>
                    <input type="number" step="${item.allow_decimal ? '0.05' : '1'}" min="0.01" data-index="${index}" class="form-control form-control-sm qty-input" 
                           value="${item.qty}" onchange="setQty(${index}, this.value)" onkeydown="handleQtyKeydown(event, ${index})" aria-label="Quantity">
                    <button class="btn btn-sm btn-outline-secondary px-1 py-0 ms-1" onclick="changeQty(${index}, 1)" aria-label="Increase quantity">+</button>
                </div>
            </td>
            <td class="text-end fw-bold">
                Rs. ${item.subtotal.toFixed(2)}
            </td>
            <td class="text-center">
                <button class="btn btn-sm text-danger p-0 border-0" onclick="removeFromCart(${index})" title="Remove item" aria-label="Remove item">
                    <i class="bi bi-x-circle-fill"></i>
                </button>
            </td>
        </tr>
    `).join('');

    calculateCartTotals();
}

// Switch Cart Item Unit (Main Pack Unit <-> Base Unit)
function switchCartUnit(index, mode) {
    const item = cart[index];
    if (!item || !item.base_unit_symbol || item.conversion_factor <= 1) return;
    const conv = parseFloat(item.conversion_factor) || 1;
    const isBase = (mode === 'base');
    item.unit_mode = isBase ? 'base' : 'main';
    item.unit_symbol = isBase ? item.base_unit_symbol : item.main_unit_symbol;
    item.allow_decimal = isBase ? item.base_allow_decimal : item.main_allow_decimal;

    const div = isBase ? conv : 1;
    item.retail_price = Math.round((item.main_retail_price / div) * 100) / 100;
    item.wholesale_price = Math.round((item.main_wholesale_price / div) * 100) / 100;
    item.min_sale_price = Math.round((item.main_min_sale_price / div) * 100) / 100;
    item.cost_price = item.main_cost_price / div;
    item.price = currentPricingTier === 'wholesale' && item.wholesale_price > 0 ? item.wholesale_price : item.retail_price;
    item.subtotal = (item.qty * item.price) - item.discount;

    renderCartTable();
    focusCartField(index, 'qty');
}

// Change Quantity (+ / -)
function changeQty(index, delta) {
    if (cart[index]) {
        const allowNeg = (typeof ALLOW_NEGATIVE_STOCK !== 'undefined' && ALLOW_NEGATIVE_STOCK);
        let newQty = cart[index].qty + delta;
        if (newQty <= 0) {
            removeFromCart(index);
            return;
        }
        if (!allowNeg && typeof cart[index].stock === 'number' && getItemMainQty(cart[index], newQty) > cart[index].stock + 0.0001) {
            const maxInUnit = cart[index].unit_mode === 'base' ? (cart[index].stock * cart[index].conversion_factor) : cart[index].stock;
            showToast(`${cart[index].name}: موجودہ اسٹاک (${Math.round(maxInUnit * 100) / 100} ${cart[index].unit_symbol}) سے زیادہ مقدار ممکن نہیں!`, "error");
            return;
        }
        cart[index].qty = Math.round(newQty * 1000) / 1000;
        cart[index].subtotal = (cart[index].qty * cart[index].price) - cart[index].discount;
        renderCartTable();
    }
}

// Set Exact Quantity (e.g. 0.250 kg)
function setQty(index, value, keepFocus = false) {
    const val = parseFloat(value);
    if (isNaN(val) || val <= 0) {
        removeFromCart(index);
        return false;
    }
    if (cart[index]) {
        const allowNeg = (typeof ALLOW_NEGATIVE_STOCK !== 'undefined' && ALLOW_NEGATIVE_STOCK);
        if (!allowNeg && typeof cart[index].stock === 'number' && getItemMainQty(cart[index], val) > cart[index].stock + 0.0001) {
            const maxInUnit = cart[index].unit_mode === 'base' ? (cart[index].stock * cart[index].conversion_factor) : cart[index].stock;
            showToast(`${cart[index].name}: موجودہ اسٹاک (${Math.round(maxInUnit * 100) / 100} ${cart[index].unit_symbol}) سے زیادہ مقدار ممکن نہیں!`, "error");
            renderCartTable();
            return false;
        }
        cart[index].qty = val;
        cart[index].subtotal = (cart[index].qty * cart[index].price) - cart[index].discount;
        renderCartTable();
        if (keepFocus === 'rate') {
            focusCartField(index, 'rate');
        }
        return true;
    }
    return false;
}

function handleUnitKeydown(e, index) {
    if (e.key === 'Enter' || (e.key === 'Tab' && !e.shiftKey)) {
        e.preventDefault();
        focusCartField(index, 'qty');
    }
}

function handleQtyKeydown(e, index) {
    if (e.key === 'Enter' || (e.key === 'Tab' && !e.shiftKey)) {
        e.preventDefault();
        setQty(index, e.target.value, 'rate');
    }
}

function handleRateKeydown(e, index) {
    if (e.key === 'Enter' || (e.key === 'Tab' && !e.shiftKey)) {
        e.preventDefault();
        const ok = setItemPrice(index, e.target.value, e.target);
        if (ok) {
            const search = document.getElementById('posProductSearch');
            if (search) {
                search.value = '';
                search.focus();
                try { search.select(); } catch (err) {}
            }
        } else {
            focusCartField(index, 'rate');
        }
    }
}

// Change Unit Price in Real-Time (Enforce min_sale_price)
function setItemPrice(index, value, inputEl = null) {
    const item = cart[index];
    if (!item) return false;

    const val = parseFloat(value);
    if (isNaN(val) || val <= 0) {
        showToast("برائے مہربانی درست قیمت درج کریں!", "error");
        if (inputEl) inputEl.value = item.price;
        return false;
    }

    const minRate = parseFloat(item.min_sale_price) || 0;
    if (minRate > 0 && val < minRate) {
        showToast(`کم از کم ریٹ (Rs. ${minRate.toFixed(2)}) سے کم پر فروخت ممکن نہیں!`, "error");
        if (inputEl) inputEl.value = item.price;
        return false;
    }

    item.price = Math.round(val * 100) / 100;
    item.subtotal = (item.qty * item.price) - item.discount;
    renderCartTable();
    return true;
}

// Remove from cart
function removeFromCart(index) {
    cart.splice(index, 1);
    renderCartTable();
}

// Reset / Clear Bill (F9)
function resetBill() {
    if (cart.length > 0) {
        if (!confirm("Are you sure you want to clear this bill? کیا آپ بل صاف کرنا چاہتے ہیں؟")) {
            return;
        }
    }
    cart = [];
    selectedCustomer = null;
    const custSel = document.getElementById('posCustomerSelect');
    if (typeof syncSearchableSelect === 'function') {
        syncSearchableSelect(custSel, '0');
    } else if (custSel) {
        custSel.value = '0';
    }
    document.getElementById('billDiscountInput').value = '0';
    document.getElementById('cashTenderedInput').value = '';
    const modalPaidEl = document.getElementById('modalPaidAmount');
    if (modalPaidEl) modalPaidEl.value = '';
    document.getElementById('changeReturnAmount').innerText = 'Rs. 0.00';
    updateCustomerBadge();
    renderCartTable();
    const search = document.getElementById('posProductSearch');
    if (search) search.focus();
}

// Calculate Cart Totals
function calculateCartTotals() {
    let subtotal = 0;
    cart.forEach(item => {
        subtotal += item.subtotal;
    });

    const discountInput = document.getElementById('billDiscountInput');
    const discount = discountInput ? (parseFloat(discountInput.value) || 0) : 0;
    const grandTotal = Math.max(0, subtotal - discount);

    document.getElementById('posSubtotal').innerText = 'Rs. ' + subtotal.toFixed(2);
    document.getElementById('posGrandTotal').innerText = 'Rs. ' + grandTotal.toFixed(2);
    document.getElementById('cartItemsCount').innerText = cart.length;

    calculateChange();
}

// Calculate Change Return
function calculateChange() {
    const grandTotalStr = document.getElementById('posGrandTotal').innerText.replace('Rs. ', '');
    const grandTotal = parseFloat(grandTotalStr) || 0;
    const cashInput = document.getElementById('cashTenderedInput');
    const tendered = cashInput ? (parseFloat(cashInput.value) || 0) : 0;

    const change = Math.max(0, tendered - grandTotal);
    const changeEl = document.getElementById('changeReturnAmount');
    if (changeEl) {
        changeEl.innerText = 'Rs. ' + change.toFixed(2);
    }
}

// Refresh Cart Prices when switching Retail / Wholesale
function refreshCartPrices() {
    cart.forEach(item => {
        item.price = currentPricingTier === 'wholesale' ? item.wholesale_price : item.retail_price;
        item.subtotal = (item.qty * item.price) - item.discount;
    });
    renderCartTable();
}

// Trigger Checkout Modal (F4)
function triggerCheckout() {
    if (cart.length === 0) {
        showToast("Cart is empty! برائے مہربانی بل میں اشیاء شامل کریں۔", "error");
        return;
    }

    const modalEl = document.getElementById('checkoutModal');
    if (modalEl) {
        const grandTotalStr = document.getElementById('posGrandTotal').innerText.replace('Rs. ', '');
        const grandTotal = parseFloat(grandTotalStr) || 0;

        document.getElementById('modalTotalAmount').innerText = 'Rs. ' + grandTotal.toFixed(2);
        
        const isWalkIn = !selectedCustomer || selectedCustomer.id <= 0;
        const optCredit = document.getElementById('optCustomerCredit') || document.querySelector('#modalPaymentMethod option[value="Customer Credit"]');
        const paymentMethodSelect = document.getElementById('modalPaymentMethod');

        if (optCredit) {
            optCredit.disabled = isWalkIn;
        }

        if (isWalkIn && paymentMethodSelect && paymentMethodSelect.value === 'Customer Credit') {
            paymentMethodSelect.value = 'Cash';
        }

        // Sync payment method with default/selected deposit account
        syncPaymentMethodWithAccount(false);

        // Carry over Tendered cash from main screen if entered; otherwise default to grand total
        const modalCash = document.getElementById('modalPaidAmount');
        const cashTenderedEl = document.getElementById('cashTenderedInput');
        const hasTendered = cashTenderedEl && cashTenderedEl.value.trim() !== '';
        if (hasTendered) {
            modalCash.value = cashTenderedEl.value;
        } else {
            modalCash.value = grandTotal;
        }
        updateModalChange();

        const bsModal = new bootstrap.Modal(modalEl);
        bsModal.show();

        // Focus cash input
        setTimeout(() => {
            modalCash.focus();
            modalCash.select();
        }, 400);
    }
}

// Auto-sync Payment Method based on selected Deposit Account type
function syncPaymentMethodWithAccount(forceOverrideCredit = false) {
    const accSelect = document.getElementById('modalPaymentAccount');
    const methodSelect = document.getElementById('modalPaymentMethod');
    if (!accSelect || !methodSelect) return;

    if (!forceOverrideCredit && methodSelect.value === 'Customer Credit') {
        return;
    }

    const opt = accSelect.options[accSelect.selectedIndex];
    const accType = opt ? (opt.dataset.type || 'cash') : 'cash';

    let targetMethod = 'Cash';
    if (accType === 'bank') targetMethod = 'Bank Transfer';
    else if (accType === 'wallet_jazzcash') targetMethod = 'JazzCash';
    else if (accType === 'wallet_easypaisa') targetMethod = 'Easypaisa';
    else targetMethod = 'Cash';

    if (typeof syncSearchableSelect === 'function') {
        syncSearchableSelect(methodSelect, targetMethod);
    } else {
        methodSelect.value = targetMethod;
    }
    updateModalChange();
}

// Update Modal Change
function updateModalChange() {
    const total = parseFloat(document.getElementById('modalTotalAmount').innerText.replace('Rs. ', '')) || 0;
    const modalPaidInput = document.getElementById('modalPaidAmount');
    const paid = parseFloat(modalPaidInput.value) || 0;
    const change = Math.max(0, paid - total);
    const balance = Math.max(0, total - paid);

    document.getElementById('modalChangeAmount').innerText = 'Rs. ' + change.toFixed(2);
    document.getElementById('modalBalanceAmount').innerText = 'Rs. ' + balance.toFixed(2);

    const isWalkIn = !selectedCustomer || selectedCustomer.id <= 0;
    const warningEl = document.getElementById('walkinCreditWarning');
    const submitBtn = document.getElementById('btnSubmitSale');
    const submitPrintBtn = document.getElementById('btnSubmitAndPrintSale');
    const paymentMethodSelect = document.getElementById('modalPaymentMethod');
    const isCreditMethod = paymentMethodSelect && paymentMethodSelect.value === 'Customer Credit';

    // Strictly forbid credit/balance for walk-in customer
    if (isWalkIn && (balance > 0 || isCreditMethod || paid < total)) {
        if (warningEl) {
            warningEl.classList.remove('d-none');
            warningEl.innerHTML = `<i class="bi bi-exclamation-triangle-fill me-1"></i> <strong>عام خریدار (Walk-in) کے لیے ادھار ممکن نہیں ہے۔</strong> پورا کیش (Rs. ${total.toFixed(2)}) وصول کریں یا کھاتہ دار گاہک منتخب کریں۔`;
        }
        [submitBtn, submitPrintBtn].forEach(btn => {
            if (btn) {
                btn.disabled = true;
                btn.classList.add('opacity-50');
                btn.title = "عام خریدار کے لیے ادھار ممکن نہیں";
            }
        });
    } else {
        if (warningEl) warningEl.classList.add('d-none');
        [submitBtn, submitPrintBtn].forEach(btn => {
            if (btn) {
                btn.disabled = false;
                btn.classList.remove('opacity-50');
                btn.removeAttribute('title');
            }
        });
    }
}

// Process Complete Sale
let isSubmittingSale = false;
let lastSavedSaleId = null;

function processSale(paymentMethodOverride = null, shouldPrint = false) {
    if (cart.length === 0 || isSubmittingSale) return;

    const subtotal = parseFloat(document.getElementById('posSubtotal').innerText.replace('Rs. ', '')) || 0;
    const discount = parseFloat(document.getElementById('billDiscountInput').value) || 0;
    const grandTotal = Math.max(0, subtotal - discount);

    let paidAmount = parseFloat(document.getElementById('modalPaidAmount').value) || 0;
    let paymentMethod = paymentMethodOverride || document.getElementById('modalPaymentMethod').value || 'Cash';
    let accountId = parseInt(document.getElementById('modalPaymentAccount').value) || 1;

    let saleType = 'cash';
    let balanceAmount = 0;
    let changeAmount = 0;

    if (paidAmount >= grandTotal) {
        changeAmount = paidAmount - grandTotal;
        paidAmount = grandTotal; // Net paid towards invoice
        saleType = 'cash';
    } else if (paidAmount > 0 && paidAmount < grandTotal) {
        saleType = 'split'; // partial credit
        balanceAmount = grandTotal - paidAmount;
    } else {
        saleType = 'credit'; // full credit
        balanceAmount = grandTotal;
    }

    // If credit or balance, ensure customer is selected
    const customerId = selectedCustomer ? selectedCustomer.id : 0;
    const customerName = selectedCustomer ? selectedCustomer.name : 'Walk-in Customer';
    const isWalkIn = customerId <= 0;

    // Strict validation: Walk-in customer cannot have credit or partial balance
    if (isWalkIn && (balanceAmount > 0 || paymentMethod === 'Customer Credit' || paidAmount < grandTotal || saleType !== 'cash')) {
        showToast("عام خریدار کو ادھار پر بل جاری نہیں کیا جا سکتا! برائے مہربانی پہلے کھاتہ سے گاہک منتخب کریں۔", "error");
        updateModalChange();
        return;
    }

    if (balanceAmount > 0 && customerId <= 0) {
        showToast("Credit sale requires selecting a customer from Khata! ادھار فروخت کے لیے گاہک منتخب کریں۔", "error");
        return;
    }

    const payload = {
        action: 'save_sale',
        customer_id: customerId,
        customer_name: customerName,
        customer_type: selectedCustomer ? selectedCustomer.customer_type : 'retail',
        sale_type: saleType,
        subtotal: subtotal,
        discount_amount: discount,
        tax_amount: 0,
        grand_total: grandTotal,
        paid_amount: paidAmount,
        balance_amount: balanceAmount,
        change_amount: changeAmount,
        payment_account_id: accountId,
        payment_method: paymentMethod,
        items: cart
    };

    isSubmittingSale = true;
    fetch('ajax/pos_actions.php?action=save_sale', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    })
    .then(res => res.json())
    .then(data => {
        isSubmittingSale = false;
        if (data.success) {
            // Close modal
            const modalEl = document.getElementById('checkoutModal');
            if (modalEl) {
                const bsModal = bootstrap.Modal.getInstance(modalEl);
                if (bsModal) bsModal.hide();
            }

            lastSavedSaleId = data.sale_id;
            showToast(data.message + (shouldPrint ? '' : ' (پرنٹ کے لیے F7 دبائیں)'), "success");

            if (shouldPrint) {
                openReceiptPrint(data.sale_id);
            } else {
                const search = document.getElementById('posProductSearch');
                if (search) setTimeout(() => search.focus(), 200);
            }

            // Reset cart
            cart = [];
            selectedCustomer = null;
            const custSel = document.getElementById('posCustomerSelect');
            if (typeof syncSearchableSelect === 'function') {
                syncSearchableSelect(custSel, '0');
            } else if (custSel) {
                custSel.value = '0';
            }
            document.getElementById('billDiscountInput').value = '0';
            document.getElementById('cashTenderedInput').value = '';
            const modalPaidEl = document.getElementById('modalPaidAmount');
            if (modalPaidEl) modalPaidEl.value = '';
            updateCustomerBadge();
            renderCartTable();

            // Refresh products stock view
            searchProducts('');
        } else {
            showToast(data.message, "error");
        }
    })
    .catch(err => {
        isSubmittingSale = false;
        console.error(err);
        showToast("Network error while completing sale!", "error");
    });
}

// Direct Print via hidden iframe when DIRECT_PRINT is enabled; otherwise open preview window
function openReceiptPrint(saleId) {
    const useDirect = (typeof DIRECT_PRINT === 'undefined') ? true : DIRECT_PRINT;

    if (!useDirect) {
        const previewWindow = window.open(`print_invoice.php?id=${saleId}`, 'InvoicePrint', 'width=460,height=650');
        if (previewWindow) {
            previewWindow.focus();
        }
        return;
    }

    const printUrl = `print_invoice.php?id=${saleId}&auto_print=1`;
    let frame = document.getElementById('posPrintFrame');
    if (frame) frame.remove();

    frame = document.createElement('iframe');
    frame.id = 'posPrintFrame';
    frame.style.position = 'fixed';
    frame.style.right = '0';
    frame.style.bottom = '0';
    frame.style.width = '0';
    frame.style.height = '0';
    frame.style.border = '0';
    frame.style.visibility = 'hidden';
    frame.src = printUrl;
    document.body.appendChild(frame);

    const search = document.getElementById('posProductSearch');
    if (search) {
        setTimeout(() => search.focus(), 300);
    }
}

// Load Customers for Dropdown
function loadCustomers() {
    fetch('ajax/pos_actions.php?action=search_customers')
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                customersList = data.customers;
                const select = document.getElementById('posCustomerSelect');
                if (select) {
                    select.innerHTML = '<option value="0">عام خریدار (Walk-in Cash Customer)</option>' +
                        data.customers.map(c => `
                            <option value="${c.id}">${c.name} (${c.phone || 'No phone'}) - بقایا: Rs. ${parseFloat(c.current_balance).toFixed(2)}</option>
                        `).join('');
                    if (typeof syncSearchableSelect === 'function') {
                        syncSearchableSelect(select);
                    }
                }
            }
        });
}

// Update Customer Info Badge on POS
function updateCustomerBadge() {
    const infoBox = document.getElementById('posCustomerInfoBox');
    if (!infoBox) return;

    if (selectedCustomer) {
        infoBox.innerHTML = `
            <div class="alert alert-info py-1 px-2 mb-2 small d-flex justify-content-between align-items-center">
                <div>
                    <strong><i class="bi bi-person-check me-1"></i> ${selectedCustomer.name}</strong><br>
                    سابقہ بقایا کھاتہ: <span class="fw-bold text-danger">Rs. ${parseFloat(selectedCustomer.current_balance).toFixed(2)}</span>
                </div>
                <div class="text-end">
                    ادھار کی حد: <span class="badge bg-secondary">${parseFloat(selectedCustomer.credit_limit) <= 0 ? 'لامحدود (Unlimited)' : 'Rs. ' + parseFloat(selectedCustomer.credit_limit).toFixed(2)}</span>
                </div>
            </div>
        `;
    } else {
        infoBox.innerHTML = '';
    }
}

// Hold Current Bill (F8)
function holdCurrentBill() {
    if (cart.length === 0) {
        showToast("Cart is empty to hold! روکنے کے لیے بل میں اشیاء ہونا ضروری ہیں۔", "error");
        return;
    }

    const payload = {
        customer_name: selectedCustomer ? selectedCustomer.name : 'Walk-in',
        customer_id: selectedCustomer ? selectedCustomer.id : 0,
        items: cart,
        grand_total: document.getElementById('posGrandTotal').innerText
    };

    fetch('ajax/pos_actions.php?action=hold_bill', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            showToast(data.message, "info");
            cart = [];
            renderCartTable();
            updateHeldBillsCount(data.held_bills.length);
        }
    });
}

// View Held Bills Modal
function showHeldBillsModal() {
    fetch('ajax/pos_actions.php?action=get_held_bills')
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                const listEl = document.getElementById('heldBillsList');
                if (data.held_bills.length === 0) {
                    listEl.innerHTML = '<div class="text-center text-muted py-4">کوئی بل ہولڈ نہیں ہے۔</div>';
                } else {
                    listEl.innerHTML = data.held_bills.map(b => `
                        <div class="card mb-2 p-2 border shadow-sm d-flex flex-row justify-content-between align-items-center">
                            <div>
                                <h6 class="mb-0 fw-bold">${b.customer_name}</h6>
                                <div class="small text-muted">${b.time} | ${b.items.length} اشیاء | ${b.total}</div>
                            </div>
                            <div class="d-flex gap-2">
                                <button class="btn btn-sm btn-success" onclick="resumeHeldBill('${b.id}')">
                                    <i class="bi bi-arrow-clockwise"></i> بحال کریں
                                </button>
                                <button class="btn btn-sm btn-outline-danger" onclick="deleteHeldBill('${b.id}')">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </div>
                        </div>
                    `).join('');
                }

                const modal = new bootstrap.Modal(document.getElementById('heldBillsModal'));
                modal.show();
            }
        });
}

// Resume Held Bill
function resumeHeldBill(holdId) {
    fetch('ajax/pos_actions.php?action=get_held_bills')
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                const bill = data.held_bills.find(b => b.id === holdId);
                if (bill) {
                    cart = bill.items;
                    if (bill.customer_id > 0) {
                        const custSel = document.getElementById('posCustomerSelect');
                        if (typeof syncSearchableSelect === 'function') {
                            syncSearchableSelect(custSel, bill.customer_id);
                        } else if (custSel) {
                            custSel.value = bill.customer_id;
                        }
                        selectedCustomer = customersList.find(c => c.id == bill.customer_id) || null;
                        updateCustomerBadge();
                    }
                    renderCartTable();

                    // Delete from held bills
                    deleteHeldBill(holdId, false);

                    const modal = bootstrap.Modal.getInstance(document.getElementById('heldBillsModal'));
                    if (modal) modal.hide();

                    showToast("Held bill resumed! روکا ہوا بل بحال کر دیا گیا۔", "success");
                }
            }
        });
}

// Delete Held Bill
function deleteHeldBill(holdId, refreshUI = true) {
    fetch(`ajax/pos_actions.php?action=delete_held_bill&hold_id=${holdId}`)
        .then(res => res.json())
        .then(data => {
            if (refreshUI) {
                showHeldBillsModal();
            }
            updateHeldBillsCount(data.held_bills.length);
        });
}

function updateHeldBillsCount(count) {
    const badge = document.getElementById('heldBillsBadge');
    if (badge) {
        badge.innerText = count;
        badge.style.display = count > 0 ? 'inline-block' : 'none';
    }
}

// Quick Audio Beep for POS
function playBeep() {
    try {
        const audioCtx = new (window.AudioContext || window.webkitAudioContext)();
        const osc = audioCtx.createOscillator();
        const gain = audioCtx.createGain();
        osc.connect(gain);
        gain.connect(audioCtx.destination);
        osc.type = 'sine';
        osc.frequency.value = 1200;
        gain.gain.value = 0.05;
        osc.start();
        setTimeout(() => {
            osc.stop();
            audioCtx.close();
        }, 60);
    } catch (e) {
        // AudioContext not allowed or unsupported
    }
}

// ==========================================
// Live Camera Barcode Scanner — Auto Zoom & Align + Zoom In/Out Modification
// ==========================================
let html5QrCodeScanner = null;
let lastScannedCode = "";
let lastScanTime = 0;

// Native BarcodeDetector scan loop state
let _scanStream = null;
let _scanAnimFrame = null;
let _scanVideo = null;
let _scanCanvas = null;
let _scanCtx = null;
let _barcodeDetector = null;

// Zoom state
let _currentManualZoom = 1.0;
let _maxZoom = 4.0;
let _minZoom = 1.0;
let _zoomTrack = null;

// Smooth crop animation state (video pixel coordinates)
let _zoomRect = null;
let _targetRect = null;

// Focus/Center alignment helper
let _barcodeFoundTime = 0;

function openCameraScanner() {
    const modalEl = document.getElementById('cameraScannerModal');
    if (!modalEl) return;

    _currentManualZoom = 1.0;
    updateZoomDisplay();

    const modal = new bootstrap.Modal(modalEl);
    modal.show();

    modalEl.addEventListener('shown.bs.modal', function onShown() {
        startCameraScanner();
        modalEl.removeEventListener('shown.bs.modal', onShown);
    });

    modalEl.addEventListener('hidden.bs.modal', function onHidden() {
        stopCameraScanner();
        modalEl.removeEventListener('hidden.bs.modal', onHidden);
    });
}

function updateZoomDisplay() {
    const el = document.getElementById('zoomLevelDisplay');
    if (el) {
        el.innerText = `${_currentManualZoom.toFixed(1)}x`;
    }
}

function adjustScannerZoom(delta) {
    const newZoom = Math.min(_maxZoom, Math.max(_minZoom, _currentManualZoom + delta));
    setScannerZoom(newZoom);
}

function resetScannerZoom() {
    setScannerZoom(1.0);
}

function setScannerZoom(zoomVal) {
    _currentManualZoom = Math.round(zoomVal * 100) / 100;
    updateZoomDisplay();

    // Apply zoom whether on Native BarcodeDetector OR on html5-qrcode fallback!
    
    // 1. Hardware track zoom (applies to both modes if track is available)
    let track = _zoomTrack;
    if (!track && html5QrCodeScanner) {
        try {
            // Retrieve video element created by html5-qrcode
            const videoElem = document.querySelector('#camera-reader video');
            if (videoElem && videoElem.srcObject) {
                const trks = videoElem.srcObject.getVideoTracks();
                if (trks.length > 0) track = trks[0];
            }
        } catch (_) {}
    }

    let hwZoomApplied = false;
    if (track && typeof track.getCapabilities === 'function') {
        try {
            const caps = track.getCapabilities();
            if (caps.zoom) {
                const hwMin = caps.zoom.min || 1;
                const hwMax = caps.zoom.max || 1;
                const hwVal = Math.min(hwMax, Math.max(hwMin, _currentManualZoom));
                track.applyConstraints({ advanced: [{ zoom: hwVal }] }).then(() => {
                    hwZoomApplied = true;
                }).catch(() => {});
            }
        } catch (_) {}
    }

    // 2. Fallback / supplementary Digital CSS Zoom:
    // If html5-qrcode is active or camera is rendering in video element,
    // apply CSS transform scale directly to the video element for instant visual zoom!
    const videoElem = document.querySelector('#camera-reader video');
    if (videoElem && html5QrCodeScanner) {
        videoElem.style.transition = 'transform 0.2s ease';
        videoElem.style.transformOrigin = 'center center';
        videoElem.style.transform = `scale(${_currentManualZoom})`;
    }

    // 3. Adjust digital canvas crop bounds immediately for native canvas scanner
    if (_scanVideo && _scanVideo.videoWidth > 0) {
        const vw = _scanVideo.videoWidth;
        const vh = _scanVideo.videoHeight;
        const cropW = vw / _currentManualZoom;
        const cropH = vh / _currentManualZoom;
        _targetRect = {
            x: (vw - cropW) / 2,
            y: (vh - cropH) / 2,
            w: cropW,
            h: cropH
        };
    }
}

function _handleScanResult(code) {
    const now = Date.now();
    if (code === lastScannedCode && (now - lastScanTime) < 1500) return;
    lastScannedCode = code;
    lastScanTime = now;

    // Visual alignment highlight: flash green reticle
    const box = document.getElementById('_scanBox');
    if (box) {
        box.style.borderColor = '#22c55e';
        box.style.boxShadow = '0 0 15px rgba(34, 197, 94, 0.9)';
        setTimeout(() => {
            if (box) {
                box.style.borderColor = 'rgba(74,222,128,0.9)';
                box.style.boxShadow = '0 0 0 9999px rgba(0,0,0,0.38)';
            }
        }, 600);
    }

    playBeep();
    showToast(`کیمرہ سے اسکین ہوا: ${code}`, "success");
    handleBarcodeInput(code);

    const continuousCheck = document.getElementById('cameraContinuousScan');
    if (continuousCheck && !continuousCheck.checked) {
        stopCameraScanner();
        const modal = bootstrap.Modal.getInstance(document.getElementById('cameraScannerModal'));
        if (modal) modal.hide();
    }
}

// Smooth linear interpolation between two crop rectangles
function _lerpRect(cur, tgt, t) {
    if (!cur) return tgt;
    return {
        x: cur.x + (tgt.x - cur.x) * t,
        y: cur.y + (tgt.y - cur.y) * t,
        w: cur.w + (tgt.w - cur.w) * t,
        h: cur.h + (tgt.h - cur.h) * t
    };
}

function _startNativeScanner(readerEl) {
    readerEl.innerHTML = '';
    readerEl.style.position = 'relative';

    // Hidden video element
    const video = document.createElement('video');
    video.setAttribute('playsinline', '');
    video.setAttribute('muted', '');
    video.style.cssText = 'position:absolute;opacity:0;pointer-events:none;width:1px;height:1px;';
    readerEl.appendChild(video);

    // Visible canvas
    const canvas = document.createElement('canvas');
    canvas.style.cssText = 'width:100%;height:100%;border-radius:8px;display:block;background:#0f172a;cursor:pointer;';
    canvas.title = "ڈبل کلک یا ٹیپ سے زوم ان / زوم آؤٹ کریں (Double-click/tap to zoom)";
    readerEl.appendChild(canvas);

    // Double-click or tap to toggle zoom
    canvas.addEventListener('dblclick', () => {
        if (_currentManualZoom > 1.2) {
            resetScannerZoom();
        } else {
            setScannerZoom(2.0);
        }
    });

    // Targeting reticle overlay with animated scan line
    const overlay = document.createElement('div');
    overlay.style.cssText = 'position:absolute;inset:0;pointer-events:none;';
    overlay.innerHTML = `
      <div style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;">
        <div id="_scanBox" style="width:78%;height:50%;border:2px solid rgba(74,222,128,0.9);border-radius:8px;
             box-shadow:0 0 0 9999px rgba(0,0,0,0.38);position:relative;transition:border-color 0.2s, box-shadow 0.2s;">
          <div style="position:absolute;top:-2px;left:-2px;width:22px;height:22px;border-top:3px solid #4ade80;border-left:3px solid #4ade80;border-radius:3px 0 0 0;"></div>
          <div style="position:absolute;top:-2px;right:-2px;width:22px;height:22px;border-top:3px solid #4ade80;border-right:3px solid #4ade80;border-radius:0 3px 0 0;"></div>
          <div style="position:absolute;bottom:-2px;left:-2px;width:22px;height:22px;border-bottom:3px solid #4ade80;border-left:3px solid #4ade80;border-radius:0 0 0 3px;"></div>
          <div style="position:absolute;bottom:-2px;right:-2px;width:22px;height:22px;border-bottom:3px solid #4ade80;border-right:3px solid #4ade80;border-radius:0 0 3px 0;"></div>
          <div style="position:absolute;top:0;left:0;width:100%;height:2px;background:linear-gradient(to right,transparent,#4ade80,transparent);animation:_kScanline 1.6s linear infinite;"></div>
        </div>
        <div style="position:absolute;bottom:10px;left:0;right:0;text-align:center;color:#e2e8f0;font-size:0.75rem;text-shadow:0 1px 3px #000;">
          خودکار الائن اور زوم فعال ہے | ڈبل ٹیپ سے زوم تبدیل کریں
        </div>
      </div>`;
    readerEl.appendChild(overlay);

    if (!document.getElementById('_kScanlineCSS')) {
        const st = document.createElement('style');
        st.id = '_kScanlineCSS';
        st.textContent = '@keyframes _kScanline{0%{top:0}100%{top:calc(100% - 2px)}}';
        document.head.appendChild(st);
    }

    _scanVideo = video;
    _scanCanvas = canvas;
    _scanCtx = canvas.getContext('2d');
    _barcodeDetector = new BarcodeDetector({
        formats: ['ean_13','ean_8','upc_a','upc_e','code_128','code_39','qr_code','itf','codabar']
    });

    navigator.mediaDevices.getUserMedia({
        video: {
            facingMode: 'environment',
            width: { ideal: 1920 },
            height: { ideal: 1080 }
        }
    }).then(stream => {
        _scanStream = stream;
        const tracks = stream.getVideoTracks();
        if (tracks.length > 0) {
            _zoomTrack = tracks[0];
            // Read hardware zoom capabilities if present
            if (typeof _zoomTrack.getCapabilities === 'function') {
                const caps = _zoomTrack.getCapabilities();
                if (caps.zoom) {
                    _minZoom = caps.zoom.min || 1;
                    _maxZoom = caps.zoom.max || 4;
                }
            }
        }

        video.srcObject = stream;
        video.play();
        video.addEventListener('loadedmetadata', () => {
            canvas.width  = readerEl.clientWidth  || 400;
            canvas.height = readerEl.clientHeight || 280;
            _zoomRect   = { x: 0, y: 0, w: video.videoWidth, h: video.videoHeight };
            _targetRect = { ..._zoomRect };
            _nativeScanLoop();
        });
    }).catch(err => {
        const errEl = document.getElementById('camera-error');
        if (errEl) {
            errEl.innerHTML = `<i class="bi bi-exclamation-triangle me-1"></i> کیمرہ آن نہیں ہو سکا: ${err}. براہ کرم براؤزر کیمرہ کی اجازت چیک کریں۔`;
            errEl.style.display = 'block';
        }
    });
}

function _nativeScanLoop() {
    if (!_scanVideo || _scanVideo.readyState < 2) {
        _scanAnimFrame = requestAnimationFrame(_nativeScanLoop);
        return;
    }

    const vw = _scanVideo.videoWidth;
    const vh = _scanVideo.videoHeight;
    const cw = _scanCanvas.width;
    const ch = _scanCanvas.height;

    // Apply manual base zoom if user zoomed in/out
    let baseW = vw / _currentManualZoom;
    let baseH = vh / _currentManualZoom;
    let baseX = (vw - baseW) / 2;
    let baseY = (vh - baseH) / 2;

    if (!_targetRect) {
        _targetRect = { x: baseX, y: baseY, w: baseW, h: baseH };
    }

    // Smooth ease toward target
    _zoomRect = _lerpRect(_zoomRect, _targetRect, 0.10);

    // Draw frame onto canvas
    _scanCtx.drawImage(_scanVideo, _zoomRect.x, _zoomRect.y, _zoomRect.w, _zoomRect.h, 0, 0, cw, ch);

    // Barcode detection on video source
    _barcodeDetector.detect(_scanVideo).then(codes => {
        if (!codes.length) {
            // Keep user manual zoom base rect
            _targetRect = { x: baseX, y: baseY, w: baseW, h: baseH };
            return;
        }

        const bc = codes[0];
        _barcodeFoundTime = Date.now();
        _handleScanResult(bc.rawValue);

        // Auto-align: Center and auto-zoom directly onto barcode bounding box
        const bb = bc.boundingBox;
        const padX = bb.width  * 0.5;
        const padY = bb.height * 0.5;
        let nx = Math.max(0, bb.left - padX);
        let ny = Math.max(0, bb.top  - padY);
        let nw = Math.min(vw - nx, bb.width  + padX * 2);
        let nh = Math.min(vh - ny, bb.height + padY * 2);

        // Maintain aspect ratio matching canvas
        const aspect = cw / ch;
        if (nw / nh > aspect) {
            nh = nw / aspect;
        } else {
            nw = nh * aspect;
        }

        const minW = vw * 0.20;
        const minH = vh * 0.20;
        nw = Math.max(nw, minW);
        nh = Math.max(nh, minH);
        nx = Math.max(0, Math.min(vw - nw, (bb.left + bb.width / 2) - nw / 2));
        ny = Math.max(0, Math.min(vh - nh, (bb.top  + bb.height / 2) - nh / 2));

        _targetRect = { x: nx, y: ny, w: nw, h: nh };
    }).catch(() => {});

    _scanAnimFrame = requestAnimationFrame(_nativeScanLoop);
}

function startCameraScanner() {
    const readerEl = document.getElementById('camera-reader');
    if (!readerEl) return;

    stopCameraScanner();
    const errEl = document.getElementById('camera-error');
    if (errEl) errEl.style.display = 'none';

    // 1. Native BarcodeDetector (Chrome 83+, Edge, Android WebView) with real-time dynamic zoom & align
    if ('BarcodeDetector' in window) {
        _startNativeScanner(readerEl);
        return;
    }

    // 2. Fallback: html5-qrcode library
    if (typeof Html5Qrcode === "undefined") {
        if (errEl) {
            errEl.innerText = "Camera scanner library is loading. Please refresh or check connection.";
            errEl.style.display = 'block';
        }
        return;
    }

    html5QrCodeScanner = new Html5Qrcode("camera-reader");
    const rw = readerEl.clientWidth || 320;
    const boxW = Math.round(Math.min(rw * 0.82, 300));

    html5QrCodeScanner.start(
        { facingMode: "environment" },
        {
            fps: 15,
            qrbox: { width: boxW, height: Math.round(boxW * 0.55) },
            aspectRatio: 1.777778,
            videoConstraints: {
                facingMode: "environment",
                width: { ideal: 1280 },
                height: { ideal: 720 },
                advanced: [{ focusMode: "continuous" }]
            }
        },
        (decodedText) => _handleScanResult(decodedText),
        (_err) => {}
    ).then(() => {
        try {
            const caps = html5QrCodeScanner.getRunningTrackCameraCapabilities();
            if (caps && typeof caps.zoomFeature === 'function') {
                const zf = caps.zoomFeature();
                if (zf && zf.isSupported()) {
                    zf.apply(Math.min(zf.min() * 1.5, zf.max()));
                }
            }
        } catch (_) {}
    }).catch(err => {
        if (errEl) {
            errEl.innerHTML = `<i class="bi bi-exclamation-triangle me-1"></i> کیمرہ آن نہیں ہو سکا: ${err}. براہ کرم براؤزر کیمرہ کی اجازت چیک کریں۔`;
            errEl.style.display = 'block';
        }
    });
}

function stopCameraScanner() {
    // Stop native scanner loop
    if (_scanAnimFrame) {
        cancelAnimationFrame(_scanAnimFrame);
        _scanAnimFrame = null;
    }
    if (_scanStream) {
        _scanStream.getTracks().forEach(t => t.stop());
        _scanStream = null;
    }
    _zoomTrack = null;
    _scanVideo = null;
    _scanCanvas = null;
    _scanCtx = null;
    _barcodeDetector = null;
    _zoomRect = null;
    _targetRect = null;
    _currentManualZoom = 1.0;

    // Stop html5-qrcode fallback
    if (html5QrCodeScanner) {
        html5QrCodeScanner.stop().then(() => {
            html5QrCodeScanner.clear();
            html5QrCodeScanner = null;
        }).catch(() => {
            html5QrCodeScanner = null;
        });
    }
}
