// 워드프레스 칼럼 수신 API 클라이언트(Task 12) — kplant-core src/Columns/Rest.php 의 4개 경로. 중복 방지·잠금은 서버가 한다.
// 인증: 응용 프로그램 비밀번호(Basic, 계정 columnbot). http:// 는 루프백만, 그 밖은 https:// 만(평문으로 비밀번호를 보내지 않음).
// 오류 메시지에는 경로·상태·오류 코드만 넣는다(주소의 사용자 정보·비밀번호·인증 헤더 없음).

export interface ColumnState {
  imported: string[];
  /** logNo → 마지막 실패 ISO 시각 */
  attempts: Record<string, string>;
}

export interface MediaResult {
  id: number;
  url: string;
  existing: boolean;
}

export interface ColumnPayload {
  logNo: string;
  title: string;
  contentHtml: string;
  /** 원문 pubDate(ISO 8601) */
  date: string;
  mediaIds: number[];
}

export interface ColumnResult {
  id: number;
  link: string;
  existing?: boolean;
}

export interface WpClient {
  state(): Promise<ColumnState>;
  recordAttempt(logNo: string, reason: string): Promise<void>;
  importMedia(sourceUrl: string, alt: string): Promise<MediaResult>;
  importColumn(payload: ColumnPayload): Promise<ColumnResult>;
}

const LOOPBACK = new Set(['127.0.0.1', 'localhost', '[::1]']);
const TIMEOUT_MS = 120_000;

/** 대상 주소 → 정규화(끝 / 없음). 오류에 받은 값을 넣지 않는다. */
export function wpBaseUrl(input: string): string {
  let u: URL;
  try {
    if (!/^https?:\/\//i.test(input)) throw new Error();
    u = new URL(input);
  } catch {
    throw new Error('WP_URL 은 http(s):// 절대 주소여야 한다(값은 보안상 찍지 않음).');
  }
  if (u.username || u.password) throw new Error('WP_URL 에 사용자 정보(user:pass@)를 넣지 않는다 — 인증은 WP_USER·WP_APP_PASSWORD.');
  if (u.search || u.hash) throw new Error('WP_URL 에 쿼리·조각(?·#)을 넣지 않는다.');
  if (u.protocol === 'http:' && !LOOPBACK.has(u.hostname)) throw new Error(`WP_URL http:// 는 루프백(127.0.0.1·localhost)만 — 운영은 https:// (${u.host}).`);
  return `${u.origin}${u.pathname.replace(/\/+$/, '')}`;
}

export function isLoopbackUrl(input: string | undefined): boolean {
  if (!input) return false;
  try {
    return LOOPBACK.has(new URL(input).hostname);
  } catch {
    return false;
  }
}

export function createWpClient(opts: { baseUrl: string; user: string; appPassword: string; fetch?: typeof fetch }): WpClient {
  const base = wpBaseUrl(opts.baseUrl);
  if (!opts.user) throw new Error('WP_USER 가 없다(칼럼 봇 계정 columnbot).');
  if (!opts.appPassword) throw new Error('WP_APP_PASSWORD 가 없다(columnbot 응용 프로그램 비밀번호 — 이 PC .env).');
  const auth = `Basic ${Buffer.from(`${opts.user}:${opts.appPassword}`).toString('base64')}`;
  const f = opts.fetch ?? fetch;

  async function call<T>(method: 'GET' | 'POST', path: string, body?: unknown): Promise<T> {
    const res = await f(`${base}/wp-json/kplant/v1/${path}`, {
      method,
      headers: { authorization: auth, accept: 'application/json', ...(body === undefined ? {} : { 'content-type': 'application/json' }) },
      body: body === undefined ? undefined : JSON.stringify(body),
      signal: AbortSignal.timeout(TIMEOUT_MS),
    });
    const text = await res.text();
    let data: any = null;
    try {
      data = JSON.parse(text);
    } catch {
      data = null;
    }
    if (!res.ok) {
      const code = data && typeof data.code === 'string' ? ` ${data.code}` : '';
      throw new Error(`${path} HTTP ${res.status}${code}`);
    }
    if (data === null) throw new Error(`${path} 응답이 JSON 이 아니다`);
    return data as T;
  }

  return {
    async state() {
      const s = await call<{ imported?: unknown; attempts?: unknown }>('GET', 'columns/state');
      const imported = Array.isArray(s.imported) ? s.imported.map(String) : [];
      const attempts: Record<string, string> = {};
      if (s.attempts && typeof s.attempts === 'object' && !Array.isArray(s.attempts)) {
        for (const [k, v] of Object.entries(s.attempts as Record<string, unknown>)) if (typeof v === 'string') attempts[k] = v;
      }
      return { imported, attempts };
    },
    async recordAttempt(logNo, reason) {
      await call('POST', 'columns/attempt', { logNo, reason });
    },
    async importMedia(sourceUrl, alt) {
      const m = await call<MediaResult>('POST', 'media/import', { sourceUrl, alt });
      return { id: Number(m.id), url: String(m.url), existing: m.existing === true };
    },
    async importColumn(payload) {
      const c = await call<ColumnResult>('POST', 'columns/import', payload);
      return { id: Number(c.id), link: String(c.link), existing: c.existing === true };
    },
  };
}
