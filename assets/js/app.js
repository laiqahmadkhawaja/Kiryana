// assets/js/app.js - Global App Helpers
document.addEventListener("DOMContentLoaded", function () {
    // Auto dismiss alerts after 4 seconds
    setTimeout(function () {
        const alerts = document.querySelectorAll('.alert-dismissible');
        alerts.forEach(function (alert) {
            const bsAlert = bootstrap.Alert.getOrCreateInstance(alert);
            bsAlert.close();
        });
    }, 4000);

    // Initialize searchable select boxes & disable browser autofill suggestions
    initSearchableSelects(document);
    disableBrowserAutofill(document);

    // Watch for dynamically added select boxes & inputs (e.g. purchase rows, modals)
    const observer = new MutationObserver(function (mutations) {
        mutations.forEach(function (mutation) {
            mutation.addedNodes.forEach(function (node) {
                if (node.nodeType === 1) {
                    if (node.matches && node.matches('select.form-select')) {
                        initSearchableSelect(node);
                    } else if (node.querySelectorAll) {
                        initSearchableSelects(node);
                    }
                    disableBrowserAutofill(node);
                }
            });
        });
    });
    observer.observe(document.body, { childList: true, subtree: true });

    // Auto-focus first visible field on page load (if nothing is focused yet)
    setTimeout(function () {
        const active = document.activeElement;
        if (!active || active === document.body || active === document.documentElement) {
            const root = document.querySelector('.main-content') || document.body;
            focusFirstField(root, true);
        }
    }, 80);
});

// Global auto-focus on first visible field whenever any Bootstrap modal opens
document.addEventListener('shown.bs.modal', function (e) {
    if (e.target) {
        disableBrowserAutofill(e.target);
        focusFirstField(e.target, false);
    }
});

// Auto-select full value in numeric/rate/qty/amount inputs on focus or click so user can type immediately
document.addEventListener('focusin', function (e) {
    const el = e.target;
    if (el && el.tagName === 'INPUT' && !el.readOnly && !el.disabled &&
        (el.type === 'number' || el.classList.contains('qty-input') || el.classList.contains('amount-input'))) {
        el.dataset.selectOnMouseUp = '1';
        setTimeout(function () {
            try { el.select(); } catch (err) {}
        }, 0);
    }
});

document.addEventListener('mouseup', function (e) {
    const el = e.target;
    if (el && el.tagName === 'INPUT' && el.dataset && el.dataset.selectOnMouseUp === '1') {
        delete el.dataset.selectOnMouseUp;
        e.preventDefault();
        try { el.select(); } catch (err) {}
    }
});

// Disable Chrome/Edge "Saved info" & personal-info autofill popups on all forms/inputs
function disableBrowserAutofill(root) {
    const scope = root || document;
    if (scope.tagName === 'FORM') {
        scope.setAttribute('autocomplete', 'off');
    }
    if (scope.querySelectorAll) {
        scope.querySelectorAll('form').forEach(function (f) {
            f.setAttribute('autocomplete', 'off');
        });
        scope.querySelectorAll('input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"]):not([type="file"]):not([type="password"]), textarea').forEach(function (el) {
            el.setAttribute('autocomplete', 'one-time-code');
            el.setAttribute('data-lpignore', 'true');
            el.setAttribute('data-form-type', 'other');
        });
    }
}

function focusFirstField(container, preventScroll = false) {
    if (!container) return;

    const isVisible = (el) => {
        if (!el || el.disabled || el.readOnly) return false;
        if (el.offsetParent === null && getComputedStyle(el).position !== 'fixed') return false;
        return true;
    };

    // 1. Prefer explicit [autofocus] inside container
    const explicit = container.querySelector('[autofocus]');
    if (explicit && isVisible(explicit)) {
        if (explicit.tomselect) {
            explicit.tomselect.focus();
        } else {
            explicit.focus({ preventScroll: preventScroll });
            if (explicit.select && (explicit.type === 'number' || explicit.type === 'text' || explicit.type === 'search')) {
                try { explicit.select(); } catch (err) {}
            }
        }
        return;
    }

    // 2. Otherwise pick the first visible input/textarea/select
    const selector = [
        'input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"]):not([type="file"]):not([type="submit"]):not([type="button"]):not([disabled]):not([readonly])',
        'textarea:not([disabled]):not([readonly])',
        'select:not([disabled])'
    ].join(', ');

    const candidates = container.querySelectorAll(selector);
    for (let i = 0; i < candidates.length; i++) {
        const el = candidates[i];
        // Skip TomSelect's internal hidden original <select> and focus its control_input instead
        if (el.tagName === 'SELECT' && el.tomselect) {
            if (el.tomselect.control && el.tomselect.control.offsetParent !== null) {
                el.tomselect.focus();
                return;
            }
            continue;
        }
        if (isVisible(el)) {
            el.focus({ preventScroll: preventScroll });
            if (!preventScroll && el.select && (el.type === 'number' || el.type === 'text' || el.type === 'search')) {
                try { el.select(); } catch (err) {}
            }
            return;
        }
    }
}

function shouldMakeSearchable(selectEl) {
    if (!selectEl || selectEl.tomselect) return false;
    if (selectEl.dataset.searchable === 'false' || selectEl.multiple) return false;
    if (selectEl.dataset.searchable === 'true') return true;
    return selectEl.options.length >= 5;
}

function initSearchableSelect(selectEl) {
    if (typeof TomSelect === 'undefined' || !shouldMakeSearchable(selectEl)) return;

    const isSmall = selectEl.classList.contains('form-select-sm');
    const isLarge = selectEl.classList.contains('form-select-lg');

    const ts = new TomSelect(selectEl, {
        create: false,
        allowEmptyOption: true,
        maxOptions: 500,
        dropdownParent: 'body',
        controlInput: '<input>',
        sortField: [],
        onChange: function () {
            // Ensure native inline onchange handlers receive updated selectedIndex
            selectEl.dispatchEvent(new Event('change', { bubbles: false }));
        }
    });

    if (isSmall) ts.wrapper.classList.add('ts-sm');
    if (isLarge) ts.wrapper.classList.add('ts-lg');

    // Prevent dropdown from inheriting narrow table cell width or overflowing viewport bottom
    ts.on('dropdown_open', function (dropdown) {
        const rect = ts.control.getBoundingClientRect();
        dropdown.style.minWidth = Math.max(rect.width, 220) + 'px';
        if (document.body.getAttribute('dir') === 'rtl') {
            dropdown.setAttribute('dir', 'rtl');
        }
        const content = dropdown.querySelector('.ts-dropdown-content');
        if (content) {
            const spaceBelow = window.innerHeight - rect.bottom - 12;
            const maxH = Math.max(120, Math.min(220, spaceBelow));
            content.style.setProperty('max-height', maxH + 'px', 'important');
            content.style.setProperty('overflow-y', 'auto', 'important');
            if (!content.dataset.scrollBound) {
                content.dataset.scrollBound = '1';
                content.addEventListener('wheel', function (ev) { ev.stopPropagation(); }, { passive: true });
                content.addEventListener('touchmove', function (ev) { ev.stopPropagation(); }, { passive: true });
            }
        }
    });
}

function initSearchableSelects(root) {
    const selects = (root || document).querySelectorAll('select.form-select');
    selects.forEach(initSearchableSelect);
}

function syncSearchableSelect(selectEl, newValue) {
    if (!selectEl) return;
    if (selectEl.tomselect) {
        selectEl.tomselect.sync();
        if (typeof newValue !== 'undefined') {
            selectEl.tomselect.setValue(String(newValue), true);
        }
    } else if (typeof newValue !== 'undefined') {
        selectEl.value = newValue;
    }
}

// Toast notification function
function showToast(message, type = 'success') {
    let container = document.getElementById('toast-container');
    if (!container) {
        container = document.createElement('div');
        container.id = 'toast-container';
        container.className = 'toast-container position-fixed bottom-0 end-0 p-3';
        container.style.zIndex = '9999';
        document.body.appendChild(container);
    }

    const toastEl = document.createElement('div');
    toastEl.className = `toast align-items-center text-white bg-${type === 'error' ? 'danger' : type} border-0 show`;
    toastEl.role = 'alert';
    toastEl.innerHTML = `
        <div class="d-flex">
            <div class="toast-body font-weight-medium">${message}</div>
            <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button>
        </div>
    `;
    container.appendChild(toastEl);

    setTimeout(() => {
        toastEl.remove();
    }, 3500);
}
