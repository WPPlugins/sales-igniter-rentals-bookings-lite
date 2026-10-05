/**
 * A composite rental (WooCommerce Composite Products): the calendar is the chosen
 * components' (sibooking-selection.js does the work, see its header). This tells it what
 * is chosen:
 *
 *   - the parts: each component with a product chosen and a quantity of at least 1 (a
 *     variable product: its chosen variation);
 *   - what is still to choose: a component that is not optional (scenarios included) with
 *     no product, or with a variable product and no variation yet. An optional component
 *     left empty holds nothing back.
 *
 * Registered as a dependency of the Composite Products script (LoadAssets::addComposite()),
 * so it is printed before it, blocking: it only listens for the composite's own events,
 * from the document (a block theme prints it in the head, before the form).
 * The shared script is deferred and may not have run yet when the first event comes;
 * the work then waits for the DOM to be ready (all deferred scripts have run by then).
 */
;( function ( $, window, document, undefined ) {

    class SibookingComposite {

        constructor(composite) {
            this.composite = composite;
            this.selection = null;
            this.init();
        }

        init = () => {
            var actions = this.composite.actions;
            actions.add_action('composite_initialized', this.updateInventory, 100, this);
            actions.add_action('component_selection_changed', this.updateInventory, 100, this);
            actions.add_action('component_quantity_changed', this.updateInventory, 100, this);
            // a variable component's variation chosen or cleared
            actions.add_action('component_selection_details_updated', this.updateInventory, 100, this);
            actions.add_action('composite_validation_status_changed', this.updateInventory, 100, this);
        }

        source() {
            var composite = this.composite;
            return {
                id: composite.composite_id,
                parts: function () {
                    var out = [];
                    composite.get_components().forEach(function (component) {
                        var id = parseInt(component.get_selected_product(false), 10);
                        var qty = parseInt(component.get_selected_quantity(), 10);
                        if (!(id > 0) || !(qty > 0)) return;
                        var variation = parseInt(component.get_selected_variation(false), 10);
                        out.push({
                            product_id: id,
                            variation_id: variation > 0 ? variation : 0,
                            quantity: qty,
                            title: component.get_title()
                        });
                    });
                    return out;
                },
                pending: function () {
                    var out = [];
                    composite.get_components().forEach(function (component) {
                        var id = parseInt(component.get_selected_product(false), 10);
                        var chosen = id > 0;
                        if (!chosen) {
                            if (!component.is_optional()) out.push(component.get_title());
                            return;
                        }
                        if (component.get_selected_product_type() === 'variable' && !(parseInt(component.get_selected_variation(false), 10) > 0)) {
                            out.push(component.get_title());
                        }
                    });
                    return out;
                },
                $quantity: function () {
                    var $form = composite.$composite_form || $(composite.$composite_data).closest('form');
                    var $q = $form.find('.composite_button input[name="quantity"]').first();
                    return $q.length ? $q : $form.find('input.qty[name="quantity"]').first();
                }
            };
        }

        updateInventory() {
            // only a composite rental's page prints the calendar's data
            if (!window.sibooking || !window.sibooking.data || !window.sibooking.data.ajaxurl) {
                return;
            }
            var self = this;
            var go = function () {
                if (!window.SibookingSelection) return;
                if (!self.selection) self.selection = new window.SibookingSelection('composite', self.source());
                self.selection.update();
            };
            if (window.SibookingSelection) { go(); } else { $(go); }
        }

    }

    // Delegated from the document: under a block theme the template is rendered before
    // wp_head, so this script (registered for the head, LoadAssets::addComposite()) is printed
    // there and runs before the composite's form exists. Bound to `.composite_data` directly it
    // caught nothing, and the calendar never left "First choose product options" (1.0.13).
    // Composite Products' trigger() bubbles up to the document.
    $( document ).on( 'wc-composite-initializing', '.composite_data', function( event, composite ) {
        window.siBookingComposite = new SibookingComposite(composite);
    });

} ) ( jQuery, window, document );
