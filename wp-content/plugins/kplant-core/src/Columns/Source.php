<?php
/**
 * 네이버 블로그 RSS·모바일 글 페이지 → 글 목록·순서 블록 → 워드프레스 블록 마크업(2026-11-29 — GitHub Actions 결제 없이 운영하려고
 * 도구 tools/column-sync/src/rss.ts·naver.ts·render.ts 를 워드프레스 안(PHP)으로 옮김). 동작·값은 도구 그대로다 — 같은 사본을 넣으면
 * 같은 결과가 나오는지 tests/columns-sync.test.php 가 도구가 만든 기준 결과(tools/column-sync/tests/fixtures/golden.json)와 대조한다.
 *
 * JS 와 PHP 의 차이를 맞춘 곳:
 *  - JS 의 공백(\s·trim) = WhiteSpace + LineTerminator(아래 WS). PCRE \s 와 다르다(NBSP·U+3000·U+FEFF 등) → 공백 정리는 WS 로.
 *  - 구조(태그·div 짝) 찾기는 바이트 단위(/u 없음) — 위치는 바이트, 자르기는 substr. 글자 단위 정리만 /u.
 *  - 사진 주소: 도구는 new URL() 로 다시 쓴다. 여기서는 같은 규칙(https·허용 호스트·_blur → w800, 나머지 글자는 그대로)만.
 * 네트워크·DB 없음(순수 함수) — 요청은 Sync.php.
 */

namespace Kplant\Core\Columns;

defined( 'ABSPATH' ) || exit;

final class Source {
	/** 본문 컨테이너(SmartEditor ONE). */
	private const CONTAINER_CLASS = 'se-main-container';

	/** 지연 로딩 자리표시(흐린 썸네일) 대신 받을 본문 크기 — 네이버 모바일 페이지가 data-lazy-src 에 쓰는 값. */
	private const BLUR_REPLACEMENT = 'w800';

	/** 원문 주소로 받는 호스트. */
	private const LINK_HOSTS = array( 'blog.naver.com', 'm.blog.naver.com' );

	/** JS 의 \s(WhiteSpace + LineTerminator) — 문자 집합 안쪽. */
	private const WS = '\t\n\x{0B}\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

	private const NAMED = array(
		'amp'  => '&',
		'lt'   => '<',
		'gt'   => '>',
		'quot' => '"',
		'apos' => "'",
		'nbsp' => ' ',
	);

	/** 모바일 글 페이지 주소. */
	public static function postUrl( string $blog_id, string $log_no ): string {
		return 'https://m.blog.naver.com/PostView.naver?blogId=' . $blog_id . '&logNo=' . $log_no;
	}

	// ── 글자 도우미 ───────────────────────────────────────────────────────

	/** JS s.trim(). */
	public static function jsTrim( string $s ): string {
		return (string) preg_replace( '/^[' . self::WS . ']+|[' . self::WS . ']+$/u', '', $s );
	}

	/** JS s.replace(/\s+/g, ' ').trim(). */
	public static function norm( string $s ): string {
		return self::jsTrim( (string) preg_replace( '/[' . self::WS . ']+/u', ' ', $s ) );
	}

	/** 깨진 UTF-8 은 U+FFFD 로(도구의 TextDecoder 와 같게) — /u 정규식이 통째로 실패하지 않게. */
	public static function utf8( string $s ): string {
		if ( mb_check_encoding( $s, 'UTF-8' ) ) {
			return $s;
		}
		$prev = mb_substitute_character();
		mb_substitute_character( 0xFFFD );
		$out = mb_scrub( $s, 'UTF-8' );
		mb_substitute_character( $prev );
		return $out;
	}

	public static function decodeEntities( string $s ): string {
		return (string) preg_replace_callback(
			'/&(#x[0-9a-f]+|#\d+|[a-z]+);/i',
			static function ( array $m ): string {
				$e = $m[1];
				if ( '#' === $e[0] ) {
					$code = ( 'x' === strtolower( $e[1] ) ) ? hexdec( substr( $e, 2 ) ) : (int) substr( $e, 1 );
					if ( is_int( $code ) && $code > 0 && $code <= 0x10FFFF ) {
						$ch = mb_chr( $code, 'UTF-8' );
						return false === $ch ? $m[0] : $ch;
					}
					return $m[0];
				}
				return self::NAMED[ strtolower( $e ) ] ?? $m[0];
			},
			$s
		);
	}

	// ── RSS(rss.ts) ──────────────────────────────────────────────────────

	/** <tag> 안쪽 텍스트. CDATA 면 그대로, 아니면 엔티티를 푼다. 없으면 null. */
	private static function tagText( string $block, string $tag ): ?string {
		if ( ! preg_match( '/<' . $tag . '(?:\s[^>]*)?>([\s\S]*?)<\/' . $tag . '>/i', $block, $m ) ) {
			return null;
		}
		$raw = self::jsTrim( $m[1] );
		if ( preg_match( '/^<!\[CDATA\[([\s\S]*?)\]\]>$/', $raw, $c ) ) {
			return $c[1];
		}
		return self::decodeEntities( $raw );
	}

	/** https 이고 네이버 블로그 주소면 추적 쿼리(fromRss·trackingCode)·조각을 뺀 주소, 아니면 null. */
	private static function cleanLink( ?string $raw ): ?string {
		if ( null === $raw || '' === $raw ) {
			return null;
		}
		$parts = wp_parse_url( self::jsTrim( $raw ) );
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) ) {
			return null;
		}
		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( ! in_array( $host, self::LINK_HOSTS, true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}
		$keep = array();
		foreach ( '' === (string) ( $parts['query'] ?? '' ) ? array() : explode( '&', (string) $parts['query'] ) as $pair ) {
			$name = rawurldecode( str_replace( '+', ' ', explode( '=', $pair, 2 )[0] ) );
			if ( 'fromRss' !== $name && 'trackingCode' !== $name ) {
				$keep[] = $pair;
			}
		}
		$port = isset( $parts['port'] ) && 443 !== (int) $parts['port'] ? ':' . (int) $parts['port'] : '';
		$path = '' === (string) ( $parts['path'] ?? '' ) ? '/' : (string) $parts['path'];
		return 'https://' . $host . $port . $path . ( $keep ? '?' . implode( '&', $keep ) : '' );
	}

	/**
	 * @return list<array{title: string, link: string, pubDate: string, category: ?string}> RSS 순서 그대로(최신 글이 위).
	 *         pubDate = ISO 8601 UTC('…T…:…:….000Z'). 제목·주소·시각 중 하나라도 없으면 그 항목만 건너뛴다.
	 */
	public static function parseRss( string $xml ): array {
		$xml   = self::utf8( $xml );
		$posts = array();
		if ( ! preg_match_all( '/<item\b[^>]*>([\s\S]*?)<\/item>/i', $xml, $all ) ) {
			return $posts;
		}
		foreach ( $all[1] as $block ) {
			$title = self::norm( self::tagText( $block, 'title' ) ?? '' );
			$link  = self::cleanLink( self::tagText( $block, 'link' ) );
			$date  = self::parseDate( self::tagText( $block, 'pubDate' ) ?? '' );
			if ( '' === $title || null === $link || null === $date ) {
				continue;
			}
			$category = self::norm( self::tagText( $block, 'category' ) ?? '' );
			$posts[]  = array(
				'title'    => $title,
				'link'     => $link,
				'pubDate'  => $date,
				'category' => '' === $category ? null : $category,
			);
		}
		return $posts;
	}

	/** RSS pubDate(RFC 2822) → ISO 8601 UTC 밀리초 'Y-m-d\TH:i:s.000\Z', 못 읽으면 null. */
	private static function parseDate( string $raw ): ?string {
		$raw = self::jsTrim( $raw );
		if ( '' === $raw ) {
			return null;
		}
		try {
			$d = new \DateTimeImmutable( $raw );
		} catch ( \Exception $e ) {
			return null;
		}
		return $d->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s.v\Z' );
	}

	/** 'https://blog.naver.com/{blogId}/{logNo}?…' 에서 logNo(숫자). 없으면 null. */
	public static function extractLogNo( string $link ): ?string {
		$parts = wp_parse_url( $link );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) ) {
			return null;
		}
		$seg = array_values( array_filter( explode( '/', (string) ( $parts['path'] ?? '' ) ), static fn( string $s ): bool => '' !== $s ) );
		if ( count( $seg ) >= 2 && preg_match( '/^\d+$/', $seg[1] ) ) {
			return $seg[1];
		}
		parse_str( (string) ( $parts['query'] ?? '' ), $q );
		$v = $q['logNo'] ?? null;
		return is_string( $v ) && preg_match( '/^\d+$/', $v ) ? $v : null;
	}

	// ── 글 페이지(naver.ts) ───────────────────────────────────────────────

	/** 여는 div 뒤부터 짝이 맞는 </div> 의 [시작 위치, 끝 위치(닫는 태그 뒤)]. 짝이 없으면 끝 = 문서 끝. */
	private static function matchDiv( string $html, int $after ): array {
		$depth = 1;
		$pos   = $after;
		while ( preg_match( '/<(\/?)div\b[^>]*>/i', $html, $t, PREG_OFFSET_CAPTURE, $pos ) ) {
			$depth += '' !== $t[1][0] ? -1 : 1;
			$pos    = $t[0][1] + strlen( $t[0][0] );
			if ( 0 === $depth ) {
				return array( $t[0][1], $pos );
			}
		}
		return array( strlen( $html ), strlen( $html ) );
	}

	/** 컨테이너 여는 태그 뒤부터 짝이 맞는 </div> 앞까지. 없으면 null. */
	private static function containerInner( string $html ): ?string {
		$open = '/<div\b[^>]*\bclass\s*=\s*["\'][^"\']*\b' . self::CONTAINER_CLASS . '\b[^"\']*["\'][^>]*>/i';
		if ( ! preg_match( $open, $html, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		$start = $m[0][1] + strlen( $m[0][0] );
		[ $close ] = self::matchDiv( $html, $start );
		return substr( $html, $start, $close - $start );
	}

	/** class 에 token 이 들어 있는 <div> 블록을 통째로 지운다. */
	private static function removeDivBlocks( string $html, string $token ): string {
		$open = '/<div\b[^>]*\bclass\s*=\s*["\'][^"\']*\b' . preg_quote( $token, '/' ) . '\b[^"\']*["\'][^>]*>/i';
		$out  = $html;
		while ( preg_match( $open, $out, $m, PREG_OFFSET_CAPTURE ) ) {
			[ , $end ] = self::matchDiv( $out, $m[0][1] + strlen( $m[0][0] ) );
			$out       = substr( $out, 0, $m[0][1] ) . substr( $out, $end );
		}
		return $out;
	}

	/** 본문 HTML → 평문(문단 사이 빈 줄 하나, 줄 안 공백 하나). */
	private static function toText( string $raw_inner ): string {
		// 링크 미리보기 카드(se-oglink)와 이미지 뷰어 UI(버튼·se-blind 안내문)는 본문이 아니다. se-caption 은 남긴다.
		$inner = self::removeDivBlocks( $raw_inner, 'se-oglink' );
		$inner = (string) preg_replace( '/<button\b[\s\S]*?<\/button>/i', '', $inner );
		$inner = (string) preg_replace( '/<span\b[^>]*\bclass\s*=\s*["\'][^"\']*\bse-blind\b[^"\']*["\'][^>]*>[\s\S]*?<\/span>/i', '', $inner );
		$with  = (string) preg_replace( '/<(script|style)\b[\s\S]*?<\/\1>/i', '', $inner );
		$with  = (string) preg_replace( '/<br\s*\/?>/i', "\n", $with );
		$with  = (string) preg_replace( '/<\/p\s*>/i', "\n\n", $with );
		$out   = '';
		$i     = 0;
		$len   = strlen( $with );
		while ( $i < $len ) {
			$lt = strpos( $with, '<', $i );
			if ( false === $lt ) {
				$out .= substr( $with, $i );
				break;
			}
			$out .= substr( $with, $i, $lt - $i );
			$gt   = strpos( $with, '>', $lt );
			if ( false === $gt ) {
				break;
			}
			$i = $gt + 1;
		}
		$text  = (string) preg_replace( '/[\x{200B}\x{FEFF}]/u', '', self::decodeEntities( self::utf8( $out ) ) );
		$lines = array_map( static fn( string $l ): string => self::jsTrim( (string) preg_replace( '/[ \t\x{A0}\x{3000}]+/u', ' ', $l ) ), explode( "\n", $text ) );
		return self::jsTrim( (string) preg_replace( '/\n{3,}/', "\n\n", implode( "\n", $lines ) ) );
	}

	/** 태그의 속성 값(엔티티 풀고 앞뒤 공백 제거). 없으면 null. */
	private static function attr( string $tag, string $name ): ?string {
		if ( ! preg_match( '/\s' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $tag, $m, PREG_UNMATCHED_AS_NULL ) ) {
			return null;
		}
		return self::jsTrim( self::decodeEntities( $m[1] ?? $m[2] ?? '' ) );
	}

	/** JS URL 이 하는 퍼센트 부호화(경로·쿼리의 공백·따옴표·꺾쇠·비 ASCII). 이미 있는 %XX 는 그대로. */
	private static function encodeUrlPart( string $s, string $extra ): string {
		return (string) preg_replace_callback(
			'/[\x00-\x20\x7F-\xFF"<>' . $extra . ']/',
			static fn( array $m ): string => '%' . strtoupper( bin2hex( $m[0] ) ),
			$s
		);
	}

	/** https 이고 허용 호스트(Import::IMAGE_HOSTS)일 때만 주소, 아니면 null. 지연 로딩 자리표시(type=…_blur)만 w800 으로. */
	private static function normalizeImage( ?string $raw ): ?string {
		if ( null === $raw || '' === $raw ) {
			return null;
		}
		$parts = wp_parse_url( $raw );
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}
		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( ! in_array( $host, Import::IMAGE_HOSTS, true ) || ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) ) {
			return null;
		}
		$path  = self::encodeUrlPart( '' === (string) ( $parts['path'] ?? '' ) ? '/' : (string) $parts['path'], '`{}' );
		$query = isset( $parts['query'] ) ? (string) $parts['query'] : null;
		if ( null !== $query ) {
			// JS searchParams.get('type') = 첫 번째 type(빈 조각은 건너뜀) — parse_str 은 마지막 값을 쓰므로 직접 찾는다(Neon 검토).
			$type = '';
			foreach ( explode( '&', $query ) as $pair ) {
				if ( '' === $pair ) {
					continue;
				}
				[ $k, $v ] = array_pad( explode( '=', $pair, 2 ), 2, '' );
				if ( 'type' === urldecode( $k ) ) {
					$type = urldecode( $v );
					break;
				}
			}
			if ( preg_match( '/_blur$/i', $type ) ) {
				// JS searchParams.set → 쿼리 전체를 application/x-www-form-urlencoded 로 다시 쓴다(공백 '+', 빈 조각 없음).
				$pairs = array();
				$set   = false;
				foreach ( '' === $query ? array() : explode( '&', $query ) as $pair ) {
					if ( '' === $pair ) {
						continue;
					}
					[ $k, $v ] = array_pad( explode( '=', $pair, 2 ), 2, '' );
					$k         = urldecode( $k );
					if ( 'type' === $k ) {
						if ( $set ) {
							continue;
						}
						$v   = self::BLUR_REPLACEMENT;
						$set = true;
					} else {
						$v = urldecode( $v );
					}
					$pairs[] = str_replace( '%2A', '*', urlencode( $k ) ) . '=' . str_replace( '%2A', '*', urlencode( $v ) );
				}
				$query = implode( '&', $pairs );
			} else {
				$query = self::encodeUrlPart( $query, "'" );
			}
		}
		$frag = isset( $parts['fragment'] ) ? '#' . self::encodeUrlPart( (string) $parts['fragment'], '`' ) : '';
		return 'https://' . $host . $path . ( null === $query ? '' : '?' . $query ) . $frag;
	}

	/**
	 * 본문 사진을 등장 순서대로: <img>(data-lazy-src 우선)와 움직이는 사진(<video data-gif-url>). 일반 동영상은 사진이 아니다.
	 *
	 * @return list<array{src: string, alt: string}>
	 */
	private static function imagesIn( string $html ): array {
		$out = array();
		if ( ! preg_match_all( '/<(img|video)\b[^<>]*>/i', $html, $all, PREG_SET_ORDER ) ) {
			return $out;
		}
		foreach ( $all as $m ) {
			if ( 'img' === strtolower( $m[1] ) ) {
				$lazy = self::attr( $m[0], 'data-lazy-src' );
				$src  = self::normalizeImage( null !== $lazy && '' !== $lazy ? $lazy : self::attr( $m[0], 'src' ) );
			} else {
				$src = self::normalizeImage( self::attr( $m[0], 'data-gif-url' ) );
			}
			if ( null !== $src ) {
				$out[] = array(
					'src' => $src,
					'alt' => self::attr( $m[0], 'alt' ) ?? '',
				);
			}
		}
		return $out;
	}

	/** @return array{text: string, images: list<array{src: string, alt: string}>}|null 컨테이너가 없으면 null. */
	public static function parsePostHtml( string $html ): ?array {
		$inner = self::containerInner( self::utf8( $html ) );
		if ( null === $inner ) {
			return null;
		}
		return array(
			'text'   => self::toText( $inner ),
			'images' => self::imagesIn( $inner ),
		);
	}

	private static function hasClass( string $class_attr, string $token ): bool {
		return 1 === preg_match( '/(?:^|\s)' . preg_quote( $token, '/' ) . '(?:\s|$)/', $class_attr );
	}

	/** from 이후 첫 se-component 여는 div 의 [시작, 끝(짝 맞는 </div> 뒤)] 와 class. 없으면 null. */
	private static function nextComponent( string $html, int $from ): ?array {
		$pos = $from;
		while ( preg_match( '/<div\b[^>]*\bclass\s*=\s*"([^"]*)"[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE, $pos ) ) {
			$pos = $m[0][1] + strlen( $m[0][0] );
			if ( ! self::hasClass( $m[1][0], 'se-component' ) ) {
				continue;
			}
			[ , $end ] = self::matchDiv( $html, $pos );
			return array(
				'start' => $m[0][1],
				'end'   => $end,
				'cls'   => $m[1][0],
			);
		}
		return null;
	}

	/**
	 * 본문을 등장 순서 그대로 h2/p/quote/img 블록으로 나눈다. 컨테이너가 없으면 null.
	 *
	 * @return list<array{type: string, text?: string, src?: string, alt?: string}>|null
	 */
	public static function parsePostBlocks( string $html ): ?array {
		$inner = self::containerInner( self::utf8( $html ) );
		if ( null === $inner ) {
			return null;
		}
		$blocks = array();
		$pos    = 0;
		for ( $c = self::nextComponent( $inner, $pos ); null !== $c; $c = self::nextComponent( $inner, $pos ) ) {
			$pos = $c['end'];
			foreach ( array( 'se-oglink', 'se-documentTitle', 'se-placesMap' ) as $skip ) {
				if ( self::hasClass( $c['cls'], $skip ) ) {
					continue 2;
				}
			}
			$part  = substr( $inner, $c['start'], $c['end'] - $c['start'] );
			$lines = array();
			if ( preg_match_all( '/<p\b[^>]*>[\s\S]*?<\/p\s*>/i', $part, $ps ) ) {
				$lines = array_map( array( self::class, 'toText' ), $ps[0] );
			}
			$paras = array_values( array_filter( $lines, static fn( string $t ): bool => '' !== $t ) );
			$text  = array();
			if ( self::hasClass( $c['cls'], 'se-sectionTitle' ) ) {
				// 한 소제목을 소제목 컴포넌트 두 개로 나눠 쓰면(예 "1. 첫 줄" + "둘째 줄") 바로 앞 h2 에 잇는다.
				$last = count( $blocks ) - 1;
				if ( $paras && $last >= 0 && 'h2' === $blocks[ $last ]['type'] ) {
					$blocks[ $last ]['text'] .= ' ' . implode( ' ', $paras );
				} elseif ( $paras ) {
					$text[] = array( 'type' => 'h2', 'text' => implode( ' ', $paras ) );
				}
			} elseif ( self::hasClass( $c['cls'], 'se-quotation' ) ) {
				if ( $paras ) {
					// 장식 선 모양 인용(quotation_line)은 도입 문장이라 일반 문단.
					$text[] = array( 'type' => self::hasClass( $c['cls'], 'se-l-quotation_line' ) ? 'p' : 'quote', 'text' => implode( "\n", $paras ) );
				}
			} else {
				// 네이버는 화면 한 줄마다 <p> 를 하나씩 만들고 문단 사이는 빈 <p> 로 띄운다 → 이어진 줄은 줄바꿈 하나로, 빈 줄에서 새 문단.
				$run = array();
				foreach ( array_merge( $lines, array( '' ) ) as $t ) {
					if ( '' !== $t ) {
						$run[] = $t;
					} elseif ( $run ) {
						$text[] = array( 'type' => 'p', 'text' => implode( "\n", $run ) );
						$run    = array();
					}
				}
			}
			$imgs = array_map( static fn( array $i ): array => array( 'type' => 'img', 'src' => $i['src'], 'alt' => $i['alt'] ), self::imagesIn( $part ) );
			// 사진 컴포넌트의 글은 사진 설명이므로 사진 뒤에, 그 밖의 컴포넌트는 글 → 사진 순서.
			$is_image = self::hasClass( $c['cls'], 'se-image' ) || self::hasClass( $c['cls'], 'se-imageStrip' ) || self::hasClass( $c['cls'], 'se-imageGroup' );
			array_push( $blocks, ...( $is_image ? array_merge( $imgs, $text ) : array_merge( $text, $imgs ) ) );
		}
		return $blocks;
	}

	/**
	 * 한 번 받은 HTML 로 순서 블록과 평문을 함께. 컨테이너가 없으면 null.
	 * 글 블록이 하나도 잡히지 않으면(네이버 구조 변경) 평문 전체를 p 하나로 두고 사진을 그 뒤에(빈 본문 게시 방지).
	 *
	 * @return array{blocks: list<array>, text: string}|null
	 */
	public static function parsePost( string $html ): ?array {
		$flat = self::parsePostHtml( $html );
		if ( null === $flat ) {
			return null;
		}
		$blocks   = self::parsePostBlocks( $html ) ?? array();
		$has_text = false;
		foreach ( $blocks as $b ) {
			if ( 'img' !== $b['type'] ) {
				$has_text = true;
				break;
			}
		}
		if ( '' !== $flat['text'] && ! $has_text ) {
			$blocks = array( array( 'type' => 'p', 'text' => $flat['text'] ) );
			foreach ( $flat['images'] as $i ) {
				$blocks[] = array( 'type' => 'img', 'src' => $i['src'], 'alt' => $i['alt'] );
			}
		}
		return array(
			'blocks' => $blocks,
			'text'   => $flat['text'],
		);
	}

	// ── 블록 마크업(render.ts) ─────────────────────────────────────────────

	private static function esc( string $s ): string {
		return htmlspecialchars( $s, ENT_QUOTES | ENT_HTML401 | ENT_SUBSTITUTE, 'UTF-8' );
	}

	private static function inline( string $s ): string {
		return (string) preg_replace( '/\r?\n/', '<br>', self::esc( $s ) );
	}

	private static function paragraph( string $text ): string {
		return "<!-- wp:paragraph -->\n<p>" . self::inline( $text ) . "</p>\n<!-- /wp:paragraph -->";
	}

	/** @param array<string, array{id: int, url: string}> $media */
	private static function block( array $b, array $media ): ?string {
		switch ( $b['type'] ) {
			case 'h2':
				return "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">" . self::inline( $b['text'] ) . "</h2>\n<!-- /wp:heading -->";
			case 'p':
				return self::paragraph( $b['text'] );
			case 'quote':
				return "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\">" . self::paragraph( $b['text'] ) . "</blockquote>\n<!-- /wp:quote -->";
			case 'img':
				$m = $media[ $b['src'] ] ?? null;
				if ( ! is_array( $m ) || ! is_int( $m['id'] ?? null ) || $m['id'] <= 0 ) {
					return null; // 받지 못한 사진은 넣지 않는다(네이버 주소 직접 연결 0).
				}
				$id      = $m['id'];
				$alt     = self::esc( $b['alt'] );
				$caption = '' !== $alt ? '<figcaption class="wp-element-caption">' . $alt . '</figcaption>' : '';
				return '<!-- wp:image {"id":' . $id . ',"sizeSlug":"full","linkDestination":"none"} -->' . "\n"
					. '<figure class="wp-block-image size-full"><img src="' . self::esc( (string) $m['url'] ) . '" alt="' . $alt . '" class="wp-image-' . $id . '"/>' . $caption . '</figure>' . "\n"
					. '<!-- /wp:image -->';
		}
		return null;
	}

	/**
	 * 블록 → 마크업(블록 사이 빈 줄). 첫 글 블록이 제목과 같으면(공백 차이 무시) 지운다 — 네이버는 본문 첫머리에 제목을 되풀이한다.
	 *
	 * @param array<string, array{id: int, url: string}> $media 원본 사진 주소 → 워드프레스 미디어
	 */
	public static function renderBlocks( string $title, array $blocks, array $media ): string {
		$drop = -1;
		foreach ( $blocks as $i => $b ) {
			if ( 'img' !== $b['type'] ) {
				$drop = self::norm( $b['text'] ) === self::norm( $title ) ? $i : -1;
				break;
			}
		}
		$out = array();
		foreach ( $blocks as $i => $b ) {
			if ( $i === $drop ) {
				continue;
			}
			$s = self::block( $b, $media );
			if ( null !== $s ) {
				$out[] = $s;
			}
		}
		return implode( "\n\n", $out );
	}
}
