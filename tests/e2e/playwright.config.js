// Konfigurasi Playwright untuk tes antarmuka FamiliaGraph.
// Aplikasi harus sudah berjalan (mis. `php -S 127.0.0.1:8080` dari folder aplikasi) dengan database KOSONG:
// tes dimulai dari wizard pemasangan. Alamat dapat diubah lewat variabel lingkungan E2E_BASE_URL.
const { defineConfig, devices } = require('@playwright/test');

module.exports = defineConfig({
    testDir: '.',
    timeout: 30000,
    expect: { timeout: 7000 },
    fullyParallel: false,
    workers: 1, // tes berurutan: semuanya memakai satu database
    retries: 0,
    reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
    use: {
        baseURL: process.env.E2E_BASE_URL || 'http://127.0.0.1:8080/',
        locale: 'id-ID',
        timezoneId: 'Asia/Jakarta',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    projects: [
        {
            name: 'desktop',
            use: {
                ...devices['Desktop Chrome'],
                // Opsional: pakai Chrome/Chromium yang sudah terpasang (mis. E2E_CHROME=/usr/bin/google-chrome)
                launchOptions: process.env.E2E_CHROME ? { executablePath: process.env.E2E_CHROME } : {},
            },
        },
    ],
});
