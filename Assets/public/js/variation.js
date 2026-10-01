;( function ( $, window, document, undefined ) {

    class SibookingVariation {

        constructor() {
            this.init();
        }

        init = () => {
            console.log('init');
            $( 'input.variation_id' ).change(()=>{
                if($( 'input.variation_id' ).val() != ''){
                    this.updateInventory();
                }
            });
        }

        updateInventory = () => {
            if ( typeof sibooking === 'undefined' || typeof sibooking.data === 'undefined' ) {
                console.warn('SiBooking: sibooking.data is not defined. Skipping inventory update.');
                return;
            }
            $("#sibooking-calendar").LoadingOverlay("show");
            let dataSend = {};
            dataSend.action = 'sibooking_calendar';
            dataSend.variationid = $( 'input.variation_id' ).val();
            // the calendar's nonce (review Q10); a page a cache kept too long renews it once
            const send = (retry) => {
                dataSend.nonce = sibooking.data.nonce;
                $.ajax({ url: sibooking.data.ajaxurl, type: "POST", data: dataSend }).done(response => {
                    if (!response || !response.success) {
                        $("#sibooking-calendar").LoadingOverlay("hide");
                        return;
                    }
                    window.sibooking.data = response.data;
                    SibookingCalendar.updateDisabledDatesAll();
                    SibookingCalendar.onCloseEnd();
                    $("#sibooking-calendar").LoadingOverlay("hide");
                }).fail(xhr => {
                    if (retry && window.sibAjax && window.sibAjax.isNonceFailure(xhr)) {
                        window.sibAjax.renewNonce().then(() => send(false), () => $("#sibooking-calendar").LoadingOverlay("hide"));
                        return;
                    }
                    // JS-01: never leave the overlay up without a word
                    $("#sibooking-calendar").LoadingOverlay("hide");
                    alert(wp.i18n.__('The availability for this option could not be loaded. Please try again.', 'sales-igniter-rentals-bookings-lite'));
                });
            };
            send(true);
        }
    }


    if ( typeof wc_add_to_cart_variation_params !== 'undefined' ) {
        // $( '.variations_form' ).each( function() {
        //     const test = '';
        // });
        window.SibookingVariation = new SibookingVariation();
    }

} )( jQuery, window, document );
