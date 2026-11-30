<?php
/**
 * Plugin Name: Limatco Posición por Etiqueta
 * Description: Asigna la posición de productos WooCommerce dentro de cada etiqueta de producto.
 * Version: 1.0.0
 * Requires Plugins: woocommerce
 */
defined( 'ABSPATH' ) || exit;

final class Limatco_Tag_Position {

	const PREFIX = '_lmt_tagpos_';

	public static function init() {
		add_action( 'admin_menu', [ __CLASS__, 'menu' ] );
		add_action( 'admin_post_lmt_tagpos_save', [ __CLASS__, 'save' ] );
		add_filter( 'posts_clauses', [ __CLASS__, 'order' ], 20, 2 );
	}

	public static function menu() {
		add_submenu_page(
			'edit.php?post_type=product',
			'Posición por etiqueta',
			'Posición por etiqueta',
			'edit_products',
			'lmt-tagpos',
			[ __CLASS__, 'page' ]
		);
	}

	public static function page() {
		if ( ! current_user_can( 'edit_products' ) ) {
			return;
		}
		$tags   = get_terms( [ 'taxonomy' => 'product_tag', 'hide_empty' => false ] );
		$tag_id = isset( $_GET['tag_id'] ) ? absint( $_GET['tag_id'] ) : 0;

		echo '<div class="wrap"><h1>Posición por etiqueta</h1>';

		if ( isset( $_GET['saved'] ) ) {
			$skipped = isset( $_GET['skipped'] ) ? sanitize_text_field( wp_unslash( $_GET['skipped'] ) ) : '';
			echo '<div class="notice notice-success is-dismissible"><p>Posiciones guardadas.</p></div>';
			if ( $skipped !== '' ) {
				echo '<div class="notice notice-warning"><p>SKU omitidos (no existen o no tienen la etiqueta): ' . esc_html( $skipped ) . '</p></div>';
			}
		}

		echo '<form method="get"><input type="hidden" name="post_type" value="product"><input type="hidden" name="page" value="lmt-tagpos">';
		echo '<select name="tag_id"><option value="0">— Etiqueta —</option>';
		foreach ( $tags as $t ) {
			printf( '<option value="%d"%s>%s (%d)</option>', $t->term_id, selected( $tag_id, $t->term_id, false ), esc_html( $t->name ), $t->count );
		}
		echo '</select> <button class="button">Cargar</button></form>';

		if ( ! $tag_id ) {
			echo '</div>';
			return;
		}

		$key = self::PREFIX . $tag_id;
		$ids = get_posts( [
			'post_type'   => 'product',
			'post_status' => [ 'publish', 'private', 'draft' ],
			'numberposts' => -1,
			'fields'      => 'ids',
			'tax_query'   => [ [ 'taxonomy' => 'product_tag', 'field' => 'term_id', 'terms' => $tag_id ] ],
		] );

		$rows = [];
		foreach ( $ids as $id ) {
			$p      = wc_get_product( $id );
			$pos    = get_post_meta( $id, $key, true );
			$rows[] = [
				'id'   => $id,
				'sku'  => $p ? $p->get_sku() : '',
				'name' => get_the_title( $id ),
				'pos'  => $pos === '' ? '' : (int) $pos,
			];
		}
		usort( $rows, function ( $a, $b ) {
			if ( $a['pos'] === '' && $b['pos'] === '' ) {
				return strcmp( $a['name'], $b['name'] );
			}
			if ( $a['pos'] === '' ) {
				return 1;
			}
			if ( $b['pos'] === '' ) {
				return -1;
			}
			return $a['pos'] <=> $b['pos'];
		} );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="lmt_tagpos_save"><input type="hidden" name="tag_id" value="' . esc_attr( $tag_id ) . '">';
		wp_nonce_field( 'lmt_tagpos_save', 'lmt_nonce' );

		echo '<h2>Asignación masiva</h2>';
		echo '<p>Una línea por producto: <code>SKU,posición</code> (ej: <code>123ABC,1</code>)</p>';
		echo '<textarea name="bulk" rows="5" cols="40" class="large-text code"></textarea>';

		echo '<h2>Productos en la etiqueta</h2>';
		echo '<p>Vacío = sin posición (se muestra al final).</p>';
		echo '<table class="widefat striped" style="max-width:800px"><thead><tr><th>SKU</th><th>Producto</th><th style="width:90px">Posición</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			printf(
				'<tr><td>%s</td><td>%s</td><td><input type="number" min="1" name="pos[%d]" value="%s" style="width:80px"></td></tr>',
				esc_html( $r['sku'] ),
				esc_html( $r['name'] ),
				$r['id'],
				esc_attr( $r['pos'] )
			);
		}
		echo '</tbody></table>';
		submit_button( 'Guardar posiciones' );
		echo '</form></div>';
	}

	public static function save() {
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_die( 'Sin permisos' );
		}
		check_admin_referer( 'lmt_tagpos_save', 'lmt_nonce' );

		$tag_id = isset( $_POST['tag_id'] ) ? absint( $_POST['tag_id'] ) : 0;
		$key    = self::PREFIX . $tag_id;
		$skipped = [];

		$pos = isset( $_POST['pos'] ) && is_array( $_POST['pos'] ) ? wp_unslash( $_POST['pos'] ) : [];
		foreach ( $pos as $id => $val ) {
			$id  = absint( $id );
			$val = absint( $val );
			if ( ! $id || ! has_term( $tag_id, 'product_tag', $id ) ) {
				continue;
			}
			$val ? update_post_meta( $id, $key, $val ) : delete_post_meta( $id, $key );
		}

		$bulk = isset( $_POST['bulk'] ) ? sanitize_textarea_field( wp_unslash( $_POST['bulk'] ) ) : '';
		foreach ( preg_split( '/\R/', $bulk ) as $line ) {
			$parts = preg_split( '/[\s,;]+/', trim( $line ) );
			if ( count( $parts ) < 2 ) {
				continue;
			}
			$sku = $parts[0];
			$val = absint( $parts[1] );
			$id  = wc_get_product_id_by_sku( $sku );
			if ( $id && 'product_variation' === get_post_type( $id ) ) {
				$id = wp_get_post_parent_id( $id );
			}
			if ( ! $id || ! has_term( $tag_id, 'product_tag', $id ) ) {
				$skipped[] = $sku;
				continue;
			}
			$val ? update_post_meta( $id, $key, $val ) : delete_post_meta( $id, $key );
		}

		wp_safe_redirect( add_query_arg( [
			'post_type' => 'product',
			'page'      => 'lmt-tagpos',
			'tag_id'    => $tag_id,
			'saved'     => 1,
			'skipped'   => rawurlencode( implode( ', ', $skipped ) ),
		], admin_url( 'edit.php' ) ) );
		exit;
	}

	public static function order( $clauses, $q ) {
		global $wpdb;
		if ( is_admin() || ! $q->is_main_query() || ! $q->is_tax( 'product_tag' ) ) {
			return $clauses;
		}
		if ( isset( $_GET['orderby'] ) && 'menu_order' !== $_GET['orderby'] ) {
			return $clauses;
		}
		$term = $q->get_queried_object();
		if ( ! $term || empty( $term->term_id ) ) {
			return $clauses;
		}
		$clauses['join']   .= $wpdb->prepare(
			" LEFT JOIN {$wpdb->postmeta} lmt_pm ON lmt_pm.post_id = {$wpdb->posts}.ID AND lmt_pm.meta_key = %s",
			self::PREFIX . $term->term_id
		);
		$clauses['orderby'] = '(lmt_pm.meta_value IS NULL) ASC, CAST(lmt_pm.meta_value AS UNSIGNED) ASC'
			. ( $clauses['orderby'] ? ', ' . $clauses['orderby'] : '' );
		return $clauses;
	}
}

add_action( 'plugins_loaded', [ 'Limatco_Tag_Position', 'init' ] );
