<?php
/**
 * Plugin Name: kplant 시험 러너(로컬 전용)
 * Description: `pnpm test:php` → POST /wp-json/kplant-test/v1/run — kplant-core/tests/*.test.php 를 워드프레스 안에서 돌린다.
 *
 * 로컬 Playground(dev/start.ts)만 이 폴더를 mu-plugins로 마운트한다. 배포 zip에 넣지 않는다(dev/ 제외).
 * 환경 유형이 local이 아니면 요청을 거부한다(blueprint가 WP_ENVIRONMENT_TYPE=local을 정의).
 *
 * 접속 위치 제한은 여기서 하지 않는다: php-wasm(Playground)은 $_SERVER['REMOTE_ADDR']를 요청이 어디서 왔든
 * 늘 '127.0.0.1'로 고정하므로(@php-wasm/universal 3.1.64) PHP에서 REMOTE_ADDR를 검사해도 LAN 요청을 막지 못한다.
 * 실제 방어는 Node 쪽 dev/loopback-only.mjs — 서버를 127.0.0.1에만 묶고, 루프백이 아닌 연결은 PHP에 닿기 전에 끊는다.
 *
 * 시험 파일 형식:
 *   test( '이름', function () { assert_same( 2, 1 + 1 ); } );
 * 응답: { passed: number, failed: [{ file, name, message }] }
 */

defined( 'ABSPATH' ) || exit;

final class Kplant_Test_Runner {
	/** @var list<array{name: string, fn: callable}> */
	public static array $tests = array();

	/** @return array{passed: int, failed: list<array{file: string, name: string, message: string}>} */
	public static function run( string $dir ): array {
		$passed = 0;
		$failed = array();
		$files  = glob( rtrim( $dir, '/' ) . '/*.test.php' ) ?: array();
		sort( $files );

		set_error_handler(
			static function ( int $severity, string $message, string $file, int $line ): bool {
				throw new ErrorException( $message, 0, $severity, $file, $line );
			}
		);
		try {
			foreach ( $files as $path ) {
				$file          = basename( $path );
				self::$tests = array();
				try {
					( static function ( string $__path ): void {
						require $__path;
					} )( $path );
				} catch ( Throwable $e ) {
					$failed[] = self::failure( $file, '(불러오기)', $e );
					continue;
				}
				foreach ( self::$tests as $t ) {
					try {
						( $t['fn'] )();
						++$passed;
					} catch ( Throwable $e ) {
						$failed[] = self::failure( $file, $t['name'], $e );
					}
				}
			}
		} finally {
			restore_error_handler();
			self::$tests = array();
		}
		return array( 'passed' => $passed, 'failed' => $failed );
	}

	private static function failure( string $file, string $name, Throwable $e ): array {
		$message = $e instanceof Kplant_Assertion_Failed
			? $e->getMessage()
			: get_class( $e ) . ': ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ')';
		return array( 'file' => $file, 'name' => $name, 'message' => $message );
	}
}

final class Kplant_Assertion_Failed extends Exception {}

if ( ! function_exists( 'test' ) ) {
	function test( string $name, callable $fn ): void {
		Kplant_Test_Runner::$tests[] = array( 'name' => $name, 'fn' => $fn );
	}
}

if ( ! function_exists( 'assert_same' ) ) {
	function assert_same( mixed $expected, mixed $actual, string $message = '' ): void {
		if ( $expected !== $actual ) {
			throw new Kplant_Assertion_Failed(
				( '' !== $message ? $message . ': ' : '' )
				. '기대 ' . var_export( $expected, true ) . ', 실제 ' . var_export( $actual, true )
			);
		}
	}
}

add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route(
			'kplant-test/v1',
			'/run',
			array(
				'methods'             => 'POST',
				'permission_callback' => static fn(): bool => 'local' === wp_get_environment_type(),
				'callback'            => static function (): WP_REST_Response {
					// 다른 플러그인이 같은 이름의 전역 함수를 먼저 만들었으면 시험 결과를 믿을 수 없다.
					foreach ( array( 'test', 'assert_same' ) as $fn ) {
						$ref = new ReflectionFunction( $fn );
						if ( $ref->getFileName() !== __FILE__ ) {
							return new WP_REST_Response( array( 'code' => 'kplant_test_name_clash', 'message' => "$fn() 이미 정의됨: " . $ref->getFileName() ), 500 );
						}
					}
					return new WP_REST_Response( Kplant_Test_Runner::run( WP_PLUGIN_DIR . '/kplant-core/tests' ), 200 );
				},
			)
		);
	}
);
