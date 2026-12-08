import { chromium } from 'playwright';

const chunks = [];

for await (const chunk of process.stdin) {
    chunks.push(chunk);
}

const jobs = JSON.parse(Buffer.concat(chunks).toString() || '[]');
const browser = await chromium.launch({ headless: true });
const succeeded = [];

try {
    let index = 0;
    const workers = Math.min(3, jobs.length);

    async function next() {
        while (index < jobs.length) {
            const job = jobs[index];
            index += 1;
            const page = await browser.newPage({
                viewport: { width: 1280, height: 720 },
            });

            try {
                // Keep each page short so a batch of sites can finish inside
                // LaunchPad's screenshot process budget (and Herd's FastCGI limit).
                await page.goto(job.url, {
                    waitUntil: 'domcontentloaded',
                    timeout: 12000,
                });
                await page
                    .waitForLoadState('networkidle', { timeout: 4000 })
                    .catch(() => {});
                await page
                    .waitForFunction(
                        () =>
                            (document.body?.innerText || '').trim().length > 0,
                        { timeout: 3000 },
                    )
                    .catch(() => {});
                await page.waitForTimeout(250);
                await page.screenshot({ path: job.destination, type: 'png' });
                succeeded.push(job.destination);
            } catch {
                // A failed capture leaves the previous preview in place.
            } finally {
                await page.close();
            }
        }
    }

    await Promise.all(Array.from({ length: workers }, () => next()));
} finally {
    await browser.close();
}

process.stdout.write(JSON.stringify(succeeded));
