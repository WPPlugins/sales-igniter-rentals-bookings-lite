<?php

namespace Sibooking\Admin;

use Sibooking\Model\DataRemoval;

/**
 * Rentals > Settings > Advanced > "Delete rental data on uninstall": the double opt-in
 * (review finding BOOT-05, the owner's answer to §7 Q8). See Model\DataRemoval.
 *
 * The block is an ACF `message` field whose message is empty; its text and its inputs
 * are printed here on `acf/render_field/key=` (right after the field renders, inside its
 * `.acf-input`), NOT put into the field's message: SCF prints a message through
 * acf_esc_html() / wp_kses(), which strips every <input>, so the box and the phrase
 * never reached the page (found by the owner on a real install, 2026-09-28).
 *
 * The inputs are this block's own (not ACF's), so nothing about it is stored by ACF: the
 * box and the typed phrase are read on acf/save_post after this block's own nonce and the
 * `manage_options` capability (the settings page itself is open to shop managers;
 * deleting every booking is an administrator's decision). A wrong or empty phrase saves
 * it as off and says so. While it is on, the plugin's row on the Plugins screen warns.
 * The box is a real checkbox with its label, drawn as SCF's on / off switch
 * (`.acf-switch`, its state from `:checked` in sibooking-admin.css).
 */
class DataRemovalSettings {

    const FIELD = 'field_68f1d0b000002';
    const NONCE = 'sibooking_data_removal_nonce';
    const ERROR = 'sibooking_data_removal_error_';

    public function init() {
        add_filter( 'acf/prepare_field/key=' . self::FIELD, [ $this, 'prepare' ] );
        add_action( 'acf/render_field/key=' . self::FIELD, [ $this, 'render' ] );
        add_action( 'acf/save_post', [ $this, 'save' ], 20 );
        add_action( 'admin_notices', [ $this, 'notice' ] );
        if ( defined( 'SIBOOKING_PLUGIN_FILE' ) && function_exists( 'sibooking_lite_is_bundled' ) && ! sibooking_lite_is_bundled() ) {
            add_action( 'after_plugin_row_' . plugin_basename( SIBOOKING_PLUGIN_FILE ), [ __CLASS__, 'plugin_row' ], 10, 0 );
        }
    }

    /**
     * The field's own message stays empty: SCF would strip the inputs out of it.
     *
     * @param array $field
     */
    public function prepare( $field ) {
        if ( is_array( $field ) ) {
            $field['message'] = '';
        }
        return $field;
    }

    /**
     * acf/render_field/key=: the block, printed after the (empty) message.
     *
     * @param array $field
     */
    public function render( $field ) {
        $record = DataRemoval::record();
        $on     = DataRemoval::isConfirmed();
        $admin  = current_user_can( \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::ADMIN ) );
        ?>
        <div class="sib-data-removal">
            <p><?php esc_html_e( 'By default nothing is deleted when you delete the plugin: your bookings and settings stay in the database, ready for a reinstall.', 'sales-igniter-rentals-bookings-lite' ); ?></p>
            <p><strong><?php esc_html_e( 'If you switch this on, deleting the plugin also permanently deletes:', 'sales-igniter-rentals-bookings-lite' ); ?></strong></p>
            <ul class="sib-data-removal-list">
                <li><?php esc_html_e( 'every booking', 'sales-igniter-rentals-bookings-lite' ); ?></li>
                <li><?php esc_html_e( 'the reminder queue and the reminder email wording', 'sales-igniter-rentals-bookings-lite' ); ?></li>
                <li><?php esc_html_e( 'all rental settings on this page, and the rental fields of every product', 'sales-igniter-rentals-bookings-lite' ); ?></li>
                <li><?php esc_html_e( 'the rental dates and party size stored on order lines (the orders themselves stay)', 'sales-igniter-rentals-bookings-lite' ); ?></li>
            </ul>
            <p><?php esc_html_e( 'While another copy of this plugin is still installed (one that another plugin carries, for example), the shared bookings and settings are kept.', 'sales-igniter-rentals-bookings-lite' ); ?></p>
            <?php if ( $on ) : ?>
                <p class="sib-data-removal-on"><strong><?php echo esc_html( sprintf(
                    /* translators: 1: user login, 2: date */
                    __( 'ON: rental data will be deleted with the plugin. Switched on by %1$s on %2$s.', 'sales-igniter-rentals-bookings-lite' ),
                    $record['login'] ? $record['login'] : '#' . (int) $record['by'],
                    wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $record['at'] )
                ) ); ?></strong></p>
            <?php else : ?>
                <p class="sib-data-removal-off"><strong><?php esc_html_e( 'OFF: rental data is kept when the plugin is deleted.', 'sales-igniter-rentals-bookings-lite' ); ?></strong></p>
            <?php endif; ?>
            <?php if ( $admin ) : ?>
                <?php wp_nonce_field( 'sibooking_data_removal', self::NONCE ); ?>
                <p><label class="sib-data-removal-switch">
                    <input type="checkbox" class="acf-switch-input" id="sibooking-data-removal-enable" name="sibooking_data_removal[enable]" value="1" <?php checked( $on ); ?>>
                    <span class="acf-switch" aria-hidden="true"><span class="acf-switch-on"><?php esc_html_e( 'Yes', 'sales-igniter-rentals-bookings-lite' ); ?></span><span class="acf-switch-off"><?php esc_html_e( 'No', 'sales-igniter-rentals-bookings-lite' ); ?></span><span class="acf-switch-slider"></span></span>
                    <span class="sib-data-removal-label"><?php esc_html_e( 'Delete all rental data when the plugin is deleted', 'sales-igniter-rentals-bookings-lite' ); ?></span>
                </label></p>
                <p><label for="sibooking-data-removal-phrase"><?php echo esc_html( sprintf(
                    /* translators: %s: the confirmation phrase */
                    __( 'To switch it on, also type %s:', 'sales-igniter-rentals-bookings-lite' ),
                    DataRemoval::PHRASE
                ) ); ?></label><br>
                <input type="text" id="sibooking-data-removal-phrase" name="sibooking_data_removal[phrase]" value="" autocomplete="off" spellcheck="false" class="regular-text"></p>
            <?php else : ?>
                <p><em><?php esc_html_e( 'Only an administrator can change this.', 'sales-igniter-rentals-bookings-lite' ); ?></em></p>
            <?php endif; ?>
        </div>
        <?php
    }

    /** acf/save_post: only for the settings page, only with this block's nonce. */
    public function save( $postId ) {
        if ( 'options' !== $postId || ! isset( $_POST[ self::NONCE ] ) ) {
            return;
        }
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ), 'sibooking_data_removal' ) || ! current_user_can( \Sibooking\Model\Capabilities::cap( \Sibooking\Model\Capabilities::ADMIN ) ) ) {
            return;
        }
        $on     = ! empty( $_POST['sibooking_data_removal']['enable'] );
        $typed  = isset( $_POST['sibooking_data_removal']['phrase'] ) ? sanitize_text_field( wp_unslash( $_POST['sibooking_data_removal']['phrase'] ) ) : '';
        $result = self::apply( $on, $typed );
        if ( is_wp_error( $result ) ) {
            set_transient( self::ERROR . get_current_user_id(), $result->get_error_message(), 5 * MINUTE_IN_SECONDS );
        }
    }

    /**
     * Save the choice (also what the tests call).
     *
     * @return true|\WP_Error
     */
    public static function apply( $on, $typed ) {
        return DataRemoval::save( (bool) $on, (string) $typed, get_current_user_id() );
    }

    public function notice() {
        $key     = self::ERROR . get_current_user_id();
        $message = get_transient( $key );
        if ( ! $message ) {
            return;
        }
        delete_transient( $key );
        echo '<div class="notice notice-error"><p>' . esc_html( (string) $message ) . '</p></div>';
    }

    /** The Plugins screen row: a warning while deleting would remove the data. */
    public static function plugin_row() {
        $warning = DataRemoval::warning();
        if ( '' === $warning ) {
            return;
        }
        echo '<tr class="plugin-update-tr active"><td colspan="4" class="plugin-update colspanchange"><div class="update-message notice inline notice-error notice-alt"><p>'
            . esc_html( $warning ) . '</p></div></td></tr>';
    }
}
