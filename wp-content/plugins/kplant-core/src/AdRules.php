<?php
/**
 * 의료광고 금지 표현 판정(설계서 §6A) — 정본 config/ad-rules.json. TypeScript(tools/ad-rules/rules.ts adHits)와 같은 순서:
 * ① term 찾기 ② 낱말 안 예외 ③ 바로 뒤 조건(next·notNext) ④ 사이 조건(gap — 뒤 8자 안, 문장부호 전까지) ⑤ skipIfNext(바로 뒤가 그 글자로 시작 — 증상 설명 문장) ⑥ 부정 꼬리(뒤 12자 안, 문장 끝 전까지). 규칙 파일을 못 읽으면 모든 글이 걸린다(닫힌 쪽으로 실패).
 * 정규식 엔진 차이를 피하려고 글자 배열 비교만 쓴다. 두 쪽 시험이 tests/fixtures/ad-rules/cases.json 을 같이 읽는다.
 *
 * 쓰는 곳: 게시·승인 검사(PublishGuard), 칼럼 자동 등록(금지어 글 건너뛰기), 팝업·비급여 저장.
 */

namespace Kplant\Core;

defined( 'ABSPATH' ) || exit;

final class AdRules {
	private const GAP_SPAN  = 8;
	private const TAIL_SPAN = 12;
	private const SENTENCE_ENDS = array( '.', '!', '?', "\n" );
	private const STOPS     = array( '.', '!', '?', "\n", ',', '·', '|', '(', ')', '/' );

	/** @var array{negationTails: list<string>, banned: list<array<string, mixed>>}|null */
	private static ?array $data = null;
	/** 규칙 파일을 못 읽었는가 — 그러면 모든 글을 막는다(검사 없이 통과시키지 않는다). */
	private static bool $broken = false;

	/** @return array{negationTails: list<string>, banned: list<array<string, mixed>>} */
	public static function data(): array {
		if ( null === self::$data ) {
			$raw        = (string) file_get_contents( dirname( __DIR__ ) . '/config/ad-rules.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- 플러그인 안 설정 파일.
			$json       = json_decode( $raw, true );
			self::$broken = ! is_array( $json ) || ! is_array( $json['banned'] ?? null ) || array() === $json['banned'];
			foreach ( self::$broken ? array() : $json['banned'] as $rule ) {
				// 항목마다 term(글자)이 있어야 한다 — 빈 항목이 하나라도 있으면 규칙 파일 오류로 본다.
				if ( ! is_array( $rule ) || ! is_string( $rule['term'] ?? null ) || '' === $rule['term'] ) {
					self::$broken = true;
				}
			}
			$json         = is_array( $json ) ? $json : array();
			self::$data = array(
				'negationTails' => array_values( (array) ( $json['negationTails'] ?? array() ) ),
				'banned'        => array_values( (array) ( $json['banned'] ?? array() ) ),
			);
		}
		return self::$data;
	}

	/** @return list<string> */
	private static function chars( string $s ): array {
		$out = preg_split( '//u', $s, -1, PREG_SPLIT_NO_EMPTY );
		return false === $out ? array() : $out;
	}

	/** @param list<string> $t */
	private static function at( array $t, int $i, string $word ): bool {
		if ( $i < 0 ) {
			return false;
		}
		foreach ( self::chars( $word ) as $k => $ch ) {
			if ( ( $t[ $i + $k ] ?? null ) !== $ch ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @return list<array{match: string, index: int, rule: string}> 글자 위치 순.
	 */
	public static function hits( string $text ): array {
		$data = self::data();
		if ( self::$broken ) {
			return '' === trim( $text ) ? array() : array(
				array(
					'match' => '(금지 표현 규칙 파일을 읽지 못했습니다)',
					'index' => 0,
					'rule'  => '규칙 파일 오류',
				),
			);
		}
		$t    = self::chars( $text );
		$n    = count( $t );
		$hits = array();
		foreach ( $data['banned'] as $r ) {
			$term = (string) ( $r['term'] ?? '' );
			$len  = count( self::chars( $term ) );
			if ( 0 === $len ) {
				continue;
			}
			for ( $i = 0; $i + $len <= $n; $i++ ) {
				if ( ! self::at( $t, $i, $term ) ) {
					continue;
				}
				$end  = $i + $len;
				$skip = false;
				foreach ( (array) ( $r['exceptions'] ?? array() ) as $ex ) {
					$elen = count( self::chars( (string) $ex ) );
					for ( $s = max( 0, $i - $elen + 1 ); $s <= $i; $s++ ) {
						if ( self::at( $t, $s, (string) $ex ) && $s + $elen >= $end ) {
							$skip = true;
							break 2;
						}
					}
				}
				if ( $skip ) {
					continue;
				}
				$after = ' ' === ( $t[ $end ] ?? '' ) ? $end + 1 : $end;
				if ( isset( $r['next'] ) ) {
					$ok = false;
					foreach ( (array) $r['next'] as $next ) {
						$ok = $ok || self::at( $t, $after, (string) $next );
					}
					if ( ! $ok ) {
						continue;
					}
				}
				if ( isset( $r['notNext'] ) ) {
					foreach ( (array) $r['notNext'] as $not ) {
						if ( self::at( $t, $end, (string) $not ) ) {
							continue 2;
						}
					}
				}
				if ( isset( $r['gap'] ) ) {
					$found = -1;
					for ( $j = $end; $j <= $end + self::GAP_SPAN && $j < $n && $found < 0; $j++ ) {
						if ( in_array( $t[ $j ], self::STOPS, true ) ) {
							break;
						}
						foreach ( (array) $r['gap'] as $g ) {
							if ( self::at( $t, $j, (string) $g ) ) {
								$found = $j + count( self::chars( (string) $g ) );
							}
						}
					}
					if ( $found < 0 ) {
						continue;
					}
					$end = $found;
				}
				foreach ( (array) ( $r['skipIfNext'] ?? array() ) as $soft ) {
					if ( self::at( $t, $end, (string) $soft ) ) {
						continue 2;
					}
				}
				$stop = min( $n, $end + self::TAIL_SPAN );
				for ( $j = $end; $j < $stop; $j++ ) {
					if ( in_array( $t[ $j ], self::SENTENCE_ENDS, true ) ) {
						$stop = $j;
					}
				}
				$tail = implode( '', array_slice( $t, $end, $stop - $end ) );
				foreach ( $data['negationTails'] as $neg ) {
					if ( str_contains( $tail, (string) $neg ) ) {
						continue 2;
					}
				}
				$hits[] = array(
					'match' => implode( '', array_slice( $t, $i, $end - $i ) ),
					'index' => $i,
					'rule'  => (string) ( $r['rule'] ?? '' ),
				);
			}
		}
		usort( $hits, static fn( array $a, array $b ): int => $a['index'] <=> $b['index'] );
		return $hits;
	}

	/** 걸린 글자 목록(중복 없이) — 화면 안내용. @return list<string> */
	public static function matches( string $text ): array {
		return array_values( array_unique( array_column( self::hits( $text ), 'match' ) ) );
	}

	/** HTML → 보이는 글자(태그·주석 뺌, 엔티티 풀기). 문단·목록·칸 같은 블록 경계는 줄바꿈으로 남긴다(부정문 판정이 문단을 넘지 않게). */
	public static function plain( string $html ): string {
		$html = preg_replace( '/<!--.*?-->/s', ' ', $html ) ?? $html;
		$html = preg_replace( '/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', $html ) ?? $html;
		$html = preg_replace( '/<br\b[^>]*>|<\/(?:p|div|li|h[1-6]|td|th|tr|dd|dt|blockquote|figcaption|section|summary)\s*>/i', "\n", $html ) ?? $html;
		return trim( html_entity_decode( wp_strip_all_tags( $html, false ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
