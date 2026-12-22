import { defineConfig } from '@playwright/test';

export default defineConfig({
  testDir: 'e2e',
  globalSetup: './e2e/global-setup.ts',
  globalTeardown: './e2e/global-teardown.ts',
  workers: 1,
  retries: 0,
  forbidOnly: true,
  reporter: 'list',
  use: { baseURL: 'http://localhost:4310', locale: 'pl-PL' },
  webServer: [
    // Nigdy nie używamy cudzego backendu na :8081 (mógłby działać z backend/.env → Atlas): zajęty port = błąd.
    { command: 'npm run e2e:backend', url: 'http://localhost:8081/api/health', reuseExistingServer: false, timeout: 120_000 },
    // Własny port i nigdy cudzy serwer: na :4300 bywa podgląd innego projektu i testy sprawdzałyby nie tę aplikację.
    {
      command: 'node node_modules/@angular/cli/bin/ng.js serve --port 4310 --proxy-config proxy.e2e.json',
      url: 'http://localhost:4310',
      reuseExistingServer: false,
      timeout: 180_000,
      env: { CI: '1', NG_CLI_ANALYTICS: 'false' },
    },
  ],
});
