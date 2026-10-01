;( function ( $, window, document, undefined ) {

    class SibookingBundle {

        constructor(bundle,bundle_data) {
            this.bundle = bundle;
            this.bundle_data = bundle_data;
            this.init();
            this.$qty       = false;
            this.qty_synced = false;
            var self = this;
        }

        init = () => {
            $(this.bundle_data).on('woocommerce-product-bundle-initialized',this.updateInventory);
            $(this.bundle_data).on('woocommerce-product-bundle-update',this.updateInventory);
            // this.composite.actions.add_action('component_selection_changed',this.updateInventory, 100, this);
            // this.composite.actions.add_action('component_quantity_changed',this.updateInventory, 100, this);
        }

        updateInventory = () => {
            let config = this.bundle.api.get_bundle_configuration();
            let dataSend = {};
            dataSend.composite = config;
            dataSend.action = 'sibooking_calendar';
            dataSend.compositeid = this.bundle.bundle_id;
            // if config composite quantity is not set return
            if (typeof config !== 'object') {
                return;
            }
            for (const [key, product] of Object.entries(config)) {
                if (typeof product.quantity === 'undefined' || product.quantity === null) {
                    return;
                }
            }
            $("#sibooking-calendar").LoadingOverlay("show");
            // the calendar's nonce (review Q10); a page a cache kept too long renews it once
            const send = (retry) => {
                dataSend.nonce = sibooking.data.nonce;
                $.ajax({ url: sibooking.data.ajaxurl, type: "POST", data: dataSend }).done(response => {
                    if (response && response.success) {
                        window.sibooking.data = response.data;
                        // the calendar boots on window load, which can come after this reply
                        if (window.SibookingCalendar) {
                            SibookingCalendar.updateDisabledDatesAll();
                            SibookingCalendar.onCloseEnd();
                        }
                    }
                    $("#sibooking-calendar").LoadingOverlay("hide");
                }).fail(xhr => {
                    if (retry && window.sibAjax && window.sibAjax.isNonceFailure(xhr)) {
                        window.sibAjax.renewNonce().then(() => send(false), () => $("#sibooking-calendar").LoadingOverlay("hide"));
                        return;
                    }
                    $("#sibooking-calendar").LoadingOverlay("hide"); // JS-01: never stuck
                });
            };
            send(true);
        }

        // this.add_hooks = function() {
        //
        //     // Keep bundle quantities in sync: Top quantity changed.
        //     if ( self.$qty ) {
        //         self.$qty.on( 'input change', function() {
        //
        //             if ( ! self.qty_synced ) {
        //                 self.qty_synced = true;
        //                 bundle.$bundle_quantity.val( self.$qty.val() ).change();
        //                 self.qty_synced = false;
        //             }
        //         } );
        //     }
        //
        //     // Keep bundle quantities in sync: Bottom quantity changed.
        //     bundle.$bundle_quantity.on( 'input change', function() {
        //         self.$qty.val( bundle.$bundle_quantity.val() ).change();
        //     } );
        // };

    }


            $bundle_data = $( '.bundle_form .bundle_data' );

            if ( $bundle_data.length > 0 ) {
                $bundle_data.on( 'woocommerce-product-bundle-initializing', function( event, bundle ) {
                    window.siBookingBundle = new SibookingBundle(bundle,$bundle_data);
                } );
            }

} )( jQuery, window, document );
