<?php
/**
 * 워드프레스 안 예약 작업 2개(2026-11-29 — 대표 "깃허브에서 왜 결제해야되는거야? 워드프레스에 먼저 진행하고 그 코드를 고치는게 낫지 않을까?").
 * 예전에는 GitHub Actions 가 바깥에서 불렀다(consult-retention.yml 매일 03:40 · column-sync.yml 매시). 이제 WP-Cron 이 사이트 안에서 돈다 —
 * 비밀값·저장소 설정·해외 서버 쓰기 요청이 없다.
 *
 *   kplant_consult_retention  매일 03:40 KST  상담 글 자동 삭제(Consult\Retention::run — 첫 답변 + 30일 / 작성 + 90일, 규칙·코드는 그대로).
 *                                            KBoard 가 꺼져 있고 남은 상담 글도 없으면 "건너뜀"(상담 게시판을 쓰지 않음 — 대표 결정 2026-11-19).
 *   kplant_column_sync        매일 10:10·22:10 KST(12시간마다 — 첫 예약은 둘 중 가까운 것)  네이버 블로그 칼럼 자동 등록(Columns\Sync::run — 게시 조건 두 개, 아니면 미리보기).
 *                                            주기 근거: 원본 블로그 RSS 50건이 약 4개월(2026-07-28~11-25)·14일에 몰아 올림 → 1회 10건 × 하루 2회면
 *                                            남지 않는다. 낮에 올린 글은 그날 22:10 에, 밤 글은 다음 날 10:10 에 실린다.
 *
 * 등록: 플러그인 활성화 때 + 요청마다 init 에서 빠진 예약을 다시 넣는다(zip 업데이트는 활성화 훅을 다시 부르지 않는다). 비활성화 때 지운다.
 * 카페24 뉴매니지드는 wp-config.php 에 DISABLE_WP_CRON 을 넣어 둔다("예약 작업은 웹 접속 트리거 대신, 서버 크론 등 외부 트리거로 실행되도록 설계" —
 * help.cafe24.com managed_wp_default_security_settings, 2026-11-29 확인). 서버 크론이 wp-cron.php 를 부르면 그대로 돈다. 우리 작업이 예정보다
 * KICK_GRACE(15분) 넘게 밀려 있으면, 방문 요청(GET 화면 — REST·AJAX·크론·CLI 제외) 끝(shutdown)에 워드프레스 기본 spawn_cron()(wp-cron.php 비동기 호출 — DISABLE_WP_CRON 이 없을 때 워드프레스가
 * 매 요청 하는 일)을 10분에 한 번만 부른다. 셋 다 안 되면 관리 화면 [지금 실행].
 *
 * 결과 기록: 옵션 kplant_job_status_{retention|columns} = { state: running|ok|skip|fail, started, at, summary, via } — 설정 → kplant-core 설정 표와
 * 알림판 위젯 "자동 작업"(직원·원장도 본다)에 보인다. 실행 중에 웹 서버 시간 제한 등으로 끊기면 shutdown 에서 "중간에 멈춤"으로 남긴다.
 */

namespace Kplant\Core;

use DateTimeImmutable;
use DateTimeZone;
use Kplant\Core\Columns\Import;
use Kplant\Core\Columns\Sync;

defined( 'ABSPATH' ) || exit;

final class Jobs {
	public const COLUMNS   = 'kplant_column_sync';

	/** 훅 → [상태 열쇠, 이름, 반복, 도는 시각(KST — 첫 예약은 이 가운데 가장 가까운 것)]. */
	public const JOBS = array(
		self::COLUMNS   => array( 'columns', '칼럼 자동 등록(네이버 블로그)', 'twicedaily', '10:10,22:10' ),
	);

	public const STATUS_PREFIX = 'kplant_job_status_';
	public const LOCK_PREFIX   = 'kplant_job_lock_';
	public const LOCK_TTL      = 900;
	public const KICK_GRACE    = 900;
	public const KICK_EVERY    = 600;
	public const KICK_FLAG     = 'kplant_jobs_kick';
	public const NONCE         = 'kplant_jobs_run';
	public const CAPABILITY    = 'manage_options';
	public const TIMEZONE      = 'Asia/Seoul';

	/** 지금 실행 중인 작업(끊김 기록용). @var array<string, string> 훅 → via */
	private static array $running = array();

	public static function register(): void {
		add_action( self::COLUMNS, array( self::class, 'cronColumns' ) );
		add_action( 'init', array( self::class, 'onInit' ), 30 );
		add_action( 'shutdown', array( self::class, 'maybeKick' ), 20 ); // 응답을 다 만든 뒤(REST_REQUEST 등이 정해진 뒤) — Neon 검토 2026-11-29
		add_action( 'wp_dashboard_setup', array( self::class, 'dashboardWidget' ) );
		add_action( 'shutdown', array( self::class, 'recordInterrupted' ), 0 );
	}

	/** init — 빠진 예약을 다시 넣는다(워드프레스는 인자 없는 훅에도 '' 를 넘기므로 ensureScheduled 를 바로 걸지 않는다). */
	public static function onInit(): void {
		self::ensureScheduled();
	}

	/** 활성화 훅. */
	public static function install(): void {
		self::ensureScheduled();
	}

	/** 비활성화 훅 — 예약을 지운다(기록은 남긴다). */
	public static function uninstall(): void {
		foreach ( array_keys( self::JOBS ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	/** 다음 KST 시각 — 'HH:MM' 또는 'HH:MM,HH:MM' 가운데 지금 이후 가장 가까운 것(같으면 다음). */
	public static function firstRun( string $times, DateTimeImmutable $now ): int {
		$kst  = $now->setTimezone( new DateTimeZone( self::TIMEZONE ) );
		$best = PHP_INT_MAX;
		foreach ( explode( ',', $times ) as $hhmm ) {
			[ $h, $m ] = array_map( 'intval', explode( ':', trim( $hhmm ) ) );
			$at         = $kst->setTime( $h, $m, 0 );
			if ( $at <= $kst ) {
				$at = $at->modify( '+1 day' );
			}
			$best = min( $best, $at->getTimestamp() );
		}
		return $best;
	}

	/** 빠졌거나 반복이 다른 예약을 다시 넣는다. @return list<string> 새로 넣은 훅 */
	public static function ensureScheduled( ?DateTimeImmutable $now = null ): array {
		$now   = $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$added = array();
		foreach ( self::JOBS as $hook => [ , , $recurrence, $at ] ) {
			$next = wp_next_scheduled( $hook );
			if ( false !== $next && wp_get_schedule( $hook ) === $recurrence ) {
				continue;
			}
			if ( false !== $next ) {
				wp_clear_scheduled_hook( $hook );
			}
			$ok = wp_schedule_event( self::firstRun( $at, $now ), $recurrence, $hook, array(), true );
			if ( true === $ok ) {
				$added[] = $hook;
			}
		}
		return $added;
	}

	// ── 실행 ──────────────────────────────────────────────────────────────

	public static function cronColumns(): void {
		self::runColumns( 'cron' );
	}

	/** @return array 기록한 상태 */
	public static function runColumns( string $via, bool $backfill = false, array $deps = array() ): array {
		return self::guarded(
			self::COLUMNS,
			$via,
			static function () use ( $backfill, $deps ): array {
				ignore_user_abort( true ); // [지금 실행]·소급 중 브라우저를 닫거나 프록시가 끊어도 글·사진 저장을 끝까지
				self::raiseTimeLimit( 300 );
				// 실제 실행 시간 상한보다 일찍 멈춘다(상한을 못 올리는 서버 — 끝 기록을 남기고 남은 글은 다음 실행).
				$limit = (int) ini_get( 'max_execution_time' );
				if ( ! isset( $deps['budgetSeconds'] ) && $limit > 0 ) {
					$deps['budgetSeconds'] = max( 10, min( Sync::BUDGET_SECS, $limit - 20 ) );
				}
				$bot    = self::columnBot();
				$before = get_current_user_id();
				if ( 0 === $bot && Sync::publishEnabled() ) {
					// 작성자 없는 칼럼을 올리지 않는다(설치 매뉴얼 5단계 — columnbot 계정). 미리보기는 계정 없이도 된다.
					return array( 'fail', '칼럼 봇 계정(역할 "칼럼 자동 등록", columnbot)이 없어 게시하지 않았습니다 — 사용자 → 사용자 추가에서 만든 뒤 [지금 실행].' );
				}
				// 칼럼 봇 권한으로 넣는다(작성자·본문 필터 kses — 관리자가 [지금 실행]을 눌러도 <script> 가 남지 않게). 봇이 없으면 비로그인(0)으로.
				wp_set_current_user( $bot );
				try {
					$r = Sync::run(
						array(
							'publish'  => Sync::publishEnabled(),
							'backfill' => $backfill,
						),
						$deps
					);
				} finally {
					wp_set_current_user( $before );
				}
				$line = Sync::summary( $r ) . ( $backfill ? ' · 소급' : '' );
				if ( ! $r['publish'] && null !== $r['reason'] ) {
					$line .= ' · ' . $r['reason'];
				}
				if ( $r['preview'] ) {
					$line .= ' · 후보: ' . implode( ' / ', array_slice( $r['preview'], 0, 3 ) ) . ( count( $r['preview'] ) > 3 ? ' …' : '' );
				}
				return array( $r['failed'] > 0 ? 'fail' : 'ok', $line );
			}
		);
	}

	/**
	 * 실행 시간 상한을 올리기만 한다 — 지금 상한이 0(무제한)이거나 이미 $seconds 이상이면 그대로(set_time_limit 은 상한을 "지금부터 N초"로
	 * 다시 정하므로, 무제한 요청에서 부르면 오히려 줄어든다). 막힌 서버도 있다 — 그때는 Sync 의 150초 상한.
	 */
	public static function raiseTimeLimit( int $seconds ): bool {
		$now = (int) ini_get( 'max_execution_time' );
		if ( 0 === $now || $now >= $seconds || ! function_exists( 'set_time_limit' ) ) {
			return false;
		}
		return @set_time_limit( $seconds ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	/** 칼럼 봇(역할 kplant_columnbot) 첫 계정 id — 없으면 0. */
	public static function columnBot(): int {
		$ids = get_users(
			array(
				'role'    => Roles::COLUMNBOT,
				'fields'  => 'ID',
				'orderby' => 'ID',
				'order'   => 'ASC',
				'number'  => 1,
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * 잠금(같은 작업 겹침 방지) + 시작·끝 기록. 작업은 [state, summary] 를 돌려준다. 예외 = 실패.
	 *
	 * @param callable(): array{0: string, 1: string} $work
	 */
	private static function guarded( string $hook, string $via, callable $work ): array {
		$key  = self::JOBS[ $hook ][0];
		$lock = self::LOCK_PREFIX . $key;
		if ( ! Import::acquireLock( $lock, self::LOCK_TTL ) ) {
			return array_merge( self::status( $hook ), array( 'busy' => true ) ); // 앞 실행이 아직 돈다 — 기록을 덮지 않는다.
		}
		$started = time();
		$prev    = self::status( $hook );
		self::write(
			$key,
			array(
				'state'   => 'running',
				'started' => $started,
				'at'      => (int) ( $prev['at'] ?? 0 ),
				'summary' => (string) ( $prev['summary'] ?? '' ),
				'via'     => $via,
			)
		);
		self::$running[ $hook ] = $via;
		$state   = 'fail';
		$summary = '실패: 알 수 없음';
		try {
			[ $state, $summary ] = $work();
		} catch ( \Throwable $e ) {
			$state   = 'fail';
			$summary = '실패: ' . $e->getMessage();
		} finally {
			unset( self::$running[ $hook ] );
			$row = array(
				'state'   => $state,
				'started' => $started,
				'at'      => time(),
				'summary' => $summary,
				'via'     => $via,
			);
			self::write( $key, $row ); // 기록 먼저, 잠금은 그다음(다음 실행의 "도는 중" 기록을 덮지 않게 — Neon 검토)
			Import::releaseLock( $lock );
		}
		return $row;
	}

	private static function write( string $key, array $row ): void {
		update_option( self::STATUS_PREFIX . $key, $row, false );
	}

	/** @return array{state?: string, started?: int, at?: int, summary?: string, via?: string} */
	public static function status( string $hook ): array {
		$key = self::STATUS_PREFIX . self::JOBS[ $hook ][0];
		wp_cache_delete( $key, 'options' );
		$row = get_option( $key, array() );
		return is_array( $row ) ? $row : array();
	}

	/** 실행 중에 끊겼으면(치명 오류·시간 초과) 그 사실을 남긴다. */
	public static function recordInterrupted(): void {
		foreach ( self::$running as $hook => $via ) {
			$err = error_get_last();
			$why = is_array( $err ) && in_array( $err['type'], array( E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) ? ' — ' . $err['message'] : '';
			self::write(
				self::JOBS[ $hook ][0],
				array(
					'state'   => 'fail',
					'started' => self::status( $hook )['started'] ?? 0,
					'at'      => time(),
					'summary' => '중간에 멈춤(웹 서버 시간 제한 등)' . $why . ' — 다음 실행이 이어서 합니다(중복은 생기지 않음).',
					'via'     => $via,
				)
			);
			Import::releaseLock( self::LOCK_PREFIX . self::JOBS[ $hook ][0] );
		}
		self::$running = array();
	}

	// ── DISABLE_WP_CRON 서버에서 밀린 작업 깨우기 ───────────────────────────

	/** 우리 작업 중 예정보다 KICK_GRACE 넘게 밀린 것이 있나. */
	public static function overdue( int $now ): bool {
		foreach ( array_keys( self::JOBS ) as $hook ) {
			$next = wp_next_scheduled( $hook );
			if ( false !== $next && $next + self::KICK_GRACE < $now ) {
				return true;
			}
		}
		return false;
	}

	/** 깨울지 판정(순수 — 시험용). */
	public static function shouldKick( bool $cron_disabled, bool $overdue, bool $recently_kicked, bool $special_request ): bool {
		return $cron_disabled && $overdue && ! $recently_kicked && ! $special_request;
	}

	/** shutdown — 방문 요청(GET 화면) 끝에 판정해 spawn_cron() 한 번(비동기 wp-cron.php 호출). */
	public static function maybeKick(): void {
		$disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		if ( ! $disabled ) {
			return; // 워드프레스가 매 요청 스스로 깨운다.
		}
		$special = 'cli' === PHP_SAPI || wp_doing_cron() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI )
			|| 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' );
		$now     = time();
		// 판정은 shouldKick 과 같고, 싼 것부터 본다(밀리지 않았으면 트랜지언트 조회도 하지 않는다 — 방문마다 DB 질의 0).
		if ( $special || ! self::overdue( $now ) || ! self::shouldKick( true, true, false !== get_transient( self::KICK_FLAG ), false ) ) {
			return;
		}
		set_transient( self::KICK_FLAG, $now, self::KICK_EVERY );
		spawn_cron( $now );
	}

	// ── 화면 ──────────────────────────────────────────────────────────────

	private static function when( ?int $ts ): string {
		return $ts ? wp_date( 'Y-m-d H:i', $ts, new DateTimeZone( self::TIMEZONE ) ) : '—';
	}

	private static function stateLabel( string $state ): string {
		return array(
			'ok'      => '성공',
			'skip'    => '건너뜀',
			'fail'    => '실패',
			'running' => '도는 중',
		)[ $state ] ?? '아직 안 돎';
	}

	/** 한 작업의 사람이 읽는 상태(화면·위젯 공용). */
	public static function rows(): array {
		$out = array();
		$now = time();
		foreach ( self::JOBS as $hook => [ $key, $label ] ) {
			$s     = self::status( $hook );
			$next  = wp_next_scheduled( $hook );
			$out[] = array(
				'hook'    => $hook,
				'key'     => $key,
				'label'   => $label,
				'next'    => false === $next ? null : (int) $next,
				'late'    => false !== $next && $next + DAY_IN_SECONDS < $now,
				'state'   => (string) ( $s['state'] ?? '' ),
				'at'      => (int) ( $s['at'] ?? 0 ),
				'summary' => (string) ( $s['summary'] ?? '' ),
				'via'     => 'manual' === ( $s['via'] ?? '' ) ? '지금 실행' : ( empty( $s['via'] ) ? '' : '예약' ),
			);
		}
		return $out;
	}

	/** 설정 → kplant-core 설정 맨 위 구역(Settings::page 가 부른다). POST 는 nonce 확인 뒤. */
	public static function settingsSection(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$notice = '';
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['kplant_jobs_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			check_admin_referer( self::NONCE );
			$action = sanitize_key( wp_unslash( $_POST['kplant_jobs_action'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( 'publish' === $action ) {
				update_option( Sync::PUBLISH_OPTION, empty( $_POST['kplant_column_publish'] ) ? '' : '1', false );
				$notice = Sync::publishEnabled() ? '칼럼 자동 게시를 켰습니다 — 다음 실행부터 허용 분류 글을 올립니다.' : '칼럼 자동 게시를 껐습니다 — 미리보기만 합니다.';
			} elseif ( in_array( $action, array( 'columns', 'backfill' ), true ) ) {
				$row    = self::runColumns( 'manual', 'backfill' === $action );
				$notice = ! empty( $row['busy'] ) ? '앞 실행이 아직 도는 중이라 시작하지 않았습니다. 잠시 뒤 다시 보세요.' : self::stateLabel( (string) $row['state'] ) . ' — ' . $row['summary'];
			}
		}
		echo '<h2 id="kplant-jobs">자동 작업(워드프레스 안에서 돎)</h2>';
		echo '<p>네이버 블로그 칼럼 자동 등록은 이 사이트 안의 예약 작업(WP-Cron)으로 돕니다. GitHub·비밀값 설정은 필요 없습니다.</p>';
		if ( '' !== $notice ) {
			printf( '<div class="notice notice-info" id="kplant-jobs-notice"><p>%s</p></div>', esc_html( $notice ) );
		}
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			echo '<p id="kplant-jobs-cron-mode">이 서버는 워드프레스 기본 예약 실행이 꺼져 있습니다(DISABLE_WP_CRON — 카페24 기본값). 서버 크론이 돌리거나, 예정보다 15분 넘게 밀리면 방문 요청 때 kplant-core 가 한 번 깨웁니다. 그래도 하루 넘게 밀리면 아래 [지금 실행]을 누르고 runbook §6 을 봅니다.</p>';
		}
		echo '<table class="widefat striped" id="kplant-jobs-table"><thead><tr><th style="width:15%">작업</th><th style="width:11%">다음 예정</th><th style="width:12%">마지막 실행</th><th>결과</th><th style="width:7em"></th></tr></thead><tbody>';
		foreach ( self::rows() as $r ) {
			printf(
				'<tr data-job="%1$s"><td><strong>%2$s</strong></td><td style="white-space:nowrap">%3$s%4$s</td><td class="kplant-job-at" style="white-space:nowrap">%5$s%6$s</td><td class="kplant-job-result"><strong>%7$s</strong> %8$s</td><td>%9$s</td></tr>',
				esc_attr( $r['key'] ),
				esc_html( $r['label'] ),
				esc_html( null === $r['next'] ? '예약 없음' : self::when( $r['next'] ) ),
				$r['late'] ? '<br><strong style="color:#b32d2e">(하루 넘게 밀림)</strong>' : '',
				esc_html( self::when( $r['at'] ?: null ) ),
				'' === $r['via'] ? '' : '<br>' . esc_html( $r['via'] ),
				esc_html( self::stateLabel( $r['state'] ) ),
				esc_html( $r['summary'] ),
				self::button( $r['key'], '지금 실행' )
			);
		}
		echo '</tbody></table>';

		echo '<h3>칼럼 자동 게시</h3>';
		echo '<form method="post">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="kplant_jobs_action" value="publish">';
		printf(
			'<p><label><input type="checkbox" id="kplant-column-publish" name="kplant_column_publish" value="1"%s> 네이버 블로그 허용 분류 글을 칼럼으로 <strong>게시</strong>합니다(켜는 시점은 대표 결정). 끄면 미리보기만 — 올릴 후보 제목을 위 표에 보여 줍니다.</label></p>',
			checked( Sync::publishEnabled(), true, false )
		);
		submit_button( '칼럼 자동 게시 저장', 'secondary', 'submit', false, array( 'id' => 'kplant-column-publish-save' ) );
		echo '</form>';
		echo '<p>' . self::button( 'backfill', '소급 실행(한 번에 50건까지)' ) . ' 처음 게시를 켠 뒤 한 번 누르면 RSS 에 남은 지난 글을 한꺼번에 올립니다(150초 안에 못 끝낸 글은 다음 실행).</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- button() 이 이스케이프.
	}

	private static function button( string $action, string $label ): string {
		return '<form method="post" style="display:inline">' . wp_nonce_field( self::NONCE, '_wpnonce', true, false )
			. '<input type="hidden" name="kplant_jobs_action" value="' . esc_attr( $action ) . '">'
			. '<button type="submit" class="button" id="kplant-job-run-' . esc_attr( $action ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/** 알림판 위젯 — 직원·원장(글 쓰기 권한)도 돌았는지 본다(버튼 없음). */
	public static function dashboardWidget(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		wp_add_dashboard_widget( 'kplant_jobs_widget', '자동 작업', array( self::class, 'renderWidget' ) );
	}

	public static function renderWidget(): void {
		echo '<ul id="kplant-jobs-widget">';
		foreach ( self::rows() as $r ) {
			printf(
				'<li data-job="%s"><strong>%s</strong><br>마지막 %s — %s%s<br><span class="description">다음 %s</span></li>',
				esc_attr( $r['key'] ),
				esc_html( $r['label'] ),
				esc_html( self::when( $r['at'] ?: null ) ),
				esc_html( self::stateLabel( $r['state'] ) ),
				'' === $r['summary'] ? '' : esc_html( ' · ' . $r['summary'] ),
				esc_html( null === $r['next'] ? '예약 없음' : self::when( $r['next'] ) )
			);
		}
		echo '</ul>';
		if ( current_user_can( self::CAPABILITY ) ) {
			printf( '<p><a href="%s">설정 → kplant-core 설정</a>에서 바로 실행할 수 있습니다.</p>', esc_url( admin_url( 'options-general.php?page=' . Settings::PAGE . '#kplant-jobs' ) ) );
		}
	}
}
