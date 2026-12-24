<?php
/**
 * What a site owner may want to say about PubliLeaf in the privacy policy.
 *
 * @package PubliLeaf
 */

namespace PubliLeaf\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The suggested text. The owner decides what of it applies.
 */
function privacy_policy_content(): string {
	// WordPress keeps the books of a deleted account, except when a network deletes it everywhere.
	$accounts = is_multisite()
		? __( 'When an account that created books is removed from this website, the books stay with their files and everything published about them. When an account that still belongs to this website is deleted from the whole network, its books are deleted from this website, but their files stay on the server. Ask us if you want them removed.', 'publileaf' )
		: __( 'When an account that created books is deleted, the books stay on this website with their files and everything published about them, even if the content of the account is deleted with it. Ask us if you want them removed.', 'publileaf' );

	$paragraphs = array(
		__( 'People who publish books on this website upload book files and enter details such as the title and the name of the author. The files are kept in a private folder on the web server. Visitors see only what was approved for publication, such as a cover, a description and a reading sample.', 'publileaf' ),
		__( 'If you change the text size or the colours while reading a sample, or ask to keep your place in a book, your browser stores this. This website does not receive it and sets no cookie for it.', 'publileaf' ),
		__( 'If you are asked at checkout to consent to an immediate download, your order records that you did, in some checkouts with the time. This is part of an export of your personal data and stays with the order, also when the order is anonymised.', 'publileaf' ),
		__( 'If a book is sold with a copy mark, your order gets a random code that is written into the EPUB and comic files you download. The code is stored with the order, is part of an export of your personal data and stays with the order, also when the order is anonymised. For some books the files also show the name from your billing details; the shop says so before you buy. The files do not hold your email or postal address.', 'publileaf' ),
		__( 'When a book is saved for approval, approved or sent back, this website sends an email with its title, the name of the account and, if it is sent back, the reason to the accounts concerned.', 'publileaf' ),
		$accounts,
		__( 'The book software of this website, PubliLeaf, sends none of this to other services.', 'publileaf' ),
	);

	$content = '<p class="privacy-policy-tutorial">' . esc_html__( 'Suggested text about what PubliLeaf stores. Check it against how you use PubliLeaf and your shop. It is no legal advice.', 'publileaf' ) . '</p>';
	foreach ( $paragraphs as $paragraph ) {
		$content .= '<p>' . esc_html( $paragraph ) . '</p>';
	}
	return $content;
}

/**
 * Offer it under Settings, Privacy.
 */
function add_privacy_policy_content(): void {
	wp_add_privacy_policy_content( 'PubliLeaf', wp_kses_post( privacy_policy_content() ) );
}
