<?php
/**
 * Plugin Name:       Empowercloud Launch Preview
 * Description:       Preview a redesign on your live site before launch: a different menu, a new home page and draft pages at their real addresses, seen only by people you choose. Go live in one click, and undo it if needed.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Empower WordPress
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       empowercloud-launch-preview
 *
 * @package Empowercloud_Launch_Preview
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EMPOWERCLOUD_LAUNCH_PREVIEW_VERSION', '1.0.0' );

/**
 * Everything lives in this one class.
 */
final class Empowercloud_Launch_Preview {

	const OPTION   = 'empowercloud_launch_preview_settings';
	const SNAPSHOT = 'empowercloud_launch_preview_last_launch';
	const COOKIE   = 'empowercloud_launch_preview';
	const QUERY    = 'empowercloud_launch_preview';
	const PAGE     = 'empowercloud-launch-preview';

	/** @var array|null */
	private static $settings = null;
	/** @var array */
	private static $path_cache = array();
	/** @var array|null */
	private static $path_map = null;
	/** @var bool|null */
	private static $active = null;

	/**
	 * Hook everything up.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'toggle' ) );
		add_filter( 'theme_mod_nav_menu_locations', array( __CLASS__, 'filter_menu_locations' ) );
		add_filter( 'pre_option_page_on_front', array( __CLASS__, 'filter_page_on_front' ) );
		add_filter( 'pre_option_show_on_front', array( __CLASS__, 'filter_show_on_front' ) );
		add_filter( 'request', array( __CLASS__, 'route' ) );
		add_filter( 'page_link', array( __CLASS__, 'filter_page_link' ), 10, 2 );
		add_filter( 'wp_setup_nav_menu_item', array( __CLASS__, 'filter_menu_item' ) );
		add_filter( 'render_block_data', array( __CLASS__, 'filter_navigation_block' ) );
		add_filter( 'block_core_navigation_render_inner_blocks', array( __CLASS__, 'filter_navigation_inner_blocks' ) );
		add_action( 'send_headers', array( __CLASS__, 'no_cache' ) );
		add_action( 'wp_footer', array( __CLASS__, 'banner' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
		add_filter( 'display_post_states', array( __CLASS__, 'post_states' ), 10, 2 );

		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
			add_action( 'admin_post_empowercloud_launch_preview_save', array( __CLASS__, 'handle_save' ) );
			add_action( 'admin_post_empowercloud_launch_preview_go_live', array( __CLASS__, 'handle_go_live' ) );
			add_action( 'admin_post_empowercloud_launch_preview_undo', array( __CLASS__, 'handle_undo' ) );
			add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'action_links' ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Saved settings with defaults.
	 *
	 * menus: location => menu term ID shown in preview.
	 * front: page ID used as the home page in preview (0 = same as live).
	 * pages: draft page ID => published page ID it replaces (0 = new page at its own address).
	 * cap:   capability needed to see the preview.
	 *
	 * @return array
	 */
	public static function settings() {
		if ( null === self::$settings ) {
			$saved          = get_option( self::OPTION, array() );
			self::$settings = wp_parse_args(
				is_array( $saved ) ? $saved : array(),
				array(
					'menus' => array(),
					'navs'  => array(),
					'front' => 0,
					'pages' => array(),
					'cap'   => 'manage_options',
				)
			);
		}
		return self::$settings;
	}

	/**
	 * Who may pick each preview audience.
	 *
	 * @return array capability => label
	 */
	private static function audiences() {
		return array(
			'manage_options'    => __( 'Administrators only', 'empowercloud-launch-preview' ),
			'edit_others_pages' => __( 'Editors and administrators', 'empowercloud-launch-preview' ),
		);
	}

	/**
	 * Can the current user see the preview?
	 *
	 * @return bool
	 */
	public static function can_preview() {
		$cap = self::settings()['cap'];
		if ( ! isset( self::audiences()[ $cap ] ) ) {
			$cap = 'manage_options';
		}
		return is_user_logged_in() && current_user_can( $cap );
	}

	/**
	 * Is preview switched on for this front-end request?
	 *
	 * @return bool
	 */
	public static function is_active() {
		if ( null !== self::$active ) {
			return self::$active;
		}
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		if ( ! did_action( 'init' ) ) {
			return false; // The user is not known yet; do not cache the answer.
		}
		self::$active = ! empty( $_COOKIE[ self::COOKIE ] ) && self::can_preview();
		return self::$active;
	}

	/**
	 * Link that turns preview on or off for the current user.
	 *
	 * @param bool   $on  Turn on (true) or off (false).
	 * @param string $url Where to land afterwards.
	 * @return string
	 */
	public static function toggle_url( $on, $url = '' ) {
		$url = $url ? $url : home_url( '/' );
		return wp_nonce_url( add_query_arg( self::QUERY, $on ? '1' : '0', $url ), 'empowercloud_launch_preview_toggle' );
	}

	/**
	 * Handle ?empowercloud_launch_preview=1 / 0.
	 */
	public static function toggle() {
		if ( ! isset( $_GET[ self::QUERY ], $_GET['_wpnonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'empowercloud_launch_preview_toggle' ) || ! self::can_preview() ) {
			return;
		}
		$on = '1' === sanitize_text_field( wp_unslash( $_GET[ self::QUERY ] ) );
		setcookie(
			self::COOKIE,
			$on ? '1' : '',
			array(
				'expires'  => $on ? 0 : time() - HOUR_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
		wp_safe_redirect( remove_query_arg( array( self::QUERY, '_wpnonce' ) ) );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* What changes while preview is on                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Swap menus in their theme locations.
	 *
	 * @param mixed $locations Theme menu locations.
	 * @return mixed
	 */
	public static function filter_menu_locations( $locations ) {
		if ( ! self::is_active() ) {
			return $locations;
		}
		$locations = (array) $locations;
		foreach ( self::settings()['menus'] as $location => $menu_id ) {
			if ( $menu_id ) {
				$locations[ $location ] = (int) $menu_id;
			}
		}
		return $locations;
	}

	/**
	 * Block themes: a Navigation block shows the preview navigation menu instead.
	 *
	 * @param array $block Parsed block.
	 * @return array
	 */
	public static function filter_navigation_block( $block ) {
		if ( ! isset( $block['blockName'] ) || ! self::is_active() ) {
			return $block;
		}
		$s = self::settings();
		if ( 'core/navigation' === $block['blockName'] && isset( $block['attrs']['ref'] ) ) {
			$ref = (int) $block['attrs']['ref'];
			if ( ! empty( $s['navs'][ $ref ] ) ) {
				$block['attrs']['ref'] = (int) $s['navs'][ $ref ];
			}
			return $block;
		}
		return self::preview_link( $block );
	}

	/**
	 * In preview, a navigation link to a preview page points at its real address.
	 *
	 * @param array $block Parsed block.
	 * @return array
	 */
	private static function preview_link( $block ) {
		if ( ! isset( $block['blockName'] ) || ! in_array( $block['blockName'], array( 'core/navigation-link', 'core/navigation-submenu' ), true )
			|| ! isset( $block['attrs']['id'], $block['attrs']['kind'] ) || 'post-type' !== $block['attrs']['kind'] ) {
			return $block;
		}
		$s      = self::settings();
		$id     = (int) $block['attrs']['id'];
		$new_id = array_search( $id, array_map( 'intval', $s['pages'] ), true );
		if ( $new_id ) {
			$id = (int) $new_id; // A link to a page being replaced goes to its new version.
		}
		if ( isset( $s['pages'][ $id ] ) || (int) $s['front'] === $id ) {
			// WordPress hides links to unpublished pages; in preview, show them at their real address.
			$block['attrs']['url']  = get_permalink( $id );
			$block['attrs']['kind'] = 'custom';
			unset( $block['attrs']['id'] );
		}
		return $block;
	}

	/**
	 * Block-theme navigation renders its links itself; adjust them before that.
	 *
	 * @param WP_Block_List $inner_blocks Navigation inner blocks.
	 * @return WP_Block_List
	 */
	public static function filter_navigation_inner_blocks( $inner_blocks ) {
		if ( self::is_active() && is_iterable( $inner_blocks ) ) {
			foreach ( $inner_blocks as $inner_block ) {
				self::preview_link_object( $inner_block );
			}
		}
		return $inner_blocks;
	}

	/**
	 * Apply preview_link() to a block object and its children.
	 *
	 * @param WP_Block $block Block.
	 */
	private static function preview_link_object( $block ) {
		$parsed = self::preview_link( $block->parsed_block );
		if ( $parsed !== $block->parsed_block ) {
			$block->parsed_block = $parsed;
			unset( $block->attributes ); // Rebuilt from parsed_block on next use.
		}
		if ( ! empty( $block->inner_blocks ) ) {
			foreach ( $block->inner_blocks as $child ) {
				self::preview_link_object( $child );
			}
		}
	}

	/**
	 * Point navigation links at new page IDs and their current addresses.
	 *
	 * @param string $content Navigation post content.
	 * @param array  $id_map  Old page ID => new page ID.
	 * @return string
	 */
	private static function relink_navigation( $content, $id_map ) {
		$walk = function ( $blocks ) use ( &$walk, $id_map ) {
			foreach ( $blocks as $i => $block ) {
				if ( in_array( $block['blockName'], array( 'core/navigation-link', 'core/navigation-submenu' ), true )
					&& isset( $block['attrs']['id'], $block['attrs']['kind'] ) && 'post-type' === $block['attrs']['kind'] ) {
					$id = (int) $block['attrs']['id'];
					if ( isset( $id_map[ $id ] ) ) {
						$id                            = (int) $id_map[ $id ];
						$blocks[ $i ]['attrs']['id']   = $id;
					}
					if ( 'publish' === get_post_status( $id ) ) {
						$blocks[ $i ]['attrs']['url'] = get_permalink( $id );
					}
				}
				if ( ! empty( $block['innerBlocks'] ) ) {
					$blocks[ $i ]['innerBlocks'] = $walk( $block['innerBlocks'] );
				}
			}
			return $blocks;
		};
		return serialize_blocks( $walk( parse_blocks( $content ) ) );
	}

	/**
	 * Block-theme navigation menus.
	 *
	 * @return WP_Post[]
	 */
	private static function navigation_menus() {
		return get_posts(
			array(
				'post_type'      => 'wp_navigation',
				'post_status'    => array( 'publish', 'draft' ),
				'posts_per_page' => 100,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
	}

	/**
	 * Preview home page.
	 *
	 * @param mixed $value Option value.
	 * @return mixed
	 */
	public static function filter_page_on_front( $value ) {
		$front = (int) self::settings()['front'];
		return ( $front && self::is_active() ) ? $front : $value;
	}

	/**
	 * A preview home page means the front page shows a page.
	 *
	 * @param mixed $value Option value.
	 * @return mixed
	 */
	public static function filter_show_on_front( $value ) {
		return ( self::settings()['front'] && self::is_active() ) ? 'page' : $value;
	}

	/**
	 * Address (path without slashes) where a preview page appears, or null.
	 *
	 * @param int $page_id Page ID.
	 * @return string|null
	 */
	public static function preview_path( $page_id ) {
		$page_id = (int) $page_id;
		if ( array_key_exists( $page_id, self::$path_cache ) ) {
			return self::$path_cache[ $page_id ];
		}
		$pages = self::settings()['pages'];
		$path  = null;
		if ( isset( $pages[ $page_id ] ) ) {
			$replaces = (int) $pages[ $page_id ];
			if ( $replaces && get_post( $replaces ) ) {
				$path = get_page_uri( $replaces );
			} else {
				$post = get_post( $page_id );
				if ( $post ) {
					$slug = $post->post_name ? $post->post_name : sanitize_title( $post->post_title );
					if ( '' !== $slug ) {
						$parent = '';
						if ( $post->post_parent ) {
							$parent = self::preview_path( $post->post_parent );
							if ( null === $parent ) {
								$parent = get_page_uri( $post->post_parent );
							}
						}
						$path = ltrim( $parent . '/' . $slug, '/' );
					}
				}
			}
		}
		self::$path_cache[ $page_id ] = ( '' === $path ) ? null : $path;
		return self::$path_cache[ $page_id ];
	}

	/**
	 * Path => preview page ID.
	 *
	 * @return array
	 */
	private static function path_map() {
		if ( null === self::$path_map ) {
			self::$path_map = array();
			foreach ( array_keys( self::settings()['pages'] ) as $page_id ) {
				$path = self::preview_path( $page_id );
				if ( null !== $path ) {
					self::$path_map[ $path ] = (int) $page_id;
				}
			}
		}
		return self::$path_map;
	}

	/**
	 * Serve preview pages at their real addresses.
	 *
	 * @param array $query_vars Parsed query vars.
	 * @return array
	 */
	public static function route( $query_vars ) {
		global $wp;
		if ( ! self::is_active() || ! isset( $wp->request ) ) {
			return $query_vars;
		}
		$path = trim( (string) $wp->request, '/' );
		$map  = self::path_map();
		foreach ( array( $path, rawurldecode( $path ) ) as $candidate ) {
			if ( '' !== $candidate && isset( $map[ $candidate ] ) ) {
				return array( 'page_id' => $map[ $candidate ] );
			}
		}
		return $query_vars;
	}

	/**
	 * Links to preview pages use their real addresses.
	 *
	 * @param string $link    Page link.
	 * @param int    $page_id Page ID.
	 * @return string
	 */
	public static function filter_page_link( $link, $page_id ) {
		if ( ! self::is_active() ) {
			return $link;
		}
		if ( (int) self::settings()['front'] === (int) $page_id ) {
			return home_url( '/' );
		}
		$path = self::preview_path( $page_id );
		return null === $path ? $link : home_url( user_trailingslashit( $path, 'page' ) );
	}

	/**
	 * In any menu, a link to a page that is being replaced shows the new page.
	 *
	 * @param object $item Menu item.
	 * @return object
	 */
	public static function filter_menu_item( $item ) {
		if ( ! self::is_active() || ! isset( $item->type, $item->object_id ) || 'post_type' !== $item->type ) {
			return $item;
		}
		$new_id = array_search( (int) $item->object_id, array_map( 'intval', self::settings()['pages'] ), true );
		if ( false !== $new_id && $new_id ) {
			$item->object_id = (int) $new_id;
			$item->url       = get_permalink( $new_id );
			if ( '' === (string) get_post_field( 'post_title', $item->ID ) ) {
				$item->title = get_the_title( $new_id );
			}
		}
		return $item;
	}

	/**
	 * Never let a cache keep a preview page.
	 */
	public static function no_cache() {
		if ( self::is_active() ) {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- standard signal read by caching plugins.
			}
			nocache_headers();
		}
	}

	/**
	 * A small bar so nobody forgets preview is on.
	 */
	public static function banner() {
		if ( ! self::is_active() ) {
			return;
		}
		printf(
			'<div class="empowercloud-launch-preview-banner" style="position:fixed;left:12px;bottom:12px;z-index:99999;background:#b32d2e;color:#fff;font:600 13px/1.4 -apple-system,BlinkMacSystemFont,sans-serif;padding:9px 14px;border-radius:6px;box-shadow:0 2px 8px rgba(0,0,0,.25)">%1$s &nbsp;&middot;&nbsp; <a href="%2$s" style="color:#fff;text-decoration:underline">%3$s</a></div>',
			esc_html__( 'Launch preview is on. Visitors still see the live site.', 'empowercloud-launch-preview' ),
			esc_url( self::toggle_url( false, self::current_url() ) ),
			esc_html__( 'Exit preview', 'empowercloud-launch-preview' )
		);
	}

	/**
	 * Current front-end URL.
	 *
	 * @return string
	 */
	private static function current_url() {
		global $wp;
		return home_url( isset( $wp->request ) ? user_trailingslashit( $wp->request ) : '/' );
	}

	/**
	 * Toolbar switch.
	 *
	 * @param WP_Admin_Bar $bar Toolbar.
	 */
	public static function admin_bar( $bar ) {
		if ( ! self::can_preview() ) {
			return;
		}
		$on   = self::is_active();
		$here = is_admin() ? home_url( '/' ) : self::current_url();
		$bar->add_node(
			array(
				'id'    => 'empowercloud-launch-preview',
				'title' => $on ? esc_html__( 'Launch preview: ON', 'empowercloud-launch-preview' ) : esc_html__( 'Launch preview', 'empowercloud-launch-preview' ),
				'href'  => self::toggle_url( ! $on, $here ),
				'meta'  => array(
					'title' => $on ? __( 'Click to see the live site again', 'empowercloud-launch-preview' ) : __( 'Click to see the site as it will look after launch', 'empowercloud-launch-preview' ),
				),
			)
		);
		if ( current_user_can( 'manage_options' ) ) {
			$bar->add_node(
				array(
					'parent' => 'empowercloud-launch-preview',
					'id'     => 'empowercloud-launch-preview-settings',
					'title'  => esc_html__( 'Launch preview settings', 'empowercloud-launch-preview' ),
					'href'   => admin_url( 'themes.php?page=' . self::PAGE ),
				)
			);
		}
	}

	/**
	 * Label pages in the Pages list.
	 *
	 * @param array   $states Post states.
	 * @param WP_Post $post   Post.
	 * @return array
	 */
	public static function post_states( $states, $post ) {
		$pages = self::settings()['pages'];
		if ( isset( $pages[ $post->ID ] ) ) {
			$states['empowercloud-launch-preview'] = $pages[ $post->ID ]
				? __( 'Launch preview: replaces a live page', 'empowercloud-launch-preview' )
				: __( 'Launch preview: new page', 'empowercloud-launch-preview' );
		}
		if ( (int) self::settings()['front'] === (int) $post->ID ) {
			$states['empowercloud-launch-preview-front'] = __( 'Launch preview: home page', 'empowercloud-launch-preview' );
		}
		return $states;
	}

	/* ------------------------------------------------------------------ */
	/* Admin screen                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Appearance > Empowercloud Launch Preview.
	 */
	public static function admin_menu() {
		add_theme_page(
			__( 'Empowercloud Launch Preview', 'empowercloud-launch-preview' ),
			__( 'Empowercloud Launch Preview', 'empowercloud-launch-preview' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'themes.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Settings', 'empowercloud-launch-preview' ) . '</a>' );
		return $links;
	}

	/**
	 * Pages that can take part in a preview (not yet live).
	 *
	 * @return WP_Post[]
	 */
	private static function candidate_pages() {
		return get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => array( 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => 500,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
	}

	/**
	 * Live pages that can be replaced.
	 *
	 * @return WP_Post[]
	 */
	private static function live_pages() {
		return get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => 1000,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
	}

	/**
	 * Status words.
	 *
	 * @param string $status Post status.
	 * @return string
	 */
	private static function status_label( $status ) {
		$obj = get_post_status_object( $status );
		return $obj ? $obj->label : $status;
	}

	/**
	 * Show a stored notice once.
	 */
	private static function notices() {
		$key    = 'empowercloud_launch_preview_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! $notice ) {
			return;
		}
		delete_transient( $key );
		printf( '<div class="notice notice-%1$s"><p>%2$s</p>', esc_attr( $notice['type'] ), esc_html( $notice['message'] ) );
		if ( ! empty( $notice['lines'] ) ) {
			echo '<ul style="list-style:disc;margin-left:20px">';
			foreach ( $notice['lines'] as $line ) {
				echo '<li>' . esc_html( $line ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	/**
	 * Store a notice and return to the screen.
	 *
	 * @param string $type    success|error|warning.
	 * @param string $message Message.
	 * @param array  $lines   Detail lines.
	 */
	private static function back( $type, $message, $lines = array() ) {
		set_transient(
			'empowercloud_launch_preview_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
				'lines'   => $lines,
			),
			5 * MINUTE_IN_SECONDS
		);
		wp_safe_redirect( admin_url( 'themes.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * The settings screen.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s          = self::settings();
		$menus      = wp_get_nav_menus();
		$locations  = get_registered_nav_menus();
		$live_locs  = (array) get_theme_mod( 'nav_menu_locations' );
		$navs       = self::navigation_menus();
		$candidates = self::candidate_pages();
		$live       = self::live_pages();
		$snapshot   = get_option( self::SNAPSHOT );
		$menu_name  = array();
		foreach ( $menus as $menu ) {
			$menu_name[ $menu->term_id ] = $menu->name;
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Empowercloud Launch Preview', 'empowercloud-launch-preview' ); ?></h1>
			<?php self::notices(); ?>
			<p style="max-width:760px"><?php esc_html_e( 'Build your new pages as drafts and your new menu as a separate menu. Pick them below, then switch preview on: you see the new site at its real addresses, and visitors keep seeing the live site. When it looks right, go live in one step. You can undo the last go-live.', 'empowercloud-launch-preview' ); ?></p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( self::toggle_url( true ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open the preview', 'empowercloud-launch-preview' ); ?></a>
				<a class="button" href="<?php echo esc_url( self::toggle_url( false ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See the live site', 'empowercloud-launch-preview' ); ?></a>
			</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="empowercloud_launch_preview_save">
				<?php wp_nonce_field( 'empowercloud_launch_preview_save' ); ?>

				<h2><?php esc_html_e( '1. Menus', 'empowercloud-launch-preview' ); ?></h2>
				<?php if ( $navs ) : ?>
				<p style="max-width:760px"><?php esc_html_e( 'Navigation menus (block themes): for each menu your site uses, pick the menu to show instead in the preview. Going live copies the new menu into the old one, so every template that shows it updates.', 'empowercloud-launch-preview' ); ?></p>
				<table class="widefat striped" style="max-width:760px;margin-bottom:16px">
					<thead><tr><th><?php esc_html_e( 'Navigation menu', 'empowercloud-launch-preview' ); ?></th><th><?php esc_html_e( 'In the preview', 'empowercloud-launch-preview' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $navs as $nav ) : ?>
						<?php $current = isset( $s['navs'][ $nav->ID ] ) ? (int) $s['navs'][ $nav->ID ] : 0; ?>
						<tr>
							<td><label for="lp-nav-<?php echo esc_attr( $nav->ID ); ?>"><?php echo esc_html( $nav->post_title ? $nav->post_title : __( '(no title)', 'empowercloud-launch-preview' ) ); ?></label></td>
							<td>
								<select id="lp-nav-<?php echo esc_attr( $nav->ID ); ?>" name="navs[<?php echo esc_attr( $nav->ID ); ?>]">
									<option value="0"><?php esc_html_e( 'Same as live', 'empowercloud-launch-preview' ); ?></option>
									<?php foreach ( $navs as $other ) : ?>
										<?php
										if ( $other->ID === $nav->ID ) {
											continue;
										}
										?>
										<option value="<?php echo esc_attr( $other->ID ); ?>" <?php selected( $current, $other->ID ); ?>><?php echo esc_html( $other->post_title ? $other->post_title : __( '(no title)', 'empowercloud-launch-preview' ) ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php endif; ?>
				<?php if ( ! $locations ) : ?>
					<?php if ( ! $navs ) : ?>
						<p><?php esc_html_e( 'Your theme has no menu locations and no navigation menus yet.', 'empowercloud-launch-preview' ); ?></p>
					<?php endif; ?>
				<?php else : ?>
				<table class="widefat striped" style="max-width:760px">
					<thead><tr><th><?php esc_html_e( 'Menu location', 'empowercloud-launch-preview' ); ?></th><th><?php esc_html_e( 'Live now', 'empowercloud-launch-preview' ); ?></th><th><?php esc_html_e( 'In the preview', 'empowercloud-launch-preview' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $locations as $loc => $label ) : ?>
						<?php $current = isset( $s['menus'][ $loc ] ) ? (int) $s['menus'][ $loc ] : 0; ?>
						<tr>
							<td><label for="lp-menu-<?php echo esc_attr( $loc ); ?>"><?php echo esc_html( $label ); ?></label></td>
							<td><?php echo esc_html( ! empty( $live_locs[ $loc ] ) && isset( $menu_name[ $live_locs[ $loc ] ] ) ? $menu_name[ $live_locs[ $loc ] ] : __( '(none)', 'empowercloud-launch-preview' ) ); ?></td>
							<td>
								<select id="lp-menu-<?php echo esc_attr( $loc ); ?>" name="menus[<?php echo esc_attr( $loc ); ?>]">
									<option value="0"><?php esc_html_e( 'Same as live', 'empowercloud-launch-preview' ); ?></option>
									<?php foreach ( $menus as $menu ) : ?>
										<option value="<?php echo esc_attr( $menu->term_id ); ?>" <?php selected( $current, $menu->term_id ); ?>><?php echo esc_html( $menu->name ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php endif; ?>

				<h2><?php esc_html_e( '2. Home page', 'empowercloud-launch-preview' ); ?></h2>
				<p>
					<label for="lp-front"><?php esc_html_e( 'Home page in the preview:', 'empowercloud-launch-preview' ); ?></label>
					<select id="lp-front" name="front">
						<option value="0"><?php esc_html_e( 'Same as live', 'empowercloud-launch-preview' ); ?></option>
						<?php foreach ( array_merge( $candidates, $live ) as $page ) : ?>
							<option value="<?php echo esc_attr( $page->ID ); ?>" <?php selected( (int) $s['front'], $page->ID ); ?>><?php echo esc_html( ( $page->post_title ? $page->post_title : __( '(no title)', 'empowercloud-launch-preview' ) ) . ' (' . self::status_label( $page->post_status ) . ')' ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>

				<h2><?php esc_html_e( '3. Pages', 'empowercloud-launch-preview' ); ?></h2>
				<p style="max-width:760px"><?php esc_html_e( 'Tick each page that is part of the new site. A page can replace a live page (it takes over that address) or be a new page at its own address.', 'empowercloud-launch-preview' ); ?></p>
				<?php if ( ! $candidates ) : ?>
					<p><em><?php esc_html_e( 'No draft, pending, scheduled or private pages yet.', 'empowercloud-launch-preview' ); ?></em></p>
				<?php else : ?>
				<table class="widefat striped" style="max-width:960px">
					<thead><tr><th style="width:70px"><?php esc_html_e( 'Include', 'empowercloud-launch-preview' ); ?></th><th><?php esc_html_e( 'Page', 'empowercloud-launch-preview' ); ?></th><th><?php esc_html_e( 'In the preview it', 'empowercloud-launch-preview' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $candidates as $page ) : ?>
						<?php
						$included = isset( $s['pages'][ $page->ID ] );
						$replaces = $included ? (int) $s['pages'][ $page->ID ] : 0;
						$own      = $page->post_name ? $page->post_name : sanitize_title( $page->post_title );
						?>
						<tr>
							<td><input type="checkbox" id="lp-inc-<?php echo esc_attr( $page->ID ); ?>" name="include[]" value="<?php echo esc_attr( $page->ID ); ?>" <?php checked( $included ); ?>></td>
							<td>
								<label for="lp-inc-<?php echo esc_attr( $page->ID ); ?>"><strong><?php echo esc_html( $page->post_title ? $page->post_title : __( '(no title)', 'empowercloud-launch-preview' ) ); ?></strong></label>
								<span style="color:#646970">(<?php echo esc_html( self::status_label( $page->post_status ) ); ?>)</span>
								<?php if ( current_user_can( 'edit_post', $page->ID ) ) : ?>
									&nbsp;<a href="<?php echo esc_url( get_edit_post_link( $page->ID ) ); ?>"><?php esc_html_e( 'Edit', 'empowercloud-launch-preview' ); ?></a>
								<?php endif; ?>
							</td>
							<td>
								<select name="replaces[<?php echo esc_attr( $page->ID ); ?>]" aria-label="<?php esc_attr_e( 'Where this page appears', 'empowercloud-launch-preview' ); ?>">
									<option value="0">
										<?php
										/* translators: %s: page address */
										echo esc_html( '' !== $own ? sprintf( __( 'is a new page at /%s/', 'empowercloud-launch-preview' ), $own ) : __( 'is a new page (give it a title or slug)', 'empowercloud-launch-preview' ) );
										?>
									</option>
									<?php foreach ( $live as $lp ) : ?>
										<option value="<?php echo esc_attr( $lp->ID ); ?>" <?php selected( $replaces, $lp->ID ); ?>>
											<?php
											/* translators: 1: page title, 2: page address */
											echo esc_html( sprintf( __( 'replaces "%1$s" at /%2$s/', 'empowercloud-launch-preview' ), $lp->post_title, get_page_uri( $lp ) ) );
											?>
										</option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php endif; ?>

				<h2><?php esc_html_e( '4. Who can see the preview', 'empowercloud-launch-preview' ); ?></h2>
				<p>
					<select name="cap" aria-label="<?php esc_attr_e( 'Who can see the preview', 'empowercloud-launch-preview' ); ?>">
						<?php foreach ( self::audiences() as $cap => $label ) : ?>
							<option value="<?php echo esc_attr( $cap ); ?>" <?php selected( $s['cap'], $cap ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<br><span class="description"><?php esc_html_e( 'They must be signed in. Visitors never see the preview.', 'empowercloud-launch-preview' ); ?></span>
				</p>

				<?php submit_button( __( 'Save preview settings', 'empowercloud-launch-preview' ) ); ?>
			</form>

			<hr>
			<h2><?php esc_html_e( 'Go live', 'empowercloud-launch-preview' ); ?></h2>
			<?php $plan = self::plan(); ?>
			<?php if ( ! $plan ) : ?>
				<p><?php esc_html_e( 'Nothing to launch yet. Pick a menu, a home page or pages above and save.', 'empowercloud-launch-preview' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Going live does this, all at once:', 'empowercloud-launch-preview' ); ?></p>
				<ul style="list-style:disc;margin-left:20px;max-width:760px">
					<?php foreach ( $plan as $line ) : ?>
						<li><?php echo esc_html( $line ); ?></li>
					<?php endforeach; ?>
				</ul>
				<p style="max-width:760px"><?php esc_html_e( 'Nothing is deleted. Replaced pages become private with "-old-" and the date added to their address, and you can undo the whole go-live below. Take a backup first if your host offers one.', 'empowercloud-launch-preview' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="empowercloud_launch_preview_go_live">
					<?php wp_nonce_field( 'empowercloud_launch_preview_go_live' ); ?>
					<p><label><input type="checkbox" name="confirm" value="1"> <?php esc_html_e( 'I have checked the preview and want to go live now.', 'empowercloud-launch-preview' ); ?></label></p>
					<?php submit_button( __( 'Go live now', 'empowercloud-launch-preview' ), 'primary', 'submit', false ); ?>
				</form>
			<?php endif; ?>

			<?php if ( is_array( $snapshot ) && ! empty( $snapshot['time'] ) ) : ?>
				<hr>
				<h2><?php esc_html_e( 'Undo the last go-live', 'empowercloud-launch-preview' ); ?></h2>
				<p>
					<?php
					/* translators: %s: date and time */
					echo esc_html( sprintf( __( 'Last go-live: %s. Undo puts back the pages, addresses, menus and home page exactly as they were before it.', 'empowercloud-launch-preview' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $snapshot['time'] ) ) );
					?>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="empowercloud_launch_preview_undo">
					<?php wp_nonce_field( 'empowercloud_launch_preview_undo' ); ?>
					<p><label><input type="checkbox" name="confirm" value="1"> <?php esc_html_e( 'Yes, put the old site back.', 'empowercloud-launch-preview' ); ?></label></p>
					<?php submit_button( __( 'Undo go-live', 'empowercloud-launch-preview' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Save the settings form.
	 */
	public static function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'empowercloud-launch-preview' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'empowercloud_launch_preview_save' );

		$errors = array();
		$new    = array(
			'menus' => array(),
			'navs'  => array(),
			'front' => 0,
			'pages' => array(),
			'cap'   => 'manage_options',
		);

		$registered = get_registered_nav_menus();
		$menus_in   = isset( $_POST['menus'] ) && is_array( $_POST['menus'] ) ? map_deep( wp_unslash( $_POST['menus'] ), 'absint' ) : array();
		foreach ( $menus_in as $loc => $menu_id ) {
			$loc = sanitize_key( $loc );
			if ( $menu_id && isset( $registered[ $loc ] ) && wp_get_nav_menu_object( $menu_id ) ) {
				$new['menus'][ $loc ] = $menu_id;
			}
		}

		$navs_in = isset( $_POST['navs'] ) && is_array( $_POST['navs'] ) ? map_deep( wp_unslash( $_POST['navs'] ), 'absint' ) : array();
		foreach ( $navs_in as $live_nav => $preview_nav ) {
			$live_nav = absint( $live_nav );
			if ( $preview_nav && $preview_nav !== $live_nav && 'wp_navigation' === get_post_type( $live_nav ) && 'wp_navigation' === get_post_type( $preview_nav ) ) {
				$new['navs'][ $live_nav ] = $preview_nav;
			}
		}

		$front = isset( $_POST['front'] ) ? absint( $_POST['front'] ) : 0;
		if ( $front && 'page' === get_post_type( $front ) ) {
			$new['front'] = $front;
		}

		$include  = isset( $_POST['include'] ) && is_array( $_POST['include'] ) ? array_map( 'absint', wp_unslash( $_POST['include'] ) ) : array();
		$replaces = isset( $_POST['replaces'] ) && is_array( $_POST['replaces'] ) ? map_deep( wp_unslash( $_POST['replaces'] ), 'absint' ) : array();
		$taken    = array();
		foreach ( $include as $page_id ) {
			$page = get_post( $page_id );
			if ( ! $page || 'page' !== $page->post_type || 'publish' === $page->post_status ) {
				continue;
			}
			$target = isset( $replaces[ $page_id ] ) ? (int) $replaces[ $page_id ] : 0;
			if ( $target ) {
				$live = get_post( $target );
				if ( ! $live || 'page' !== $live->post_type || 'publish' !== $live->post_status ) {
					$target = 0;
				} elseif ( isset( $taken[ $target ] ) ) {
					/* translators: %s: page title */
					$errors[] = sprintf( __( 'Two pages were set to replace "%s". Only the first one was kept.', 'empowercloud-launch-preview' ), $live->post_title );
					continue;
				}
				$taken[ $target ] = true;
			}
			$new['pages'][ $page_id ] = $target;
		}

		$cap = isset( $_POST['cap'] ) ? sanitize_key( wp_unslash( $_POST['cap'] ) ) : 'manage_options';
		if ( isset( self::audiences()[ $cap ] ) ) {
			$new['cap'] = $cap;
		}

		update_option( self::OPTION, $new, false );
		self::$settings = null;

		if ( $errors ) {
			self::back( 'warning', __( 'Saved, with a problem:', 'empowercloud-launch-preview' ), $errors );
		}
		self::back( 'success', __( 'Preview settings saved.', 'empowercloud-launch-preview' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Go live and undo                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Plain-words list of what going live will do.
	 *
	 * @return string[]
	 */
	private static function plan() {
		$s     = self::settings();
		$lines = array();
		foreach ( $s['menus'] as $loc => $menu_id ) {
			$menu = wp_get_nav_menu_object( $menu_id );
			$locs = get_registered_nav_menus();
			if ( $menu && isset( $locs[ $loc ] ) ) {
				/* translators: 1: menu name, 2: menu location */
				$lines[] = sprintf( __( 'Show the menu "%1$s" in "%2$s".', 'empowercloud-launch-preview' ), $menu->name, $locs[ $loc ] );
			}
		}
		foreach ( $s['navs'] as $live_nav => $preview_nav ) {
			if ( get_post( $live_nav ) && get_post( $preview_nav ) ) {
				/* translators: 1: new navigation menu, 2: old navigation menu */
				$lines[] = sprintf( __( 'Copy the navigation menu "%1$s" into "%2$s", so the site shows the new links.', 'empowercloud-launch-preview' ), get_the_title( $preview_nav ), get_the_title( $live_nav ) );
			}
		}
		if ( $s['front'] && get_post( $s['front'] ) ) {
			/* translators: %s: page title */
			$lines[] = sprintf( __( 'Make "%s" the home page (and publish it if needed).', 'empowercloud-launch-preview' ), get_the_title( $s['front'] ) );
		}
		foreach ( $s['pages'] as $page_id => $replaces ) {
			if ( ! get_post( $page_id ) ) {
				continue;
			}
			if ( $replaces && get_post( $replaces ) ) {
				/* translators: 1: new page title, 2: address, 3: old page title */
				$lines[] = sprintf( __( 'Publish "%1$s" at /%2$s/ in place of "%3$s" (the old page becomes private).', 'empowercloud-launch-preview' ), get_the_title( $page_id ), get_page_uri( $replaces ), get_the_title( $replaces ) );
			} else {
				/* translators: 1: page title, 2: address */
				$lines[] = sprintf( __( 'Publish "%1$s" at /%2$s/.', 'empowercloud-launch-preview' ), get_the_title( $page_id ), (string) self::preview_path( $page_id ) );
			}
		}
		return $lines;
	}

	/**
	 * Record a post's current state for undo.
	 *
	 * @param array $snapshot Snapshot (by reference).
	 * @param int   $post_id  Post ID.
	 */
	private static function remember( &$snapshot, $post_id ) {
		$post = get_post( $post_id );
		if ( $post && ! isset( $snapshot['posts'][ $post->ID ] ) ) {
			$snapshot['posts'][ $post->ID ] = array(
				'post_name'     => $post->post_name,
				'post_status'   => $post->post_status,
				'post_title'    => $post->post_title,
				'post_parent'   => $post->post_parent,
				'post_date'     => $post->post_date,
				'post_date_gmt' => $post->post_date_gmt,
			);
		}
	}

	/**
	 * Publish a page now (also turns a scheduled page live today).
	 *
	 * @param array $args wp_update_post arguments with ID.
	 * @return true|WP_Error
	 */
	private static function publish( $args ) {
		$args = array_merge(
			$args,
			array(
				'post_status'   => 'publish',
				'post_date'     => current_time( 'mysql' ),
				'post_date_gmt' => current_time( 'mysql', true ),
				'edit_date'     => true,
			)
		);
		$result = wp_update_post( $args, true );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Go live.
	 */
	public static function handle_go_live() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'empowercloud-launch-preview' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'empowercloud_launch_preview_go_live' );
		if ( empty( $_POST['confirm'] ) ) {
			self::back( 'error', __( 'Nothing changed. Tick the box to confirm you want to go live.', 'empowercloud-launch-preview' ) );
		}

		$s        = self::settings();
		$snapshot = array(
			'time'       => time(),
			'user'       => get_current_user_id(),
			'settings'   => $s,
			'posts'      => array(),
			'menu_items' => array(),
			'navs'       => array(),
			'locations'  => get_theme_mod( 'nav_menu_locations' ),
			'front'      => get_option( 'page_on_front' ),
			'show_front' => get_option( 'show_on_front' ),
		);

		foreach ( $s['pages'] as $page_id => $replaces ) {
			self::remember( $snapshot, $page_id );
			if ( $replaces ) {
				self::remember( $snapshot, $replaces );
				// Every menu item (any menu) that links to the old page will link to the new one.
				$items = get_posts(
					array(
						'post_type'      => 'nav_menu_item',
						'post_status'    => 'any',
						'posts_per_page' => -1,
						'fields'         => 'ids',
						'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one-off admin action.
							'relation' => 'AND',
							array(
								'key'   => '_menu_item_object_id',
								'value' => (string) $replaces,
							),
							array(
								'key'   => '_menu_item_type',
								'value' => 'post_type',
							),
						),
					)
				);
				foreach ( $items as $item_id ) {
					$snapshot['menu_items'][ $item_id ] = (int) $replaces;
				}
			}
		}
		if ( $s['front'] ) {
			self::remember( $snapshot, $s['front'] );
		}
		foreach ( $s['navs'] as $live_nav => $preview_nav ) {
			if ( get_post( $live_nav ) && get_post( $preview_nav ) ) {
				$snapshot['navs'][ $live_nav ] = get_post_field( 'post_content', $live_nav, 'raw' );
			}
		}

		update_option( self::SNAPSHOT, $snapshot, false );
		if ( get_option( self::SNAPSHOT ) != $snapshot ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- arrays compared by value.
			self::back( 'error', __( 'Nothing changed: the undo record could not be saved.', 'empowercloud-launch-preview' ) );
		}

		$lines  = array();
		$suffix = '-old-' . wp_date( 'Ymd' );

		foreach ( $s['pages'] as $page_id => $replaces ) {
			if ( ! $replaces || ! isset( $snapshot['posts'][ $replaces ], $snapshot['posts'][ $page_id ] ) ) {
				continue;
			}
			$old  = $snapshot['posts'][ $replaces ];
			$slug = $old['post_name'];
			$r    = wp_update_post(
				array(
					'ID'          => $replaces,
					'post_name'   => $slug . $suffix,
					'post_status' => 'private',
				),
				true
			);
			if ( is_wp_error( $r ) ) {
				/* translators: 1: page title, 2: error */
				$lines[] = sprintf( __( 'Could not move "%1$s": %2$s', 'empowercloud-launch-preview' ), $old['post_title'], $r->get_error_message() );
				continue;
			}
			$r = self::publish(
				array(
					'ID'          => $page_id,
					'post_name'   => $slug,
					'post_parent' => $old['post_parent'],
				)
			);
			foreach ( $snapshot['menu_items'] as $item_id => $points_to ) {
				if ( (int) $points_to === (int) $replaces ) {
					update_post_meta( $item_id, '_menu_item_object_id', (string) $page_id );
				}
			}
			$got = get_post_field( 'post_name', $page_id );
			if ( is_wp_error( $r ) ) {
				/* translators: 1: page title, 2: error */
				$lines[] = sprintf( __( 'Could not publish "%1$s": %2$s', 'empowercloud-launch-preview' ), get_the_title( $page_id ), $r->get_error_message() );
			} elseif ( $got !== $slug ) {
				/* translators: 1: page title, 2: address wanted, 3: address given */
				$lines[] = sprintf( __( '"%1$s" should be at /%2$s/ but WordPress gave it /%3$s/. Check it.', 'empowercloud-launch-preview' ), get_the_title( $page_id ), $slug, $got );
			} else {
				/* translators: 1: page title, 2: address */
				$lines[] = sprintf( __( '"%1$s" is live at /%2$s/.', 'empowercloud-launch-preview' ), get_the_title( $page_id ), get_page_uri( $page_id ) );
			}
		}

		foreach ( $s['pages'] as $page_id => $replaces ) {
			if ( $replaces || ! isset( $snapshot['posts'][ $page_id ] ) ) {
				continue;
			}
			$post   = get_post( $page_id );
			$wanted = $post->post_name ? $post->post_name : sanitize_title( $post->post_title );
			$r      = self::publish(
				array(
					'ID'        => $page_id,
					'post_name' => $wanted,
				)
			);
			if ( is_wp_error( $r ) ) {
				/* translators: 1: page title, 2: error */
				$lines[] = sprintf( __( 'Could not publish "%1$s": %2$s', 'empowercloud-launch-preview' ), $post->post_title, $r->get_error_message() );
				continue;
			}
			$got = get_post_field( 'post_name', $page_id );
			/* translators: 1: page title, 2: address */
			$lines[] = $got === $wanted ? sprintf( __( '"%1$s" is live at /%2$s/.', 'empowercloud-launch-preview' ), $post->post_title, get_page_uri( $page_id ) )
				/* translators: 1: page title, 2: address wanted, 3: address given */
				: sprintf( __( '"%1$s" should be at /%2$s/ but the address was taken, so WordPress gave it /%3$s/. Check it.', 'empowercloud-launch-preview' ), $post->post_title, $wanted, $got );
		}

		if ( $s['front'] ) {
			if ( 'publish' !== get_post_status( $s['front'] ) ) {
				self::publish( array( 'ID' => $s['front'] ) );
			}
			update_option( 'page_on_front', (int) $s['front'] );
			update_option( 'show_on_front', 'page' );
			/* translators: %s: page title */
			$lines[] = sprintf( __( 'Home page is now "%s".', 'empowercloud-launch-preview' ), get_the_title( $s['front'] ) );
		}

		if ( $s['menus'] ) {
			$locations = (array) get_theme_mod( 'nav_menu_locations' );
			foreach ( $s['menus'] as $loc => $menu_id ) {
				$locations[ $loc ] = (int) $menu_id;
			}
			set_theme_mod( 'nav_menu_locations', $locations );
			$lines[] = __( 'New menus are live.', 'empowercloud-launch-preview' );
		}

		// Block-theme navigation: copy each new menu into the live one, then fix links in every menu.
		$id_map = array();
		foreach ( $s['pages'] as $page_id => $replaces ) {
			if ( $replaces ) {
				$id_map[ (int) $replaces ] = (int) $page_id;
			}
		}
		$copied = array();
		foreach ( $s['navs'] as $live_nav => $preview_nav ) {
			if ( ! isset( $snapshot['navs'][ $live_nav ] ) ) {
				continue;
			}
			$r = wp_update_post(
				wp_slash(
					array(
						'ID'           => $live_nav,
						'post_content' => self::relink_navigation( get_post_field( 'post_content', $preview_nav, 'raw' ), $id_map ),
					)
				),
				true
			);
			$copied[ $live_nav ] = true;
			/* translators: %s: navigation menu name */
			$lines[] = is_wp_error( $r ) ? sprintf( __( 'Could not update the navigation menu "%s".', 'empowercloud-launch-preview' ), get_the_title( $live_nav ) )
				/* translators: %s: navigation menu name */
				: sprintf( __( 'Navigation menu "%s" now has the new links.', 'empowercloud-launch-preview' ), get_the_title( $live_nav ) );
		}
		foreach ( self::navigation_menus() as $nav ) {
			if ( isset( $copied[ $nav->ID ] ) ) {
				continue;
			}
			$fixed = self::relink_navigation( $nav->post_content, $id_map );
			if ( $fixed !== $nav->post_content && serialize_blocks( parse_blocks( $nav->post_content ) ) !== $fixed ) {
				$snapshot['navs'][ $nav->ID ] = $nav->post_content;
				update_option( self::SNAPSHOT, $snapshot, false );
				wp_update_post(
					wp_slash(
						array(
							'ID'           => $nav->ID,
							'post_content' => $fixed,
						)
					)
				);
			}
		}

		// The preview has become the live site; start the next preview empty.
		update_option(
			self::OPTION,
			array(
				'menus' => array(),
				'navs'  => array(),
				'front' => 0,
				'pages' => array(),
				'cap'   => $s['cap'],
			),
			false
		);

		self::back( 'success', __( 'You are live. If anything looks wrong, use "Undo go-live" below.', 'empowercloud-launch-preview' ), $lines );
	}

	/**
	 * Put back everything the last go-live changed.
	 */
	public static function handle_undo() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'empowercloud-launch-preview' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'empowercloud_launch_preview_undo' );
		if ( empty( $_POST['confirm'] ) ) {
			self::back( 'error', __( 'Nothing changed. Tick the box to confirm the undo.', 'empowercloud-launch-preview' ) );
		}
		$snapshot = get_option( self::SNAPSHOT );
		if ( ! is_array( $snapshot ) || empty( $snapshot['time'] ) ) {
			self::back( 'error', __( 'There is no go-live to undo.', 'empowercloud-launch-preview' ) );
		}

		// First move pages that go back to unpublished off the shared addresses.
		foreach ( $snapshot['posts'] as $id => $old ) {
			if ( 'publish' !== $old['post_status'] && get_post( $id ) ) {
				wp_update_post(
					array(
						'ID'          => $id,
						'post_name'   => 'empowercloud-launch-preview-undo-' . $id,
						'post_status' => 'draft',
					)
				);
			}
		}
		$lines = array();
		foreach ( $snapshot['posts'] as $id => $old ) {
			if ( ! get_post( $id ) ) {
				/* translators: %s: page title */
				$lines[] = sprintf( __( '"%s" no longer exists and was skipped.', 'empowercloud-launch-preview' ), $old['post_title'] );
				continue;
			}
			wp_update_post(
				array(
					'ID'            => $id,
					'post_name'     => $old['post_name'],
					'post_status'   => $old['post_status'],
					'post_title'    => $old['post_title'],
					'post_parent'   => $old['post_parent'],
					'post_date'     => $old['post_date'],
					'post_date_gmt' => $old['post_date_gmt'],
					'edit_date'     => true,
				)
			);
		}
		foreach ( $snapshot['menu_items'] as $item_id => $object_id ) {
			update_post_meta( $item_id, '_menu_item_object_id', (string) $object_id );
		}
		if ( ! empty( $snapshot['navs'] ) ) {
			foreach ( $snapshot['navs'] as $live_nav => $content ) {
				if ( get_post( $live_nav ) ) {
					wp_update_post(
						wp_slash(
							array(
								'ID'           => $live_nav,
								'post_content' => $content,
							)
						)
					);
				}
			}
		}
		set_theme_mod( 'nav_menu_locations', $snapshot['locations'] );
		update_option( 'page_on_front', $snapshot['front'] );
		update_option( 'show_on_front', $snapshot['show_front'] );
		update_option( self::OPTION, $snapshot['settings'], false );
		delete_option( self::SNAPSHOT );

		self::back( 'success', __( 'The old site is back, and your preview settings are restored.', 'empowercloud-launch-preview' ), $lines );
	}
}

Empowercloud_Launch_Preview::init();
