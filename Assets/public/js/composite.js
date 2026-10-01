;( function ( $, window, document, undefined ) {


    class SibookingComposite {

        constructor(composite) {
            this.composite = composite;
            this.init();
        }

        init = () => {
            console.log('init');
                    this.composite.actions.add_action('composite_initialized',this.updateInventory, 100, this);
                    this.composite.actions.add_action('component_selection_changed',this.updateInventory, 100, this);
                    this.composite.actions.add_action('component_quantity_changed',this.updateInventory, 100, this);
        }

        updateInventory() {
            // if no sibooking or is null return
            if (typeof sibooking === 'undefined' || sibooking === null) {
                return;
            }
            $("#sibooking-calendar").LoadingOverlay("show");
            let config = this.composite.api.get_composite_configuration();
            let dataSend = {};
            dataSend.composite = config;
            dataSend.action = 'sibooking_calendar';
            dataSend.compositeid = this.composite.composite_id;
            if ($.ajaxq.isRunning("sibookingCompositeUpdate")) {
                $.ajaxq.abort("sibookingCompositeUpdate")
            }
            // the calendar's nonce (review Q10); a page a cache kept too long renews it once
            const send = (retry) => {
                dataSend.nonce = sibooking.data.nonce;
                $.ajaxq('sibookingCompositeUpdate', { url: sibooking.data.ajaxurl, type: "POST", data: dataSend }).done(response => {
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
                    if (xhr && xhr.statusText === 'abort') return; // a newer selection replaced it
                    if (retry && window.sibAjax && window.sibAjax.isNonceFailure(xhr)) {
                        window.sibAjax.renewNonce().then(() => send(false), () => $("#sibooking-calendar").LoadingOverlay("hide"));
                        return;
                    }
                    $("#sibooking-calendar").LoadingOverlay("hide"); // JS-01: never stuck
                });
            };
            send(true);
        }

    }

    $( '.composite_data' )
        .on( 'wc-composite-initializing', function( event, composite ) {
            console.log('initialized');
            window.siBookingComposite = new SibookingComposite(composite);
        });

} ) ( jQuery, window, document );
