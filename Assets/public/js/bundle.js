/**
 * A bundle rental (WooCommerce Product Bundles): the calendar is the bundled items'
 * (sibooking-selection.js does the work, see its header). This tells it what is chosen:
 *
 *   - the parts: each bundled item with a quantity of at least 1 (a variable item: its
 *     chosen variation); an optional item left unticked has quantity 0 and is not counted;
 *   - what is still to choose: a variable item with a quantity and no variation yet.
 */
;( function ( $, window, document, undefined ) {

    class SibookingBundle {

        constructor(bundle,bundle_data) {
            this.bundle = bundle;
            this.bundle_data = bundle_data;
            this.selection = null;
            this.init();
        }

        init = () => {
            $(this.bundle_data).on('woocommerce-product-bundle-initialized',this.updateInventory);
            $(this.bundle_data).on('woocommerce-product-bundle-update',this.updateInventory);
        }

        items() {
            var items = this.bundle.bundled_items || {};
            return Object.keys(items).map(function (k) { return items[k]; });
        }

        source() {
            var self = this, bundle = this.bundle;
            var qtyOf = function (item) {
                var q = bundle.price_data && bundle.price_data.quantities ? bundle.price_data.quantities[item.bundled_item_id] : undefined;
                return q === undefined || q === null ? null : (parseInt(q, 10) || 0);
            };
            return {
                id: bundle.bundle_id,
                parts: function () {
                    var out = [];
                    self.items().forEach(function (item) {
                        var qty = qtyOf(item);
                        if (!(qty > 0)) return;
                        var variation = parseInt(item.get_variation_id(), 10);
                        out.push({
                            product_id: parseInt(item.get_product_id(), 10),
                            variation_id: variation > 0 ? variation : 0,
                            quantity: qty,
                            title: item.get_title(true) || item.get_product_title(true)
                        });
                    });
                    return out;
                },
                pending: function () {
                    var out = [];
                    self.items().forEach(function (item) {
                        var qty = qtyOf(item);
                        // the bundle has not counted this item yet
                        if (qty === null) { out.push(item.get_title(true) || item.get_product_title(true)); return; }
                        if (qty > 0 && item.is_variable_product_type() && !(parseInt(item.get_variation_id(), 10) > 0)) {
                            out.push(item.get_title(true) || item.get_product_title(true));
                        }
                    });
                    return out;
                },
                $quantity: function () {
                    return bundle.$bundle_quantity && bundle.$bundle_quantity.length ? bundle.$bundle_quantity.first() : $(self.bundle_data).find('.bundle_button input.qty').first();
                }
            };
        }

        updateInventory = () => {
            // only a bundle rental's page prints the calendar's data; anywhere else there is
            // no calendar to update (1.0.13: a bundle that is not a rental threw
            // "sibooking is not defined" here and stopped the bundle's own script)
            if (!window.sibooking || !window.sibooking.data || !window.sibooking.data.ajaxurl) {
                return;
            }
            var self = this;
            var go = function () {
                if (!window.SibookingSelection) return;
                if (!self.selection) self.selection = new window.SibookingSelection('bundle', self.source());
                self.selection.update();
            };
            if (window.SibookingSelection) { go(); } else { $(go); }
        }

    }


            const $bundle_data = $( '.bundle_form .bundle_data' );

            if ( $bundle_data.length > 0 ) {
                $bundle_data.on( 'woocommerce-product-bundle-initializing', function( event, bundle ) {
                    window.siBookingBundle = new SibookingBundle(bundle,$bundle_data);
                } );
            }

} )( jQuery, window, document );
