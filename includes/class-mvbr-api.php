<?php
/**
 * Midvash API Client
 *
 * Responsible for making requests to the public API and managing cache.
 * Uses the new REST API format: /{version}/{book}/{chapter}/{verse}
 *
 * @package Midvash_Bible_References
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * HTTP client for the Midvash Bible API with transient/object caching.
 */
class MVBR_API {

	/**
	 * API Base URL.
	 *
	 * @var string
	 */
	private $api_url;

	/**
	 * Plugin options.
	 *
	 * @var array
	 */
	private $options;

	/**
	 * Current locale.
	 *
	 * @var string
	 */
	private $locale;

	/**
	 * Object cache group used as in-request fast path before transients.
	 *
	 * On sites with a persistent object cache (Redis, Memcached, MemCachier…),
	 * lookups stay in-memory; on vanilla installs transients hit the options
	 * table — still fine, just slower. Group names ending in "-mvbr" keep
	 * keys isolated from other plugins.
	 */
	const CACHE_GROUP = 'mvbr';

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->api_url = MVBR_API_BASE_URL;
		$this->options = get_option(
			'mvbr_options',
			array(
				'cache_enabled' => true,
				'cache_ttl'     => 2592000,
				'timeout'       => 5,
				'versao'        => 'onbv',
				'locale'        => 'pt-br',
			)
		);
		$this->locale  = isset( $this->options['locale'] ) ? $this->options['locale'] : 'pt-br';
		$this->locale  = MVBR_Books::normalize_locale( $this->locale );
	}

	/**
	 * Resolves the version slug to request: the explicit one, else the saved
	 * setting, else the locale default, mapped away from a version the API
	 * does not serve (see MVBR_Books::resolve_version()), so widgets, blocks
	 * and shortcodes that stored an old slug keep working.
	 *
	 * @param string|null $version Requested version slug, if any.
	 * @return string Lowercased slug.
	 */
	private function resolve_version( $version ) {
		if ( ! $version ) {
			$version = ! empty( $this->options['versao'] )
				? $this->options['versao']
				: MVBR_Books::get_default_version( $this->locale );
		}
		return MVBR_Books::resolve_version( $version );
	}

	/**
	 * Builds API path from parsed reference
	 *
	 * @param array  $parsed Parsed reference data.
	 * @param string $version Bible version.
	 * @return string API path
	 */
	private function build_api_path( $parsed, $version ) {
		// Get slug in English for API (API uses English slugs).
		$book_slug = MVBR_Books::get_book_slug( $parsed['book_id'], 'en' );
		$path      = '/' . strtolower( $version ) . '/' . $book_slug . '/' . $parsed['chapter'];

		// Not an API route: only the cache key of a span fetched by get_span().
		if ( ! empty( $parsed['chapter_end'] ) ) {
			return $path . '/' . $parsed['verse'] . '-' . $parsed['chapter_end'] . ':' . $parsed['verse_end'];
		}

		if ( $parsed['verse'] ) {
			if ( $parsed['verse_end'] && $parsed['verse_end'] !== $parsed['verse'] ) {
				$path .= '/' . $parsed['verse'] . '-' . $parsed['verse_end'];
			} else {
				$path .= '/' . $parsed['verse'];
			}
		}

		return $path;
	}

	/**
	 * Reads a reference in the site's language first, so that "Jn 1:1" on a
	 * Portuguese site is Jonah, then in any language (a block may hold another).
	 *
	 * @param string $reference Bible reference.
	 * @return array|null Result of MVBR_Books::parse_reference().
	 */
	private function parse( $reference ) {
		$parsed = MVBR_Books::parse_reference( $reference, $this->locale );
		return $parsed ? $parsed : MVBR_Books::parse_reference( $reference );
	}

	/**
	 * A whole chapter comes from the API as a `verses` list, without `text` or
	 * `verse`. Fills them in, so every caller reads the same shape. Also runs on
	 * cached entries, which may have been stored before this existed.
	 *
	 * @param array $data Verse data.
	 * @return array
	 */
	private function with_text( $data ) {
		if ( empty( $data['text'] ) && ! empty( $data['verses'] ) && is_array( $data['verses'] ) ) {
			$data['text'] = implode( ' ', $data['verses'] );
		}
		if ( ! empty( $data['verses'] ) && empty( $data['verse'] ) ) {
			$data['verse'] = 1;
		}
		return $data;
	}

	/**
	 * Most chapters one span may cover. "Mateus 5:1-7:29" (the Sermon on the
	 * Mount) is three.
	 */
	const MAX_SPAN_CHAPTERS = 5;

	/**
	 * Fetches a range into a later chapter ("João 3:16-4:2"), which the API has
	 * no route for: each chapter whole, cut at both ends, in one text.
	 *
	 * @param array  $parsed  Result of MVBR_Books::parse_reference(), with `chapter_end`.
	 * @param string $version Bible version, already resolved.
	 * @return array|null Verse data or null on error.
	 */
	private function get_span( $parsed, $version ) {
		if ( $parsed['chapter_end'] - $parsed['chapter'] + 1 > self::MAX_SPAN_CHAPTERS ) {
			return null;
		}

		$path = $this->build_api_path( $parsed, $version );
		if ( $this->is_cache_enabled() ) {
			$cached = $this->get_from_cache( $path, $version );
			if ( false !== $cached ) {
				return $cached;
			}
		}

		$book_slug = MVBR_Books::get_book_slug( $parsed['book_id'], 'en' );
		$texts     = array();
		$copyright = '';
		for ( $chapter = $parsed['chapter']; $chapter <= $parsed['chapter_end']; $chapter++ ) {
			$data = $this->make_request( '/' . strtolower( $version ) . '/' . $book_slug . '/' . $chapter );
			if ( ! $data || empty( $data['verses'] ) || ! is_array( $data['verses'] ) ) {
				return null;
			}
			$verses = $data['verses'];
			if ( $chapter === $parsed['chapter_end'] ) {
				$verses = array_slice( $verses, 0, $parsed['verse_end'] );
			}
			if ( $chapter === $parsed['chapter'] ) {
				$verses = array_slice( $verses, $parsed['verse'] - 1 );
			}
			$texts[] = implode( ' ', $verses );
			if ( '' === $copyright ) {
				$copyright = ! empty( $data['copyright'] ) ? $data['copyright'] : ( ! empty( $data['meta']['copyright'] ) ? $data['meta']['copyright'] : '' );
			}
		}

		$result = array(
			'version'   => $version,
			'chapter'   => $parsed['chapter'],
			'verse'     => $parsed['verse'],
			'text'      => implode( ' ', $texts ),
			'reference' => $this->display_reference( $parsed ),
		);
		if ( '' !== $copyright ) {
			$result['copyright'] = $copyright;
		}

		if ( $this->is_cache_enabled() ) {
			$this->save_to_cache( $path, $version, $result );
		}
		return $result;
	}

	/**
	 * Reference as shown to the reader, in the site's language.
	 *
	 * @param array $parsed Result of MVBR_Books::parse_reference().
	 * @return string
	 */
	private function display_reference( $parsed ) {
		$reference = $parsed['book']['names'][ $this->locale ] . ' ' . $parsed['chapter'];
		if ( $parsed['verse'] ) {
			$reference .= ':' . $parsed['verse'];
			if ( ! empty( $parsed['chapter_end'] ) ) {
				$reference .= '-' . $parsed['chapter_end'] . ':' . $parsed['verse_end'];
			} elseif ( $parsed['verse_end'] && $parsed['verse_end'] !== $parsed['verse'] ) {
				$reference .= '-' . $parsed['verse_end'];
			}
		}
		return $reference;
	}

	/**
	 * Most references of a page prefetched in a licensed version, one call each.
	 */
	const MAX_LICENSED_PREFETCH = 20;

	/**
	 * Longest a licensed passage stays cached: API.Bible text must not be more
	 * than 30 days old, and the Midvash copy is renewed within that window.
	 */
	const LICENSED_CACHE_TTL = 604800; // 7 days.

	/**
	 * Fetches a passage of a version licensed from API.Bible (ARA, NVT, NLT…)
	 * from MVBR_LICENSED_API_URL. The answer carries the publisher's notice
	 * (`copyright`), shown with the text, and a FUMS token (`fums_token`) the
	 * visitor's browser reports (assets/js/mvbr-fums.js). One chapter at most,
	 * up to 25 verses: a span into another chapter is not served.
	 *
	 * @param array  $parsed  Result of MVBR_Books::parse_reference().
	 * @param string $version Licensed version slug.
	 * @return array|null Verse data or null on error.
	 */
	private function get_licensed( $parsed, $version ) {
		if ( ! empty( $parsed['chapter_end'] ) ) {
			return null;
		}

		$cache_path = 'licensed:' . $this->build_api_path( $parsed, $version );
		if ( $this->is_cache_enabled() ) {
			$cached = $this->get_from_cache( $cache_path, $version );
			if ( false !== $cached ) {
				return $cached;
			}
		}

		$args = array(
			'version' => $version,
			'book'    => MVBR_Books::get_book_slug( $parsed['book_id'], 'en' ),
			'chapter' => $parsed['chapter'],
		);
		if ( $parsed['verse'] ) {
			$args['verses'] = $parsed['verse_end'] && $parsed['verse_end'] !== $parsed['verse']
				? $parsed['verse'] . '-' . $parsed['verse_end']
				: (string) $parsed['verse'];
		}

		$data = $this->make_request( '/verses', $args, 1, MVBR_LICENSED_API_URL );
		if ( ! $data || empty( $data['text'] ) || empty( $data['copyright'] ) ) {
			return null;
		}

		$result = array(
			'version'    => $version,
			'chapter'    => (int) $data['chapter'],
			'verse'      => (int) $data['verse'],
			'verse_end'  => (int) $data['verseEnd'],
			'text'       => (string) $data['text'],
			'copyright'  => (string) $data['copyright'],
			'fums_token' => ! empty( $data['fumsToken'] ) ? (string) $data['fumsToken'] : '',
			'licensed'   => true,
			'reference'  => $this->display_reference( $parsed ),
		);
		// Numbered verses for the tooltip, only when they follow one another
		// (a publisher may join "1-3" into one verse).
		if ( ! empty( $data['verses'] ) && is_array( $data['verses'] ) && count( $data['verses'] ) > 1 ) {
			$numbers = wp_list_pluck( $data['verses'], 'number' );
			if ( range( $result['verse'], $result['verse'] + count( $numbers ) - 1 ) === array_map( 'intval', $numbers ) ) {
				$result['verses'] = array_map( 'strval', wp_list_pluck( $data['verses'], 'text' ) );
			}
		}

		if ( $this->is_cache_enabled() ) {
			$this->save_to_cache( $cache_path, $version, $result, self::LICENSED_CACHE_TTL );
		}
		return $result;
	}

	/**
	 * Validates reference before making request
	 *
	 * @param string $reference Reference to validate.
	 * @return bool|string True if valid, error message if invalid
	 */
	private function validate_reference( $reference ) {
		if ( empty( trim( $reference ) ) ) {
			return 'Empty reference';
		}

		if ( strlen( $reference ) > 100 ) {
			return 'Reference too long (maximum 100 characters)';
		}

		// Check maximum range (50 verses).
		if ( preg_match( '/(\d+):(\d+)-(\d+)/', $reference, $matches ) ) {
			$start = intval( $matches[2] );
			$end   = intval( $matches[3] );
			if ( $end - $start + 1 > 50 ) {
				return 'Interval too large (maximum 50 verses)';
			}
		}

		return true;
	}

	/**
	 * Fetches a verse from the API
	 *
	 * @param string $reference Bible reference (e.g. "John 3:16").
	 * @param string $version Bible version (e.g. "onbv").
	 * @return array|null Verse data (with `copyright` when the API sends one) or null on error.
	 */
	public function get_verse( $reference, $version = null ) {
		$version = $this->resolve_version( $version );

		// Validate reference.
		$validation = $this->validate_reference( $reference );
		if ( true !== $validation ) {
			return null;
		}

		// Parse reference (centralized in MVBR_Books).
		$parsed = $this->parse( $reference );
		if ( ! $parsed ) {
			return null;
		}

		if ( MVBR_Books::is_licensed( $version ) ) {
			return $this->get_licensed( $parsed, $version );
		}

		if ( ! empty( $parsed['chapter_end'] ) ) {
			return $this->get_span( $parsed, $version );
		}

		// Build API path.
		$path = $this->build_api_path( $parsed, $version );
		if ( ! $path ) {
			return null;
		}

		// Check cache first.
		if ( $this->is_cache_enabled() ) {
			$cached = $this->get_from_cache( $path, $version );
			if ( false !== $cached ) {
				return $this->with_text( $cached );
			}
		}

		// Make API request.
		$data = $this->make_request( $path );

		if ( $data ) {
			$data = $this->with_text( $data );

			// Attribution travels with the text: flat legacy routes send a
			// top-level `copyright`, /v1 routes nest it under `meta`.
			if ( empty( $data['copyright'] ) && ! empty( $data['meta']['copyright'] ) ) {
				$data['copyright'] = $data['meta']['copyright'];
			}

			// Add reference info to response.
			$data['reference'] = $this->display_reference( $parsed );

			// Save to cache.
			if ( $this->is_cache_enabled() ) {
				$this->save_to_cache( $path, $version, $data );
			}
			return $data;
		}

		return null;
	}

	/**
	 * Fetches several references in one round-trip via /v1/passages.
	 *
	 * Cache-aware: references already cached (same keys used by get_verse)
	 * are served locally; only misses go upstream, chunked at the API's
	 * 20-refs-per-request limit. Refs are sent in canonical English-slug
	 * form ("john 3:16-18") built from the parsed reference, never as raw
	 * user text.
	 *
	 * @param array  $references List of Bible references as typed in content.
	 * @param string $version    Bible version slug; defaults to the configured one.
	 * @return array Map of input reference => verse data array (or null when unresolvable).
	 */
	public function get_passages( $references, $version = null ) {
		$version = $this->resolve_version( $version );
		$results = array();
		$misses  = array(); // canonical ref => input ref.

		// Licensed versions have no batch route: one short call per reference,
		// each cached like get_verse(). Capped so a cold page stays light.
		if ( MVBR_Books::is_licensed( $version ) ) {
			$references = array_slice( array_unique( array_map( 'trim', array_map( 'strval', $references ) ) ), 0, self::MAX_LICENSED_PREFETCH );
			foreach ( $references as $reference ) {
				if ( '' !== $reference ) {
					$results[ $reference ] = $this->get_verse( $reference, $version );
				}
			}
			return $results;
		}

		foreach ( $references as $reference ) {
			$reference = trim( (string) $reference );
			if ( '' === $reference || true !== $this->validate_reference( $reference ) ) {
				continue;
			}
			$parsed = $this->parse( $reference );
			if ( ! $parsed ) {
				continue;
			}
			// A span across chapters has no single API route: get_verse() builds it.
			if ( ! empty( $parsed['chapter_end'] ) ) {
				$results[ $reference ] = $this->get_verse( $reference, $version );
				continue;
			}

			$path = $this->build_api_path( $parsed, $version );
			if ( $this->is_cache_enabled() ) {
				$cached = $this->get_from_cache( $path, $version );
				if ( false !== $cached ) {
					$results[ $reference ] = $this->with_text( $cached );
					continue;
				}
			}

			$canonical = MVBR_Books::get_book_slug( $parsed['book_id'], 'en' ) . ' ' . $parsed['chapter'];
			if ( $parsed['verse'] ) {
				$canonical .= ':' . $parsed['verse'];
				if ( $parsed['verse_end'] && $parsed['verse_end'] !== $parsed['verse'] ) {
					$canonical .= '-' . $parsed['verse_end'];
				}
			}
			$misses[ $canonical ] = array(
				'input'  => $reference,
				'parsed' => $parsed,
				'path'   => $path,
			);
		}

		foreach ( array_chunk( array_keys( $misses ), 20 ) as $chunk ) {
			$response = $this->make_request(
				'/v1/passages',
				array(
					'refs'    => implode( ',', $chunk ),
					'version' => $version,
				)
			);
			if ( ! $response || ! isset( $response['data'] ) || ! is_array( $response['data'] ) ) {
				continue;
			}
			// Batch-level attribution (meta.copyright) applies to every item.
			$batch_copyright = ! empty( $response['meta']['copyright'] ) ? $response['meta']['copyright'] : '';
			foreach ( $response['data'] as $item ) {
				if ( ! isset( $item['ref'] ) || ! isset( $misses[ $item['ref'] ] ) || isset( $item['error'] ) ) {
					continue;
				}
				$miss   = $misses[ $item['ref'] ];
				$parsed = $miss['parsed'];
				unset( $item['ref'] );
				if ( empty( $item['copyright'] ) && '' !== $batch_copyright ) {
					$item['copyright'] = $batch_copyright;
				}

				// Localized display reference, mirroring get_verse().
				$item['reference'] = $this->display_reference( $parsed );

				$results[ $miss['input'] ] = $item;
				if ( $this->is_cache_enabled() ) {
					$this->save_to_cache( $miss['path'], $version, $item );
				}
			}
		}

		return $results;
	}

	/**
	 * Headers for every API request. The plugin key (MVBR_PLUGIN_KEY) only
	 * travels here, server to server.
	 *
	 * @return array
	 */
	private function request_headers() {
		$headers = array(
			'Accept'     => 'application/json',
			'User-Agent' => 'Midvash-WP-Plugin/' . MVBR_VERSION,
		);
		if ( '' !== MVBR_PLUGIN_KEY ) {
			$headers['X-Midvash-Plugin-Key'] = MVBR_PLUGIN_KEY;
		}
		return $headers;
	}

	/**
	 * Makes a GET request to the Midvash API.
	 *
	 * Retry policy is deliberately *minimal* (1 retry, 1s backoff): this code
	 * runs synchronously inside AJAX handlers and `the_content` filters, where
	 * long sleep() chains snowball into PHP-FPM timeouts and bad UX. The API
	 * documents that it has no rate limit (no 429s, no X-RateLimit-* headers),
	 * so only transport errors and 5xx get the single retry.
	 *
	 * @param string $path    API endpoint path (with leading slash).
	 * @param array  $args    Query parameters.
	 * @param int    $attempt Internal — recursion guard.
	 * @param string $base    Base URL; the public API by default.
	 * @return array|null Decoded JSON body or null on failure.
	 */
	private function make_request( $path, $args = array(), $attempt = 1, $base = null ) {
		$max_retries = 2;
		$timeout     = isset( $this->options['timeout'] ) ? intval( $this->options['timeout'] ) : 5;
		$timeout     = max( 1, min( 30, $timeout ) ); // Matches admin field constraint.

		$url = ( $base ? $base : $this->api_url ) . $path;
		if ( ! empty( $args ) ) {
			$url = add_query_arg( $args, $url );
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => $timeout,
				'sslverify'           => true,
				'reject_unsafe_urls'  => true, // Hard-blocks local/private redirects (SSRF defence).
				'limit_response_size' => 256 * 1024, // 256 KB — verses are small JSON.
				'headers'             => $this->request_headers(),
			)
		);

		if ( is_wp_error( $response ) ) {
			if ( $attempt < $max_retries ) {
				sleep( 1 );
				return $this->make_request( $path, $args, $attempt + 1, $base );
			}
			return null;
		}

		$status_code = wp_remote_retrieve_response_code( $response );

		if ( $status_code >= 500 && $attempt < $max_retries ) {
			sleep( 1 );
			return $this->make_request( $path, $args, $attempt + 1, $base );
		}

		if ( 200 === $status_code ) {
			$body = wp_remote_retrieve_body( $response );
			$data = json_decode( $body, true );
			if ( is_array( $data ) ) {
				return $data;
			}
		}

		return null;
	}

	/**
	 * Checks if cache is enabled
	 */
	private function is_cache_enabled() {
		return isset( $this->options['cache_enabled'] ) && $this->options['cache_enabled'];
	}

	/**
	 * Generates cache key
	 *
	 * @param string $reference API path or reference used to build the key.
	 * @param string $version Bible version slug.
	 */
	private function get_cache_key( $reference, $version ) {
		return 'mvbr_' . md5( $reference . '_' . $version );
	}

	/**
	 * Read-through cache: object cache (in-memory) → transient (persistent).
	 *
	 * On WPCom / managed hosts with a persistent object cache (Redis…), reads
	 * stay in-memory between requests — significantly faster than the options
	 * table round-trip that transients fall back to.
	 *
	 * @param string $reference API path or reference used to build the key.
	 * @param string $version Bible version slug.
	 */
	private function get_from_cache( $reference, $version ) {
		$key = $this->get_cache_key( $reference, $version );
		$hit = wp_cache_get( $key, self::CACHE_GROUP );
		if ( false !== $hit ) {
			return $hit;
		}
		$stored = get_transient( $key );
		if ( false !== $stored ) {
			wp_cache_set( $key, $stored, self::CACHE_GROUP, HOUR_IN_SECONDS );
			return $stored;
		}
		return false;
	}

	/**
	 * Write-through cache: persist via transient, mirror in object cache.
	 *
	 * @param string $reference API path or reference used to build the key.
	 * @param string $version Bible version slug.
	 * @param array  $data Verse data to cache.
	 * @param int    $max_ttl Upper bound for the configured TTL, in seconds (0 = none).
	 */
	private function save_to_cache( $reference, $version, $data, $max_ttl = 0 ) {
		$key = $this->get_cache_key( $reference, $version );
		$ttl = isset( $this->options['cache_ttl'] ) ? intval( $this->options['cache_ttl'] ) : 2592000;
		if ( $max_ttl > 0 ) {
			$ttl = min( $ttl, $max_ttl );
		}
		set_transient( $key, $data, $ttl );
		wp_cache_set( $key, $data, self::CACHE_GROUP, min( $ttl, HOUR_IN_SECONDS ) );
	}

	/**
	 * Fetches the full version catalogue from /v1/versions (enriched with
	 * localizedNames and copyright), cached for 7 days.
	 *
	 * @param bool $allow_fetch False to read the cache only.
	 * @return array|null List of version arrays or null on error.
	 */
	private function get_catalog( $allow_fetch = true ) {
		// v3: refetch with the plugin key, which adds the versions with
		// reserved rights (flagged `restricted`).
		$cache_key = MVBR_Books::CATALOG_CACHE_KEY;
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $cached;
		}

		// A recent failure is remembered for a while, so an offline API costs
		// one timeout per window instead of one per request.
		if ( ! $allow_fetch || false !== get_transient( 'mvbr_versions_failed' ) ) {
			return null;
		}

		$result = $this->make_request( '/v1/versions' );
		if ( $result && isset( $result['data'] ) && is_array( $result['data'] ) && ! empty( $result['data'] ) ) {
			$catalog = $this->with_licensed_versions( $result['data'] );
			set_transient( $cache_key, $catalog, 7 * DAY_IN_SECONDS );
			return $catalog;
		}

		set_transient( 'mvbr_versions_failed', 1, 15 * MINUTE_IN_SECONDS );
		return null;
	}

	/**
	 * Adds the versions licensed from API.Bible to the API's catalogue, in
	 * place of any entry with the same slug (they are served apart).
	 *
	 * @param array $catalog Versions from /v1/versions.
	 * @return array
	 */
	private function with_licensed_versions( $catalog ) {
		$catalog = array_values(
			array_filter(
				$catalog,
				function ( $v ) {
					return ! isset( $v['slug'] ) || ! MVBR_Books::is_licensed( $v['slug'] );
				}
			)
		);
		foreach ( MVBR_Books::LICENSED_VERSIONS as $slug => $v ) {
			$catalog[] = array(
				'slug'            => $slug,
				'name'            => $v['name'],
				'shortName'       => $v['shortName'],
				'language'        => $v['language'],
				'hasOldTestament' => true,
				'hasNewTestament' => true,
				'restricted'      => true,
				'licensed'        => true,
				'copyright'       => MVBR_Books::licensed_attribution( $v['language'] ),
			);
		}
		return $catalog;
	}

	/**
	 * Whether the version catalogue is cached (or failed recently, which
	 * counts as "do not try again yet").
	 *
	 * @return bool
	 */
	public function has_catalog_cache() {
		return false !== get_transient( MVBR_Books::CATALOG_CACHE_KEY ) || false !== get_transient( 'mvbr_versions_failed' );
	}

	/**
	 * Fetches available Bible versions, optionally filtered by locale.
	 *
	 * Same array-of-versions shape as before, now with the additive
	 * `localizedNames` and `copyright` fields from /v1/versions.
	 *
	 * @param string|null $locale Filter versions by language (pt-br, en, es…).
	 * @return array|null Array of versions or null on error
	 */
	public function get_versions( $locale = null ) {
		$locale = $locale ? $locale : $this->locale;
		$locale = MVBR_Books::normalize_locale( $locale );

		$catalog = $this->get_catalog();
		if ( ! $catalog ) {
			return null;
		}

		$filtered = array_filter(
			$catalog,
			function ( $v ) use ( $locale ) {
				$version_locale = isset( $v['language'] ) ? $v['language'] : '';
				// pt-pt groups with pt-br, matching the API's legacy locale rule.
				if ( 'pt-br' === $version_locale || 'pt' === $version_locale || 'pt-pt' === $version_locale ) {
					return ( 'pt-br' === $locale );
				}
				return ( $version_locale === $locale );
			}
		);

		return ! empty( $filtered ) ? array_values( $filtered ) : null;
	}

	/**
	 * Returns the catalogue entry for a single version slug, or null.
	 *
	 * Used to surface the localized version name and copyright attribution
	 * in the admin and in the tooltip footer.
	 *
	 * @param string $version_slug Version slug (onbv, kjv…).
	 * @param bool   $allow_fetch  False to read the cache only (page renders).
	 * @return array|null Version array with localizedNames/copyright, or null.
	 */
	public function get_version_meta( $version_slug, $allow_fetch = true ) {
		$version_slug = MVBR_Books::resolve_version( $version_slug );
		$catalog      = $this->get_catalog( $allow_fetch );
		if ( ! $catalog ) {
			return null;
		}
		foreach ( $catalog as $v ) {
			if ( isset( $v['slug'] ) && strtolower( $v['slug'] ) === $version_slug ) {
				return $v;
			}
		}
		return null;
	}

	/**
	 * Short label of a version for badges ("BL" for almeida-livre), from the
	 * cached catalogue only. Falls back to the uppercased slug.
	 *
	 * @param string $version_slug Version slug.
	 * @return string
	 */
	public function get_version_label( $version_slug ) {
		$meta = $this->get_version_meta( $version_slug, false );
		if ( $meta && ! empty( $meta['shortName'] ) && is_string( $meta['shortName'] ) ) {
			return $meta['shortName'];
		}
		return strtoupper( MVBR_Books::resolve_version( $version_slug ) );
	}

	/**
	 * Fetches the verse of the day from the API
	 *
	 * @param string $locale  Content locale (pt-br, en, es…).
	 * @param string $version Bible version slug (onbv, kjv…).
	 * @return array|null Verse data or null on error
	 */
	public function get_votd( $locale = null, $version = null ) {
		$locale  = $locale ? $locale : $this->locale;
		$locale  = MVBR_Books::normalize_locale( $locale );
		$version = MVBR_Books::resolve_version( $version ? $version : MVBR_Books::get_default_version( $locale ) );
		// The verse of the day comes from api.midvash.com, which does not serve
		// the versions licensed from API.Bible.
		if ( MVBR_Books::is_licensed( $version ) ) {
			$version = MVBR_Books::get_default_version( $locale );
		}

		// Hashed: $version comes from the shortcode with no length limit, and a
		// transient key longer than 172 characters would not be stored.
		$cache_key = 'mvbr_votd_' . md5( $locale . '|' . $version . '|' . gmdate( 'Y-m-d' ) );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $cached;
		}

		$result = $this->make_request(
			'/votd',
			array(
				'language' => $locale,
				'version'  => $version,
			)
		);

		if ( $result && isset( $result['text'] ) ) {
			// Retry with locale default version if the chosen version returned an error.
			if ( isset( $result['error'] ) ) {
				$fallback = MVBR_Books::get_default_version( $locale );
				if ( $fallback !== $version ) {
					$result = $this->make_request(
						'/votd',
						array(
							'language' => $locale,
							'version'  => $fallback,
						)
					);
				}
			}
		}

		if ( $result && isset( $result['text'] ) && ! isset( $result['error'] ) ) {
			if ( empty( $result['copyright'] ) && ! empty( $result['meta']['copyright'] ) ) {
				$result['copyright'] = $result['meta']['copyright'];
			}
			set_transient( $cache_key, $result, DAY_IN_SECONDS );
			return $result;
		}

		return null;
	}

	// Note: an HTTP-backed get_books() and a direct-SQL clear_cache() lived
	// here in earlier versions but had zero callers (the parser uses the
	// static MVBR_Books data, and cache wiping moved to uninstall.php). They
	// were removed to keep the API surface minimal.
}
