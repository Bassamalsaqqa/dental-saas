// Use the shared offline payout rows and contexts. Open, inspect and dismiss only.
async page => {
 const assert = (ok, message) => { if (!ok) throw Error(message); };
 const origin = 'http://127.0.0.1:57526';
 for (const lang of ['en','ar']) {
  const p = await page.context().newPage(), issued = [];
  try {
   p.on('request', request => {
    const url = new URL(request.url());
    if (url.pathname === '/finance/settlement-context') issued.push(url.searchParams.get('targets'));
   });
   await p.goto(origin+'/payouts-'+lang+'.html');
   // A closed, paid allocation must not retain the previous task's identity.
   for (const [id, balance, currency] of [[1,'400.00','ILS'],[3,'0.00','ILS'],[2,'150.00','USD']]) {
    const provider = 'Synthetic doctor '+id;
    await p.getByRole('link',{name:provider,exact:true}).click();
    const modal = p.getByRole('dialog',{name:provider,exact:true});
    await modal.waitFor();
    const form = modal.locator('#money-payout-form');
    assert(await modal.locator('[data-money-record-identity] bdi').first().textContent()==='SYN-'+(100+id),'Wrong transaction');
    assert(await modal.getByText((lang==='ar'?'مستحقات رقم':'Payout')+' '+id,{exact:true}).isVisible(),'Wrong allocation');
    if (id===3) {
     assert(await form.isHidden(), 'Settled payout exposed');
     assert(!await form.locator('[data-current-settlement-facts],[name=request_key],[name=settlement_revision]').count(), 'Stale context');
    } else {
     await form.locator('[name=request_key]').waitFor({state:'attached'});
     assert(await form.locator('[name=request_key]').inputValue()==='synthetic-'+id,'Wrong key');
     assert(await form.locator('[name=settlement_revision]').inputValue()==='revision-'+id,'Wrong revision');
     assert(await form.getAttribute('data-allocation-reference')===String(id).repeat(64),'Wrong allocation reference');
     const amount = modal.getByRole('spinbutton',{name:lang==='ar'?'المبلغ':'Amount',exact:true});
     assert(await amount.isEnabled() && await amount.inputValue()===balance,'Wrong payment');
    }
    assert(await modal.locator('[data-money-outstanding]').textContent()===balance+' '+currency,'Wrong balance');
    await p.keyboard.press('Escape');
    await modal.waitFor({state:'hidden'});
   }
   assert(issued.join(',')==='1,2','Unexpected requests');
  } finally { await p.close(); }
 }
}
