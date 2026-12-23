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

    // Initialize searchable select boxes
    initSearchableSelects(document);

    // Watch for dynamically added select boxes (e.g. purchase rows, modals)
    const observer = new MutationObserver(function (mutations) {
        mutations.forEach(function (mutation) {
            mutation.addedNodes.forEach(function (node) {
                if (node.nodeType === 1) {
                    if (node.matches && node.matches('select.form-select')) {
                        initSearchableSelect(node);
                    } else if (node.querySelectorAll) {
                        initSearchableSelects(node);
                    }
                }
            });
        });
    });
    observer.observe(document.body, { childList: true, subtree: true });
});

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

    // Prevent dropdown from inheriting narrow table cell width when attached to body
    ts.on('dropdown_open', function (dropdown) {
        const rect = ts.control.getBoundingClientRect();
        dropdown.style.minWidth = Math.max(rect.width, 220) + 'px';
        if (document.body.getAttribute('dir') === 'rtl') {
            dropdown.setAttribute('dir', 'rtl');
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
