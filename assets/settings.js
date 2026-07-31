/* Alba Display Settings - Admin JS */
(function ($) {
    'use strict';

    // ── Drag & Drop via SortableJS ─────────────────────────────────────────
    var sortableEl = document.getElementById('alba-sortable-sections');
    if (sortableEl && typeof Sortable !== 'undefined') {
        var sortable = Sortable.create(sortableEl, {
            handle: '.alba-sort-handle',
            animation: 180,
            ghostClass: 'alba-sort-ghost',
            chosenClass: 'alba-sort-chosen',
            dragClass: 'alba-sort-drag',
            easing: 'cubic-bezier(0.25, 1, 0.5, 1)',
            onEnd: function () {
                updateOrderInput();
                updateBadgeNumbers();
            }
        });
    }

    function updateOrderInput() {
        var items = document.querySelectorAll('#alba-sortable-sections .alba-sortable-item');
        var keys = [];
        items.forEach(function (el) { keys.push(el.getAttribute('data-key')); });
        var input = document.getElementById('alba-section-order-input');
        if (input) input.value = keys.join(',');
    }

    function updateBadgeNumbers() {
        var items = document.querySelectorAll('#alba-sortable-sections .alba-sortable-item');
        items.forEach(function (el, idx) {
            var badge = el.querySelector('.alba-sort-badge');
            if (badge) badge.textContent = idx + 1;
        });
    }

    // ── Layout Picker ──────────────────────────────────────────────────────
    $(document).on('change', 'input[name="alba_mg_layout"]', function () {
        $('.alba-layout-option').removeClass('active');
        $(this).closest('.alba-layout-option').addClass('active');
    });

    // ── Feature Toggle visual feedback ───────────────────────────────────
    $(document).on('change', '.alba-feature-row .alba-toggle input[type="checkbox"]', function () {
        var $row = $(this).closest('.alba-feature-row');
        if ($(this).is(':checked')) {
            $row.removeClass('alba-feature-disabled');
        } else {
            $row.addClass('alba-feature-disabled');
        }
    });

    // Init disabled states on load
    $('.alba-feature-row .alba-toggle input[type="checkbox"]').each(function () {
        if (!$(this).is(':checked')) {
            $(this).closest('.alba-feature-row').addClass('alba-feature-disabled');
        }
    });

})(jQuery);
