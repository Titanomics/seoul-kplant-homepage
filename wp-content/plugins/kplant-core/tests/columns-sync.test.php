<?php
/**
 * 2026-11-29 — 칼럼 자동 등록을 워드프레스 안(PHP)으로: Columns\Source(파서·마크업) · Columns\Sync(흐름) · Jobs::runColumns(이 사이트에 실제로 등록). `pnpm test:php`
 *  - 같은 결과: 도구(TS)가 사본에서 만든 tools/column-sync/tests/fixtures/golden.json 과 PHP 결과가 같다(RSS 100건·글 2편·합성 글).
 *  - 흐름(도구 tests/sync.test.ts 와 같은 경우): 미리보기 기본·허용 분류·제외 글·299/300자·23/25시간·사진 실패·부분 실패 뒤 재실행·이미 가져온 글·
 *    1회 10건/소급 50건·RSS 실패·빈 응답(항목 0개 = 실패)·시간 상한.
 *  - 네트워크 0: 요청은 가짜 fetch(주소 → 본문). 마지막 시험만 실제 Import(사진 내려받기는 dev/mu-plugins/kplant-column-fixtures.php 가 1×1 PNG 로 답함).
 */

use Kplant\Core\Columns\Import;
use Kplant\Core\Columns\Meta;
use Kplant\Core\Columns\Source;
use Kplant\Core\Columns\Sync;
use Kplant\Core\Jobs;

const KPLANT_CS_FIXTURES = WP_CONTENT_DIR . '/kplant-column-fixtures/';

function kplant_cs_fixture( string $name ): string {
	$path = KPLANT_CS_FIXTURES . $name;
	if ( ! is_readable( $path ) ) {
		throw new Kplant_Assertion_Failed( "사본 없음: {$path} (dev/start.ts 마운트 확인)" );
	}
	return (string) file_get_contents( $path );
}

function kplant_cs_golden(): array {
	static $g = null;
	$g ??= json_decode( kplant_cs_fixture( 'golden.json' ), true, 512, JSON_THROW_ON_ERROR );
	return $g;
}

/** 다른 첫 자리를 알려 주는 같음 비교(배열이 커서 assert_same 메시지로는 못 찾는다). */
function kplant_cs_same( $expected, $actual, string $label ): void {
	if ( $expected === $actual ) {
		return;
	}
	$e = is_string( $expected ) ? $expected : (string) wp_json_encode( $expected, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
	$a = is_string( $actual ) ? $actual : (string) wp_json_encode( $actual, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
	$n = 0;
	$len = min( strlen( $e ), strlen( $a ) );
	while ( $n < $len && $e[ $n ] === $a[ $n ] ) {
		++$n;
	}
	throw new Kplant_Assertion_Failed( sprintf( '%s — %d바이트째부터 다름. 기대 …%s… / 실제 …%s…', $label, $n, substr( $e, max( 0, $n - 80 ), 200 ), substr( $a, max( 0, $n - 80 ), 200 ) ) );
}

// ── 같은 결과(golden) ──────────────────────────────────────────────────────

test( 'Source::parseRss — 사본 RSS 2개(seoulkdent·seoulkdent) 결과 = 도구 golden.json(제목·주소·ISO 시각·분류 100건)', function () {
	foreach ( kplant_cs_golden()['rss'] as $name => $expected ) {
		kplant_cs_same( $expected, Source::parseRss( kplant_cs_fixture( $name ) ), $name );
	}
} );

test( 'Source::extractLogNo — golden 의 주소마다 같은 글 번호(추적 쿼리·m. 주소·숫자 아닌 주소·주소 아님 포함)', function () {
	foreach ( kplant_cs_golden()['logNos'] as $link => $expected ) {
		assert_same( $expected, Source::extractLogNo( (string) $link ), (string) $link );
	}
} );

test( 'Source::parsePost·renderBlocks — 실제 글 2편 + 합성 글(엔티티·전각 공백·흐린 사진 w800·GIF·링크 카드·이어진 소제목) = golden', function () {
	foreach ( kplant_cs_golden()['posts'] as $p ) {
		$html   = 'synthetic' === $p['name'] ? kplant_cs_golden()['syntheticHtml'] : kplant_cs_fixture( $p['name'] );
		$parsed = Source::parsePost( $html );
		kplant_cs_same( $p['parsed'], $parsed, $p['name'] . ' parsePost' );
		$media = array();
		foreach ( (array) $p['media'] as $src => $m ) {
			$media[ $src ] = array(
				'id'  => (int) $m['id'],
				'url' => (string) $m['url'],
			);
		}
		kplant_cs_same( $p['rendered'], Source::renderBlocks( $p['title'], $parsed['blocks'], $media ), $p['name'] . ' renderBlocks(사진 있음)' );
		kplant_cs_same( $p['renderedNoMedia'], Source::renderBlocks( $p['title'], $parsed['blocks'], array() ), $p['name'] . ' renderBlocks(받은 사진 없음 → 사진 0)' );
	}
	assert_same( null, Source::parsePost( '<html><body><p>컨테이너 없음</p></body></html>' ), '컨테이너 없음 → null' );
} );

test( 'Sync::config — 운영 설정 = 도구와 같은 파일(config/column-sync.json): seoulkdent·허용 분류 치아건강컬럼·제외 0편', function () {
	$c = Sync::config( Sync::configPath() );
	assert_same( 'seoulkdent', $c['blogId'] );
	assert_same( 'https://rss.blog.naver.com/seoulkdent.xml', $c['rss'] );
	assert_same( array( 300, 10, 1000, 50, 3000, 24 ), array( $c['minChars'], $c['runLimit'], $c['runPauseMs'], $c['backfillLimit'], $c['backfillPauseMs'], $c['retryAfterHours'] ) );
	assert_same( array( '치아건강컬럼' ), $c['allowCategories'] );
	assert_same( array(), $c['excludeLogNos'] );
	$bad = wp_tempnam( 'kplant-cs' );
	file_put_contents( $bad, wp_json_encode( array_merge( $c, array( 'allowCategories' => 'A' ) ) ) );
	try {
		Sync::config( $bad );
		throw new Kplant_Assertion_Failed( '형식 오류인데 통과' );
	} catch ( RuntimeException $e ) {
		assert_same( true, str_contains( $e->getMessage(), 'allowCategories' ), $e->getMessage() );
	} finally {
		unlink( $bad );
	}
} );

// ── 흐름(가짜 서버·가짜 fetch) ─────────────────────────────────────────────

/** 수신 API 와 같은 동작(사진 = 주소로 하나, 글 = logNo 로 하나) + 호출 기록. */
final class Kplant_CS_Fake {
	public array $posts    = array();
	public array $media    = array();
	public array $attempts = array();
	public array $calls    = array( 'state' => 0, 'recordAttempt' => array(), 'importMedia' => array(), 'importColumn' => array() );
	public int $failColumn = 0;
	public int $failMedia  = 0;
	private int $seq       = 100;
	public function __construct( private DateTimeImmutable $now ) {}

	public function client(): array {
		return array(
			'state'         => function (): array {
				++$this->calls['state'];
				return array( 'imported' => array_map( 'strval', array_keys( $this->posts ) ), 'attempts' => $this->attempts );
			},
			'recordAttempt' => function ( string $log_no, string $reason ): void {
				$this->calls['recordAttempt'][] = array( $log_no, $reason );
				$this->attempts[ $log_no ]     = $this->now->format( 'Y-m-d\TH:i:s\Z' );
			},
			'importMedia'   => function ( string $src, string $alt ): array {
				$this->calls['importMedia'][] = $src;
				if ( $this->failMedia > 0 ) {
					--$this->failMedia;
					throw new RuntimeException( 'kplant_media_download' );
				}
				if ( isset( $this->media[ $src ] ) ) {
					return $this->media[ $src ] + array( 'existing' => true );
				}
				$id                   = ++$this->seq;
				$this->media[ $src ] = array( 'id' => $id, 'url' => "http://127.0.0.1:9412/wp-content/uploads/m{$id}.jpg" );
				return $this->media[ $src ] + array( 'existing' => false );
			},
			'importColumn'  => function ( array $payload ): array {
				$this->calls['importColumn'][] = $payload;
				if ( $this->failColumn > 0 ) {
					--$this->failColumn;
					throw new RuntimeException( 'kplant_column_insert' );
				}
				if ( isset( $this->posts[ $payload['logNo'] ] ) ) {
					return array( 'id' => $this->posts[ $payload['logNo'] ]['id'], 'link' => '/columns/x/', 'existing' => true );
				}
				$id                             = ++$this->seq;
				$this->posts[ $payload['logNo'] ] = array( 'id' => $id, 'payload' => $payload );
				unset( $this->attempts[ $payload['logNo'] ] );
				return array( 'id' => $id, 'link' => "/columns/{$id}/", 'existing' => false );
			},
		);
	}
}

const KPLANT_CS_RSS = 'https://rss.blog.naver.com/seoulkdent.xml';

function kplant_cs_config( array $over = array() ): array {
	return array_merge(
		array(
			'blogId'          => 'seoulkdent',
			'rss'             => KPLANT_CS_RSS,
			'minChars'        => 300,
			'runLimit'        => 10,
			'runPauseMs'      => 1000,
			'backfillLimit'   => 50,
			'backfillPauseMs' => 3000,
			'retryAfterHours' => 24,
			'allowCategories' => array(),
			'excludeLogNos'   => array(),
		),
		$over
	);
}

/** @param list<array{logNo: string, title: string, category?: string}> $items */
function kplant_cs_rss( array $items ): string {
	$out = '<rss><channel>';
	foreach ( $items as $i ) {
		$out .= '<item><title><![CDATA[' . $i['title'] . ']]></title><link><![CDATA[https://blog.naver.com/seoulkdent/' . $i['logNo'] . '?fromRss=true&trackingCode=rss]]></link>'
			. ( isset( $i['category'] ) ? '<category><![CDATA[' . $i['category'] . ']]></category>' : '' )
			. '<pubDate>' . ( $i['pubDate'] ?? 'Mon, 16 Nov 2026 09:00:00 +0900' ) . '</pubDate></item>';
	}
	return $out . '</channel></rss>';
}

/** 글자 수 n(공백 없음) 본문 + 사진들. */
function kplant_cs_post( int $n, array $imgs = array() ): string {
	$out = '<html><body><div class="se-main-container"><div class="se-component se-text"><div class="se-component-content"><p class="se-text-paragraph"><span>' . str_repeat( '가', $n ) . '</span></p></div></div>';
	foreach ( $imgs as $src ) {
		$out .= '<div class="se-component se-image"><div class="se-component-content"><img src="' . $src . '" alt="사진"></div></div>';
	}
	return $out . '</div></body></html>';
}

/**
 * @param array<string, string|int> $routes 주소 → 본문(문자열)·상태 코드(정수). 없는 주소는 404.
 * @return array{deps: array, seen: ArrayObject, sleeps: ArrayObject, fake: Kplant_CS_Fake}
 */
function kplant_cs_deps( array $routes, array $config = array(), ?Kplant_CS_Fake $fake = null, ?DateTimeImmutable $now = null ): array {
	$now    = $now ?? new DateTimeImmutable( '2026-11-17T00:00:00Z' );
	$fake   = $fake ?? new Kplant_CS_Fake( $now );
	$seen   = new ArrayObject();
	$sleeps = new ArrayObject();
	return array(
		'deps'   => array(
			'config' => kplant_cs_config( $config ),
			'fetch'  => static function ( string $url ) use ( $routes, $seen ): ?array {
				$seen[] = $url;
				$r      = $routes[ $url ] ?? 404;
				return is_int( $r ) ? array( 'status' => $r, 'body' => '' ) : array( 'status' => 200, 'body' => $r );
			},
			'client' => $fake->client(),
			'now'    => static fn(): DateTimeImmutable => $now,
			'sleep'  => static function ( int $ms ) use ( $sleeps ): void {
				$sleeps[] = $ms;
			},
		),
		'seen'   => $seen,
		'sleeps' => $sleeps,
		'fake'   => $fake,
	);
}

test( 'Sync — allowCategories=[] 이면 게시를 켜도 미리보기: 제목 목록만, 본문·사진·글 요청 0, 상태 읽기만', function () {
	$x = kplant_cs_deps( array( KPLANT_CS_RSS => kplant_cs_fixture( 'seoulkdent-rss.xml' ) ) );
	$r = Sync::run( array( 'publish' => true ), $x['deps'] );
	assert_same( array( false, 33, 0 ), array( $r['publish'], $r['seen'], $r['created'] ) );
	assert_same( 33, count( $r['preview'] ), '제목 33' );
	assert_same( array( KPLANT_CS_RSS ), $x['seen']->getArrayCopy(), 'RSS 만' );
	assert_same( array( 1, array(), array(), array() ), array( $x['fake']->calls['state'], $x['fake']->calls['recordAttempt'], $x['fake']->calls['importMedia'], $x['fake']->calls['importColumn'] ) );
	assert_same( true, str_contains( (string) $r['reason'], 'allowCategories' ) );
	$off = Sync::run( array( 'publish' => false ), kplant_cs_deps( array( KPLANT_CS_RSS => kplant_cs_fixture( 'seoulkdent-rss.xml' ) ), array( 'allowCategories' => array( '치아건강컬럼' ) ) )['deps'] );
	assert_same( array( false, 27 ), array( $off['publish'], count( $off['preview'] ) ), '게시 꺼짐 → 허용 분류 글만 미리보기(27편)' );
} );

test( 'Sync — 게시: 허용 분류 1편만 본문 요청 → 글 등록 1(date = 원문 pubDate, 첫 문단 = 제목은 지움), 다른 분류·분류 없음은 요청 없이 건너뜀', function () {
	$long = kplant_cs_fixture( 'post-224436940716.html' );
	$rss  = kplant_cs_rss(
		array(
			array( 'logNo' => '3', 'title' => '분류 없음' ),
			array( 'logNo' => '2', 'title' => '다른 분류', 'category' => '일기' ),
			array( 'logNo' => '1', 'title' => '칼럼 제목', 'category' => ' 성장  클리닉 ' ),
		)
	);
	$x    = kplant_cs_deps( array( KPLANT_CS_RSS => $rss, Source::postUrl( 'seoulkdent', '1' ) => $long ), array( 'allowCategories' => array( '성장 클리닉' ) ) );
	$r    = Sync::run( array( 'publish' => true ), $x['deps'] );
	assert_same( array( 3, 1, 2, 0 ), array( $r['seen'], $r['created'], $r['skipped'], $r['failed'] ) );
	assert_same( array( KPLANT_CS_RSS, Source::postUrl( 'seoulkdent', '1' ) ), $x['seen']->getArrayCopy() );
	$p = $x['fake']->calls['importColumn'][0];
	assert_same( array( '1', '칼럼 제목', $p['date'] ), array( $p['logNo'], $p['title'], $p['date'] ) );
	$parsed = Source::parsePost( $long );
	// 사본 글에는 사진이 있다 — 사진 블록(올린 첨부로 바뀜)을 뺀 글자 부분이 원문 그대로인지 본다.
	$no_images = static fn( string $html ): string => trim( (string) preg_replace( '/\s*<!-- wp:image .*?<!-- \/wp:image -->\s*/s', "\n\n", $html ) );
	assert_same( $no_images( Source::renderBlocks( '칼럼 제목', $parsed['blocks'], array() ) ), $no_images( $p['contentHtml'] ), '본문 = 원문 그대로(도구와 같은 마크업)' );
	assert_same( true, substr_count( $p['contentHtml'], '<!-- wp:image ' ) >= 1, '사진은 올린 첨부 블록으로' );
} );

test( 'Sync — 본문 299자 → 건너뜀 + 실패 기록(empty-body), 300자 → 등록 · 제외 글(excludeLogNos)은 요청 0·기록 0', function () {
	$rss = kplant_cs_rss(
		array(
			array( 'logNo' => '13', 'title' => '뺀 글', 'category' => 'A' ),
			array( 'logNo' => '12', 'title' => '300', 'category' => 'A' ),
			array( 'logNo' => '11', 'title' => '299', 'category' => 'A' ),
		)
	);
	$x   = kplant_cs_deps(
		array( KPLANT_CS_RSS => $rss, Source::postUrl( 'seoulkdent', '11' ) => kplant_cs_post( 299 ), Source::postUrl( 'seoulkdent', '12' ) => kplant_cs_post( 300 ), Source::postUrl( 'seoulkdent', '13' ) => kplant_cs_post( 900 ) ),
		array( 'allowCategories' => array( 'A' ), 'excludeLogNos' => array( '13' ) )
	);
	$r   = Sync::run( array( 'publish' => true ), $x['deps'] );
	assert_same( array( 1, 2, 0 ), array( $r['created'], $r['skipped'], $r['failed'] ) );
	assert_same( array( array( '11', 'empty-body' ) ), $x['fake']->calls['recordAttempt'] );
	assert_same( array( '12' ), array_map( 'strval', array_keys( $x['fake']->posts ) ) );
	assert_same( false, in_array( Source::postUrl( 'seoulkdent', '13' ), $x['seen']->getArrayCopy(), true ), '제외 글 본문 요청 0' );
	assert_same( 600, Sync::jsLength( str_repeat( '😀', 300 ) ), '길이는 도구와 같은 UTF-16 단위' );
} );

test( 'Sync — 실패 기록 23시간 전 → 요청 없이 건너뜀, 25시간 전 → 다시 시도', function () {
	$rss = kplant_cs_rss( array( array( 'logNo' => '21', 'title' => 'x', 'category' => 'A' ) ) );
	$now = new DateTimeImmutable( '2026-11-17T00:00:00Z' );
	foreach ( array( 23 => 0, 25 => 1 ) as $hours => $created ) {
		$fake                  = new Kplant_CS_Fake( $now );
		$fake->attempts['21'] = $now->modify( "-{$hours} hours" )->format( 'Y-m-d\TH:i:s\Z' );
		$x                     = kplant_cs_deps( array( KPLANT_CS_RSS => $rss, Source::postUrl( 'seoulkdent', '21' ) => kplant_cs_post( 400 ) ), array( 'allowCategories' => array( 'A' ) ), $fake, $now );
		$r                     = Sync::run( array( 'publish' => true ), $x['deps'] );
		assert_same( $created, $r['created'], "{$hours}시간" );
		assert_same( 1 + $created, count( $x['seen'] ), "{$hours}시간 요청 수" );
	}
} );

test( 'Sync — 사진 실패 → failed(media)·글 안 만듦 / 사진 성공 뒤 글 예외 → 다음 실행(25시간 뒤) 같은 사진 existing·같은 id → 사진 1·글 1', function () {
	$img = 'https://postfiles.pstatic.net/a/b.jpg?type=w966';
	$rss = kplant_cs_rss( array( array( 'logNo' => '31', 'title' => 'x', 'category' => 'A' ) ) );
	$routes = array( KPLANT_CS_RSS => $rss, Source::postUrl( 'seoulkdent', '31' ) => kplant_cs_post( 400, array( $img ) ) );
	$now  = new DateTimeImmutable( '2026-11-17T00:00:00Z' );
	$fake = new Kplant_CS_Fake( $now );
	$fake->failMedia = 1;
	$r = Sync::run( array( 'publish' => true ), kplant_cs_deps( $routes, array( 'allowCategories' => array( 'A' ) ), $fake, $now )['deps'] );
	assert_same( array( 0, 1, array() ), array( $r['created'], $r['failed'], $fake->calls['importColumn'] ) );
	assert_same( array( '31', 'media' ), $fake->calls['recordAttempt'][0] );

	$fake2 = new Kplant_CS_Fake( $now );
	$fake2->failColumn = 1;
	$r1 = Sync::run( array( 'publish' => true ), kplant_cs_deps( $routes, array( 'allowCategories' => array( 'A' ) ), $fake2, $now )['deps'] );
	assert_same( array( 0, 1 ), array( $r1['created'], $r1['failed'] ) );
	$id = $fake2->media[ $img ]['id'];
	$later = $now->modify( '+25 hours' );
	$r2 = Sync::run( array( 'publish' => true ), kplant_cs_deps( $routes, array( 'allowCategories' => array( 'A' ) ), $fake2, $later )['deps'] );
	assert_same( array( 1, 1, 1 ), array( $r2['created'], count( $fake2->media ), count( $fake2->posts ) ) );
	assert_same( array( $id ), $fake2->calls['importColumn'][1]['mediaIds'], '같은 사진 id' );
	assert_same( true, str_contains( $fake2->calls['importColumn'][1]['contentHtml'], "wp-image-{$id}" ) && ! str_contains( $fake2->calls['importColumn'][1]['contentHtml'], 'pstatic.net' ), '본문 사진 = 워드프레스 미디어(네이버 주소 0)' );
} );

test( 'Sync — 이미 가져온 글 → 요청 0 skipped / 서버가 existing 이면 skipped(created 아님) / 본문 비200 → failed(fetch-post)', function () {
	$rss  = kplant_cs_rss( array( array( 'logNo' => '43', 'title' => 'c', 'category' => 'A' ), array( 'logNo' => '42', 'title' => 'b', 'category' => 'A' ), array( 'logNo' => '41', 'title' => 'a', 'category' => 'A' ) ) );
	$now  = new DateTimeImmutable( '2026-11-17T00:00:00Z' );
	$fake = new Kplant_CS_Fake( $now );
	$fake->posts['41'] = array( 'id' => 7, 'payload' => array() );
	$x = kplant_cs_deps( array( KPLANT_CS_RSS => $rss, Source::postUrl( 'seoulkdent', '42' ) => kplant_cs_post( 400 ), Source::postUrl( 'seoulkdent', '43' ) => 500 ), array( 'allowCategories' => array( 'A' ) ), $fake, $now );
	$r = Sync::run( array( 'publish' => true ), $x['deps'] );
	assert_same( array( 3, 1, 1, 1 ), array( $r['seen'], $r['created'], $r['skipped'], $r['failed'] ) );
	assert_same( false, in_array( Source::postUrl( 'seoulkdent', '41' ), $x['seen']->getArrayCopy(), true ) );
	assert_same( array( array( '43', 'fetch-post' ) ), $fake->calls['recordAttempt'] );
	// 서버 상태에는 없는데 등록 때 existing(동시 실행이 먼저 넣음) → skipped
	$fake2 = new Kplant_CS_Fake( $now );
	$client = $fake2->client();
	$client['state'] = static fn(): array => array( 'imported' => array(), 'attempts' => array() );
	$client['importColumn'] = static fn( array $p ): array => array( 'id' => 9, 'link' => '/columns/9/', 'existing' => true );
	$y = kplant_cs_deps( array( KPLANT_CS_RSS => kplant_cs_rss( array( array( 'logNo' => '44', 'title' => 'd', 'category' => 'A' ) ) ), Source::postUrl( 'seoulkdent', '44' ) => kplant_cs_post( 400 ) ), array( 'allowCategories' => array( 'A' ) ), $fake2, $now );
	$y['deps']['client'] = $client;
	$r2 = Sync::run( array( 'publish' => true ), $y['deps'] );
	assert_same( array( 0, 1 ), array( $r2['created'], $r2['skipped'] ) );
} );

test( 'Sync — 1회 10건·글 사이 1초 / 소급 50건·3초 — 오래된 글부터 · 시간 상한(150초)을 넘기면 다음 실행으로', function () {
	$items  = array();
	$routes = array();
	for ( $i = 60; $i >= 1; $i-- ) { // RSS 는 최신 글이 위
		$items[]                                   = array( 'logNo' => (string) ( 500 + $i ), 'title' => "t{$i}", 'category' => 'A' );
		$routes[ Source::postUrl( 'seoulkdent', (string) ( 500 + $i ) ) ] = kplant_cs_post( 400 );
	}
	$routes[ KPLANT_CS_RSS ] = kplant_cs_rss( $items );
	$x = kplant_cs_deps( $routes, array( 'allowCategories' => array( 'A' ) ) );
	$r = Sync::run( array( 'publish' => true ), $x['deps'] );
	assert_same( array( 10, 50 ), array( $r['created'], $r['deferred'] ) );
	assert_same( '501', $x['fake']->calls['importColumn'][0]['logNo'], '가장 오래된 글부터' );
	assert_same( array_fill( 0, 9, 1000 ), $x['sleeps']->getArrayCopy() );
	$y = kplant_cs_deps( $routes, array( 'allowCategories' => array( 'A' ) ) );
	$b = Sync::run( array( 'publish' => true, 'backfill' => true ), $y['deps'] );
	assert_same( array( 50, 10 ), array( $b['created'], $b['deferred'] ) );
	assert_same( array_fill( 0, 49, 3000 ), $y['sleeps']->getArrayCopy() );
	// 시간 상한: 글 사이 쉼이 60초인 가짜 시계 → 판정 시각 0·0·60·120초에 시작한 4건 뒤(180초 ≥ 150초) 새 글을 시작하지 않는다
	$t = 0.0;
	$z = kplant_cs_deps( $routes, array( 'allowCategories' => array( 'A' ) ) );
	$z['deps']['clock'] = static function () use ( &$t ): float {
		return $t;
	};
	$z['deps']['sleep'] = static function ( int $ms ) use ( &$t ): void {
		$t += 60;
	};
	$c = Sync::run( array( 'publish' => true ), $z['deps'] );
	assert_same( array( 4, 56 ), array( $c['created'], $c['deferred'] ) );
} );

test( 'Sync — 수집 판정: RSS 500·네트워크 오류·항목 0개(빈 응답)는 예외(0건으로 치지 않음), 서버 쓰기 0', function () {
	$cases = array(
		'500'  => array( 500, 'RSS HTTP 500' ),
		'빈'   => array( '<rss><channel></channel></rss>', 'RSS 항목 0개' ),
		'HTML' => array( '<html><body>점검 중</body></html>', 'RSS 항목 0개' ),
	);
	foreach ( $cases as $label => [ $body, $msg ] ) {
		$x = kplant_cs_deps( array( KPLANT_CS_RSS => $body ), array( 'allowCategories' => array( 'A' ) ) );
		try {
			Sync::run( array( 'publish' => true ), $x['deps'] );
			throw new Kplant_Assertion_Failed( "{$label}: 예외가 없다" );
		} catch ( RuntimeException $e ) {
			assert_same( true, str_contains( $e->getMessage(), $msg ), "{$label}: " . $e->getMessage() );
		}
		assert_same( 0, $x['fake']->calls['state'] + count( $x['fake']->calls['importColumn'] ), "{$label}: 서버 0" );
	}
	$x = kplant_cs_deps( array() );
	$x['deps']['fetch'] = static fn( string $url ): ?array => null;
	try {
		Sync::run( array( 'publish' => true ), $x['deps'] );
		throw new Kplant_Assertion_Failed( '네트워크: 예외가 없다' );
	} catch ( RuntimeException $e ) {
		assert_same( true, str_contains( $e->getMessage(), '네트워크' ), $e->getMessage() );
	}
} );

test( 'Sync::publishMode — 두 조건(사이트 설정 + 허용 분류) 모두일 때만 게시', function () {
	assert_same( false, Sync::publishMode( false, kplant_cs_config( array( 'allowCategories' => array( 'A' ) ) ) )['publish'] );
	assert_same( false, Sync::publishMode( true, kplant_cs_config() )['publish'] );
	assert_same( true, Sync::publishMode( true, kplant_cs_config( array( 'allowCategories' => array( 'A' ) ) ) )['publish'] );
	$before = get_option( Sync::PUBLISH_OPTION, '' );
	try {
		delete_option( Sync::PUBLISH_OPTION );
		assert_same( false, Sync::publishEnabled(), '기본 꺼짐' );
		update_option( Sync::PUBLISH_OPTION, '1', false );
		assert_same( true, Sync::publishEnabled() );
	} finally {
		update_option( Sync::PUBLISH_OPTION, $before, false );
	}
} );

// ── 이 사이트에 실제로(Jobs::runColumns → Import) ───────────────────────────

test( 'Jobs::runColumns — 실제 등록: 칼럼 봇 작성·공개·columns 분류·원문 번호·정리일, 기록 "성공", 다시 돌리면 created 0(중복 0) · 작업 뒤 현재 사용자 그대로', function () {
	$log_no = '9' . substr( (string) time(), -7 ) . '01';
	$img    = 'https://postfiles.pstatic.net/kplant-php/' . $log_no . '/a.jpg?type=w966';
	$rss    = kplant_cs_rss( array( array( 'logNo' => $log_no, 'title' => "PHP 예약 등록 시험 {$log_no}", 'category' => 'A' ) ) );
	$routes = array( KPLANT_CS_RSS => $rss, Source::postUrl( 'seoulkdent', $log_no ) => kplant_cs_post( 400, array( $img ) ) );
	$before_user    = get_current_user_id();
	$before_publish = get_option( Sync::PUBLISH_OPTION, '' );
	$deps           = static function () use ( $routes ): array {
		$x = kplant_cs_deps( $routes, array( 'allowCategories' => array( 'A' ) ) );
		unset( $x['deps']['client'], $x['deps']['now'] ); // 실제 Import·실제 시각
		return $x['deps'];
	};
	$made = array();
	try {
		update_option( Sync::PUBLISH_OPTION, '1', false );
		$row = Jobs::runColumns( 'manual', false, $deps() );
		assert_same( 'ok', $row['state'], (string) $row['summary'] );
		assert_same( true, str_contains( $row['summary'], '새로 올림 1' ), $row['summary'] );
		global $wpdb;
		$id     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", Meta::LOG_NO, $log_no ) );
		$made[] = $id;
		$post   = get_post( $id );
		assert_same( array( 'publish', Jobs::columnBot() ), array( $post->post_status, (int) $post->post_author ), '공개·칼럼 봇 작성' );
		assert_same( true, Jobs::columnBot() > 0, '칼럼 봇 계정 있음(blueprint)' );
		assert_same( array( 'columns' ), wp_list_pluck( get_the_category( $id ), 'slug' ) );
		assert_same( Import::importedAtFor( new DateTimeImmutable( 'now' ) ), get_post_meta( $id, Meta::IMPORTED_AT, true ) );
		assert_same( false, str_contains( $post->post_content, 'pstatic.net' ), '네이버 사진 주소 0' );
		foreach ( get_attached_media( 'image', $id ) as $a ) {
			$made[] = (int) $a->ID;
		}
		assert_same( 1, count( get_attached_media( 'image', $id ) ), '사진 1장이 그 글에 붙음' );
		assert_same( $before_user, get_current_user_id(), '사용자 되돌림' );
		$again = Jobs::runColumns( 'cron', false, $deps() );
		assert_same( true, str_contains( $again['summary'], '새로 올림 0' ) && str_contains( $again['summary'], '건너뜀 1' ), $again['summary'] );
		assert_same( 'cron', Jobs::status( Jobs::COLUMNS )['via'] );
	} finally {
		update_option( Sync::PUBLISH_OPTION, $before_publish, false );
		foreach ( $made as $m ) {
			if ( $m > 0 ) {
				wp_delete_post( $m, true );
			}
		}
	}
} );

test( 'Jobs::runColumns — 게시 켬 + 칼럼 봇 계정 없음 → 게시하지 않고 실패 기록(작성자 없는 글 0) · 네이버 요청 0', function () {
	$bot    = get_user_by( 'login', 'columnbot' );
	$before = get_option( Sync::PUBLISH_OPTION, '' );
	$x      = kplant_cs_deps( array( KPLANT_CS_RSS => kplant_cs_fixture( 'seoulkdent-rss.xml' ) ), array( 'allowCategories' => array( '치아건강컬럼' ) ) );
	unset( $x['deps']['client'] );
	try {
		$bot->set_role( 'subscriber' );
		update_option( Sync::PUBLISH_OPTION, '1', false );
		assert_same( 0, Jobs::columnBot() );
		$row = Jobs::runColumns( 'manual', false, $x['deps'] );
		assert_same( 'fail', $row['state'] );
		assert_same( true, str_contains( $row['summary'], '칼럼 봇 계정' ), $row['summary'] );
		assert_same( 0, count( $x['seen'] ), '네이버 요청 0' );
	} finally {
		$bot->set_role( \Kplant\Core\Roles::COLUMNBOT );
		update_option( Sync::PUBLISH_OPTION, $before, false );
	}
	assert_same( (int) $bot->ID, Jobs::columnBot(), '되돌림' );
} );

test( 'Jobs::runColumns — RSS 실패면 기록 "실패: RSS …"(조용히 0건 아님) · 게시 꺼짐이면 미리보기 후보 제목을 기록에', function () {
	$x = kplant_cs_deps( array( KPLANT_CS_RSS => 503 ) );
	unset( $x['deps']['client'] );
	$row = Jobs::runColumns( 'manual', false, $x['deps'] );
	assert_same( array( 'fail', true ), array( $row['state'], str_contains( $row['summary'], 'RSS HTTP 503' ) ), $row['summary'] );
	$before = get_option( Sync::PUBLISH_OPTION, '' );
	try {
		delete_option( Sync::PUBLISH_OPTION );
		$y = kplant_cs_deps( array( KPLANT_CS_RSS => kplant_cs_fixture( 'seoulkdent-rss.xml' ) ), array( 'allowCategories' => array( '치아건강컬럼' ) ) );
		unset( $y['deps']['client'] );
		$p = Jobs::runColumns( 'manual', false, $y['deps'] );
		assert_same( 'ok', $p['state'] );
		assert_same( true, str_contains( $p['summary'], '미리보기' ) && str_contains( $p['summary'], '올릴 후보 27건' ), $p['summary'] );
	} finally {
		update_option( Sync::PUBLISH_OPTION, $before, false );
	}
} );

test(
	'Sync(치과) — 의료광고 금지 표현이 든 글은 올리지 않고 기록한다(skippedAd·요약 줄), 깨끗한 글은 올린다',
	function () {
		$clean = kplant_cs_post( 400 );
		$bad   = str_replace( '</p>', ' 임플란트 이벤트 할인 안내</p>', kplant_cs_post( 400 ) );
		$rss   = kplant_cs_rss(
			array(
				array( 'logNo' => '72', 'title' => '금지 표현 글', 'category' => 'A' ),
				array( 'logNo' => '71', 'title' => '깨끗한 글', 'category' => 'A' ),
			)
		);
		$x = kplant_cs_deps( array( KPLANT_CS_RSS => $rss, Source::postUrl( 'seoulkdent', '71' ) => $clean, Source::postUrl( 'seoulkdent', '72' ) => $bad ), array( 'allowCategories' => array( 'A' ) ) );
		$r = Sync::run( array( 'publish' => true ), $x['deps'] );
		assert_same( array( 1, 1 ), array( $r['created'], count( $r['skippedAd'] ) ), wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) );
		assert_same( array( '72', '금지 표현 글' ), array( $r['skippedAd'][0]['logNo'], $r['skippedAd'][0]['title'] ) );
		assert_same( true, in_array( '이벤트', $r['skippedAd'][0]['hits'], true ) );
		assert_same( array( '71' ), array_column( $x['fake']->calls['importColumn'], 'logNo' ), '금지 표현 글은 등록 요청 0' );
		assert_same( true, str_contains( Sync::summary( $r ), '의료광고 검사로 건너뜀 1건' ), Sync::summary( $r ) );
		$title = Sync::run( array( 'publish' => true ), kplant_cs_deps( array( KPLANT_CS_RSS => kplant_cs_rss( array( array( 'logNo' => '73', 'title' => '계양구 1위 치과', 'category' => 'A' ) ) ), Source::postUrl( 'seoulkdent', '73' ) => $clean ), array( 'allowCategories' => array( 'A' ) ) )['deps'] );
		assert_same( array( 0, 1 ), array( $title['created'], count( $title['skippedAd'] ) ), '제목도 본다' );
	}
);
