// Bridge Playwright para esquivar el bot-detection (Fastly/JA3) de Sofascore.
// Uso: node fetch.js <url-de-la-api-sofascore>
// Imprime el JSON de la respuesta en stdout. Cualquier error va a stderr con
// exit code != 0.
const { chromium } = require('playwright');
const { fetchJsonViaPage } = require('./robustGoto');

async function main() {
    const targetUrl = process.argv[2];
    if (!targetUrl) {
        console.error('Uso: node fetch.js <url>');
        process.exit(1);
    }

    // channel 'chromium' = modo headless "nuevo" (Chromium completo). El
    // headless shell por defecto de Playwright recibe 403 "challenge" de
    // Sofascore siempre. Tampoco se fuerza un userAgent: un UA de otra versión
    // de Chrome no coincide con los client hints (sec-ch-ua) y delata al bot.
    const browser = await chromium.launch({
        headless: true,
        channel: 'chromium',
        args: ['--disable-blink-features=AutomationControlled'],
    });
    try {
        const context = await browser.newContext({ locale: 'es-ES' });
        const page = await context.newPage();

        // fetchJsonViaPage navega la home primero (deja la sesión "calentada"
        // como un usuario real) y pide targetUrl con fetch() desde dentro de
        // esa página, no como navegación directa — ver robustGoto.js.
        const { status, body } = await fetchJsonViaPage(page, targetUrl);

        if (status !== 200) {
            console.error(`HTTP ${status}: ${body.slice(0, 300)}`);
            process.exit(2);
        }

        process.stdout.write(body);
    } finally {
        await browser.close();
    }
}

main().catch((err) => {
    console.error('Error Playwright: ' + err.message);
    process.exit(1);
});
