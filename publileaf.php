<?php
/**
 * Plugin Name: PubliLeaf
 * Plugin URI: https://github.com/TS-LU/publileaf-plugin
 * Description: A WordPress publishing workspace for independent creators.
 * Version: 1.8.0
 * Requires at least: 7.2
 * Requires PHP: 8.3
 * Author: Tom Schockmel
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * Text Domain: publileaf
 * Domain Path: /languages
 * Update URI: https://github.com/TS-LU/publileaf-plugin
 *
 * @package PubliLeaf
 */

namespace PubliLeaf;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.8.0';

require_once __DIR__ . '/src/request.php';
require_once __DIR__ . '/src/localization.php';
require_once __DIR__ . '/src/Catalogue/books.php';
require_once __DIR__ . '/src/Storage/preflight.php';
require_once __DIR__ . '/src/Storage/folder.php';
require_once __DIR__ . '/src/Storage/temporary.php';
require_once __DIR__ . '/src/Storage/checksum.php';
require_once __DIR__ . '/src/Storage/probe.php';
require_once __DIR__ . '/src/Storage/owner.php';
require_once __DIR__ . '/src/Storage/allowance.php';
require_once __DIR__ . '/src/Import/book-archive.php';
require_once __DIR__ . '/src/Import/epub-inspector.php';
require_once __DIR__ . '/src/Import/class-style-check.php';
require_once __DIR__ . '/src/Import/cbz-inspector.php';
require_once __DIR__ . '/src/Import/pdf-process.php';
require_once __DIR__ . '/src/Import/pdf-inspector.php';
require_once __DIR__ . '/src/Import/class-browser-pdf.php';
require_once __DIR__ . '/src/Import/editions.php';
require_once __DIR__ . '/src/Import/staged-sample.php';
require_once __DIR__ . '/src/Import/jobs.php';
require_once __DIR__ . '/src/Import/watermark.php';
require_once __DIR__ . '/src/Import/watermarked-export.php';
require_once __DIR__ . '/src/Import/copy-mark.php';
require_once __DIR__ . '/src/Import/sample-image.php';
require_once __DIR__ . '/src/Admin/pdf-upload.php';
require_once __DIR__ . '/src/Assistant/progress.php';
require_once __DIR__ . '/src/Assistant/books.php';
require_once __DIR__ . '/src/Import/section-names.php';
require_once __DIR__ . '/src/Assistant/screens.php';
require_once __DIR__ . '/src/Assistant/mail.php';
require_once __DIR__ . '/src/Assistant/sell.php';
require_once __DIR__ . '/src/Assistant/request.php';
require_once __DIR__ . '/src/Assistant/previews.php';
require_once __DIR__ . '/src/Admin/edition.php';
require_once __DIR__ . '/src/Admin/staged-sample.php';
require_once __DIR__ . '/src/Admin/edition-history.php';
require_once __DIR__ . '/src/Admin/library.php';
require_once __DIR__ . '/src/Admin/messages.php';
require_once __DIR__ . '/src/Admin/book-list.php';
require_once __DIR__ . '/src/Admin/archive.php';
require_once __DIR__ . '/src/Admin/setup.php';
require_once __DIR__ . '/src/Admin/setup-folder.php';
require_once __DIR__ . '/src/Admin/setup-downloads.php';
require_once __DIR__ . '/src/Admin/support-report.php';
require_once __DIR__ . '/src/Admin/help.php';
require_once __DIR__ . '/src/Admin/privacy.php';
require_once __DIR__ . '/src/Admin/catalogue-page.php';
require_once __DIR__ . '/src/Catalogue/covers.php';
require_once __DIR__ . '/src/Admin/cover.php';
require_once __DIR__ . '/src/Catalogue/samples.php';
require_once __DIR__ . '/src/Catalogue/sample-reader.php';
require_once __DIR__ . '/src/Admin/sample-publication.php';
require_once __DIR__ . '/src/Embeds/appearance.php';
require_once __DIR__ . '/src/Embeds/snippets.php';
require_once __DIR__ . '/src/Admin/snippets.php';
require_once __DIR__ . '/src/Catalogue/listings.php';
require_once __DIR__ . '/src/Catalogue/catalogue-search.php';
require_once __DIR__ . '/src/Admin/listing.php';
require_once __DIR__ . '/src/Catalogue/book-page.php';
require_once __DIR__ . '/src/Catalogue/book-details.php';
require_once __DIR__ . '/src/Catalogue/book-discovery.php';
require_once __DIR__ . '/src/Embeds/blocks.php';
require_once __DIR__ . '/src/Commerce/woocommerce.php';
require_once __DIR__ . '/src/Commerce/private-files.php';
require_once __DIR__ . '/src/Commerce/copies.php';
require_once __DIR__ . '/src/Commerce/sell.php';
require_once __DIR__ . '/src/Commerce/buyer-help.php';
require_once __DIR__ . '/src/Commerce/shop-import.php';
require_once __DIR__ . '/src/Commerce/waiting-product.php';
require_once __DIR__ . '/src/Commerce/preorder.php';
require_once __DIR__ . '/src/Commerce/variations.php';
require_once __DIR__ . '/src/Commerce/not-yet-out.php';
require_once __DIR__ . '/src/Commerce/shop-display.php';
require_once __DIR__ . '/src/Admin/shop-display.php';
require_once __DIR__ . '/src/Admin/variants.php';
require_once __DIR__ . '/src/Commerce/delivery.php';
require_once __DIR__ . '/src/Admin/shop-import.php';
require_once __DIR__ . '/src/Admin/commerce.php';
require_once __DIR__ . '/src/Admin/deactivation-hint.php';
require_once __DIR__ . '/src/Reservations/limits.php';
require_once __DIR__ . '/src/Reservations/reservations.php';
require_once __DIR__ . '/src/Reservations/pages.php';
require_once __DIR__ . '/src/Reservations/notify.php';
require_once __DIR__ . '/src/Admin/reservations.php';
require_once __DIR__ . '/src/Admin/reservation-list.php';
require_once __DIR__ . '/src/Copies/links.php';
require_once __DIR__ . '/src/Copies/pages.php';
require_once __DIR__ . '/src/Admin/copy-links.php';
require_once __DIR__ . '/src/Admin/waiting-product.php';
require_once __DIR__ . '/src/Admin/preorders.php';
require_once __DIR__ . '/src/Commerce/consent.php';
require_once __DIR__ . '/src/Commerce/admin-access.php';
require_once __DIR__ . '/src/Catalogue/delete-book.php';
require_once __DIR__ . '/src/Catalogue/variants.php';
require_once __DIR__ . '/src/Admin/delete-book.php';
require_once __DIR__ . '/src/Catalogue/history.php';
require_once __DIR__ . '/src/Admin/history.php';
require_once __DIR__ . '/src/Admin/allowance.php';
require_once __DIR__ . '/src/Admin/sign-in.php';
add_filter( 'gettext_with_context_default', __NAMESPACE__ . '\\Catalogue\\translate_role_name', 10, 3 );
add_action( 'transition_post_status', __NAMESPACE__ . '\\Catalogue\\note_off_sale', 10, 3 );
add_action( 'transition_post_status', __NAMESPACE__ . '\\Catalogue\\note_on_sale', 10, 3 );
add_action( 'woocommerce_after_product_object_save', __NAMESPACE__ . '\\Catalogue\\note_saved_product' );
add_action( 'woocommerce_product_duplicate_before_save', __NAMESPACE__ . '\\Catalogue\\forget_book_on_copy' );
add_action( 'admin_post_publileaf_archive_book', __NAMESPACE__ . '\\Admin\\handle_archive_book' );
add_action( 'added_post_meta', __NAMESPACE__ . '\\Catalogue\\restore_worked_book', 10, 3 );
add_action( 'updated_post_meta', __NAMESPACE__ . '\\Catalogue\\restore_worked_book', 10, 3 );
add_action( 'admin_post_publileaf_delete_book', __NAMESPACE__ . '\\Admin\\handle_delete_book' );
add_action( 'admin_post_publileaf_take_offline', __NAMESPACE__ . '\\Admin\\handle_take_offline' );
foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $publileaf_change ) {
	add_action( $publileaf_change, __NAMESPACE__ . '\\Catalogue\\note_book_change', 10, 3 );
}
add_action( 'added_post_meta', __NAMESPACE__ . '\\Catalogue\\note_first_file', 10, 4 );
add_action( 'update_post_meta', __NAMESPACE__ . '\\Catalogue\\note_next_file', 10, 4 );
add_action( 'before_delete_post', __NAMESPACE__ . '\\Catalogue\\begin_deletion', 10, 2 );
add_action( 'after_delete_post', __NAMESPACE__ . '\\Catalogue\\note_deletion', 10, 2 );

register_activation_hook( __FILE__, __NAMESPACE__ . '\\Catalogue\\activate' );
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\\Catalogue\\deactivate' );
Catalogue\register_book_page_hooks();
Catalogue\register_book_discovery_hooks();
Catalogue\register_reader_hooks();

add_action(
	'init',
	static function (): void {
		load_plugin_textdomain( 'publileaf', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
		Localization\register_translation_hooks();
		Catalogue\register_book_type();
		Catalogue\register_deletion_type();
		Embeds\register_snippet_type();
		Embeds\register_appearance_style();
		Embeds\register_blocks();
	}
);
// Outside init: WordPress may look for the translation before that.
add_filter( 'load_textdomain_mofile', __NAMESPACE__ . '\\Localization\\nearest_translation_file', 10, 2 );
add_filter( 'wp_insert_post_data', __NAMESPACE__ . '\\Catalogue\\keep_draft_status' );
add_filter( 'map_meta_cap', __NAMESPACE__ . '\\Catalogue\\map_book_access', 10, 4 );
add_filter( 'user_has_cap', __NAMESPACE__ . '\\Catalogue\\grant_publishing_to_administrators' );
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/src/Import/cli.php';
	require_once __DIR__ . '/src/Commerce/cli.php';
}

add_action( 'admin_menu', __NAMESPACE__ . '\\Admin\\register_menu' );
add_filter( 'submenu_file', __NAMESPACE__ . '\\Admin\\current_submenu', 10, 2 );
add_action( 'added_post_meta', __NAMESPACE__ . '\\Admin\\touch_edited_book', 10, 3 );
add_action( 'updated_post_meta', __NAMESPACE__ . '\\Admin\\touch_edited_book', 10, 3 );
add_action( 'deleted_post_meta', __NAMESPACE__ . '\\Admin\\touch_edited_book', 10, 3 );
add_action( 'admin_notices', __NAMESPACE__ . '\\Admin\\render_setup_hint' );
add_action( 'admin_post_publileaf_support_report', __NAMESPACE__ . '\\Admin\\download_support_report' );
add_action( 'admin_post_publileaf_hide_setup_hint', __NAMESPACE__ . '\\Admin\\hide_setup_hint' );
add_action( 'admin_post_publileaf_create_catalogue_page', __NAMESPACE__ . '\\Admin\\create_catalogue_page' );
add_action( 'admin_notices', __NAMESPACE__ . '\\Admin\\render_storage_warning' );
add_action( 'admin_post_publileaf_confirm_storage', __NAMESPACE__ . '\\Admin\\confirm_storage' );
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), __NAMESPACE__ . '\\Admin\\plugin_links' );
add_action( 'admin_init', __NAMESPACE__ . '\\Localization\\register_site_setting' );
add_action( 'admin_init', __NAMESPACE__ . '\\Admin\\register_account_limit_setting' );
add_action( 'admin_init', __NAMESPACE__ . '\\Admin\\register_copy_link_setting' );
add_action( 'admin_init', __NAMESPACE__ . '\\Storage\\claim_storage' );
add_action( 'init', __NAMESPACE__ . '\\Storage\\schedule_probe' );
add_action( 'publileaf_storage_probe', __NAMESPACE__ . '\\Storage\\run_scheduled_probe' );
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\\Storage\\clear_probe_schedule' );
add_action( 'admin_post_publileaf_create_folder', __NAMESPACE__ . '\\Admin\\create_private_folder' );
add_action( 'admin_post_publileaf_confirm_folder', __NAMESPACE__ . '\\Admin\\confirm_private_folder' );
add_action( 'admin_post_publileaf_relink', __NAMESPACE__ . '\\Admin\\relink_from_setup' );
add_action( 'admin_post_publileaf_claim_storage', __NAMESPACE__ . '\\Admin\\take_over_storage' );
add_action( 'show_user_profile', __NAMESPACE__ . '\\Localization\\profile_field' );
add_action( 'personal_options_update', __NAMESPACE__ . '\\Localization\\save_profile_language' );
add_action( 'admin_post_publileaf_save_book', __NAMESPACE__ . '\\Admin\\save_book' );
add_action( 'admin_post_publileaf_sample_image', __NAMESPACE__ . '\\Assistant\\serve_sample_image' );
add_action( 'admin_post_publileaf_page_preview', __NAMESPACE__ . '\\Assistant\\serve_page_preview' );
add_filter( 'wp_refresh_nonces', __NAMESPACE__ . '\\Assistant\\refresh_form_nonce', 10, 2 );
add_filter( 'heartbeat_received', __NAMESPACE__ . '\\Assistant\\refresh_form_nonce', 10, 2 );

add_action( 'admin_post_publileaf_import_epub', __NAMESPACE__ . '\\Admin\\import_epub' );
add_action( 'admin_post_publileaf_make_sample', __NAMESPACE__ . '\\Admin\\make_sample' );
add_action( 'wp_ajax_publileaf_generate_sample_stage', __NAMESPACE__ . '\\Admin\\generate_sample_stage' );
add_action( 'admin_post_publileaf_pdf_batch', __NAMESPACE__ . '\\Admin\\receive_pdf_batch' );
add_action( 'admin_post_publileaf_restore_edition', __NAMESPACE__ . '\\Admin\\restore_edition' );

add_shortcode( 'publileaf_cover', __NAMESPACE__ . '\\Catalogue\\cover_shortcode' );
add_shortcode( 'publileaf_product_sample', __NAMESPACE__ . '\\Commerce\\product_sample_shortcode' );
add_action( 'woocommerce_single_product_summary', __NAMESPACE__ . '\\Commerce\\print_product_sample', 31 );
add_filter( 'woocommerce_product_get_image_id', __NAMESPACE__ . '\\Commerce\\product_image_id', 10, 2 );
add_filter( 'woocommerce_product_variation_get_image_id', __NAMESPACE__ . '\\Commerce\\product_image_id', 10, 2 );
add_filter( 'post_thumbnail_id', __NAMESPACE__ . '\\Commerce\\product_thumbnail_id', 10, 2 );
foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $publileaf_change ) {
	add_action( $publileaf_change, __NAMESPACE__ . '\\Commerce\\cover_approval_changed', 10, 3 );
}
add_action( 'transition_post_status', __NAMESPACE__ . '\\Commerce\\cover_book_status', 10, 3 );
add_action( 'update_option_publileaf_shop_cover_image', __NAMESPACE__ . '\\Commerce\\cover_switched', 10, 0 );
add_action( 'publileaf_cover_cleanup_pending', __NAMESPACE__ . '\\Commerce\\drop_cover_copies_pending' );
register_activation_hook( __FILE__, __NAMESPACE__ . '\\Commerce\\drop_cover_copies_pending' );
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\\Commerce\\drop_all_cover_copies' );
add_filter( 'rest_request_before_callbacks', __NAMESPACE__ . '\\Commerce\\enter_api_route', 10, 3 );
add_filter( 'rest_request_after_callbacks', __NAMESPACE__ . '\\Commerce\\leave_api_route' );
add_action( 'admin_init', __NAMESPACE__ . '\\Admin\\register_shop_display_settings' );
add_action( 'admin_post_publileaf_take_over_links', __NAMESPACE__ . '\\Admin\\take_over_links' );
add_action( 'add_meta_boxes_product', __NAMESPACE__ . '\\Admin\\add_shop_book_box' );
add_action( 'woocommerce_admin_process_product_object', __NAMESPACE__ . '\\Admin\\save_product_book' );
add_action( 'woocommerce_admin_process_variation_object', __NAMESPACE__ . '\\Admin\\save_variation_book', 10, 2 );
add_action( 'woocommerce_product_after_variable_attributes', __NAMESPACE__ . '\\Admin\\render_variation_book', 10, 3 );
add_action( 'admin_post_publileaf_cover_image', __NAMESPACE__ . '\\Catalogue\\serve_cover' );
add_action( 'admin_post_nopriv_publileaf_cover_image', __NAMESPACE__ . '\\Catalogue\\serve_cover' );
add_action( 'admin_post_publileaf_save_cover', __NAMESPACE__ . '\\Admin\\save_public_cover' );
add_action( 'admin_post_publileaf_preview_cover', __NAMESPACE__ . '\\Admin\\preview_cover' );
add_action( 'admin_post_publileaf_pdf_source', __NAMESPACE__ . '\\Admin\\send_pdf_source' );

add_shortcode( 'publileaf_sample', __NAMESPACE__ . '\\Catalogue\\sample_shortcode' );
add_action( 'admin_post_publileaf_read_sample', __NAMESPACE__ . '\\Catalogue\\serve_sample' );
add_action( 'admin_post_nopriv_publileaf_read_sample', __NAMESPACE__ . '\\Catalogue\\serve_sample' );
add_action( 'admin_post_publileaf_publish_sample', __NAMESPACE__ . '\\Admin\\save_public_sample' );

add_shortcode( 'publileaf_book', __NAMESPACE__ . '\\Catalogue\\book_shortcode' );
add_shortcode( 'publileaf_catalogue', __NAMESPACE__ . '\\Catalogue\\catalogue_shortcode' );
add_shortcode( 'publileaf_catalog', __NAMESPACE__ . '\\Catalogue\\catalogue_shortcode' );
add_shortcode( 'publileaf_snippet', __NAMESPACE__ . '\\Embeds\\snippet_shortcode' );
add_action( 'admin_post_publileaf_save_snippet', __NAMESPACE__ . '\\Admin\\save_snippet' );
add_action( 'admin_post_publileaf_save_listing', __NAMESPACE__ . '\\Admin\\save_public_listing' );
add_action( 'template_redirect', __NAMESPACE__ . '\\Catalogue\\catalogue_cache_headers' );
add_action( 'rest_api_init', __NAMESPACE__ . '\\Embeds\\register_book_picker' );
add_action( 'admin_post_publileaf_export_watermarked', __NAMESPACE__ . '\\Admin\\export_watermarked_edition' );

add_action( 'before_woocommerce_init', __NAMESPACE__ . '\\Commerce\\declare_compatibility' );
add_filter( 'login_redirect', __NAMESPACE__ . '\\Admin\\login_destination', 10, 3 );
// A form sent after the session has ended leads to the sign-in page instead of an empty error.
foreach ( array( 'archive_book', 'claim_storage', 'confirm_folder', 'confirm_storage', 'create_catalogue_page', 'create_folder', 'delete_book', 'end_copy', 'export_watermarked', 'hide_setup_hint', 'import_epub', 'make_sample', 'notify_readers', 'preorder_books', 'preorder_settings', 'publish_sample', 'relink', 'restore_edition', 'save_book', 'save_cover', 'save_listing', 'save_product', 'save_reservations', 'save_snippet', 'shop_import', 'shop_unlink', 'support_report', 'take_offline', 'variants', 'waiting_product' ) as $publileaf_form ) {
	add_action( 'admin_post_nopriv_publileaf_' . $publileaf_form, __NAMESPACE__ . '\\Admin\\send_to_sign_in' );
}
add_filter( 'woocommerce_prevent_admin_access', __NAMESPACE__ . '\\Commerce\\creator_admin_access', 1 );
add_filter( 'woocommerce_disable_admin_bar', __NAMESPACE__ . '\\Commerce\\creator_admin_access', 1 );
add_action( 'admin_post_publileaf_save_product', __NAMESPACE__ . '\\Admin\\save_book_product' );
add_action( 'admin_post_publileaf_waiting_product', __NAMESPACE__ . '\\Admin\\save_waiting_product' );
add_action( 'before_delete_post', __NAMESPACE__ . '\\Commerce\\return_adopted_product' );
add_action( 'admin_post_publileaf_shop_import', __NAMESPACE__ . '\\Admin\\save_shop_import' );
add_action( 'admin_post_publileaf_shop_unlink', __NAMESPACE__ . '\\Admin\\save_shop_unlink' );
add_filter( 'woocommerce_downloadable_file_allowed_mime_types', __NAMESPACE__ . '\\Commerce\\downloadable_mimes' );
// Late, so that no other filter turns a refused product back on.
add_filter( 'woocommerce_is_purchasable', __NAMESPACE__ . '\\Commerce\\purchasable', 1000, 2 );
add_filter( 'wp_insert_post_data', __NAMESPACE__ . '\\Commerce\\keep_unchecked_draft', 100, 2 );
add_filter( 'redirect_post_location', __NAMESPACE__ . '\\Commerce\\held_product_location', 10, 2 );
add_action( 'admin_notices', __NAMESPACE__ . '\\Commerce\\render_held_product' );
add_filter( 'woocommerce_download_product_filepath', __NAMESPACE__ . '\\Commerce\\verify_download_path', 1000, 5 );
add_filter( 'woocommerce_file_download_method', __NAMESPACE__ . '\\Commerce\\download_method', 1000, 2 );
add_filter( 'woocommerce_file_download_method', __NAMESPACE__ . '\\Commerce\\release_download_lock', PHP_INT_MAX );
add_filter( 'woocommerce_file_download_filename', __NAMESPACE__ . '\\Commerce\\download_filename', 20, 2 );
add_action( 'woocommerce_check_cart_items', __NAMESPACE__ . '\\Commerce\\validate_cart' );
// Before WooCommerce serves a download, which it does on init as well.
add_action( 'init', __NAMESPACE__ . '\\Commerce\\record_existing_sales', 5 );
add_action( 'init', __NAMESPACE__ . '\\Commerce\\record_existing_marks', 6 );
// The only hook that every way of copying a product runs.
add_action( 'woocommerce_product_duplicate_before_save', __NAMESPACE__ . '\\Commerce\\record_duplicate_sale', 10, 2 );
add_action( 'after_delete_post', __NAMESPACE__ . '\\Commerce\\forget_sale', 10, 2 );
add_filter( 'woocommerce_product_get_downloads', __NAMESPACE__ . '\\Commerce\\earlier_downloads', 10, 2 );
add_filter( 'woocommerce_is_downloadable', __NAMESPACE__ . '\\Commerce\\earlier_downloadable', 10, 2 );
add_action( 'linguacart_converted_to_editions', __NAMESPACE__ . '\\Commerce\\adopt_converted_variation', 10, 2 );
add_filter( 'linguacart_keeps_download_rights', __NAMESPACE__ . '\\Commerce\\keeps_download_rights', 10, 2 );
add_filter( 'woocommerce_available_variation', __NAMESPACE__ . '\\Commerce\\variation_notes', 10, 3 );
add_filter( 'woocommerce_is_purchasable', __NAMESPACE__ . '\\Commerce\\not_out_purchasable', 20, 2 );
add_filter( 'woocommerce_variation_is_purchasable', __NAMESPACE__ . '\\Commerce\\not_out_purchasable', 20, 2 );
add_filter( 'woocommerce_get_availability', __NAMESPACE__ . '\\Commerce\\not_out_availability', 20, 2 );
add_action( 'woocommerce_product_options_general_product_data', __NAMESPACE__ . '\\Commerce\\render_not_out_product' );
add_action( 'woocommerce_product_after_variable_attributes', __NAMESPACE__ . '\\Commerce\\render_not_out_variation', 10, 3 );
add_action( 'woocommerce_admin_process_product_object', __NAMESPACE__ . '\\Commerce\\save_not_out_product' );
add_action( 'woocommerce_admin_process_variation_object', __NAMESPACE__ . '\\Commerce\\save_not_out_variation', 10, 2 );
add_action( 'woocommerce_after_product_object_save', __NAMESPACE__ . '\\Commerce\\plan_edition_out' );
add_filter( 'linguacart_edition_meta_keys', __NAMESPACE__ . '\\Commerce\\not_out_edition_keys' );
add_action( 'woocommerce_before_pay_action', __NAMESPACE__ . '\\Commerce\\refuse_payment_before_out' );
add_action( 'woocommerce_checkout_validate_order_before_payment', __NAMESPACE__ . '\\Commerce\\refuse_block_payment_before_out', 10, 2 );
add_action( 'publileaf_edition_out', __NAMESPACE__ . '\\Commerce\\refresh_edition_page' );
add_action( 'linguacart_restored_from_editions', __NAMESPACE__ . '\\Commerce\\restore_converted_product' );
add_action( 'woocommerce_new_product_variation', __NAMESPACE__ . '\\Commerce\\clean_copied_variation' );
add_action( 'admin_post_publileaf_variants', __NAMESPACE__ . '\\Admin\\save_variants' );
add_filter( 'woocommerce_product_export_row_data', __NAMESPACE__ . '\\Commerce\\export_row_without_private_files', 1000, 2 );
add_filter( 'woocommerce_product_export_skip_meta_keys', __NAMESPACE__ . '\\Commerce\\export_skip_release_keys' );
add_filter( 'wxr_export_skip_postmeta', __NAMESPACE__ . '\\Commerce\\export_skip_private_meta', 10, 3 );
add_filter( 'rest_post_dispatch', __NAMESPACE__ . '\\Commerce\\hide_private_files_in_rest', 1000, 3 );
// Webhooks and the point of sale catalogue send products away without passing that filter.
add_filter( 'woocommerce_webhook_payload', __NAMESPACE__ . '\\Commerce\\without_private_files', 1000 );
add_filter( 'woocommerce_pos_catalog_map_product', __NAMESPACE__ . '\\Commerce\\without_private_files', 1000 );
// Before WooCommerce grants access at priority 10, so that no access exists without the decision;
// and again when access is granted by another way.
add_action( 'woocommerce_order_status_processing', __NAMESPACE__ . '\\Commerce\\note_order_copy', 9 );
add_action( 'woocommerce_order_status_completed', __NAMESPACE__ . '\\Commerce\\note_order_copy', 9 );
add_action( 'woocommerce_grant_product_download_permissions', __NAMESPACE__ . '\\Commerce\\note_order_copy' );
add_filter( 'woocommerce_downloadable_file_permission', __NAMESPACE__ . '\\Commerce\\note_given_copy', 10, 3 );
add_action( 'woocommerce_single_product_summary', __NAMESPACE__ . '\\Commerce\\copy_mark_product_note', 25 );
add_filter( 'woocommerce_get_item_data', __NAMESPACE__ . '\\Commerce\\copy_mark_cart_note', 10, 2 );
add_action( 'woocommerce_checkout_create_order_line_item', __NAMESPACE__ . '\\Commerce\\note_announced_name', 10, 3 );
add_action( 'woocommerce_email_order_meta', __NAMESPACE__ . '\\Commerce\\copy_mark_email_note', 10, 3 );
add_action( 'woocommerce_admin_order_data_after_billing_address', __NAMESPACE__ . '\\Commerce\\copy_mark_admin_note' );
// Help for buyers, before the shop's other notes in the email.
add_action( 'woocommerce_order_details_after_order_table', __NAMESPACE__ . '\\Commerce\\order_buyer_help', 5 );
add_action( 'woocommerce_after_account_downloads', __NAMESPACE__ . '\\Commerce\\account_buyer_help' );
add_action( 'woocommerce_email_order_meta', __NAMESPACE__ . '\\Commerce\\email_buyer_help', 5, 3 );
// The plugins screen says when book products are still on sale.
add_action( 'after_plugin_row_' . plugin_basename( __FILE__ ), __NAMESPACE__ . '\\Admin\\render_deactivation_hint' );
add_filter( 'woocommerce_order_table_search_query_meta_keys', __NAMESPACE__ . '\\Commerce\\search_copy_codes' );
add_filter( 'woocommerce_shop_order_search_fields', __NAMESPACE__ . '\\Commerce\\search_copy_codes' );
add_filter( 'woocommerce_hpos_admin_search_filters', __NAMESPACE__ . '\\Commerce\\copy_search_choice' );
add_filter( 'woocommerce_hpos_generate_where_for_search_filter', __NAMESPACE__ . '\\Commerce\\copy_search_condition', 10, 4 );
add_filter( 'woocommerce_privacy_export_order_personal_data', __NAMESPACE__ . '\\Commerce\\export_copy_code', 10, 2 );
// Books that are paid before they come out.
add_action( 'init', __NAMESPACE__ . '\\Commerce\\register_preorder_field', 20 );
add_action( 'woocommerce_single_product_summary', __NAMESPACE__ . '\\Commerce\\preorder_product_note', 24 );
add_filter( 'woocommerce_product_single_add_to_cart_text', __NAMESPACE__ . '\\Commerce\\preorder_button_text', 20, 2 );
add_filter( 'woocommerce_product_add_to_cart_text', __NAMESPACE__ . '\\Commerce\\preorder_button_text', 20, 2 );
add_filter( 'woocommerce_structured_data_product_offer', __NAMESPACE__ . '\\Commerce\\preorder_structured_data', 20, 2 );
add_filter( 'woocommerce_get_item_data', __NAMESPACE__ . '\\Commerce\\preorder_cart_day', 9, 2 );
add_action( 'woocommerce_checkout_create_order_line_item', __NAMESPACE__ . '\\Commerce\\note_preorder', 10, 3 );
add_filter( 'woocommerce_order_item_get_formatted_meta_data', __NAMESPACE__ . '\\Commerce\\preorder_item_day', 10, 2 );
add_action( 'woocommerce_review_order_before_payment', __NAMESPACE__ . '\\Commerce\\preorder_classic_notice' );
add_action( 'woocommerce_review_order_before_payment', __NAMESPACE__ . '\\Commerce\\classic_preorder_field', 11 );
add_action( 'woocommerce_after_checkout_validation', __NAMESPACE__ . '\\Commerce\\validate_classic_preorder', 10, 2 );
add_action( 'woocommerce_checkout_create_order', __NAMESPACE__ . '\\Commerce\\save_classic_preorder' );
add_action( 'woocommerce_store_api_checkout_update_order_from_request', __NAMESPACE__ . '\\Commerce\\save_block_preorder', 10, 2 );
add_action( 'woocommerce_checkout_validate_order_before_payment', __NAMESPACE__ . '\\Commerce\\validate_preorder_payment', 10, 2 );
add_filter( 'woocommerce_order_button_text', __NAMESPACE__ . '\\Commerce\\preorder_order_button', 20 );
add_filter( 'render_block_woocommerce/checkout-actions-block', __NAMESPACE__ . '\\Commerce\\preorder_block_button' );
add_filter( 'render_block_woocommerce/checkout-fields-block', __NAMESPACE__ . '\\Commerce\\preorder_fields_first' );
add_filter( 'render_block_woocommerce/checkout-fields-block', __NAMESPACE__ . '\\Commerce\\forget_ticked_boxes' );
add_action( 'woocommerce_pay_order_before_payment', __NAMESPACE__ . '\\Commerce\\pay_page_preorder' );
add_action( 'woocommerce_before_pay_action', __NAMESPACE__ . '\\Commerce\\validate_pay_page_preorder' );
add_action( 'woocommerce_email_order_meta', __NAMESPACE__ . '\\Commerce\\preorder_email_note', 9, 3 );
add_action( 'woocommerce_admin_order_data_after_billing_address', __NAMESPACE__ . '\\Commerce\\preorder_admin_note' );
add_filter( 'woocommerce_privacy_export_order_personal_data', __NAMESPACE__ . '\\Commerce\\export_preorder', 10, 2 );
add_action( 'init', __NAMESPACE__ . '\\Commerce\\schedule_deliveries' );
add_action( 'publileaf_deliver_preorders', __NAMESPACE__ . '\\Commerce\\deliver_preorders', 10, 0 );
// Before WooCommerce grants access and before the copies are settled.
add_action( 'woocommerce_order_status_processing', __NAMESPACE__ . '\\Commerce\\expect_delivery', 8 );
add_action( 'woocommerce_order_status_completed', __NAMESPACE__ . '\\Commerce\\expect_delivery', 8 );
add_action( 'woocommerce_payment_complete', __NAMESPACE__ . '\\Commerce\\expect_delivery', 8 );
add_action( 'woocommerce_order_status_completed', __NAMESPACE__ . '\\Commerce\\drop_double_access', 20 );
add_action( 'woocommerce_order_status_processing', __NAMESPACE__ . '\\Commerce\\grant_files_beside_preorders', 11 );
add_action( 'woocommerce_order_status_completed', __NAMESPACE__ . '\\Commerce\\grant_missing_files', 20 );
// After WooCommerce has run the chosen order action.
add_action( 'woocommerce_process_shop_order_meta', __NAMESPACE__ . '\\Commerce\\grant_after_regeneration', 60 );
add_action( 'woocommerce_grant_product_download_permissions', __NAMESPACE__ . '\\Commerce\\drop_early_access' );
add_filter( 'map_meta_cap', __NAMESPACE__ . '\\Commerce\\keep_awaited_product', 10, 4 );
add_filter( 'pre_delete_post', __NAMESPACE__ . '\\Commerce\\refuse_awaited_deletion', 10, 2 );
add_action( 'admin_notices', __NAMESPACE__ . '\\Admin\\render_awaited_product' );
add_action( 'wp_ajax_woocommerce_remove_variations', __NAMESPACE__ . '\\Commerce\\refuse_variation_removal', 1 );
add_action( 'wp_ajax_woocommerce_bulk_edit_variations', __NAMESPACE__ . '\\Commerce\\refuse_variation_removal', 1 );
add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\Commerce\\explain_refused_removal', 20 );
add_action( 'woocommerce_new_order_item', __NAMESPACE__ . '\\Commerce\\note_added_line', 10, 3 );
add_action( 'woocommerce_order_refunded', __NAMESPACE__ . '\\Commerce\\note_refund' );
add_action( 'woocommerce_refund_deleted', __NAMESPACE__ . '\\Commerce\\note_deleted_refund', 10, 2 );
add_filter( 'woocommerce_cod_process_payment_order_status', __NAMESPACE__ . '\\Commerce\\unpaid_until_money_came', 20, 2 );
add_filter( 'woocommerce_order_item_needs_processing', __NAMESPACE__ . '\\Commerce\\preorder_needs_processing', 20, 3 );
add_filter( 'woocommerce_order_is_download_permitted', __NAMESPACE__ . '\\Commerce\\preorder_download_permitted', 1000, 2 );
add_filter( 'woocommerce_get_item_downloads', __NAMESPACE__ . '\\Commerce\\hide_locked_files', 1000, 2 );
add_filter( 'woocommerce_customer_available_downloads', __NAMESPACE__ . '\\Commerce\\hide_locked_downloads', 1000 );
// Before the file is checked and marked.
add_filter( 'woocommerce_download_product_filepath', __NAMESPACE__ . '\\Commerce\\guard_preorder_download', 900, 5 );
add_filter( 'woocommerce_email_classes', __NAMESPACE__ . '\\Commerce\\register_release_email' );
add_filter( 'woocommerce_email_enabled_customer_completed_order', __NAMESPACE__ . '\\Commerce\\one_mail_for_delivery', 20, 2 );
add_filter( 'woocommerce_privacy_export_order_personal_data', __NAMESPACE__ . '\\Commerce\\export_download_consent', 10, 2 );
add_action( 'admin_menu', __NAMESPACE__ . '\\Admin\\register_preorder_page', 20 );
add_action( 'admin_post_publileaf_preorder_settings', __NAMESPACE__ . '\\Admin\\save_preorder_settings' );
add_action( 'admin_post_publileaf_preorder_books', __NAMESPACE__ . '\\Admin\\save_preorder_books' );
add_action( 'admin_init', __NAMESPACE__ . '\\Commerce\\register_consent_setting' );
add_action( 'admin_init', __NAMESPACE__ . '\\Admin\\add_privacy_policy_content' );
// After WooCommerce has started and after the translation hooks, which run at the default priority.
add_action( 'init', __NAMESPACE__ . '\\Commerce\\register_block_consent', 20 );
add_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_after', __NAMESPACE__ . '\\Commerce\\enqueue_block_checkout' );
add_action( 'woocommerce_review_order_before_submit', __NAMESPACE__ . '\\Commerce\\classic_consent_field' );
add_action( 'woocommerce_after_checkout_validation', __NAMESPACE__ . '\\Commerce\\validate_classic_consent', 10, 2 );
add_action( 'woocommerce_checkout_create_order', __NAMESPACE__ . '\\Commerce\\save_classic_consent' );
add_action( 'woocommerce_store_api_checkout_update_order_from_request', __NAMESPACE__ . '\\Commerce\\save_block_consent', 10, 2 );
add_action( 'woocommerce_email_order_meta', __NAMESPACE__ . '\\Commerce\\consent_email_note', 10, 3 );
add_action( 'woocommerce_admin_order_data_after_billing_address', __NAMESPACE__ . '\\Commerce\\consent_admin_note' );
add_filter( 'woocommerce_filter_fields_for_order_confirmation', __NAMESPACE__ . '\\Commerce\\hide_consent_field', 10, 4 );
add_filter( 'woocommerce_admin_shipping_fields', __NAMESPACE__ . '\\Commerce\\hide_consent_admin_field', 20 );
add_filter( 'render_block_woocommerce/order-confirmation-additional-fields-wrapper', __NAMESPACE__ . '\\Commerce\\drop_empty_order_details' );
add_filter( 'woocommerce_privacy_export_order_personal_data', __NAMESPACE__ . '\\Commerce\\export_consent', 10, 2 );

// Readers ask for a message about a book that is not out yet.
add_shortcode( 'publileaf_notify', __NAMESPACE__ . '\\Reservations\\form_shortcode' );
// Before WordPress looks for a nicer address of the front page.
add_action( 'template_redirect', __NAMESPACE__ . '\\Reservations\\handle_page', 0 );
add_action( 'init', __NAMESPACE__ . '\\Reservations\\schedule_purge' );
add_action( 'publileaf_purge_reservations', __NAMESPACE__ . '\\Reservations\\purge' );
add_action( 'after_delete_post', __NAMESPACE__ . '\\Reservations\\forget_book', 10, 2 );
add_filter( 'wpmu_drop_tables', __NAMESPACE__ . '\\Reservations\\drop_with_site' );
add_filter( 'wp_privacy_personal_data_exporters', __NAMESPACE__ . '\\Reservations\\register_exporter' );
add_filter( 'wp_privacy_personal_data_erasers', __NAMESPACE__ . '\\Reservations\\register_eraser' );
add_action( 'admin_post_publileaf_save_reservations', __NAMESPACE__ . '\\Admin\\save_reservation_settings' );
add_action( 'admin_init', __NAMESPACE__ . '\\Admin\\register_reservation_consent' );
add_filter( 'user_has_cap', __NAMESPACE__ . '\\Reservations\\grant_addresses_to_administrators' );
add_action( 'admin_menu', __NAMESPACE__ . '\\Admin\\register_reservation_page', 11 );
add_action( 'admin_post_publileaf_notify_readers', __NAMESPACE__ . '\\Admin\\notify_readers' );
add_action( 'publileaf_send_notifications', __NAMESPACE__ . '\\Reservations\\send_portion' );

// Links to review copies and gifts.
add_action( 'template_redirect', __NAMESPACE__ . '\\Copies\\handle_page', 0 );
add_action( 'after_delete_post', __NAMESPACE__ . '\\Copies\\forget_book', 10, 2 );
add_filter( 'wpmu_drop_tables', __NAMESPACE__ . '\\Copies\\drop_with_site' );
add_action( 'admin_menu', __NAMESPACE__ . '\\Admin\\register_copy_page', 11 );
add_action( 'admin_post_publileaf_end_copy', __NAMESPACE__ . '\\Admin\\end_copy' );
