<?php
/**
 * 병원 기본 정보 — 이 파일 한 곳에서만 정한다. 화면·구조화 데이터·llms.txt 는 Kplant\Core\Schema\Graph::clinicInfo() 로만 읽는다.
 * 출처: 기존 홈페이지 https://seoulkplant.kr/ (바닥글·오시는 길·구조화 데이터, 2026-12-02 실측 — analysis/kplant/content/site-survey.md §1),
 *       병원 원고(analysis/kplant/content/hospital-manuscript.md), 대표 답 2026-12-02(대표자 = 강인식, 주차 = 병원 이용 시간만큼).
 *
 * 키:
 *   name · legalName   화면 이름 · 의료기관 명칭(처리방침·바닥글 상호).
 *   address            region · locality · street · country · postalCode. 화면 한 줄 = region + ' ' + locality + ' ' + street.
 *   geo                위도·경도(기존 홈페이지 구조화 데이터 값).
 *   telephone · fax    화면 표기 그대로. 팩스는 자료에 없어 빈 값(빈 값이면 화면·구조화 데이터에 내지 않는다).
 *   medicalSpecialty   schema.org 값(치과 = Dentistry).
 *   representative · businessNumber · email  바닥글 사업자 정보(화면 전용). 이메일은 자료에 없어 빈 값.
 *   columnAuthor · columnAuthorTitle  칼럼 글 작성자 표시(병원 블로그 seoulkdent 원문).
 *   blog · instagram · youtube        바로가기(값 있는 것만 단추).
 *   sameAs             구조화 데이터 sameAs(기존 홈페이지 구조화 데이터와 같은 5개).
 *   parking · transit  오시는 길 안내 글(기존 홈페이지 안내 이미지의 글자를 옮김).
 */

defined( 'ABSPATH' ) || exit;

return array(
	'name'              => '서울케이플란트치과',
	'legalName'         => '서울케이플란트치과의원',
	'address'           => array(
		'region'     => '인천광역시',
		'locality'   => '계양구',
		'street'     => '계양대로 32, 2~3층',
		'country'    => 'KR',
		'postalCode' => '21120',
	),
	'geo'               => array( 'latitude' => 37.5266254313376, 'longitude' => 126.722658158482 ),
	'telephone'         => '032-542-2879',
	'fax'               => '',
	'medicalSpecialty'  => 'Dentistry',
	'representative'    => '강인식',
	'businessNumber'    => '532-05-03396',
	'email'             => '',
	'columnAuthor'      => '서울케이플란트치과',
	'columnAuthorTitle' => '',
	'youtube'           => '',
	'blog'              => 'https://blog.naver.com/seoulkdent',
	'instagram'         => 'https://www.instagram.com/seoulkplantdental',
	'sameAs'            => array(
		'https://www.instagram.com/seoulkplantdental',
		'https://blog.naver.com/seoulkdent',
		'https://pf.kakao.com/_qNyMX',
		'https://place.map.kakao.com/932277660',
		'https://m.place.naver.com/hospital/1150569460/home',
	),
	'parking'           => '건물 뒤 카리스호텔 주차장(인천 계양구 계양대로 28)을 이용하실 수 있습니다. 진료받으시는 동안 병원 이용 시간만큼 주차를 지원합니다.',
	'transit'           => array(
		'지하철' => '인천1호선 작전역 4번 출구에서 걸어서 약 5분',
		'버스'   => '「작전동 삼성 홈플러스」 정류장 하차 후 바로 앞 (30, 86, 88, 90, 583, 584-1)',
	),
);
