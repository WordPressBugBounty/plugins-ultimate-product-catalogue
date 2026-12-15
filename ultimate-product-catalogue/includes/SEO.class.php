<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ewdupcpSEO' ) ) {
	/**
	 * Class to handle interactions with the Yoast SEO platform
	 *
	 * @since 5.0.0
	 */
	class ewdupcpSEO {

		private const MAX_SYNCED_REFERENCES = 64;

		private $uses_block_template_canvas = false;
		private $rendered_detail_hosts      = array();
		private $catalog_content_hosts      = array();

		public function __construct() {

			add_action( 'init', array( $this, 'add_hooks' ) );
			add_filter( 'template_include', array( $this, 'observe_template' ), PHP_INT_MAX );
			add_filter( 'ewd_upcp_catalog_output', array( $this, 'observe_catalog_output' ), PHP_INT_MAX, 2 );
		}

		/**
		 * Adds in the necessary hooks to handle WooCommerce integration
		 * @since 5.0.0
		 */
		public function add_hooks() {
			global $ewd_upcp_controller;

			add_filter( 'wp_sitemaps_post_types', array( $this, 'filter_core_sitemap_post_types' ) );
			add_filter( 'wp_sitemaps_taxonomies', array( $this, 'filter_core_sitemap_taxonomies' ) );
			add_filter( 'wp_robots', array( $this, 'filter_robots' ) );

			if ( 'yoast' !== $ewd_upcp_controller->settings->get_setting( 'seo-plugin' ) ) {
				return; }

			if ( $this->catalog_only_enabled() ) {
				add_filter( 'wpseo_robots', array( $this, 'filter_yoast_robots' ) );
				add_filter( 'wpseo_sitemap_exclude_post_type', array( $this, 'filter_yoast_post_type' ), 10, 2 );
				add_filter( 'wpseo_sitemap_exclude_taxonomy', array( $this, 'filter_yoast_taxonomy' ), 10, 2 );

				return;
			}

			// @to-do: Deprecated, see https://github.com/Yoast/wordpress-seo/issues/14698 for how to replace
			//add_filter( 'wpseo_opengraph_image',  array( $this, 'add_open_graph_image' ) );

			add_filter( 'wpseo_canonical', array( $this, 'change_canonical_url' ) );

			add_filter( 'wpseo_metadesc', array( $this, 'change_description' ) );
			add_filter( 'wpseo_opengraph_desc', array( $this, 'change_description' ) );

			add_filter( 'wpseo_title', array( $this, 'change_title' ) );
			add_filter( 'wpseo_opengraph_title', array( $this, 'change_title' ) );
		}

		private function catalog_only_enabled() {
			global $ewd_upcp_controller;

			return (bool) $ewd_upcp_controller->settings->get_setting( 'catalog-only-visibility' );
		}

		public function filter_core_sitemap_post_types( $post_types ) {
			if ( $this->catalog_only_enabled() ) {
				unset( $post_types[ EWD_UPCP_PRODUCT_POST_TYPE ] );
			}

			return $post_types;
		}

		public function filter_core_sitemap_taxonomies( $taxonomies ) {
			if ( $this->catalog_only_enabled() ) {
				unset( $taxonomies[ EWD_UPCP_PRODUCT_CATEGORY_TAXONOMY ] );
				unset( $taxonomies[ EWD_UPCP_PRODUCT_TAG_TAXONOMY ] );
			}

			return $taxonomies;
		}

		public function filter_robots( $robots ) {
			if ( $this->catalog_only_enabled() && $this->is_upcp_public_route() ) {
				$robots['noindex'] = true;
				$robots['follow']  = true;
			}

			return $robots;
		}

		public function filter_yoast_robots( $robots ) {
			return $this->is_upcp_public_route() ? 'noindex, follow' : $robots;
		}

		public function filter_yoast_post_type( $excluded, $post_type ) {
			return EWD_UPCP_PRODUCT_POST_TYPE === $post_type ? true : $excluded;
		}

		public function filter_yoast_taxonomy( $excluded, $taxonomy ) {
			return in_array( $taxonomy, array( EWD_UPCP_PRODUCT_CATEGORY_TAXONOMY, EWD_UPCP_PRODUCT_TAG_TAXONOMY ), true ) ? true : $excluded;
		}

		private function is_upcp_public_route() {
			if ( is_singular( EWD_UPCP_PRODUCT_POST_TYPE ) || is_tax( array( EWD_UPCP_PRODUCT_CATEGORY_TAXONOMY, EWD_UPCP_PRODUCT_TAG_TAXONOMY ) ) ) {
				return true;
			}

			$product = ewd_upcp_routed_product();
			return $product && $this->queried_page_contains_catalog( $product->ID );
		}

		/** Core renders its selected block template before wp_head(). */
		public function observe_template( $template ) {
			$this->uses_block_template_canvas = is_string( $template ) && wp_normalize_path( $template ) === wp_normalize_path( ABSPATH . WPINC . '/template-canvas.php' );
			return $template;
		}

		/** Record only a routed catalog detail rendered before the metadata is emitted. */
		public function observe_catalog_output( $output, $catalog = null ) {
			if ( ! did_action( 'wp_head' ) && is_string( $output ) && '' !== trim( $output )
				&& $catalog instanceof ewdupcpViewCatalog && ! empty( $catalog->selected_product_id ) && $catalog->items instanceof ewdupcpViewSingleProduct ) {
				$page = get_queried_object();
				if ( $page instanceof WP_Post ) {
					$this->rendered_detail_hosts[ $page->ID ][ $catalog->selected_product_id ] = true;
				}
			}
			return $output;
		}

		/** Require evidence that this public host displays the routed product. */
		private function queried_page_contains_catalog( $product_id ) {
			$page = get_queried_object();
			if ( ! $page instanceof WP_Post || 'publish' !== $page->post_status || ! empty( $page->post_password ) ) {
				return false;
			}

			if ( ! empty( $this->rendered_detail_hosts[ $page->ID ][ $product_id ] ) ) {
				return true;
			}
			// A block template may omit the page content. Its rendered output is authoritative.
			if ( $this->uses_block_template_canvas ) {
				return false;
			}

			// Classic themes usually render post content after wp_head(). Follow native synced blocks
			// without executing content or predicting what arbitrary PHP templates will render.
			if ( ! isset( $this->catalog_content_hosts[ $page->ID ] ) ) {
				$this->catalog_content_hosts[ $page->ID ] = $this->content_contains_catalog( $page->post_content );
			}
			return $this->catalog_content_hosts[ $page->ID ];
		}

		private function content_contains_catalog( $content ) {
			$documents = array( $content );
			$seen      = array();
			for ( $index = 0; $index < count( $documents ); ++$index ) {
				$content = $documents[ $index ];
				if ( has_shortcode( $content, 'product-catalog' ) || has_shortcode( $content, 'product-catalogue' )
					|| has_block( 'ultimate-product-catalogue/ewd-upcp-display-catalog-block', $content ) ) {
					return true;
				}
				if ( ! has_block( 'core/block', $content ) ) {
					continue;
				}
				$blocks = parse_blocks( $content );
				while ( $blocks ) {
					$block = array_pop( $blocks );
					foreach ( $block['innerBlocks'] as $inner ) {
						$blocks[] = $inner;
					}
					$ref = $block['attrs']['ref'] ?? 0;
					if ( 'core/block' !== $block['blockName'] || ! is_int( $ref ) || $ref < 1 || isset( $seen[ $ref ] )
						|| count( $seen ) >= self::MAX_SYNCED_REFERENCES ) {
						continue;
					}
					$seen[ $ref ] = true;
					$pattern      = get_post( $ref );
					if ( $pattern && 'wp_block' === $pattern->post_type && 'publish' === $pattern->post_status && empty( $pattern->post_password ) ) {
						$documents[] = $pattern->post_content;
					}
				}
			}
			return false;
		}

		/**
		 * Adds the product's image to the open graph information (used by Facebook)
		 * @since 5.0.0
		 */
		public function add_open_graph_image( $image ) {
			global $ewd_upcp_controller;

			if ( empty( get_query_var( 'single_product' ) ) and empty( $_GET['singleproduct'] ) ) {
				return $image; }

			if ( ! empty( $_GET['singleproduct'] ) ) {
				$selected_product_id = intval( $_GET['singleproduct'] ); }
			if ( ! empty( get_query_var( 'single_product' ) ) ) {

				$post = get_page_by_path( sanitize_text_field( trim( get_query_var( 'single_product' ), '/? ' ) ), OBJECT, EWD_UPCP_PRODUCT_POST_TYPE );

				$selected_product_id = ! empty( $post ) ? $post->ID : 0;
			}

			if ( empty( $selected_product_id ) ) {
				return $image; }

			$product = new ewdupcpProduct();

			$product->load_post( $selected_product_id );

			return $product->get_main_image_url();

			//$GLOBALS['wpseo_og']->image_output( $product->get_main_image_url() );
		}

		/** Keep the public WordPress callbacks stable while the paid algorithms live in Helper. */
		public function change_canonical_url( $str ) {
			return $this->rewrite_with_helper( 'canonical', $str );
		}

		public function change_description( $str ) {
			return $this->rewrite_with_helper( 'description', $str );
		}

		public function change_title( $str ) {
			return $this->rewrite_with_helper( 'title', $str );
		}

		private function rewrite_with_helper( $field, $value ) {
			global $ewd_upcp_controller;
			$delegate = $ewd_upcp_controller->premium_seo_presentation;
			if ( ! is_string( $value ) || ! $delegate instanceof ewdphUPCPSeoPresentation
				|| empty( $ewd_upcp_controller->premium_runtime_modules['seo_presentation'] )
				|| ! $ewd_upcp_controller->permissions->check_permission( 'seo' ) ) {
				return $value;
			}
			$post = ewd_upcp_routed_product();
			return $post && $this->queried_page_contains_catalog( $post->ID )
				? $delegate->rewrite( $field, $value, $post, $ewd_upcp_controller->settings )
				: $value;
		}
	}
}
