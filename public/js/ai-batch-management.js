document.addEventListener('DOMContentLoaded', function () {
    const selectAll = document.getElementById('aiBatchManageSelectAll');
    const count = document.getElementById('aiBatchManageCount');
    const help = document.getElementById('aiBatchManageHelp');
    const reviewForm = document.getElementById('aiBatchReviewSelectedForm');
    const deleteForm = document.getElementById('aiBatchDeleteSelectedForm');
    const reviewButton = document.getElementById('aiBatchReviewSelected');
    const deleteButton = document.getElementById('aiBatchDeleteSelected');

    if (!selectAll || !reviewForm || !deleteForm) return;

    const defaultHelp = help ? help.textContent.trim() : '';
    const checkboxes = function () {
        return Array.from(document.querySelectorAll('.ai-batch-manage-checkbox'));
    };
    const selected = function () {
        return checkboxes().filter(function (checkbox) {
            return checkbox.checked && !checkbox.disabled;
        });
    };

    function sync() {
        const available = checkboxes().filter(function (checkbox) { return !checkbox.disabled; });
        const current = selected();
        const allReviewable = current.every(function (checkbox) {
            return checkbox.dataset.reviewable === '1';
        });

        count.textContent = current.length + (current.length === 1 ? ' seleccionado' : ' seleccionados');
        selectAll.disabled = available.length === 0;
        selectAll.checked = available.length > 0 && current.length === available.length;
        selectAll.indeterminate = current.length > 0 && current.length < available.length;
        reviewButton.disabled = current.length === 0 || !allReviewable;
        deleteButton.disabled = current.length === 0;

        if (help) {
            help.textContent = current.length > 0 && !allReviewable
                ? 'La selección incluye SKU inexistente u omitido. Podés eliminarlo del lote, pero no revisarlo con IA.'
                : defaultHelp;
        }
    }

    function appendSelection(form) {
        form.querySelectorAll('[data-ai-batch-generated]').forEach(function (input) { input.remove(); });
        selected().forEach(function (checkbox) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'item_ids[]';
            input.value = checkbox.value;
            input.dataset.aiBatchGenerated = '1';
            form.appendChild(input);
        });
    }

    selectAll.addEventListener('change', function () {
        checkboxes().forEach(function (checkbox) {
            if (!checkbox.disabled) checkbox.checked = selectAll.checked;
        });
        sync();
    });

    checkboxes().forEach(function (checkbox) {
        checkbox.addEventListener('change', sync);
    });

    reviewForm.addEventListener('submit', function (event) {
        if (reviewButton.disabled || !window.confirm('¿Volver a revisar con IA solamente los productos seleccionados?')) {
            event.preventDefault();
            return;
        }
        appendSelection(reviewForm);
        reviewButton.disabled = true;
    });

    deleteForm.addEventListener('submit', function (event) {
        if (deleteButton.disabled || !window.confirm('¿Eliminar los productos seleccionados del lote? Los productos seguirán existiendo en el catálogo.')) {
            event.preventDefault();
            return;
        }
        appendSelection(deleteForm);
        deleteButton.disabled = true;
    });

    window.saxAiBatchManagementSync = sync;
    sync();
});
