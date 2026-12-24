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
		__( 'If you are asked to agree to the start of a download before the withdrawal period ends, your order records that you did, with the text and the time. It serves as proof. This is part of an export of your personal data and stays with the order, also when the order is anonymised.', 'publileaf' ),
		__( 'If you preorder a book, your order also keeps the text you confirmed with its time, the promised day and the time of delivery. This is needed to deliver the book and to prove what was agreed. On the day the book comes out you get an email with the download link at the address of your order.', 'publileaf' ),
		__( 'If a book is sold with a copy mark, your order gets a random code that is written into the EPUB and comic files you download. The code is stored with the order, is part of an export of your personal data and stays with the order, also when the order is anonymised. For some books the files also show the name from your billing details; the shop says so before you buy. The files do not hold your email or postal address.', 'publileaf' ),
		__( 'When a book is saved for approval, approved or sent back, this website sends an email with its title, the name of the account and, if it is sent back, the reason to the accounts concerned.', 'publileaf' ),
		__( 'This website notes which account chose, approved, withdrew, archived or deleted a book, and when. The notes go with the book; for the books deleted last, the name of the book stays with the time and the number of the account.', 'publileaf' ),
		__( 'If you ask for a message about a book that is not out yet, this website stores your email address, the book, your language, what you agreed to and the times. It is used for one email to confirm your address and one when the book is out. The legal basis is your consent (Article 6(1)(a) GDPR). You can withdraw it at any time with the link in every email; your address is then deleted at once. An address that is not confirmed is deleted after 7 days, a confirmed one 30 days after the message and in any case after 24 months. To prevent abuse, the website counts how often the form is sent. For this it uses check codes made from your internet address and your email address, which are removed after about two days at the latest. The legal basis for this is our legitimate interest in preventing abuse (Article 6(1)(f) GDPR).', 'publileaf' ),
		__( 'If you get a link to a review copy or a gift, this website stores a random code for the link and how often each file was downloaded, together with a note of the publisher. The EPUB and comic files carry the code. It names no person.', 'publileaf' ),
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
