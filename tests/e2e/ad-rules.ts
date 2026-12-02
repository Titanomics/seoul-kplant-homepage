/**
 * 의료광고 금지 표현 검사 정규식 — e2e(templates·crawl)가 같이 쓴다(시험 파일이 아니다 — .spec 아님). 단위 시험: tests/unit/ad-rules.test.ts.
 *
 * "전문"은 전문의 자격 표기("소아청소년과 전문의")만 예외였다. 대표 확인(2026-11-25)으로 고시환 원장 경력의 민간 자격명
 * "아동발달전문지도사"(옛 홈페이지 sub01_02 목록)를 다시 넣으면서, **그 자격명 하나만** 예외로 둔다 —
 * "아동발달전문가"·"아동발달 전문"·"성장 전문" 같은 다른 "○○ 전문" 표현(전문의 사칭 소지)은 그대로 걸린다.
 */
export const AD_BANNED =
  /후기|체험기|경험담|별점|리뷰|전\s?후\s?사진|치료\s?사례|시술\s?장면|보증|A\/S|최초|최고|1위|100\s?%|완치|할인|이벤트|(?<!아동발달)전문(?!의)|아동발달전문(?!지도사)/;

/**
 * 외국어 쪽(영어·베트남어·중국어 간체 — 대표 결정 2026-11-26) 의료광고 금지 표현 — AD_BANNED 와 같은 뜻(후기·전후 사진·최고·1위·100%·보증·완치·할인·
 * 이벤트·전문가 표방)을 그 언어로. 단위 시험(tests/unit/i18n-pages.test.ts — 원고)·e2e(tests/e2e/i18n.spec.ts — 공개 화면)가 같이 쓴다.
 * 베트남어 "đánh giá"(평가)는 "Đánh giá phát triển"(발달평가) 같은 의학 낱말이라 "đánh giá của …"(이용자 평가)만 잡는다.
 */
export const AD_BANNED_FOREIGN: Record<'en' | 'vi' | 'zh', RegExp> = {
  en: /\breviews?\b|testimonial|before[- ]and[- ]after|\bbest\b|\bno\.?\s?1\b|number one|\bfirst\s+(?:clinic|hospital|in)\b|100\s?%|guarantee|\bcure[sd]?\b|discount|\bevents?\b|\bexperts?\b|\bspecialists?\b|\bleading\b|top[- ]rated/i,
  vi: /đánh giá của (?:khách|bệnh nhân|người bệnh)|nhận xét của (?:khách|bệnh nhân)|trước và sau|tốt nhất|số 1|hàng đầu|100\s?%|cam kết|bảo đảm|đảm bảo|chữa khỏi|khỏi hẳn|giảm giá|khuyến mãi|ưu đãi|sự kiện|chuyên gia/i,
  zh: /评价|好评|点评|心得|体验|前后对比|治疗案例|最好|最佳|第一|首家|首个|100\s?%|保证|根治|治愈|痊愈|优惠|折扣|打折|活动|专家|权威/,
};

/**
 * 외국인 환자 유치 문구(대표 결정 2026-11-26 "그런 문구 안 넣어도 돼" — 의료법 제56조 ②12호 외국인환자 유치 국내광고 소지): 외국인 환자 환영·유치·통역·
 * 관광·예약 대행·교통·숙박 안내. 한국어·영어·베트남어·중국어 모두.
 */
export const FOREIGN_PATIENT_BANNED: Record<'ko' | 'en' | 'vi' | 'zh', RegExp> = {
  ko: /외국인\s?환자|환영|유치|통역|관광|숙박|공항|픽업|비자/,
  en: /foreign(?:er)?s?\s+patients?|international\s+patients?|\bwelcome|interpret|translator|\btouris[mt]|medical\s+tour|\btravel|\bhotel|accommodation|airport|pick-?up|\bvisa\b/i,
  vi: /bệnh nhân nước ngoài|người nước ngoài|chào đón|chào mừng|phiên dịch|thông dịch|du lịch|khách sạn|chỗ ở|đưa đón|sân bay|thị thực/i,
  zh: /外国患者|外国人患者|国际患者|外籍|欢迎|翻译|口译|旅游|观光|医疗旅游|酒店|住宿|接送|机场|签证/,
};
