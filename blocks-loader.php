<?php
/**
 * Hooks the blocks component to WordPress.
 *
 * @package     wpum-blocks
 * @copyright   Copyright (c) 2020 WP User Manager
 * @license     http://opensource.org/licenses/gpl-2.0.php GNU Public License
 * @since       0.1.0
 */

class WPUM_Blocks {

	/**
	 * @var WPUM_Blocks
	 */
	protected static $instance;

	protected $loader;

	private function __construct() {
	}

	/**
	 * Get instance.
	 *
	 * @return static
	 * @since
	 * @access static
	 */
	public static function get_instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
			self::$instance->init();
		}

		return self::$instance;
	}

	public function init() {
		/**
		 * Register the WP User Manager blocks category for the block editor.
		 */
		add_filter( 'block_categories_all', function ( $categories ) {
			return array_merge( $categories, array(
				array(
					'slug'  => 'wpum',
					'title' => 'WP User Manager',
				),
			) );
		} );

		/**
		 * Start the blocks up
		 */
		$this->loader = new WPUserManagerBlocks\Loader();
		$this->loader->init();

		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_scripts' ), 1 );
		add_action( 'wp_loaded', array( $this, 'register_block_attrs' ), 100 );
		add_action( 'rest_api_init', array( $this, 'register_roles_route' ) );
		add_action( 'render_block', array( $this, 'maybe_restrict_content' ), 10, 2 );
		add_filter( 'get_the_excerpt', array( $this, 'maybe_restrict_excerpt' ), 11, 2 );
		add_action( 'widget_display_callback', array( $this, 'maybe_restrict_widget' ), 10, 3 );
		add_action( 'widget_update_callback', array( $this, 'update_legacy_widget' ), 10, 2 );
	}

	public function enqueue_scripts() {
		wp_enqueue_script( 'wpum-blocks', WPUM_PLUGIN_URL . 'vendor/wp-user-manager/wpum-blocks/build/index.js', [
			'wp-blocks',
			'wp-i18n',
			'wp-element',
			'wp-components',
			'wp-editor',
			'lodash',
		], WPUM_VERSION );

		wp_enqueue_style( 'wpum-blocks-admin', WPUM_PLUGIN_URL . 'vendor/wp-user-manager/wpum-blocks/build/style.css', [], WPUM_VERSION );
		wp_enqueue_style( 'wpum-blocks-admin-style', WPUM_PLUGIN_URL . 'assets/css/wpum.min.css', false, WPUM_VERSION );

		wp_localize_script( 'wpum-blocks', 'wpum_blocks', $this->loader->get_js_vars() );
	}

	/**
	 * Add Custom Attributes needed for src/extensions/ to all blocks
	 *
	 * This is needed because serverSideRender component isn’t able to handle the extra props passed to it.
	 *
	 * src: https://github.com/Codeinwp/blocks-css/pull/5/files
	 */
	public function register_block_attrs() {
		$registered_blocks = WP_Block_Type_Registry::get_instance()->get_all_registered();

		foreach ( $registered_blocks as $name => $block ) {

			$block->attributes['wpum_restrict_type']  = array(
				'type'    => 'string',
				'default' => "wpum_restrict_type_state",
			);
			$block->attributes['wpum_hide_state_in']  = array(
				'type'    => 'boolean',
				'default' => false,
			);
			$block->attributes['wpum_hide_state_out'] = array(
				'type'    => 'boolean',
				'default' => false,
			);
			$block->attributes['wpum_hide_users']     = array(
				'type' => 'array',
			);
			$block->attributes['wpum_restrict_show_message']     = array(
				'type' => 'array',
			);
			$block->attributes['wpum_hide_roles']     = array(
				'type' => 'array',
			);
			$block->attributes['wpum_restrict_users']     = array(
				'type' => 'array',
			);
			$block->attributes['wpum_restrict_state'] = array(
				'type' => 'array',
			);
		}
	}

	public function register_roles_route() {
		register_rest_route( 'wp-user-manager', 'user-roles', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_user_roles' ),
			'permission_callback' => function () {
				return current_user_can( 'edit_posts' );
			},
		) );
	}

	/**
	 * Parse Blocks through render_block fn.
	 *
	 * @param string $block_content Content output per block from Gutenberg.
	 * @param array  $block         Array of block contents, attributes etc.
	 *
	 * @return string $block_content Modified Block Content.
	 */
	public function maybe_restrict_content( $block_content, $block ) {
		if ( $this->is_editor_request() && $this->current_user_can_edit() ) {
			// Always show the block content in the editor
			return $block_content;
		}

		$attrs = $block['attrs'];

		if ( empty( $attrs ) || ! $this->is_restricted( $attrs ) ) {
			return $block_content;
		}

		$show_message = true;
		if ( isset( $attrs['wpum_restrict_show_message'] ) && ! $attrs['wpum_restrict_show_message'] ) {
			$show_message = false;
		}

		return $show_message ? $this->get_restricted_message() : '';
	}

	/**
	 * Whether a block's restriction settings hide it from the current user.
	 *
	 * @param array $attrs Block attributes.
	 *
	 * @return bool
	 */
	protected function is_restricted( $attrs ) {
		if ( isset( $attrs['wpum_restrict_state_in'] ) && $attrs['wpum_restrict_state_in'] && ! is_user_logged_in() ) {
			return true;
		}

		// The user state setting only applies to the state type, or to blocks saved before
		// there were types. A role or user block can still hold the state chosen before its
		// type was changed, and the editor no longer shows it.
		$is_state_type = empty( $attrs['wpum_restrict_type'] ) || 'wpum_restrict_type_state' === $attrs['wpum_restrict_type'];

		if ( $is_state_type && ! empty( $attrs['wpum_restrict_state'] ) && 'in' === $attrs['wpum_restrict_state'] && ! is_user_logged_in() ) {
			return true;
		}

		if ( $is_state_type && ! empty( $attrs['wpum_restrict_state'] ) && 'out' === $attrs['wpum_restrict_state'] && is_user_logged_in() ) {
			return true;
		}

		// Logged in and logged out restrictions are checked above. A block whose type is
		// left at, or saved as, the default state type is otherwise open to everyone.
		if ( $is_state_type ) {
			return false;
		}

		if ( 'wpum_restrict_type_role' === $attrs['wpum_restrict_type'] ) {
			$allowed_roles = empty( $attrs['wpum_restrict_roles'] ) || ! is_array( $attrs['wpum_restrict_roles'] ) ? array() : $attrs['wpum_restrict_roles'];
			$allowed_roles = array_map( 'trim', $allowed_roles );
			$current_user  = wp_get_current_user();
			if ( is_user_logged_in() && array_intersect( wpum_get_user_access_roles( $current_user ), $allowed_roles ) ) {
				return false;
			}
		}

		if ( 'wpum_restrict_type_user' === $attrs['wpum_restrict_type'] ) {
			$allowed_users = empty( $attrs['wpum_restrict_users'] ) || ! is_array( $attrs['wpum_restrict_users'] ) ? array() : $attrs['wpum_restrict_users'];
			$allowed_users = array_map( 'trim', $allowed_users );
			if ( is_user_logged_in() && in_array( wp_get_current_user()->ID, $allowed_users ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether this request is the block editor loading a post.
	 *
	 * @return bool
	 */
	protected function is_editor_request() {
		return ( is_admin() && isset( $_GET['action'] ) && $_GET['action'] === 'edit' ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST && isset( $_GET['context'] ) && $_GET['context'] === 'edit' );
	}

	/**
	 * Build the automatic excerpt without the blocks the current user can't see.
	 *
	 * WordPress renders the inner blocks of Group and Columns blocks one by one
	 * when it builds an automatic excerpt (excerpt_remove_blocks()), so the
	 * wrapper's render_block filter never runs and its restriction is skipped.
	 * The excerpt feeds the REST API, RSS and Atom feeds, search results and
	 * the Post Excerpt block.
	 *
	 * @param string           $excerpt The excerpt.
	 * @param WP_Post|int|null $post    The post.
	 *
	 * @return string
	 */
	public function maybe_restrict_excerpt( $excerpt, $post = null ) {
		$post = get_post( $post );

		if ( empty( $post ) || '' !== trim( $post->post_excerpt ) ) {
			// A hand-written excerpt is the author's choice.
			return $excerpt;
		}

		if ( false === strpos( $post->post_content, 'wpum_restrict' ) || ! has_blocks( $post->post_content ) || post_password_required( $post ) ) {
			return $excerpt;
		}

		if ( $this->is_editor_request() && current_user_can( 'edit_post', $post->ID ) ) {
			return $excerpt;
		}

		$removed = false;
		$blocks  = $this->remove_restricted_blocks( parse_blocks( $post->post_content ), $removed );

		if ( ! $removed ) {
			return $excerpt;
		}

		$filtered               = clone $post;
		$filtered->post_content = serialize_blocks( $blocks );
		$filtered->filter       = 'raw';

		return wp_trim_excerpt( '', $filtered );
	}

	/**
	 * Remove the blocks the current user can't see, with everything inside them.
	 *
	 * @param array $blocks  Parsed blocks.
	 * @param bool  $removed Set to true when a block is removed.
	 *
	 * @return array
	 */
	protected function remove_restricted_blocks( $blocks, &$removed ) {
		$kept = array();

		foreach ( $blocks as $block ) {
			if ( ! empty( $block['attrs'] ) && $this->is_restricted( $block['attrs'] ) ) {
				$removed = true;
				continue;
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				// innerContent holds a null where each inner block goes, so drop
				// the placeholder along with the block.
				$inner_blocks  = array();
				$inner_content = array();
				$index         = 0;

				foreach ( $block['innerContent'] as $chunk ) {
					if ( null !== $chunk ) {
						$inner_content[] = $chunk;
						continue;
					}

					if ( ! isset( $block['innerBlocks'][ $index ] ) ) {
						continue;
					}

					$inner = $this->remove_restricted_blocks( array( $block['innerBlocks'][ $index ] ), $removed );
					$index++;

					if ( $inner ) {
						$inner_blocks[]  = $inner[0];
						$inner_content[] = null;
					}
				}

				$block['innerBlocks']  = $inner_blocks;
				$block['innerContent'] = $inner_content;
			}

			$kept[] = $block;
		}

		return $kept;
	}

	/**
	 * The editor shows restricted blocks so they can be edited, but only to
	 * users who can edit the post. The request arguments alone are not enough.
	 *
	 * @return bool
	 */
	protected function current_user_can_edit() {
		$post_id = get_the_ID();

		return $post_id ? current_user_can( 'edit_post', $post_id ) : current_user_can( 'edit_posts' );
	}

	/**
	 * @return string
	 */
	public function get_restricted_message( $widget = false ) {
		global $wpum_restricted_id, $post;

		if ( ! empty( $wpum_restricted_id ) && $wpum_restricted_id === $post->ID && $widget ) {
			return '';
		}

		if ( ! isset( $post->ID ) ) {
			return '';
		}

		$wpum_restricted_id = $post->ID;

		ob_start();
		$login_page = get_permalink( wpum_get_core_page_id( 'login' ) );
		$login_page = add_query_arg( [
			'redirect_to' => get_permalink(),
		], $login_page );

		$message = sprintf( __( 'This content is available to members only. Please <a href="%1$s">login</a> or <a href="%2$s">register</a> to view this area.', 'wp-user-manager' ), $login_page, get_permalink( wpum_get_core_page_id( 'register' ) ) );

		/**
		 * Filter: allow developers to modify the content restriction shortcode message.
		 *
		 * @param string $message the original message.
		 *
		 * @return string
		 */
		$message = apply_filters( 'wpum_content_restriction_message', $message );

		WPUM()->templates->set_template_data( [
			'message' => $message,
		] )->get_template_part( 'messages/general', 'warning' );

		$output = ob_get_clean();

		return $output;
	}

	function get_user_roles() {
		global $wp_roles;

		$roles      = array();
		$user_roles = $wp_roles->roles;

		foreach ( $user_roles as $key => $role ) {
			$roles[] = array(
				'value' => $key,
				'label' => $role['name'],
			);
		}

		return $roles;
	}

	/**
	 * support for legacy widget
	 *
	 */
	public function maybe_restrict_widget( $instance, $widget, $args ) {
		global $pagenow;

		if ( ( ( is_admin() && isset( $pagenow ) && $pagenow == 'widgets.php' ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) && current_user_can( 'edit_theme_options' ) ) {
			return $instance;
		}

		$show_message = true;

		if ( isset( $instance['wpum_restrict_show_message'] ) && ! $instance['wpum_restrict_show_message'] ) {
			$show_message = false;
		}

		if ( isset( $instance['wpum_restrict_type'] ) && 'wpum_restrict_type_state' === $instance['wpum_restrict_type'] && ! empty( $instance['wpum_restrict_state'] ) && 'in' === $instance['wpum_restrict_state'] && ! is_user_logged_in() ) {
			echo $show_message ? $this->get_restricted_message() : '';
			return false;
		}


		if ( isset( $instance['wpum_restrict_type'] ) && 'wpum_restrict_type_state' === $instance['wpum_restrict_type'] && ! empty( $instance['wpum_restrict_state'] ) && 'in' === $instance['wpum_restrict_state'] && is_user_logged_in() ) {
			return $instance;
		}

		if ( isset( $instance['wpum_restrict_type'] ) && 'wpum_restrict_type_state' === $instance['wpum_restrict_type'] && ! empty( $instance['wpum_restrict_state'] ) && 'out' === $instance['wpum_restrict_state'] && is_user_logged_in() ) {
			echo $show_message ? $this->get_restricted_message() : '';
			return false;
		}

		if ( isset( $instance['wpum_restrict_type'] ) && 'wpum_restrict_type_state' === $instance['wpum_restrict_type'] && ! empty( $instance['wpum_restrict_state'] ) && 'out' === $instance['wpum_restrict_state'] && ! is_user_logged_in() ) {
			return $instance;
		}

		// Logged in and logged out restrictions are checked above. A widget with no type, or
		// saved as the state type with "Show to all users", is open to everyone, as for blocks.
		if ( empty( $instance['wpum_restrict_type'] ) || 'wpum_restrict_type_state' === $instance['wpum_restrict_type'] ) {
			return $instance;
		}

		if ( 'wpum_restrict_type_role' === $instance['wpum_restrict_type'] ) {
			$allowed_roles = empty( $instance['wpum_restrict_roles'] ) || ! is_array( $instance['wpum_restrict_roles'] ) ? array() : $instance['wpum_restrict_roles'];
			$allowed_roles = array_map( 'trim', $allowed_roles );
			$current_user  = wp_get_current_user();

			if ( is_user_logged_in() && array_intersect( wpum_get_user_access_roles( $current_user ), $allowed_roles ) ) {
				return $instance;
			}
		}

		if ( 'wpum_restrict_type_user' === $instance['wpum_restrict_type'] ) {
			$allowed_users = empty( $instance['wpum_restrict_users'] ) || ! is_array( $instance['wpum_restrict_users'] ) ? array() : $instance['wpum_restrict_users'];
			$allowed_users = array_map( 'trim', $allowed_users );
			if ( is_user_logged_in() && in_array( wp_get_current_user()->ID, $allowed_users ) ) {
				return $instance;
			}
		}

		echo $show_message ? $this->get_restricted_message() : '';
		return false;

	}

	public function update_legacy_widget( $instance, $new ) {
		$controls = [
			'wpum_restrict_type',
			'wpum_restrict_state',
			'wpum_restrict_users',
			'wpum_restrict_roles',
			'wpum_restrict_show_message',
		];

		foreach ( $controls as $control ) {
			if ( isset( $new[ $control ] ) ) {
				$instance[ $control ] = $new[ $control ];
			} else {
				unset( $instance[ $control ] );
			}
		}

		return $instance;
	}

}
