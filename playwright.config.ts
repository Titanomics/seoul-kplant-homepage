import { defineConfig, devices } from '@playwright/test';

// WP_URL을 주면 이미 떠 있는 서버를 쓴다(CI: Playground 기동 → fixtures → test:php → e2e).
// 없으면 `pnpm dev`(dev/start.ts)로 새 Playground를 띄우고 끝나면 끈다.
const external = process.env.WP_URL;
const baseURL = external ?? 'http://127.0.0.1:9412';

// 브라우저는 헤드리스만(사용자 마우스·창 포커스 보호).
export default defineConfig({
  testDir: 'tests/e2e',
  timeout: 120_000,
  workers: 1,
  reporter: [['list']],
  use: { baseURL, headless: true },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'], headless: true } }],
  webServer: external
    ? undefined
    : {
        command: 'pnpm dev',
        // /wp-json/ 200은 blueprint 도중에도 나온다 → url 대신 dev/start.ts가 blueprint 완료 뒤 찍는 줄을 기다린다.
        wait: { stdout: /로컬 워드프레스 준비됨/ },
        timeout: 600_000,
        stdout: 'pipe',
        stderr: 'pipe',
      },
});
