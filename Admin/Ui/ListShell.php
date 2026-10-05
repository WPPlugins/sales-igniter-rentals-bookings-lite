<?php

namespace Sibooking\Admin\Ui;

/**
 * Renders a WP_List_Table inside the plugin's panel shell: title and count, a toolbar
 * (search, optional filter segments, optional primary action), a selection bar whose
 * buttons drive WordPress's own hidden bulk-action controls, and the table itself.
 *
 * A list table opts in by `use ListShell;` and implementing:
 *
 *   shell_title(): string                       heading
 *   shell_count(): string                       "214 units" (optional)
 *   shell_filters(): array                      optional, [ ['label','url','current'=>bool,'count'=>int], ... ]
 *   shell_primary(): array|null                 optional, ['label','url'] rendered as the orange button
 *   shell_bulk_labels(): array                  optional, action => button label overrides
 *   shell_footer(): string                      optional HTML below the table (hints, submit)
 *   shell_footer_script(): string               optional JavaScript printed after the footer
 *   shell_title_help(): string                  optional HTML beside the title (a help tooltip)
 *   shell_extra_toolbar(): string               optional HTML appended to the toolbar
 *
 * Every HTML fragment a screen hands over (those four, shell_selbar_extra() and the
 * $hidden fields) is printed through wp_kses() with shell_allowed_html(): form
 * controls, links, pills and inline icons, and nothing that runs. A select that
 * should reload the list on change carries data-sib-autosubmit (sibooking-admin.js),
 * not onchange="".
 *
 * Not auto-wired by InitLoader (Admin\Ui\ is excluded).
 */
trait ListShell {

    protected function shell_count() { return ''; }
    protected function shell_filters() { return []; }
    protected function shell_primary() { return null; }
    protected function shell_bulk_labels() { return []; }
    protected function shell_footer() { return ''; }
    /** Optional HTML rendered inside the <h1>, after the title. Escaped by the caller. */
    protected function shell_title_help() { return ''; }
    protected function shell_extra_toolbar() { return ''; }
    /** Optional JavaScript (no <script> tag) printed after the footer with wp_print_inline_script_tag(). */
    protected function shell_footer_script() { return ''; }
    protected function shell_search_placeholder() { return __( 'Search', 'sales-igniter-rentals-bookings-lite' ); }
    /* translators: %d: number of selected rows */
    protected function shell_selection_label() { return __( '%d selected', 'sales-igniter-rentals-bookings-lite' ); }

    /**
     * Echo the whole screen. $form_attrs lets the caller keep its existing <form>
     * attributes (method, extra hidden fields via $hidden).
     */
    protected function render_shell( $hidden = '', $method = 'post' ) {
        $this->prepare_items();

        if ( ! \Sibooking\Includes\AdminUi::is_modern() ) {
            $this->render_classic( $hidden, $method );
            return;
        }

        // Read-only: the current list filters (sanitised) pick what this screen shows; nothing is saved, and the bulk actions check their nonce.
        $search  = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change
        $filters = $this->shell_filters();
        $primary = $this->shell_primary();
        $bulk    = $this->get_bulk_actions();
        $labels  = $this->shell_bulk_labels();
        $extra   = $this->shell_extra_toolbar();
        $footer  = $this->shell_footer();
        ?>
        <div class="wrap sib-wrap">
            <h1 class="wp-heading-inline"><?php echo esc_html( $this->shell_title() ); ?></h1>
            <hr class="wp-header-end">
            <?php
            /**
             * Fires above the list on this plugin's list screens, where add-ons print their notices.
             *
             * @since 1.0.2
             */
            do_action( 'sibooking_admin_shell_notices' );
            ?>
            <div class="sib-panel">
                <form method="<?php echo esc_attr( $method ); ?>" id="sib-list-form">
                    <?php echo wp_kses( $hidden, self::shell_allowed_html() ); ?>
                    <?php // Read-only: the current list filters (sanitised) are carried over into the form; nothing is saved. ?>
                    <?php // phpcs:disable WordPress.Security.NonceVerification.Recommended -- the current list filters are carried over into the form, read-only ?>
                    <input type="hidden" name="page" value="<?php echo esc_attr( isset( $_REQUEST['page'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['page'] ) ) : '' ); ?>">
                    <?php foreach ( [ 'orderby', 'order', 'product_filter', 'sib_state', 'sib_when', 'sib_status' ] as $keep ) :
                        if ( isset( $_REQUEST[ $keep ] ) && $_REQUEST[ $keep ] !== '' ) : ?>
                            <input type="hidden" name="<?php echo esc_attr( $keep ); ?>" value="<?php echo esc_attr( sanitize_text_field( wp_unslash( $_REQUEST[ $keep ] ) ) ); ?>">
                        <?php endif;
                    endforeach; ?>
                    <?php // phpcs:enable WordPress.Security.NonceVerification.Recommended ?>

                    <div class="sib-titlerow">
                        <h1><?php echo esc_html( $this->shell_title() ); ?></h1>
                        <?php
                        // Optional help beside the heading. Note this is the VISIBLE
                        // title: sibooking-admin.css hides .wrap > h1.wp-heading-inline
                        // on our screens, so anything added to that one is never seen.
                        echo wp_kses( $this->shell_title_help(), self::shell_allowed_html() );
                        ?>
                        <?php if ( $this->shell_count() !== '' ) : ?><span class="sib-count"><?php echo esc_html( $this->shell_count() ); ?></span><?php endif; ?>
                    </div>

                    <div class="sib-toolbar">
                        <label class="sib-field">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                            <input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php echo esc_attr( $this->shell_search_placeholder() ); ?>" aria-label="<?php esc_attr_e( 'Search', 'sales-igniter-rentals-bookings-lite' ); ?>">
                        </label>
                        <?php if ( $filters ) : ?>
                            <div class="sib-seg" role="group" aria-label="<?php esc_attr_e( 'Filter', 'sales-igniter-rentals-bookings-lite' ); ?>">
                                <?php foreach ( $filters as $f ) : ?>
                                    <a href="<?php echo esc_url( $f['url'] ); ?>"<?php echo ! empty( $f['current'] ) ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $f['label'] ); ?><?php if ( isset( $f['count'] ) ) : ?><span class="sib-n"><?php echo (int) $f['count']; ?></span><?php endif; ?></a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <?php echo wp_kses( $extra, self::shell_allowed_html() ); ?>
                        <span class="sib-grow"></span>
                        <?php if ( $primary ) : ?>
                            <a class="sib-btn sib-primary" href="<?php echo esc_url( $primary['url'] ); ?>">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                                <?php echo esc_html( $primary['label'] ); ?>
                            </a>
                        <?php endif; ?>
                    </div>

                    <?php if ( $bulk ) : ?>
                        <div class="sib-selbar" data-label="<?php echo esc_attr( $this->shell_selection_label() ); ?>" hidden>
                            <span class="sib-n"></span>
                            <?php foreach ( $bulk as $action => $label ) :
                                $is_delete = $action === 'delete'; ?>
                                <button type="button" class="sib-btn<?php echo $is_delete ? ' sib-danger' : ''; ?>" data-sib-bulk="<?php echo esc_attr( $action ); ?>"<?php if ( $is_delete ) : ?> data-sib-confirm="<?php esc_attr_e( 'Delete the selected items? This cannot be undone.', 'sales-igniter-rentals-bookings-lite' ); ?>"<?php endif; ?>><?php echo esc_html( isset( $labels[ $action ] ) ? $labels[ $action ] : $label ); ?></button>
                            <?php endforeach; ?>
                            <?php echo wp_kses( $this->shell_selbar_extra(), self::shell_allowed_html() ); ?>
                        </div>
                    <?php endif; ?>

                    <div class="sib-scroll">
                        <?php $this->display(); ?>
                    </div>

                    <?php $this->shell_print_footer( $footer ); ?>
                </form>
            </div>
        </div>
        <?php
    }

    /** The plain WordPress list table, for users on the classic UI. */
    protected function render_classic( $hidden = '', $method = 'post' ) {
        $primary = $this->shell_primary();
        $filters = $this->shell_filters();
        ?>
        <div class="wrap">
            <h1 class="wp-heading-inline"><?php echo esc_html( $this->shell_title() ); ?></h1>
            <?php if ( $primary ) : ?><a href="<?php echo esc_url( $primary['url'] ); ?>" class="page-title-action"><?php echo esc_html( $primary['label'] ); ?></a><?php endif; ?>
            <hr class="wp-header-end">
            <?php do_action( 'sibooking_admin_shell_notices' ); ?>
            <?php if ( $filters ) : ?>
                <ul class="subsubsub">
                    <?php foreach ( $filters as $i => $f ) : ?>
                        <li><a href="<?php echo esc_url( $f['url'] ); ?>"<?php echo ! empty( $f['current'] ) ? ' class="current"' : ''; ?>><?php echo esc_html( $f['label'] ); ?><?php if ( isset( $f['count'] ) ) : ?> <span class="count">(<?php echo (int) $f['count']; ?>)</span><?php endif; ?></a><?php echo $i < count( $filters ) - 1 ? ' |' : ''; ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <form method="<?php echo esc_attr( $method ); ?>" id="sib-list-form">
                <?php echo wp_kses( $hidden, self::shell_allowed_html() ); ?>
                <?php // Read-only: the current list filters (sanitised) are carried over into the form; nothing is saved. ?>
                <?php // phpcs:disable WordPress.Security.NonceVerification.Recommended -- the current list filters are carried over into the form, read-only ?>
                <input type="hidden" name="page" value="<?php echo esc_attr( isset( $_REQUEST['page'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['page'] ) ) : '' ); ?>">
                <?php foreach ( [ 'orderby', 'order', 'product_filter', 'sib_state', 'sib_when', 'sib_status' ] as $keep ) :
                    if ( isset( $_REQUEST[ $keep ] ) && $_REQUEST[ $keep ] !== '' ) : ?>
                        <input type="hidden" name="<?php echo esc_attr( $keep ); ?>" value="<?php echo esc_attr( sanitize_text_field( wp_unslash( $_REQUEST[ $keep ] ) ) ); ?>">
                    <?php endif;
                endforeach; ?>
                <?php // phpcs:enable WordPress.Security.NonceVerification.Recommended ?>
                <?php $extra = $this->shell_extra_toolbar(); if ( $extra ) : ?><div class="alignleft actions" style="margin:6px 0"><?php echo wp_kses( $extra, self::shell_allowed_html() ); ?></div><?php endif; ?>
                <?php $this->search_box( __( 'Search', 'sales-igniter-rentals-bookings-lite' ), 'sib-search' ); ?>
                <?php $this->display(); ?>
                <?php $this->shell_print_footer( $this->shell_footer() ); ?>
            </form>
        </div>
        <?php
    }

    /** Extra controls inside the selection bar (e.g. a checkbox option). */
    protected function shell_selbar_extra() { return ''; }

    /**
     * What a screen may put in the fragments this shell prints for it: form
     * controls, links, text, state pills and inline SVG icons. No script, style
     * element, iframe or event-handler attribute survives.
     *
     * @return array<string, array<string, bool>>
     */
    protected static function shell_allowed_html() {
        $common = [
            'class'            => true,
            'id'               => true,
            'title'            => true,
            'role'             => true,
            'hidden'           => true,
            'style'            => true,
            'tabindex'         => true,
            'aria-label'       => true,
            'aria-hidden'      => true,
            'aria-describedby' => true,
            'aria-live'        => true,
            'aria-current'     => true,
            'data-sib-mirror'  => true,
            'data-sib-autosubmit' => true,
        ];
        $shape = [ 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'transform' => true ];
        return [
            'div'      => $common,
            'span'     => $common,
            'p'        => $common,
            'small'    => $common,
            'strong'   => $common,
            'em'       => $common,
            'b'        => $common,
            'i'        => $common,
            'br'       => [],
            'label'    => $common + [ 'for' => true ],
            'a'        => $common + [ 'href' => true, 'target' => true, 'rel' => true ],
            'button'   => $common + [ 'type' => true, 'name' => true, 'value' => true, 'disabled' => true, 'data-sib-bulk' => true, 'data-sib-confirm' => true, 'data-sib-needs-selection' => true ],
            'input'    => $common + [ 'type' => true, 'name' => true, 'value' => true, 'checked' => true, 'disabled' => true, 'readonly' => true, 'placeholder' => true, 'autocomplete' => true, 'min' => true, 'max' => true, 'step' => true, 'size' => true ],
            'select'   => $common + [ 'name' => true, 'multiple' => true, 'disabled' => true ],
            'option'   => [ 'value' => true, 'selected' => true, 'disabled' => true ],
            'optgroup' => [ 'label' => true ],
            'svg'      => $shape + [ 'class' => true, 'width' => true, 'height' => true, 'viewbox' => true, 'aria-hidden' => true, 'focusable' => true, 'role' => true ],
            'g'        => $shape,
            'path'     => $shape + [ 'd' => true ],
            'circle'   => $shape + [ 'cx' => true, 'cy' => true, 'r' => true ],
            'rect'     => $shape + [ 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true, 'ry' => true ],
            'line'     => $shape + [ 'x1' => true, 'y1' => true, 'x2' => true, 'y2' => true ],
            'polyline' => $shape + [ 'points' => true ],
        ];
    }

    /**
     * The footer, escaped, then the screen's script.
     *
     * A screen's JavaScript belongs in shell_footer_script(), which is printed with
     * wp_print_inline_script_tag(). Screens of older add-on versions still append a
     * <script> element to shell_footer() instead; kses would drop it without a word
     * and the screen would stop working, so such an element is taken out of the footer before it is escaped
     * and printed through the same API. Only a screen's own PHP builds a footer.
     *
     * @param string $footer
     */
    private function shell_print_footer( $footer ) {
        $scripts = [];
        $footer  = (string) preg_replace_callback(
            '#<script\b[^>]*>(.*?)</script>#is',
            static function ( $m ) use ( &$scripts ) {
                $scripts[] = $m[1];
                return '';
            },
            (string) $footer
        );
        echo wp_kses( $footer, self::shell_allowed_html() );

        $own = (string) $this->shell_footer_script();
        if ( '' !== $own ) {
            $scripts[] = $own;
        }
        foreach ( $scripts as $js ) {
            wp_print_inline_script_tag( $js );
        }
    }

    /** URL of the current screen with a query var changed, preserving the search. */
    protected function shell_url( array $args ) {
        // Read-only: the current list filters (sanitised) pick what this screen shows; nothing is saved, and the bulk actions check their nonce.
        $base = [ 'page' => isset( $_REQUEST['page'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['page'] ) ) : '' ]; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change
        if ( ! empty( $_REQUEST['s'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change
            $base['s'] = sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change
        }
        return add_query_arg( array_merge( $base, $args ), admin_url( 'admin.php' ) );
    }
}
