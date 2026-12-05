import { defineConfig } from '@playwright/test';

// Tests temps réel : plusieurs navigateurs (admin + membres) en parallèle contre l'image de production
// (FrankenPHP + Mercure intégré). Voir README.md.
export default defineConfig({
    testDir: './tests',
    fullyParallel: true,
    workers: Number(process.env.E2E_WORKERS ?? 4),
    retries: 0,
    timeout: 60_000,
    expect: { timeout: 8_000 },
    reporter: [['list']],
    use: {
        baseURL: process.env.E2E_BASE_URL ?? 'http://localhost:8089',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
});
