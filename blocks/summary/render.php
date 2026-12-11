<?php
/**
 * Front-end (and editor preview) output of the TL;DR Summary block.
 *
 * Variables provided by WordPress:
 *
 * @var array     $attributes Block attributes.
 * @var string    $content    Inner content (unused).
 * @var \WP_Block $block      Block instance; context holds the current post ID.
 *
 * @package Tersora
 */

defined( 'ABSPATH' ) || exit;

if ( Tersora\Summarizer::is_preparing() ) {
	return;
}

$ali_tldr_post_id = isset( $block->context['postId'] ) ? (int) $block->context['postId'] : (int) get_the_ID();
$ali_tldr_html    = $ali_tldr_post_id ? Tersora\Frontend::render( $ali_tldr_post_id ) : '';

if ( '' === $ali_tldr_html ) {
	return;
}
?>
<div <?php echo get_block_wrapper_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by core. ?>>
	<?php echo $ali_tldr_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts in Frontend::render(). ?>
</div>
