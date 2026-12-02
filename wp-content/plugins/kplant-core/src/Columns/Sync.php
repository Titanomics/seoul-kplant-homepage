<?php
/**
 * 네이버 블로그 → 치아건강 칼럼 자동 등록을 워드프레스 안에서 돈다(2026-11-29 — GitHub Actions `column-sync.yml` 매시 실행 대신 예약 작업 Jobs.php).
 * 흐름·값은 도구 tools/column-sync/src/sync.ts 그대로: RSS 를 오래된 글부터 → 이미 가져온 글·허용 분류 밖·원장 검토 제외(excludeLogNos)·24시간 안
 * 실패한 글은 건너뜀 → (게시일 때만) 글 페이지 1회 + 사진 N장(Import::importMedia — 같은 주소면 같은 첨부) → 글 등록(Import::importColumn — 같은
 * logNo 면 그 글). 한 번에 runLimit(10)건·글 사이 runPauseMs(1초), 소급은 50건·3초. AI 호출 없음 — 원문 그대로.
 *
 * 게시 조건 두 개(둘 다일 때만, 아니면 미리보기 — RSS 만 읽고 쓰기 0):
 *   ① 사이트 설정 `칼럼 자동 게시`(옵션 kplant_column_publish = '1' — 설정 → kplant-core 설정, 켜는 시점은 대표 결정. 예전 저장소 변수 COLUMN_SYNC_PUBLISH)
 *   ② config/column-sync.json 의 allowCategories 가 비어 있지 않음.
 * 설정 파일 config/column-sync.json 은 도구(pnpm column-sync)도 같은 파일을 읽는다(한 벌).
 *
 * 수집 판정(team-rules:judging-feed-collection): RSS 요청 실패·HTTP 오류·**항목 0개(빈 응답)** 는 실행 실패(예외) — "새 글 0건"으로 치지 않는다.
 * 시간 상한: budgetSeconds(기본 150초)를 넘기면 새 글을 더 시작하지 않는다(남은 글은 다음 실행 — 상한 10건과 같은 처리). 웹 서버 시간 제한에
 * 중간에 끊겨도 중복은 서버 잠금이 막지만, 끝 기록을 남기려고 미리 멈춘다.
 */

namespace Kplant\Core\Columns;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

final class Sync {
	/** 게시 조건 ① — 사이트 설정(관리자 화면). */
	public const PUBLISH_OPTION = 'kplant_column_publish';

	/** 요청 시한·본문 크기 상한 — 도구 naver.ts·sync.ts 와 같은 값. */
	private const TIMEOUT    = 10;
	private const MAX_BYTES  = 5242880;
	private const UA         = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)';
	public const BUDGET_SECS = 150;

	public static function configPath(): string {
		return dirname( __DIR__, 2 ) . '/config/column-sync.json';
	}

	/**
	 * 설정 읽기·검사(도구 cli.ts loadConfig 와 같은 규칙).
	 *
	 * @return array{blogId: string, rss: string, minChars: int, runLimit: int, runPauseMs: int, backfillLimit: int, backfillPauseMs: int, retryAfterHours: int, allowCategories: list<string>, excludeLogNos: list<string>}
	 * @throws RuntimeException 형식이 틀리면.
	 */
	public static function config( ?string $path = null ): array {
		$path = $path ?? self::configPath();
		$text = is_readable( $path ) ? file_get_contents( $path ) : false;
		$raw  = false === $text ? null : json_decode( $text, true );
		if ( ! is_array( $raw ) ) {
			throw new RuntimeException( '칼럼 설정(config/column-sync.json)을 읽지 못했다.' );
		}
		$out = array();
		foreach ( array( 'blogId', 'rss' ) as $k ) {
			if ( ! is_string( $raw[ $k ] ?? null ) || '' === $raw[ $k ] ) {
				throw new RuntimeException( "설정 {$k} 는 문자열이어야 한다." );
			}
			$out[ $k ] = $raw[ $k ];
		}
		foreach ( array( 'minChars', 'runLimit', 'runPauseMs', 'backfillLimit', 'backfillPauseMs', 'retryAfterHours' ) as $k ) {
			if ( ! is_int( $raw[ $k ] ?? null ) || $raw[ $k ] < 0 ) {
				throw new RuntimeException( "설정 {$k} 는 0 이상의 정수여야 한다." );
			}
			$out[ $k ] = $raw[ $k ];
		}
		$allow = $raw['allowCategories'] ?? null;
		if ( ! is_array( $allow ) || ! array_is_list( $allow ) ) {
			throw new RuntimeException( '설정 allowCategories 는 블로그 분류 이름(문자열) 목록이어야 한다.' );
		}
		foreach ( $allow as $c ) {
			if ( ! is_string( $c ) || '' === Source::jsTrim( $c ) ) { // 도구 cli.ts 의 c.trim() === '' 와 같게(전각 공백 포함)
				throw new RuntimeException( '설정 allowCategories 는 블로그 분류 이름(문자열) 목록이어야 한다.' );
			}
		}
		$exclude = $raw['excludeLogNos'] ?? array();
		if ( ! is_array( $exclude ) || ! array_is_list( $exclude ) ) {
			throw new RuntimeException( '설정 excludeLogNos 는 네이버 글 번호(숫자 문자열) 목록이어야 한다.' );
		}
		foreach ( $exclude as $n ) {
			if ( ! is_string( $n ) || ! preg_match( '/^\d+$/', $n ) ) {
				throw new RuntimeException( '설정 excludeLogNos 는 네이버 글 번호(숫자 문자열) 목록이어야 한다.' );
			}
		}
		$out['allowCategories'] = $allow;
		$out['excludeLogNos']   = $exclude;
		/** 로컬 시험만 바꾼다(dev/mu-plugins/kplant-column-fixtures.php — 환경 유형 local 일 때). 도구의 COLUMN_SYNC_LOCAL_CONFIG 자리. */
		return 'local' === wp_get_environment_type() ? (array) apply_filters( 'kplant/columns/config', $out ) : $out;
	}

	/** 게시 조건 ① 사이트 설정이 켜져 있나. */
	public static function publishEnabled(): bool {
		return '1' === (string) get_option( self::PUBLISH_OPTION, '' );
	}

	/** 게시 여부 — 두 조건 모두일 때만(도구 sync.ts publishMode 와 같은 판정). @return array{publish: bool, reason: ?string} */
	public static function publishMode( bool $publish, array $config ): array {
		if ( ! $publish ) {
			return array(
				'publish' => false,
				'reason'  => '칼럼 자동 게시 꺼짐(설정 → kplant-core 설정) — 미리보기만',
			);
		}
		if ( array() === $config['allowCategories'] ) {
			return array(
				'publish' => false,
				'reason'  => 'config/column-sync.json allowCategories 가 비어 있음(병원 확인 대기) — 미리보기만',
			);
		}
		return array(
			'publish' => true,
			'reason'  => null,
		);
	}

	/**
	 * 기본 요청 — wp_safe_remote_get(사설 주소 거부) · 시한 10초 · 5MB 초과는 실패.
	 *
	 * @return array{status: int, body: string}|null 네트워크 오류면 null.
	 */
	public static function httpGet( string $url ): ?array {
		$res = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => self::TIMEOUT,
				'redirection'         => 3,
				'user-agent'          => self::UA,
				'headers'             => array( 'Accept' => 'text/html,application/xml;q=0.9,*/*;q=0.8' ),
				'limit_response_size' => self::MAX_BYTES + 1,
			)
		);
		if ( is_wp_error( $res ) ) {
			return null;
		}
		$body = (string) wp_remote_retrieve_body( $res );
		if ( strlen( $body ) > self::MAX_BYTES ) {
			return array(
				'status' => 413,
				'body'   => '',
			);
		}
		return array(
			'status' => (int) wp_remote_retrieve_response_code( $res ),
			'body'   => $body,
		);
	}

	/**
	 * 이 사이트에 바로 쓰는 기본 상태·쓰기(REST 수신 API 와 같은 Import 함수). 실패는 예외(도구 wp.ts 의 HTTP 오류와 같은 자리).
	 *
	 * @return array{state: callable, recordAttempt: callable, importMedia: callable, importColumn: callable}
	 */
	public static function localClient(): array {
		$throw = static function ( $r ) {
			if ( is_wp_error( $r ) ) {
				throw new RuntimeException( $r->get_error_code() );
			}
			return $r;
		};
		return array(
			'state'         => static fn(): array => Import::state(),
			'recordAttempt' => static function ( string $log_no, string $reason ): void {
				Import::recordAttempt( $log_no, $reason );
			},
			'importMedia'   => static fn( string $src, string $alt ): array => $throw( Import::importMedia( $src, $alt ) ),
			'importColumn'  => static fn( array $payload ): array => $throw( Import::importColumn( $payload ) ),
		);
	}

	/**
	 * 한 번 돌린다.
	 *
	 * @param array{publish: bool, backfill?: bool} $opts
	 * @param array{
	 *   config?: array, fetch?: callable(string): ?array, client?: array, now?: callable(): DateTimeImmutable,
	 *   sleep?: callable(int): void, log?: callable(string): void, clock?: callable(): float, budgetSeconds?: int
	 * } $deps
	 * @return array{seen: int, created: int, skipped: int, failed: int, deferred: int, skippedAd: list<array{logNo: string, title: string, hits: list<string>}>, preview: list<string>, publish: bool, reason: ?string}
	 * @throws RuntimeException RSS 실패·빈 응답·서버 상태 읽기 실패·설정 오류.
	 */
	public static function run( array $opts, array $deps = array() ): array {
		$cfg      = $deps['config'] ?? self::config();
		$fetch    = $deps['fetch'] ?? array( self::class, 'httpGet' );
		$client   = $deps['client'] ?? self::localClient();
		$now      = $deps['now'] ?? static fn(): DateTimeImmutable => new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$sleep    = $deps['sleep'] ?? static function ( int $ms ): void {
			usleep( $ms * 1000 );
		};
		$log      = $deps['log'] ?? static function ( string $line ): void {};
		$clock    = $deps['clock'] ?? static fn(): float => microtime( true );
		$budget   = $deps['budgetSeconds'] ?? self::BUDGET_SECS;
		$backfill = ! empty( $opts['backfill'] );
		$mode     = self::publishMode( ! empty( $opts['publish'] ), $cfg );
		$res      = array(
			'seen'     => 0,
			'created'  => 0,
			'skipped'  => 0,
			'failed'   => 0,
			'deferred' => 0,
			'skippedAd' => array(),
			'preview'  => array(),
			'publish'  => $mode['publish'],
			'reason'   => $mode['reason'],
		);
		$allow    = array_flip( array_map( array( Source::class, 'norm' ), $cfg['allowCategories'] ) );
		$exclude  = array_flip( $cfg['excludeLogNos'] );
		$limit    = $backfill ? $cfg['backfillLimit'] : $cfg['runLimit'];
		$pause    = $backfill ? $cfg['backfillPauseMs'] : $cfg['runPauseMs'];
		$retry    = $cfg['retryAfterHours'] * 3600;
		$started  = $clock();

		$rss = $fetch( $cfg['rss'] );
		if ( null === $rss ) {
			throw new RuntimeException( 'RSS 요청 실패(네트워크)' );
		}
		if ( $rss['status'] < 200 || $rss['status'] > 299 ) { // 도구의 res.ok 와 같게
			throw new RuntimeException( 'RSS HTTP ' . $rss['status'] );
		}
		$posts = Source::parseRss( $rss['body'] );
		if ( array() === $posts ) {
			throw new RuntimeException( 'RSS 항목 0개(빈 응답 — 막혔거나 형식이 바뀜, 0건으로 치지 않음)' );
		}
		$state    = ( $client['state'] )();
		$imported = array_flip( array_map( 'strval', $state['imported'] ?? array() ) );
		$attempts = is_array( $state['attempts'] ?? null ) ? $state['attempts'] : array();

		$processed = 0;
		// RSS 는 최신 글이 위 — 오래된 글부터 처리해 상한에 걸린 최신 글은 다음 실행으로 미룬다(도구와 같은 순서).
		foreach ( array_reverse( $posts ) as $post ) {
			$log_no = Source::extractLogNo( $post['link'] );
			if ( null === $log_no ) {
				continue;
			}
			++$res['seen'];
			if ( isset( $imported[ $log_no ] ) ) {
				++$res['skipped'];
				continue;
			}
			if ( $allow && ( null === $post['category'] || ! isset( $allow[ Source::norm( $post['category'] ) ] ) ) ) {
				++$res['skipped'];
				continue;
			}
			if ( isset( $exclude[ $log_no ] ) ) {
				++$res['skipped'];
				$log( "[columns] exclude {$log_no}" );
				continue;
			}
			// 최근 24시간 안에 실패한 글은 네이버에 다시 묻지 않는다.
			$last = isset( $attempts[ $log_no ] ) && is_string( $attempts[ $log_no ] ) ? strtotime( $attempts[ $log_no ] ) : false;
			if ( false !== $last && $now()->getTimestamp() - $last < $retry ) {
				++$res['skipped'];
				continue;
			}
			if ( ! $mode['publish'] ) {
				$res['preview'][] = $post['title'];
				continue;
			}
			if ( $processed >= $limit || ( $processed > 0 && $clock() - $started >= $budget ) ) {
				++$res['deferred']; // 다음 실행에서 처리
				continue;
			}
			if ( $processed > 0 ) {
				$sleep( $pause );
			}
			++$processed;

			$fail = static function ( string $reason, string $counted = 'failed' ) use ( &$res, $client, $log, $log_no ): void {
				++$res[ $counted ];
				$log( '[columns] ' . ( 'failed' === $counted ? 'fail' : 'skip' ) . " {$log_no} {$reason}" );
				try {
					( $client['recordAttempt'] )( $log_no, $reason );
				} catch ( \Throwable $e ) {
					$log( "[columns] attempt-record-failed {$log_no}" );
				}
			};

			$page    = $fetch( Source::postUrl( $cfg['blogId'], $log_no ) );
			$content = ( null !== $page && $page['status'] >= 200 && $page['status'] <= 299 ) ? Source::parsePost( $page['body'] ) : null;
			if ( null === $content ) {
				$fail( 'fetch-post' );
				continue;
			}
			// 본문이 비었거나 너무 짧으면(사진·동영상만 있는 글, 네이버 구조 변경) 게시하지 않는다.
			if ( self::jsLength( Source::jsTrim( $content['text'] ) ) < $cfg['minChars'] ) {
				$fail( 'empty-body', 'skipped' );
				continue;
			}

			// 의료광고 금지 표현(설계서 §6A — 정본 config/ad-rules.json)이 든 글은 올리지 않고 기록한다(대표 결정 2026-12-02: 블로그 연결은 하되 이 검사는 유지).
			$ad = \Kplant\Core\AdRules::matches( $post['title'] . "\n" . $content['text'] );
			if ( array() !== $ad ) {
				$res['skippedAd'][] = array(
					'logNo' => (string) $log_no,
					'title' => (string) $post['title'],
					'hits'  => array_slice( $ad, 0, 5 ),
				);
				$log( "[columns] ad-rules {$log_no} " . implode( ',', array_slice( $ad, 0, 5 ) ) );
				$fail( 'ad-rules', 'skipped' );
				continue;
			}

			// 사진: 같은 주소면 같은 첨부(부분 실패 뒤 재실행에도 1장). 하나라도 실패하면 이 글은 다음 기회로.
			$media = array();
			try {
				foreach ( $content['blocks'] as $b ) {
					if ( 'img' !== $b['type'] || isset( $media[ $b['src'] ] ) ) {
						continue;
					}
					$m                  = ( $client['importMedia'] )( $b['src'], $b['alt'] );
					$media[ $b['src'] ] = array(
						'id'  => (int) $m['id'],
						'url' => (string) $m['url'],
					);
				}
			} catch ( \Throwable $e ) {
				$log( "[columns] media {$log_no} " . $e->getMessage() );
				$fail( 'media' );
				continue;
			}

			try {
				$created = ( $client['importColumn'] )(
					array(
						'logNo'       => $log_no,
						'title'       => $post['title'],
						'contentHtml' => Source::renderBlocks( $post['title'], $content['blocks'], $media ),
						'date'        => $post['pubDate'],
						'mediaIds'    => array_values( array_map( static fn( array $m ): int => $m['id'], $media ) ),
					)
				);
				if ( ! empty( $created['existing'] ) ) {
					++$res['skipped'];
					continue;
				}
				++$res['created'];
				$log( "[columns] created {$log_no} " . ( $created['link'] ?? '' ) );
			} catch ( \Throwable $e ) {
				$log( "[columns] import {$log_no} " . $e->getMessage() );
				$fail( 'error' );
			}
		}
		return $res;
	}

	/** JS 문자열 길이(UTF-16 단위) — 도구의 `text.trim().length` 와 같은 수. */
	public static function jsLength( string $s ): int {
		return intdiv( strlen( mb_convert_encoding( $s, 'UTF-16LE', 'UTF-8' ) ), 2 );
	}

	/** 사람이 읽는 한 줄(관리 화면·대시보드). */
	public static function summary( array $r ): string {
		$line = sprintf( '읽은 글 %d · 새로 올림 %d · 건너뜀 %d · 실패 %d', $r['seen'], $r['created'], $r['skipped'], $r['failed'] );
		if ( ! empty( $r['skippedAd'] ) ) {
			$titles = array_map( static fn( array $a ): string => $a['title'] . '(' . implode( ', ', $a['hits'] ) . ')', array_slice( $r['skippedAd'], 0, 3 ) );
			$line  .= sprintf( ' · 의료광고 검사로 건너뜀 %d건: %s', count( $r['skippedAd'] ), implode( ' / ', $titles ) );
		}
		if ( $r['deferred'] > 0 ) {
			$line .= sprintf( ' · 다음 실행으로 %d', $r['deferred'] );
		}
		if ( ! $r['publish'] ) {
			$line .= sprintf( ' — 미리보기(게시 안 함): 올릴 후보 %d건', count( $r['preview'] ) );
		}
		return $line;
	}
}
