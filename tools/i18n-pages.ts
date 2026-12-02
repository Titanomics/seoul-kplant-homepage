/**
 * 외국어 쪽 — 이 사이트는 만들지 않는다(설계서 §2 비목표: 다국어 없음 — 외국인 환자 유치 광고 소지, §6A-12).
 * setup-site 가 같은 모양으로 부르므로 빈 목록만 돌려준다.
 */
export interface ForeignPage {
  lang: string;
  slug: string;
  path: string;
  title: string;
  content: string;
}

export function foreignPages(): ForeignPage[] {
  return [];
}
