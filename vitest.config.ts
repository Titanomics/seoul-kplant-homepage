import { defineConfig } from 'vitest/config';

// 단위 시험만(Node). 워드프레스가 필요한 시험은 tests/e2e(Playwright)·`pnpm test:php`(PHP 러너).
export default defineConfig({
  test: {
    include: ['tests/unit/**/*.test.ts', 'tools/**/tests/**/*.test.ts'],
    environment: 'node',
  },
});
