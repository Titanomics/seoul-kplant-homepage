/**
 * 홈 팝업 저장 때 거는 의료광고 금지 표현(kplant-core Popups::BANNED, PHP)이 e2e·원고 검사의 AD_BANNED(tests/e2e/ad-rules.ts)와 같은 식인지.
 * 한쪽만 고치면 이 시험이 깨진다. 팝업 스크립트(popup.js)의 저장 키 앞부분이 PHP 상수와 같은지·쿠키를 쓰지 않는지도 본다.
 */
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { AD_BANNED } from '../e2e/ad-rules';

const ROOT = join(__dirname, '../..');
const php = readFileSync(join(ROOT, 'wp-content/plugins/kplant-core/src/Popups.php'), 'utf8');
const js = readFileSync(join(ROOT, 'wp-content/plugins/kplant-core/assets/popup.js'), 'utf8');

describe('Popups::BANNED = AD_BANNED', () => {
  it('정규식 본문이 같다(PHP 구분자·u 플래그만 다름)', () => {
    const m = /public const BANNED = '\/(.*)\/u';/.exec(php);
    expect(m, 'Popups::BANNED 상수').not.toBeNull();
    // PHP 작은따옴표 문자열 안의 \/ 는 그대로 \/(정규식 이스케이프) — JS source 와 같은 글자.
    expect(m![1]).toBe(AD_BANNED.source);
  });
});

describe('popup.js', () => {
  it('저장 키 앞부분 = Popups::STORAGE_PREFIX', () => {
    const prefix = /STORAGE_PREFIX = '([^']+)';/.exec(php)?.[1];
    expect(prefix).toBe('kplant-popup-hide:');
    expect(js).toContain(`var PREFIX = '${prefix}';`);
  });

  it('쿠키·외부 주소·sessionStorage 를 쓰지 않는다', () => {
    const code = js.replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/.*$/gm, '');
    expect(code).not.toMatch(/document\.cookie|sessionStorage|https?:\/\/|fetch\(|XMLHttpRequest|sendBeacon|import\(/);
  });
});
