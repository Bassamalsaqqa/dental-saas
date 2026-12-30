'use strict';

const {chromium, firefox, webkit} = require('playwright-core');

// Firefox rejects the document before route.fulfill in offline mode. Give
// the fixture handlers first refusal and abort every other request locally.
async function intercepted(browser) {
    const isolate = async context => {
        await context.route('**/*', route => route.abort());
        return context;
    };
    return {
        async newContext(options) {
            return isolate(await browser.newContext({...options, offline:false, serviceWorkers:'block'}));
        },
        async newPage(options) {
            const page = await browser.newPage({...options, offline:false, serviceWorkers:'block'});
            await isolate(page.context());
            return page;
        },
        close:() => browser.close(),
    };
}

module.exports = async function launchOfflineBrowser() {
    switch (process.env.DENTA_TEST_ENGINE || 'chromium') {
    case 'chromium':
        return chromium.launch({
            executablePath:process.env.CHROMIUM,
            chromiumSandbox:true,
            args:['--host-resolver-rules=MAP * ~NOTFOUND', '--renderer-process-limit=2'],
        });
    case 'firefox':
        return intercepted(await firefox.launch());
    case 'webkit':
        return intercepted(await webkit.launch());
    default:
        throw Error('Unknown DENTA_TEST_ENGINE');
    }
};
