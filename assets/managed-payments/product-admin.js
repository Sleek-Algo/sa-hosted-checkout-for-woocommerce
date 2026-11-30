(function ($) {
    'use strict';

    function sync(section) {
        var $section = $(section);
        var variation = $section.attr('data-mp-variation') === 'yes';
        var mode = variation ? $section.find('.sahcfwc-mp-mode').val() : ($section.find('.sahcfwc-mp-enabled').prop('checked') ? 'enabled' : 'disabled');
        var active = variation ? mode === 'override' : mode === 'enabled';
        $section.find('.sahcfwc-mp-details').prop('hidden', !active);
        $section.find('.sahcfwc-mp-inherit').prop('hidden', mode !== 'inherit');

        var productType = variation ? 'variation' : ($('#product-type').val() || $section.attr('data-mp-product-type'));
        var $virtual = variation ? $section.closest('.woocommerce_variation').find('input.variable_is_virtual') : $('#_virtual');
        if ($virtual.length || productType === 'variable') {
            var virtualProduct = productType === 'variable' || $virtual.prop('checked');
            $section.find('.sahcfwc-mp-virtual-warning').prop('hidden', !!virtualProduct);
        }
        // Hiding never clears values, removes field names or disables inputs.
        // Server-side presence markers and nonce/capability checks own all saves.
    }

    function refresh() {
        $('.sahcfwc-mp-admin').each(function () { sync(this); });
    }

    $(refresh);
    $(document).on('change', '.sahcfwc-mp-mode, .sahcfwc-mp-enabled', function () {
        sync($(this).closest('.sahcfwc-mp-admin'));
    });
    $(document).on('change', '#_virtual, input.variable_is_virtual, #product-type', refresh);
    $(document.body).on('woocommerce_variations_loaded woocommerce_variations_added', refresh);
}(jQuery));
