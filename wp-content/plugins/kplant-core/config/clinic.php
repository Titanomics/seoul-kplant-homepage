<?php
/**
 * 병원 기본 정보 — 병원 확인 전 잠정값(계획서 Global Constraints, analysis/kplant/content/content-inventory.md §1).
 * 이 파일 한 곳에서만 정한다. 화면(Task 7 머리·바닥글)·구조화 데이터(Task 6 MedicalClinic)·llms.txt(Task 9)는
 * 이 파일을 직접 읽지 않고 Kplant\Core\Schema\Graph::clinicInfo()로만 읽는다(주소 한 줄 addressText 도 거기서 만든다).
 *
 * 키:
 *   name              화면 브랜드 이름(머리·홈·구조화 데이터 name·llms — 사이트 제목과 같게).
 *   legalName         법적 문서용 의료기관 명칭(개인정보처리방침·바닥글 사업자 정보 '상호'). 의료법상 명칭은 종별(의원)을 붙인다 —
 *                     네이버 플레이스(1731923539) 이름 "삼성아이웰소아청소년과의원"·처리방침 본문과 같다(교차 확인 agy Neon P2, 2026-11-25).
 *   address           region(시·도) · locality(시·군·구) · street(나머지: 읍·면·동, 도로명, 건물) · country(ISO 3166-1).
 *                     화면용 한 줄 = region + ' ' + locality + ' ' + street.
 *   telephone · fax   화면 표기 그대로(구조화 데이터도 같은 값 — 화면과 다르게 쓰지 않는다).
 *   medicalSpecialty  schema.org MedicalSpecialty 값(소아청소년과 = Pediatric).
 *   representative · businessNumber · email  바닥글 사업자 정보(화면 전용, Task 7).
 *   youtube · blog    병원 유튜브 채널·네이버 블로그 주소(화면 PC 우측 퀵바 전용, 2026-11-23).
 */

defined( 'ABSPATH' ) || exit;

return array(
	'name'             => '삼성아이웰소아청소년과',
	'legalName'        => '삼성아이웰소아청소년과의원',
	'address'          => array(
		'region'   => '경기도',
		'locality' => '용인시 처인구',
		'street'   => '포곡읍 포곡로 113, 2층(우상빌딩)',
		'country'  => 'KR',
	),
	'telephone'        => '031-322-7799',
	'fax'              => '031-322-7798',
	'medicalSpecialty' => 'Pediatric',
	// 바닥글 사업자 정보(Task 7) — 현 사이트 바닥글 원문(병원 자료 docx "대표자 : 고시환 | 사업자등록번호 : 667-91-02129 | … | E-mail : gfph@naver.com").
	// 구조화 데이터에는 쓰지 않는다(화면 바닥글 전용).
	'representative'   => '고시환',
	'businessNumber'   => '667-91-02129',
	'email'            => 'gfph@naver.com',
	// 원장 칼럼 작성자(Task 8) — 칼럼 = 네이버 블로그 seoulkdent 원문(원장 본인 글 — 2026-11-25 대표 결정으로 gfph 에서 바꿈, 설계서 §6-9). 화면 '작성자 {columnAuthor} {columnAuthorTitle}'(병원 자료
	// "고시환 대표원장", docx L199) · 구조화 데이터 칼럼 author = 같은 이름의 게시된 의료진 페이지(kplant_physician.name)가 있으면 그 Physician @id, 없으면
	// Person{name, jobTitle}. (평면 키 — 이 파일을 '키' => '값' 으로 읽는 시험이 있어 'name' 같은 키를 중첩해 겹치지 않게.)
	'columnAuthor'      => '고시환',
	'columnAuthorTitle' => '대표원장',
	// 유튜브 채널(대표 지시 2026-11-23 — 고시환 대표원장 채널 「아이 성장 감별사, 닥터 고시환」, 공유 추적 인자 si 뺌).
	// 화면 PC 우측 퀵바 바로가기 전용(테마 quickBar, 새 창). 구조화 데이터에는 쓰지 않는다. 빈 값이면 단추 없음.
	'youtube'           => 'https://www.youtube.com/channel/UC6auCu-6FXG7D-ePFRdua1A',
	// 네이버 블로그(대표 지시 2026-11-23 "블로그도추가") — 칼럼 원문 블로그와 같은 곳(Columns\Meta::ORIGIN . BLOG_ID).
	// 2026-11-25 대표 결정: 네이버 플레이스 대표 블로그 seoulkdent("3대째 찾는 소아과,30년 경력의 고시환 대표원장")로 바꿈 — 예전 gfph 는 개인 글이 섞인 블로그.
	// 화면 PC 우측 퀵바 바로가기 전용(새 창). 빈 값이면 단추 없음.
	'blog'              => 'https://blog.naver.com/seoulkdent',
);
