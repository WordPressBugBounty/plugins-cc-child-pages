<?php
/**
 * Visibility policy for CC Child Pages queries and renderers.
 *
 * Shortcode and block attributes select content; they never grant access to it.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CCChildPages_Content_Access {
	/** Return only registered, publicly viewable statuses, plus private for signed-in visitors. */
	public static function statuses( $requested, $default_private = false ) {
		$public = array_values( array_filter( get_post_stati(), 'is_post_status_viewable' ) );
		// Never render internal, unpublished or inherited statuses, even in admin/REST requests.
		$public = array_diff( $public, array( 'private', 'draft', 'pending', 'future', 'trash', 'auto-draft', 'inherit' ) );
		$allowed = $public;
		if ( is_user_logged_in() ) {
			$allowed[] = 'private';
		}
		if ( '' === $requested || null === $requested || array() === $requested ) {
			return array_values( $default_private ? $allowed : array_intersect( array( 'publish' ), $allowed ) );
		}
		$requested = is_array( $requested ) ? $requested : ( is_string( $requested ) ? explode( ',', $requested ) : array() );
		$requested = array_map( static function ( $status ) {
			return is_string( $status ) ? trim( $status ) : '';
		}, $requested );
		if ( in_array( 'any', $requested, true ) ) {
			return array_values( $allowed );
		}
		return array_values( array_intersect( $allowed, $requested ) );
	}

	/** Limit post types to those that can be viewed on the front end. */
	private static function types( $requested ) {
		if ( 'any' === $requested ) {
			$requested = get_post_types( array( 'exclude_from_search' => false ) );
		}
		$requested = (array) $requested;
		return array_values( array_unique( array_filter( $requested, static function ( $type ) {
			return is_string( $type ) && is_post_type_viewable( $type );
		} ) ) );
	}

	/** Check a concrete post before accessing its title, content, metadata or slug. */
	public static function can_view( $post ) {
		if ( ! $post ) {
			return false;
		}
		$post = get_post( $post );
		if ( ! $post || ! is_post_type_viewable( $post->post_type ) ) {
			return false;
		}
		if ( 'private' === $post->post_status ) {
			$type = get_post_type_object( $post->post_type );
			$allowed = is_user_logged_in() && $type && (
				( (int) $post->post_author === get_current_user_id() && current_user_can( $type->cap->read ) ) ||
				current_user_can( $type->cap->read_private_posts )
			) && current_user_can( 'read_post', $post->ID );
			if ( $allowed ) {
				self::prevent_page_cache();
			}
			return $allowed;
		}
		return in_array( $post->post_status, self::statuses( 'any' ), true ) && is_post_publicly_viewable( $post );
	}

	/** Mark personalised output as unsuitable for shared full-page caches. */
	public static function prevent_page_cache() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Shared cache-plugin convention.
		}
	}

	/** Prepare explicit status and type constraints, after plugin-specific query filters. */
	private static function secure_args( $args, $default_private, $default_type ) {
		$types = self::types( $args['post_type'] ?? $default_type );
		$statuses = self::statuses( $args['post_status'] ?? '', $default_private );
		if ( ! $types || ! $statuses ) {
			return false;
		}
		$args['post_type'] = count( $types ) === 1 ? reset( $types ) : $types;
		$args['post_status'] = $statuses;
		$args['suppress_filters'] = false;
		// Core fetches additional sticky posts with publish status only.
		// Preserve sticky behaviour when publish is permitted; otherwise disable it.
		if ( ! in_array( 'publish', $statuses, true ) ) {
			$args['ignore_sticky_posts'] = true;
		}
		// Core uses a synthetic capability for multi-type queries. Our SQL guard
		// below handles the real capability of each type in that case.
		$args['perm'] = count( $types ) === 1 ? 'readable' : '';
		if ( in_array( 'private', $statuses, true ) ) {
			self::prevent_page_cache();
		}
		return $args;
	}

	/** Add explicit per-type status and private ownership/capability SQL conditions. */
	private static function where( $where, $args ) {
		global $wpdb;
		$clauses = array();
		foreach ( (array) $args['post_type'] as $type_name ) {
			$type = get_post_type_object( $type_name );
			if ( ! $type ) {
				continue;
			}
			$status_clauses = array();
			foreach ( $args['post_status'] as $status ) {
				$condition = $wpdb->prepare( "{$wpdb->posts}.post_status = %s", $status );
				if ( 'private' === $status ) {
					if ( ! is_user_logged_in() ) {
						continue;
					}
					if ( ! current_user_can( $type->cap->read_private_posts ) ) {
						if ( ! current_user_can( $type->cap->read ) ) {
							continue;
						}
						$condition = '(' . $condition . $wpdb->prepare( " AND {$wpdb->posts}.post_author = %d)", get_current_user_id() );
					}
				}
				$status_clauses[] = $condition;
			}
			if ( $status_clauses ) {
				$clauses[] = '(' . $wpdb->prepare( "{$wpdb->posts}.post_type = %s", $type_name ) . ' AND (' . implode( ' OR ', $status_clauses ) . '))';
			}
		}
		return $where . ( $clauses ? ' AND (' . implode( ' OR ', $clauses ) . ')' : ' AND 1=0' );
	}

	/** Run a grid query with an instance-scoped SQL guard. */
	public static function query( $args ) {
		$args = self::secure_args( $args, true, 'post' );
		if ( false === $args ) {
			return null;
		}
		$query = new WP_Query();
		$guard = static function ( $where, $candidate ) use ( $query, $args ) {
			return $candidate === $query ? self::where( $where, $args ) : $where;
		};
		add_filter( 'posts_where', $guard, PHP_INT_MAX, 2 );
		try {
			$query->query( $args );
		} finally {
			remove_filter( 'posts_where', $guard, PHP_INT_MAX );
		}
		return $query;
	}

	/** Scope get_pages() query and result guards to our particular wp_list_pages() call. */
	public static function list_pages( $args ) {
		$args = self::secure_args( $args, false, 'page' );
		if ( false === $args || ! is_string( $args['post_type'] ) ) {
			return '';
		}
		$token = wp_unique_id( 'ccchildpages-access-' );
		$args['ccchildpages_access_token'] = $token;
		$args['echo'] = false;
		$args['ignore_sticky_posts'] = true;
		$prepare = static function ( $query_args, $parsed_args ) use ( $token, $args ) {
			if ( ( $parsed_args['ccchildpages_access_token'] ?? null ) !== $token ) {
				return $query_args;
			}
			foreach ( array( 'post_type', 'post_status', 'perm', 'ignore_sticky_posts', 'suppress_filters', 'ccchildpages_access_token' ) as $key ) {
				$query_args[ $key ] = $args[ $key ];
			}
			return $query_args;
		};
		$guard = static function ( $where, $query ) use ( $token, $args ) {
			return $query->get( 'ccchildpages_access_token' ) === $token ? self::where( $where, $args ) : $where;
		};
		$filter = static function ( $pages, $parsed_args ) use ( $token, $args ) {
			if ( ( $parsed_args['ccchildpages_access_token'] ?? null ) !== $token || ! is_array( $pages ) ) {
				return $pages;
			}
			return array_values( array_filter( $pages, static function ( $post ) use ( $args ) {
				return $post->post_type === $args['post_type'] && in_array( $post->post_status, $args['post_status'], true ) && self::can_view( $post );
			} ) );
		};
		add_filter( 'get_pages_query_args', $prepare, PHP_INT_MAX, 2 );
		add_filter( 'posts_where', $guard, PHP_INT_MAX, 2 );
		add_filter( 'get_pages', $filter, PHP_INT_MAX, 2 );
		try {
			return (string) wp_list_pages( $args );
		} finally {
			remove_filter( 'get_pages_query_args', $prepare, PHP_INT_MAX );
			remove_filter( 'posts_where', $guard, PHP_INT_MAX );
			remove_filter( 'get_pages', $filter, PHP_INT_MAX );
		}
	}
}
