<?php
/**
 * 러너 동작 확인용 시험. `pnpm test:php` → dev/mu-plugins/kplant-test-runner.php
 */

test( '1 + 1 은 2', function () {
	assert_same( 2, 1 + 1 );
} );
