import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vitest/config';

// 로컬 사이트 통합(verify 를 떠 있는 로컬 워드프레스에) — 기본 `pnpm test` 에는 들어가지 않는다(서버 필요).
// KPLANT_VERIFY_URL=http://127.0.0.1:94xx pnpm vitest run --config tools/verify/vitest.live.config.ts
export default defineConfig({
  root: fileURLToPath(new URL('../../', import.meta.url)),
  test: {
    include: ['tools/verify/tests/live/**/*.live.ts'],
    environment: 'node',
    fileParallelism: false,
  },
});
