<?php
/**
 * Site-wide pieces, kept between requests in one row.
 *
 * @package     SugarCommerce\Data
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Data;

use Closure;

defined( 'ABSPATH' ) || exit;

/**
 * What every page of a site draws the same for everybody -- a menu of
 * collections, the products a search box suggests, which products are new
 * -- worked out once and kept until something it reads changes.
 *
 * With a persistent object cache (Redis, Memcached) each piece is an entry
 * in it. Without one -- a shared host, most sites -- every piece of a
 * plugin's is kept in **one** option that is not autoloaded, so a page
 * reads all of them in a single query, where a transient a piece is a
 * query a piece and the object cache is empty on every request.
 *
 *     $kept = new Kept( 'myshop_storefront' );
 *
 *     $menu = $kept->remember( 'menu', fn() => myshop_build_menu() );
 *     $new  = $kept->remember( 'new', fn() => myshop_newest(), $next_expiry );
 *
 *     add_action( 'myshop_product_saved', [ $kept, 'forget' ] );
 *
 * **Never anything per visitor.** A piece is handed to everybody.
 *
 * **Right after a write.** forget() moves a generation, an autoloaded
 * option, as the request ends -- once however many writes -- and every
 * piece is stored with the generation it was worked out under, so one
 * worked out by another request before the write, and saved after it, is
 * never read: it carries the old generation. From its first forget() on,
 * the writing request works pieces out afresh and keeps none.
 *
 * **Bounded.** A piece lives until the moment it names or `lifetime`,
 * whichever is sooner, and the row keeps at most `limit` pieces, the
 * newest. A piece worked out while the page is drawn is written as the
 * request ends, merged with what other requests wrote meanwhile; two
 * requests at once may lose each other's, which only means working one
 * out again.
 *
 * @since 1.0.0
 */
final class Kept {

	/**
	 * Seconds a piece is kept at most, unless the settings say otherwise.
	 *
	 * @since 1.0.0
	 */
	public const LIFETIME = DAY_IN_SECONDS;

	/**
	 * How many pieces the row holds at most.
	 *
	 * @since 1.0.0
	 */
	public const LIMIT = 100;

	/**
	 * Seconds a piece is kept at most.
	 *
	 * @var int
	 */
	private int $lifetime;

	/**
	 * How many pieces the row holds at most.
	 *
	 * @var int
	 */
	private int $limit;

	/**
	 * The pieces read and worked out in this request: key => `value`,
	 * `expires`, `at`.
	 *
	 * @var array<string, array{value: mixed, expires: int, at: int}>|null
	 */
	private ?array $pieces = null;

	/**
	 * The generation the pieces were read under.
	 *
	 * @var string
	 */
	private string $read_under = '';

	/**
	 * The keys worked out in this request, to be written as it ends.
	 *
	 * @var array<string, true>
	 */
	private array $built = [];

	/**
	 * Whether this request has said something changed.
	 *
	 * @var bool
	 */
	private bool $changed = false;

	/**
	 * How many times it has, so a piece whose working out saw one is not kept.
	 *
	 * @var int
	 */
	private int $writes = 0;

	/**
	 * Whether the end-of-request write is hooked.
	 *
	 * @var bool
	 */
	private bool $hooked = false;

	/**
	 * Name it.
	 *
	 * @param string               $name     The option the pieces are kept in, and the
	 *                                       object cache group; `{name}_generation`
	 *                                       holds the generation.
	 * @param array<string, mixed> $settings `lifetime` (seconds, a day) and `limit`
	 *                                       (pieces, a hundred).
	 *
	 * @since 1.0.0
	 */
	public function __construct( private readonly string $name, array $settings = [] ) {
		$this->lifetime = max( 1, (int) ( $settings['lifetime'] ?? self::LIFETIME ) );
		$this->limit    = max( 1, (int) ( $settings['limit'] ?? self::LIMIT ) );
	}

	/**
	 * A piece, worked out once and kept until something changes, its moment
	 * comes or its lifetime ends.
	 *
	 * @param string            $key     What it is, with whatever it depends on in it.
	 * @param callable(): mixed $build   Works it out. Null and false are kept as any value.
	 * @param int|Closure       $expires Unix time it goes stale at; nought for the
	 *                                   lifetime. One already past is not kept. Or
	 *                                   `( mixed $value ): int`, asked only when the
	 *                                   piece is worked out, for a moment that costs
	 *                                   something to find.
	 *
	 * @return mixed
	 * @since 1.0.0
	 */
	public function remember( string $key, callable $build, int|Closure $expires = 0 ): mixed {
		$now = time();

		// Written to in this request, what is kept is from before the write.
		if ( $this->changed ) {
			return $build();
		}

		$this->load();

		$piece = $this->pieces[ $key ] ?? null;

		if ( null === $piece && wp_using_ext_object_cache() ) {
			$found = wp_cache_get( $this->generation() . ':' . $key, $this->name );
			$piece = is_array( $found ) && array_key_exists( 'value', $found ) ? $found : null;
		}

		if ( null !== $piece && (int) $piece['expires'] > $now ) {
			return $piece['value'];
		}

		$writes = $this->writes;
		$value  = $build();

		if ( $expires instanceof Closure ) {
			$expires = (int) $expires( $value );
		}

		// Kept only if nothing changed while it was worked out, and not at
		// all once its moment has passed.
		if ( $writes !== $this->writes || $this->changed || ( $expires > 0 && $expires <= $now ) ) {
			return $value;
		}

		$expires = $expires > 0 ? min( $expires, $now + $this->lifetime ) : $now + $this->lifetime;

		$piece = [
			'value'   => $value,
			'expires' => $expires,
			'at'      => $now,
		];

		$this->pieces[ $key ] = $piece;

		if ( wp_using_ext_object_cache() ) {
			wp_cache_set( $this->generation() . ':' . $key, $piece, $this->name, max( 1, $expires - $now ) );

			return $value;
		}

		$this->built[ $key ] = true;
		$this->hook();

		return $value;
	}

	/**
	 * Something every piece may read has changed: none is read again.
	 *
	 * Forgets this request's pieces at once, and moves the generation as
	 * the request ends.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function forget(): void {
		++$this->writes;

		$this->changed = true;
		$this->pieces  = [];
		$this->built   = [];

		$this->hook();
	}

	/**
	 * End the request: move the generation if something changed, else write
	 * the pieces worked out. Runs at `shutdown`; a test that is several
	 * requests in one process calls it to end one, then reset().
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function save(): void {
		$this->hooked = false;

		if ( $this->changed ) {
			update_option( $this->name . '_generation', uniqid( '', true ), true );

			if ( ! wp_using_ext_object_cache() ) {
				delete_option( $this->name );
			}

			$this->changed = false;

			return;
		}

		if ( [] === $this->built || wp_using_ext_object_cache() ) {
			return;
		}

		// Worked out under a generation that has moved since: never read.
		if ( $this->stored_generation() !== $this->read_under ) {
			$this->built = [];

			return;
		}

		$now  = time();
		$ours = array_intersect_key( (array) $this->pieces, $this->built );

		// What other requests wrote meanwhile, under the same generation.
		wp_cache_delete( $this->name, 'options' );

		$row    = get_option( $this->name, [] );
		$theirs = is_array( $row ) && ( $row['generation'] ?? null ) === $this->read_under && is_array( $row['pieces'] ?? null ) ? $row['pieces'] : [];
		$pieces = array_filter(
			$ours + $theirs,
			static fn( $piece ): bool => is_array( $piece ) && (int) ( $piece['expires'] ?? 0 ) > $now
		);

		if ( count( $pieces ) > $this->limit ) {
			uasort( $pieces, static fn( array $a, array $b ): int => (int) $b['at'] <=> (int) $a['at'] );
			$pieces = array_slice( $pieces, 0, $this->limit, true );
		}

		update_option(
			$this->name,
			[
				'generation' => $this->read_under,
				'pieces'     => $pieces,
			],
			false
		);

		// The generation written down, autoloaded: until it is, every page
		// asks for an option that is not there, which is a query.
		if ( '0' === $this->read_under ) {
			add_option( $this->name . '_generation', '0', '', true );
		}

		$this->built = [];
	}

	/**
	 * Forget what this request read and worked out, as a new request would.
	 * For tests: save() first, or a change is forgotten unsaid.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function reset(): void {
		$this->pieces     = null;
		$this->read_under = '';
		$this->built      = [];
		$this->changed    = false;
	}

	/**
	 * The generation as this request knows it.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function generation(): string {
		return (string) get_option( $this->name . '_generation', '0' );
	}

	/**
	 * Read the row once a request: every piece in one query.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	private function load(): void {
		if ( null !== $this->pieces ) {
			return;
		}

		$this->pieces     = [];
		$this->read_under = $this->generation();

		if ( wp_using_ext_object_cache() ) {
			return;
		}

		$row = get_option( $this->name, [] );

		if ( is_array( $row ) && ( $row['generation'] ?? null ) === $this->read_under && is_array( $row['pieces'] ?? null ) ) {
			$this->pieces = $row['pieces'];
		}
	}

	/**
	 * The generation as stored now, past this request's copy of the
	 * autoloaded options: another request may have moved it.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private function stored_generation(): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The cached copy is what may be out of date.
		$stored = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $this->name . '_generation' ) );

		return null === $stored ? '0' : (string) maybe_unserialize( $stored );
	}

	/**
	 * Write as the request ends, once.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	private function hook(): void {
		if ( $this->hooked ) {
			return;
		}

		$this->hooked = true;

		add_action( 'shutdown', [ $this, 'save' ], 0 );
	}
}
