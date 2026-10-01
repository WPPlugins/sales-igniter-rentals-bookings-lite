(function( $) {
    'use strict';

    const {__, _x, _n, sprintf} = wp.i18n;

    document.addEventListener('DOMContentLoaded', function() {
        $(document).on('click','#btn-ok',(e)=>
        {
            /**
             * triggers save action so that meta of the rental dates will show to admin
             */
            $('button.save-action').trigger('click');
            // $().on('items_saved',()=>{
            //     console.log('test');
            // })
        })
    });



})(jQuery);
