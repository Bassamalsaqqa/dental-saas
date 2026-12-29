// From the repository root: node tests/regression/RegistrationSearchOffline.cjs [all|PageName|--fixtures]
// No server. Child pages and the script-disabled pass share the same interception policy.
'use strict';
const {execFileSync} = require('node:child_process');
const {readFileSync, statSync} = require('node:fs');
const {resolve} = require('node:path');
const {runInNewContext} = require('node:vm');
const assert = require('node:assert/strict');

assert.equal(process.cwd(), resolve(__dirname, '../..'), 'Run from the repository root');
const checks = ['RegistrationSearch', 'ExpenseMethodWording', 'FinanceAuditPresentation',
    'FinanceContextCancellation', 'InventoryDialogLayout', 'PatientWorkflowPresentation', 'PayablesCategorySearch',
    'ProviderSettlementIdentity'];
const [selection = checks[0]] = process.argv.slice(2);
if (process.argv.length > 3 || ![...checks, 'all', '--fixtures'].includes(selection)) {
    throw Error('Expected all, --fixtures or one of ' + checks.join(', '));
}
const origin = 'http://127.0.0.1:57526';
const fixtures = new Map();
for (const locale of ['en', 'ar']) {
    const add = (path, presenter, ...args) => fixtures.set('/' + path,
        ['tests/_support/fixtures/' + presenter + 'Presenter.php', locale, ...args]);
    for (const mode of ['page', 'dialog', 'edit', 'fullshell', 'inventory']) {
        const path = 'registration-search/' + locale + '/' + mode + '.html';
        add(path, 'RegistrationSearch', mode, 'allowed');
        if (['page', 'dialog', 'edit'].includes(mode)) add(path + '?permission=denied', 'RegistrationSearch', mode, 'denied');
    }
    for (const mode of ['expense', 'expense-pending', 'payables', 'payouts']) {
        add(mode + '-' + locale + '.html', 'FinanceDrawer', mode);
    }
    add('booking-' + locale + '.html', 'Booking', 'settings');
    const patient = 'patient-workflow/' + locale + '/';
    for (const mode of ['workspace', 'examination', 'treatment_create']) {
        add(patient + mode + '.html', 'PatientWorkflow', mode);
        if (mode !== 'treatment_create') add(patient + mode + '.html?permissions=none', 'PatientWorkflow', mode, 'none');
    }
    add(patient + 'workspace.html?permissions=treatment-only', 'PatientWorkflow', 'workspace', 'treatment-only');
    for (const variant of ['missing', 'malformed', 'truncated', 'empty', 'mixed']) {
        add(patient + 'money_trail.html?money=' + variant, 'PatientWorkflow', 'money_trail', 'all', variant);
    }
}

const rendered = new Map();
// The registration partial also loads the layout's field bindings explicitly.
const assets = new Set(['/assets/js/studio-controls.js']);
function render(path) {
    if (!rendered.has(path)) {
        const args = fixtures.get(path);
        assert(args, 'Unknown fixture');
        const html = execFileSync('php', args, {encoding:'utf8'});
        assert(html.includes('<html lang="' + args[1] + '" dir="' + (args[1] === 'ar' ? 'rtl' : 'ltr') + '"'), path);
        for (const [, src] of html.matchAll(/<(?:script|link)\b[^>]*?\b(?:src|href)="([^"]+)"/g)) {
            const url = new URL(src, origin);
            if (url.origin === origin && /^\/assets\/(css\/[\w-]+\.css|js\/[\w-]+\.js)$/.test(url.pathname)) {
                assert(statSync('public' + url.pathname).isFile());
                assets.add(url.pathname + url.search);
            }
        }
        rendered.set(path, html);
    }
    return rendered.get(path);
}

// Synthetic read responses only. Each row has a distinct allocation identity.
const payouts = [
    ['unpaid','ILS',1000,400,600,0,400],
    ['partial','USD',500,250,250,100,150],
    ['paid','ILS',800,320,480,320,0],
    ['unpaid','UNKNOWN',600,300,300,0,300],
    ['void','ILS',400,200,200,0,0]
].map(([status,currency,gross_amount,provider_share_amount,clinic_share_amount,provider_paid_amount,provider_balance_due], i) => ({
    id:i+1, finance_id:101+i, transaction_id:'SYN-' + (101+i), allocation_reference:String(i+1).repeat(64),
    provider_name:'Synthetic doctor ' + (i+1), provider_type:'user', status, currency, gross_amount,
    provider_share_amount, clinic_share_amount, provider_paid_amount, provider_balance_due
}));
const contexts = new Map(payouts.filter(row => row.provider_balance_due > 0).map(row => [
    '/finance/settlement-context?operation=provider_payment&targets=' + row.id,
    {request_key:'synthetic-' + row.id, settlement_revision:'revision-' + row.id, allocation_reference:row.allocation_reference,
        currency:row.currency, transaction_id:row.transaction_id, facts:{total:row.provider_share_amount.toFixed(2),
            paid:row.provider_paid_amount.toFixed(2), due:row.provider_balance_due.toFixed(2)}}
]));

async function offlineContext(browser, errors, name, javaScriptEnabled = true) {
    const allowPayouts = ['FinanceAuditPresentation','FinanceContextCancellation','ProviderSettlementIdentity'].includes(name);
    const context = await browser.newContext({offline:true, serviceWorkers:'block', javaScriptEnabled});
    context.setDefaultTimeout(5000);
    context.on('page', page => page.on('pageerror', error => errors.push(error.message)));
    await context.route('**/*', route => {
        const request = route.request(), url = new URL(request.url()), path = url.pathname + url.search;
        const method = request.method();
        if (url.origin === origin && !url.username && !url.password) {
            if (method === 'GET') {
                if (fixtures.has(path)) return route.fulfill({contentType:'text/html;charset=utf-8', body:render(path)});
                if (/^\/assets\/fonts\/studio\/[\w-]+\.(woff2|ttf)$/.test(url.pathname)) return route.fulfill({path:'public'+url.pathname});
                if (assets.has(path)) return route.fulfill({path:'public' + url.pathname});
                if (allowPayouts && contexts.has(path)) return route.fulfill({json:{success:true, context:contexts.get(path)}});
                if (url.pathname === '/assets/images/favicon.png') return route.abort();
            }
            if (allowPayouts && method === 'POST' && path === '/finance/payouts/data') {
                return route.fulfill({json:{recordsTotal:payouts.length, recordsFiltered:payouts.length, data:payouts}});
            }
        }
        // The full layout references a remote font stylesheet. Use local fallback fonts.
        if (method === 'GET' && url.origin === 'https://fonts.googleapis.com' && request.resourceType() === 'stylesheet') return route.abort();
        errors.push(method + ' ' + url.pathname);
        return route.abort();
    });
    return context;
}

async function main() {
    if (selection === '--fixtures') {
        for (const path of fixtures.keys()) render(path);
        console.log('PASS', rendered.size, 'CLI presenter variants');
        return;
    }
    // These managed files are Page expressions, not CommonJS modules. Never load a caller-supplied path.
    const selected = checks.filter(name => selection === 'all' || selection === name);
    const {chromium} = require('playwright-core');
    const browser = await chromium.launch({
        executablePath:process.env.CHROMIUM, chromiumSandbox:true,
        args:['--host-resolver-rules=MAP * ~NOTFOUND']
    });
    try {
        for (const name of selected) {
            const filename = 'tests/js/' + name + '.browser.js';
            const check = runInNewContext(readFileSync(filename,'utf8'), {URL}, {filename});
            const errors = [];
            const context = await offlineContext(browser, errors, name);
            try {
                const result = await check(await context.newPage(), () => offlineContext(browser, errors, name, false));
                assert.deepEqual(errors, [], name);
                const groups = result?.groups ?? result?.length;
                console.log('PASS', name, groups === undefined ? '' : groups + ' groups');
            } finally {
                await context.close();
            }
        }
    } finally {
        await browser.close();
    }
}
main();
