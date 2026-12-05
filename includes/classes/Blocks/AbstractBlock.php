<?php
/**
 * Helper methods for a block.
 *
 * @package     wpum-blocks
 * @copyright   Copyright (c) 2020, WP User Manager
 * @license     http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since       0.1.0
 */

namespace WPUserManagerBlocks\Blocks;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

abstract class AbstractBlock {

	protected $name;
	protected $shortcode_function;

	abstract protected function get_labels();

	abstract protected function get_attributes();

	/**
	 * Handles output of the block.
	 *
	 * @param array $attributes settings sent through.
	 *
	 * @return string
	 */
	public function render_callback( $attributes ) {
		$output = call_user_func( apply_filters( 'wpum_blocks_block_callback', $this->shortcode_function, $this->name ), $attributes );

		return is_string( $output ) ? self::escape_shortcode_brackets( $output ) : $output;
	}

	/**
	 * Block output goes into the post content before WordPress runs shortcodes
	 * on it, so any square brackets in it, such as a submitted value repeated in
	 * a form error or text from a user's profile, would be parsed as shortcodes.
	 * Encode them so they display as typed. The browser decodes the entities in
	 * text and attribute values. Script and style contents are left as they are,
	 * because entities are not decoded there.
	 *
	 * The entities are zero-padded because a block can render inside a do_shortcode()
	 * pass, and unescape_invalid_shortcodes() at the end of that pass turns &#91; and
	 * &#93; back into brackets. It leaves &#091; and &#093; alone. Brackets that are
	 * already entities, such as &#91; in a profile field that esc_html() leaves as it
	 * is, are rewritten the same way.
	 *
	 * @param string $output Block output.
	 *
	 * @return string
	 */
	public static function escape_shortcode_brackets( $output ) {
		if ( false === strpos( $output, '[' ) && false === strpos( $output, ']' ) && false === strpos( $output, '&' ) ) {
			return $output;
		}

		$parts = preg_split( '#(<script\b[^>]*>.*?</script>|<style\b[^>]*>.*?</style>)#is', $output, -1, PREG_SPLIT_DELIM_CAPTURE );

		if ( false === $parts ) {
			return self::encode_shortcode_brackets( $output );
		}

		foreach ( $parts as $i => $part ) {
			if ( 1 === $i % 2 ) {
				continue;
			}

			$parts[ $i ] = self::encode_shortcode_brackets( $part );
		}

		return implode( '', $parts );
	}

	/**
	 * Writes square brackets, and the character references for them, as &#091; and &#093;.
	 *
	 * Covers decimal and hexadecimal references in any case, with any number of leading
	 * zeros and with or without the closing semicolon, and the named references.
	 *
	 * @param string $html HTML without script or style elements.
	 *
	 * @return string
	 */
	protected static function encode_shortcode_brackets( $html ) {
		if ( false !== strpos( $html, '&' ) ) {
			$encoded = preg_replace(
				array(
					'/&#(?:0*91(?![0-9])|[xX]0*5[bB](?![0-9a-fA-F]));?|&(?:lsqb|lbrack);/i',
					'/&#(?:0*93(?![0-9])|[xX]0*5[dD](?![0-9a-fA-F]));?|&(?:rsqb|rbrack);/i',
				),
				array( '&#091;', '&#093;' ),
				$html
			);

			// Should the pattern fail, stop any numeric reference from being decoded.
			$html = is_string( $encoded ) ? $encoded : str_replace( '&#', '&amp;#', $html );
		}

		return str_replace( array( '[', ']' ), array( '&#091;', '&#093;' ), $html );
	}

	public function register() {
		add_filter( 'wpum_blocks', function ( $blocks ) {
			$blocks[ $this->name ] = array(
				'labels'     => $this->get_labels(),
				'attributes' => $this->get_attributes(),
			);

			return $blocks;
		} );

		register_block_type( 'wpum/' . $this->name, [
			'attributes'      => $this->get_attributes(),
			'render_callback' => [ $this, 'render_callback' ],
		] );
	}
}
