<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" >
<input type="hidden" name="action" value="sibooking_tools">
<?php wp_nonce_field( 'sibooking_tools' ); ?>
    <div class="wrap">

        <h1 class="wp-heading-inline">Tools Page</h1>
        <br /><br />

        <?php if ( \Sibooking\Includes\Tools::devToolsEnabled() ) : // review ARCH-07: developer builds only ?>
        <div class="postbox dokan-postbox">
            <div class="postbox-header"><h2 class="hndle"><span>Sandbox Code</span></h2>
            </div>
            <div class="inside">
                <div class="main"><p></p>
                    <div><input type="submit" name="sandboxcode" class="button button-primary" value="Run" /></div>
                </div>
            </div>
        </div>

<div class="postbox dokan-postbox">
    <div class="postbox-header"><h2 class="hndle"><span>Generate Test Products</span></h2>
    </div>
    <div class="inside">
        <div class="main"><p></p>
            <div><input type="submit" name="generateproducts" class="button button-primary" value="Generate" /></div>
        </div>
    </div>
</div>

        <div class="postbox dokan-postbox">
            <div class="postbox-header"><h2 class="hndle"><span>Delete Test Products</span></h2>
            </div>
            <div class="inside">
                <div class="main"><p></p>
                    <div><input type="submit" name="deleteproducts" class="button button-primary" value="Delete" /></div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <?php
        /**
         * Add-ons put their own developer cards here (the REST API tester).
         *
         * @since 1.0.2
         */
        do_action( 'sibooking_tools_page' );
        ?>

    </div>
</form>

