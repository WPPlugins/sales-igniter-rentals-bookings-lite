(function( $) {
    'use strict';

    const {__, _x, _n, sprintf} = wp.i18n;

    /**
     * After an item (or a tax) is added in the order screen, save the order items so that the rental date meta
     * shows to the admin.
     *
     * The save waits until WooCommerce's own add request has finished: started straight away, it ran at the same
     * time as the add and could save a half-written line (a bundle container line ended with quantity 0 and total 0,
     * so the order was under-charged).
     */
    const ADD_REQUEST = /(?:^|&)action=woocommerce_add_order_(?:item|tax)(?:&|$)/;
    let savePending = false;

    document.addEventListener('DOMContentLoaded', function() {
        $(document).on('click', '#btn-ok', () => {
            savePending = true;
        });

        $(document).on('ajaxComplete', (event, xhr, settings) => {
            if (!savePending) {
                return;
            }
            const data = settings && typeof settings.data === 'string' ? settings.data : '';
            if (!ADD_REQUEST.test(data)) {
                return;
            }
            savePending = false;
            // WooCommerce shows its own error when the add failed: nothing new to save then
            if (xhr && xhr.responseJSON && xhr.responseJSON.success) {
                $('button.save-action').trigger('click');
            }
        });
    });

})(jQuery);
