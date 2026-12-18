// Run only against the offline loopback payout page with Alpha/1 and Beta/2.
// Settlement contexts and the successful payment transport are simulated.
// After the success reload, read and remove sessionStorage.markPaidProbe.
(async () => {
    const drawer = document.getElementById('money-record-drawer');
    const confirm = document.getElementById('money-confirm');
    const rows = [...document.querySelectorAll('#money-rows [data-money-review]')];
    const check = (ok, message) => { if (!ok) throw Error(message); };
    check(location.hostname === '127.0.0.1' && location.pathname === '/finance/payouts'
        && rows.length === 2 && rows[0].textContent === 'Alpha' && rows[1].textContent === 'Beta'
        && rows.every((row, i) => row.dataset.moneyReview === String(i + 1)), 'Synthetic payout fixture required');
    const tick = () => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    const context = id => ({
        transaction_id: 'TEST-' + id, currency: 'ILS', facts: {total:'12', paid:'0', due:'12'},
        request_key:'key-' + id, settlement_revision:'revision-' + id,
    });
    const posts = [];
    let sequence = 0;
    const transport = payment => async (url, options) => {
        const match = url.match(/payouts\/(\d+)\/(prepare|verify|reviewed)$/);
        if (!match) return payment(url, options);
        const payout = Number(match[1]);
        const attempt = match[2] === 'prepare' ? String(++sequence).padStart(32, '0') : options.body.get('attempt');
        return Response.json({success:true, attempt, payout, finance:payout});
    };
    const original = window.fetch;
    const forUrl = window.StudioSettlement.forUrl;
    const button = () => drawer.querySelector('.money-record-actions button');
    let release;
    sessionStorage.removeItem('markPaidProbe');
    try {
        const go = confirm.querySelector('[data-money-confirm-go]');
        const error = confirm.querySelector('[data-money-confirm-error]');
        const openConfirmation = async index => {
            rows[index].click();
            await tick();
            button().click();
            await tick();
            check(confirm.open && confirm.textContent.includes('TEST-' + (index + 1)), 'Missing confirmation');
        };
        window.StudioSettlement.forUrl = async url => context(url.includes('/1/') ? 1 : 2);
        for (const success of [true,false]) {
            const pending = [];
            window.fetch = transport((url,options) => new Promise(resolve => {
                check(options.method === 'POST' && url.endsWith('/' + (pending.length + 1) + '/mark-paid'),
                    'Unexpected submission or retry');
                pending.push(result => resolve(Response.json(result)));
            }));
            await openConfirmation(0);
            go.click();
            await tick();
            confirm.close();
            await tick();
            await openConfirmation(1);
            go.click();
            await tick();
            check(pending.length === 2 && go.disabled, 'Beta is not pending');
            if (!success) {
                pending[1]({success:false,message:'Beta failure'});
                await tick();
            }
            pending[0]({success,message:'Alpha failure'});
            await tick();
            check(confirm.open && confirm.textContent.includes('TEST-2') && go.disabled === success
                && (success ? error.hidden : error.textContent === 'Beta failure' && !error.hidden),
                'Late Alpha submission displaced Beta');
            if (success) {
                pending[1]({success:false,message:'Beta failure'});
                await tick();
            }
            check(pending.length === 2 && !go.disabled, 'Beta did not recover independently');
            confirm.close();
            await tick();
        }
        window.StudioSettlement.forUrl = async url => {
            if (url.endsWith('/1/mark-paid')) return new Promise(resolve => { release = resolve; });
            return context(url.includes('/1/') ? 1 : 2);
        };
        window.fetch = transport(async (url, options) => {
            posts.push(new URL(url, location.href).pathname);
            check(posts.length === 1 && posts[0] === '/finance/payouts/2/mark-paid'
                && options.method === 'POST' && options.body.get('request_key') === 'key-2'
                && options.body.get('settlement_revision') === 'revision-2'
                && options.body.get('payment_method') === 'cash', 'Unexpected payment');
            sessionStorage.setItem('markPaidProbe', JSON.stringify({locale:document.documentElement.lang, posts}));
            return Response.json({success:true});
        });
        rows[0].click();
        await tick();
        button().click();
        check(typeof release === 'function', 'Missing delayed lookup');
        await window.StudioFinanceTask.requestClose(drawer.id);
        await tick();
        rows[1].click();
        await tick();
        release(context(1));
        await tick();
        check(drawer.open && drawer.querySelector('#money-record-title').textContent === 'Beta'
            && !confirm.open && !posts.length, 'Late Alpha response displaced Beta');
        button().click();
        await tick();
        check(confirm.open && !drawer.open && confirm.textContent.includes('TEST-2'), 'Beta confirmation missing');
        confirm.querySelector('[data-money-confirm-go]').click();
        for (let n = 0; !posts.length && n < 10; n++) await tick();
        check(posts.length === 1 && sessionStorage.getItem('markPaidProbe'), 'Missing Beta submission');
        return 'Beta only';
    } finally {
        window.fetch = original;
        window.StudioSettlement.forUrl = forUrl;
    }
})()
