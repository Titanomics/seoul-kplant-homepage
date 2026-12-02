<?php
/**
 * 비급여 진료비 초기값 — 관리 화면 `비급여 진료비`에서 저장하기 전까지 쓰는 값(Kplant\Core\Fees::data).
 * 출처: 기존 홈페이지 https://seoulkplant.kr/ 바닥글 "비급여 수가표"와 병원 원고 9(같은 금액, 41항목).
 *       병원 확인 — 홈페이지 게시 금액이 지금 적용가, 스케일링 두 줄도 맞음(대표 답 2026-12-02).
 * 부가세: 원고에 "+ VAT 10%"로 적힌 3항목(라미네이트 4전치 이상·미백 1 cycle·미백 3 cycle)만 '별도', 나머지는 표기가 없어 '포함'으로 두었다.
 * 단위: 원고에 "(치당)"으로 적힌 항목만 '치당'.
 */

defined( 'ABSPATH' ) || exit;

return array(
	'asof' => '2026-12-02',
	'rows' => array(
		array( 'group' => '임플란트', 'item' => '메가젠 임플란트', 'amount' => 1000000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '임플란트', 'item' => '오스템 BA 임플란트', 'amount' => 1100000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '임플란트', 'item' => '오스템 SOI 임플란트', 'amount' => 1500000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '임플란트', 'item' => '뼈이식', 'amount' => 300000, 'unit' => '치당', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '임플란트', 'item' => '상악동 Crestal (단순)', 'amount' => 500000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '임플란트', 'item' => '상악동 Crestal (복잡)', 'amount' => 700000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '임플란트', 'item' => '상악동 Lateral', 'amount' => 1500000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '임플란트', 'item' => '커스텀 어벗먼트', 'amount' => 100000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '임플란트', 'item' => '지르코니아 어벗먼트', 'amount' => 200000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '보철', 'item' => 'PFM 크라운', 'amount' => 450000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '보철', 'item' => '지르코니아 크라운 (구치부)', 'amount' => 500000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '보철', 'item' => '지르코니아 크라운 (전치부)', 'amount' => 600000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '보철', 'item' => 'Pontic-Zir', 'amount' => 400000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '보철', 'item' => '타원 어벗+Zir', 'amount' => 700000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '보철', 'item' => '타원 Zir', 'amount' => 500000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '심미·보존', 'item' => '라미네이트 (싱글)', 'amount' => 600000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '심미·보존', 'item' => '라미네이트 (4전치 이상)', 'amount' => 450000, 'unit' => '', 'vat' => '별도', 'note' => '' ),
		array( 'group' => '심미·보존', 'item' => '인레이', 'amount' => 300000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '심미·보존', 'item' => 'Diastema', 'amount' => 300000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '심미·보존', 'item' => '레진코어', 'amount' => 50000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '심미·보존', 'item' => '포스트', 'amount' => 100000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '심미·보존', 'item' => '레진충전', 'amount' => 60000, 'unit' => '치당', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '소아·예방', 'item' => '소아레진', 'amount' => 80000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '소아·예방', 'item' => '치아 홈메우기 (실란트)', 'amount' => 30000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '소아·예방', 'item' => '불소도포', 'amount' => 50000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '소아·예방', 'item' => '치면세마', 'amount' => 10000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '소아·예방', 'item' => '스케일링', 'amount' => 9000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '기타', 'item' => '교근 보톡스', 'amount' => 200000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '기타', 'item' => '측두근 보톡스', 'amount' => 300000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '기타', 'item' => '턱관절 스플린트', 'amount' => 800000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '기타', 'item' => '이갈이 장치 (Hard)', 'amount' => 500000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '기타', 'item' => '비보험 스케일링', 'amount' => 9000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '기타', 'item' => '미백 1 cycle', 'amount' => 150000, 'unit' => '', 'vat' => '별도', 'note' => '' ),
		array( 'group' => '기타', 'item' => '미백 3 cycle', 'amount' => 390000, 'unit' => '', 'vat' => '별도', 'note' => '' ),
		array( 'group' => '교정', 'item' => '교정진단', 'amount' => 100000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '교정', 'item' => '클리피씨', 'amount' => 3500000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '교정', 'item' => '인비절라인', 'amount' => 7000000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '교정', 'item' => 'S-line 브라켓', 'amount' => 3800000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '교정', 'item' => '리테이너 풀세트', 'amount' => 600000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '교정', 'item' => 'Window opening', 'amount' => 300000, 'unit' => '', 'vat' => '포함', 'note' => '' ),
		array( 'group' => '교정', 'item' => '교정발치', 'amount' => 50000, 'unit' => '치당', 'vat' => '포함', 'note' => '' ),
	),
);
