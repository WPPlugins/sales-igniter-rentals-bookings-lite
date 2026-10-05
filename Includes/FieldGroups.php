<?php

namespace Sibooking\Includes;

/**
 * Registers this plugin's own field groups (Model/ACF/group_*.json) with the
 * field framework Secure Custom Fields provides, seeds their defaults once,
 * and keeps a stale database copy of one of our groups in step with the file.
 * Nothing here bundles or copies that framework: it is a required plugin.
 */
class FieldGroups {

    /** The sibooking-settings ACF options page field group -- see Model/ACF/group_61d2ba5188b94.json */
    const SETTINGS_FIELD_GROUP = 'group_61d2ba5188b94';

    /** Set by ActivateDeactivate::activate(); cleared once apply_default_settings_once() has run. */
    const APPLY_DEFAULTS_FLAG = 'sibooking_apply_default_settings';

    public function init() {
        add_filter('acf/fields/post_object/query/key=field_61ea29941555a', [$this,'product_only_booking'], 10, 3);
        add_filter('acf/fields/post_object/query/key=field_61e5111adfebb', [$this,'calendar_report_product_query'], 10, 3);
        add_filter('acf/settings/load_json', [$this,'json_load_paths']);
        add_filter('acf/settings/save_json/key=group_61d28753aedd5', [$this,'json_save_path']);
        add_filter('acf/settings/save_json/key=group_61d2ba5188b94', [$this,'json_save_path']);
        add_filter('acf/settings/save_json/key=group_61e510f9d85b9', [$this,'json_save_path']);
        add_filter('acf/settings/save_json/key=group_61ea29940a9bf', [$this,'json_save_path']);

        // priority 20: run after ACF's own acf/init handling has synced local JSON
        // field groups, so acf_get_field_group() below can actually find ours
        add_action('acf/init', [$this, 'apply_default_settings_once'], 20);
        add_action('acf/init', [$this, 'sync_json_groups_once'], 21);

        add_filter('acf/prepare_field', [$this, 'inert_template_row'], 20);
    }

    /**
     * Field types whose input carries the browser's `required` attribute when the field
     * is required (Secure Custom Fields' text-like inputs; a select, a checkbox or a
     * picker never gets it).
     */
    const REQUIRED_ATTRIBUTE_TYPES = [ 'text', 'textarea', 'number', 'email', 'url', 'range', 'password' ];

    /**
     * acf/prepare_field: a repeater's hidden template row, in this plugin's field groups,
     * is rendered with its required inputs disabled.
     *
     * A repeater prints one extra, hidden row (`acf[<repeater>][acfcloneindex][...]`) that
     * "Add Row" copies. Its inputs are empty, and a required one carries the `required`
     * attribute. Nothing disables them on the server: Secure Custom Fields' script does it
     * when it starts, on DOM ready, and on the product screen the Update button is on
     * screen well before that (the page's footer scripts still loading). A click in that
     * window runs the browser's own form check, which finds the empty, hidden, required
     * template input, cannot focus it, logs "An invalid form control with
     * name='acf[...][acfcloneindex][...]' is not focusable" and refuses to submit.
     * Rendering it disabled is the state the script puts it in anyway (a disabled input is
     * never checked or posted), so that click submits like any other; "Add Row" still gives
     * an enabled row, because the script enables the copy. Real rows keep `required`, and a
     * blank one is still refused by the field framework's validation.
     *
     * Only this plugin's groups (AcfTooltips::GROUPS), which include the fields add-ons
     * register into them; another plugin's repeaters are left as they are.
     *
     * @param array|false $field
     * @return array|false
     */
    public function inert_template_row( $field ) {
        if ( ! is_array( $field ) || empty( $field['required'] ) || false === strpos( (string) ( $field['prefix'] ?? '' ), '[acfcloneindex]' ) ) {
            return $field;
        }
        if ( ! in_array( (string) ( $field['type'] ?? '' ), self::REQUIRED_ATTRIBUTE_TYPES, true ) || ! $this->in_own_group( (string) $field['prefix'] ) ) {
            return $field;
        }
        $field['disabled'] = 1;
        return $field;
    }

    /**
     * Is the top-level field of an input-name prefix (`acf[field_x][acfcloneindex]`) in one
     * of this plugin's field groups?
     *
     * @param string $prefix
     * @return bool
     */
    private function in_own_group( $prefix ) {
        if ( ! preg_match( '/\[(field_[A-Za-z0-9_]+)\]/', $prefix, $m ) || ! function_exists( 'acf_get_field' ) ) {
            return false;
        }
        $top    = acf_get_field( $m[1] );
        $parent = is_array( $top ) ? ( $top['parent'] ?? '' ) : '';
        if ( is_numeric( $parent ) && function_exists( 'acf_get_field_group' ) ) {
            // a database copy of the group: its parent is the group's post id
            $group  = acf_get_field_group( (int) $parent );
            $parent = is_array( $group ) ? ( $group['key'] ?? '' ) : '';
        }
        return in_array( (string) $parent, AcfTooltips::GROUPS, true );
    }

    /** Option holding the plugin version the JSON groups were last synced into DB copies for. */
    const JSON_SYNC_FLAG = 'sibooking_acf_json_synced';

    /**
     * Fields this plugin's groups used to carry and no longer do. The product
     * Inventory tab and "Use Serial Tracking?" belong to another plugin,
     * which registers them itself under the same keys; the hidden "Inventory
     * Array Cache" textarea is plain post meta now. A database copy of the
     * product group made before they went still has them, and ACF's admin
     * would show (and on save write back) the copy, so they are removed from
     * every copy, however new it is. Stored values are post meta and stay.
     */
    const RETIRED_FIELDS = [
        'field_63eeebc057fd0', // product: Inventory tab
        'field_63eeececd6989', // product: Use Serial Tracking?
        'field_648bcccbd8d06', // product: Inventory Array Cache
    ];

    /**
     * Normally the field groups are loaded straight from Model/ACF/*.json and an
     * upgrade ships new fields automatically. A site where somebody once edited
     * a group in ACF's own admin also has a *database copy* with the same key,
     * which ACF's admin screens show and edit instead of the file -- so it
     * would keep fields the file dropped and miss ones it gained (the
     * closed-days "Reason" column in 1.0.61). Once per plugin version, update
     * every such copy from the newer JSON with acf_import_field_group(), which
     * keeps the keys and therefore every stored value, and removes the fields
     * the file no longer has.
     *
     * @return string[] keys that were synced
     */
    public function sync_json_groups_once() {
        if (get_option(self::JSON_SYNC_FLAG) === SIBOOKING_VERSION || !function_exists('acf_import_field_group')) {
            return [];
        }
        $synced = $this->sync_json_groups();
        update_option(self::JSON_SYNC_FLAG, SIBOOKING_VERSION, false);
        return $synced;
    }

    /** @return string[] keys whose database copies were refreshed from a newer JSON file */
    public function sync_json_groups() {
        $synced = [];
        // acf_import_field_group() ends in ACF's local-JSON save, which would
        // write the group back into this plugin's own Model/ACF folder
        // (json_save_path()). The file is the source here, never the target.
        add_filter('acf/settings/json', [$this, 'no_json_save'], 99);
        try {
            foreach (glob(SIBOOKING_PLUGIN_ROOT . 'Model/ACF/group_*.json') ?: [] as $file) {
                $json = wp_json_file_decode($file, ['associative' => true]);
                if (empty($json['key']) || empty($json['fields'])) {
                    continue;
                }
                foreach ($this->database_copies($json['key']) as $copy) {
                    // Not acf_get_field_group($key): while the JSON is loaded that
                    // returns the file's group (ID 0) and a copy is never found.
                    if ((int) ($json['modified'] ?? 0) > (int) get_post_modified_time('U', true, $copy)) {
                        // With the ID the import updates this copy in place and deletes
                        // its fields that are not in the file; without it it would insert
                        // *another* copy -- how a site ends up with six of one group.
                        $json['ID'] = $copy->ID;
                        acf_import_field_group($json);
                        $synced[] = $json['key'];
                    }
                    $this->remove_retired_fields($copy->ID);
                }
            }
        } finally {
            remove_filter('acf/settings/json', [$this, 'no_json_save'], 99);
        }
        return array_values(array_unique($synced));
    }

    /** acf/settings/json while sync_json_groups() runs. */
    public function no_json_save() {
        return false;
    }

    /**
     * Every database copy of one of our groups (normally none).
     *
     * @param string $key
     * @return \WP_Post[]
     */
    private function database_copies($key) {
        return get_posts([
            'post_type'        => 'acf-field-group',
            'post_status'      => ['publish', 'acf-disabled'],
            'name'             => $key,
            'posts_per_page'   => -1,
            'orderby'          => 'ID',
            'order'            => 'ASC',
            'no_found_rows'    => true,
        ]);
    }

    /** Delete RETIRED_FIELDS from one database copy of a group. */
    private function remove_retired_fields($group_id) {
        $ids = get_posts([
            'post_type'        => 'acf-field',
            'post_status'      => 'any',
            'post_parent'      => (int) $group_id,
            'post_name__in'    => self::RETIRED_FIELDS,
            'posts_per_page'   => -1,
            'fields'           => 'ids',
            'no_found_rows'    => true,
        ]);
        foreach ($ids as $id) {
            acf_delete_field((int) $id);
        }
    }

    /**
     * On a fresh install get_field() falls back to each field's configured
     * default_value at read time, but that fallback has proven unreliable in
     * practice for some settings on the sibooking-settings options page
     * until the page has actually been saved once (the point where ACF
     * writes real wp_options rows for every field). Rather than rely on the
     * runtime fallback, write each field's default_value for real the first
     * time the plugin is active -- equivalent to an admin opening Settings
     * and clicking Save once, but automatic.
     *
     * Only ever does real work once: gated by an activation-time flag, and
     * per field by whether it already has a saved value, so re-activating
     * the plugin later never overwrites settings an admin has customized.
     */
    public function apply_default_settings_once() {
        if (!get_option(self::APPLY_DEFAULTS_FLAG)) {
            return;
        }

        if (function_exists('acf_get_field_group') && function_exists('acf_get_fields')) {
            $field_group = acf_get_field_group(self::SETTINGS_FIELD_GROUP);
            if ($field_group) {
                $this->apply_default_values(acf_get_fields($field_group));
            }
        }

        delete_option(self::APPLY_DEFAULTS_FLAG);
    }

    /**
     * Recurse into group sub fields (they store as their own top-level
     * option, same as any other field); skip repeaters/flexible content
     * (rows are legitimately empty until an admin adds one -- there's no
     * single "default row" to seed) and layout-only fields like tabs.
     *
     * @param array $fields
     */
    private function apply_default_values($fields) {
        if (!is_array($fields)) {
            return;
        }

        foreach ($fields as $field) {
            if (!empty($field['sub_fields']) && ($field['type'] ?? '') === 'group') {
                $this->apply_default_values($field['sub_fields']);
                continue;
            }

            if (empty($field['name']) || !array_key_exists('default_value', $field)) {
                continue;
            }

            // reference row ACF writes alongside every saved field value
            // (the field key it belongs to) -- absent only when this
            // specific field has genuinely never been saved. Options-page
            // values are stored under an "options_" prefix (not the bare
            // field name), so the reference row is "_options_{name}" --
            // resolve it the same way ACF itself does rather than
            // hardcoding the prefix.
            $option_post_id = acf_get_valid_post_id('option');
            if (acf_get_metadata($option_post_id, $field['name'], true) !== null) {
                continue;
            }

            update_field($field['name'], $field['default_value'], 'option');
        }
    }

    /**
     * The secret that the ICS / CSV export URLs carry (Includes\CsvIcsExport
     * compares it). Created on first use and reused after that.
     *
     * @return string
     */
    public function add_ics_export_field() {
        // field_6401b8c35b2d2 = sibooking_ics_export_secure_keys not working via name for some reason
        $keys = get_field('sibooking_ics_export_secure_keys','option');
        if (is_array($keys) && !empty($keys[0]['sibooking_key'])) {
            return (string) $keys[0]['sibooking_key'];
        }
        // not time-derived: this key is the only thing standing between the
        // export URL and the shop's bookings
        $key = wp_generate_password(32, false);
        update_field('sibooking_ics_export_secure_keys', [ [ 'sibooking_key' => $key ] ], 'option');
        return $key;
    }

    /**
     * acf/settings/load_json: also read our field groups from Model/ACF.
     *
     * @param string[] $paths
     * @return string[]
     */
    public function json_load_paths( $paths ) {
        $paths[] = SIBOOKING_PLUGIN_ROOT . 'Model/ACF';
        return $paths;
    }

    /**
     * acf/settings/save_json/key=<our group>: a group edited in the admin is
     * written back to its own file rather than to the theme.
     *
     * @param string $path
     * @return string
     */
    public function json_save_path( $path ) {
        return SIBOOKING_PLUGIN_ROOT . 'Model/ACF';
    }

    public function product_only_booking( $args, $field, $post_id ) {

        // The ACF product picker, limited to rentable products: one indexed meta key, admin screens only.
        $args['meta_query'] = [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- ACF product picker limited to rentable products; a single indexed boolean key
            ['key' => 'sibooking_enable_booking',
                'value' =>'1']
        ];

        return $args;
    }

    /**
     * Calendar Report's Product filter (field_61e5111adfebb): the same
     * bookable-products-only rule as product_only_booking(); another plugin may narrow it
     * further (products it sells as something other than a rental, say).
     */
    public function calendar_report_product_query( $args, $field, $post_id ) {
        $args = $this->product_only_booking( $args, $field, $post_id );
        /**
         * The query arguments of the Bookings Calendar's product filter (an ACF post
         * object field): rentable products only.
         *
         * @since 1.0.9
         *
         * @param array $args    WP_Query arguments
         * @param array $field   the ACF field
         * @param mixed $post_id
         */
        $filtered = apply_filters( 'sibooking_calendar_report_product_args', $args, $field, $post_id );
        return is_array( $filtered ) ? $filtered : $args;
    }
}
