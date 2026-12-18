async page => {
 const assert = (ok, message) => { if (!ok) throw Error(message); };
 const rows = [1,2,3].map(id => ({
  id, finance_id: 100+id, transaction_id: 'TX-'+id, provider_name: 'Provider '+id,
  currency: 'ILS', status: id===2 ? 'paid' : 'partial', gross_amount: 1000,
  provider_share_amount: 400, provider_paid_amount: id===2 ? 400 : 400-id*50,
  provider_balance_due: id===2 ? 0 : id*50
 }));
 for (const lang of ['en','ar']) {
  const p = await page.context().newPage(), issued = [];
  try {
   await p.route('**/finance/payouts/data', route => route.fulfill({json:{data:rows,recordsFiltered:3}}));
   await p.route('**/finance/settlement-context?*', route => {
    const id = Number(new URL(route.request().url()).searchParams.get('targets'));
    issued.push(id);
    return route.fulfill({json:{success:true,context:{
     transaction_id:'TX-'+id, currency:'ILS', request_key:'key-'+id, settlement_revision:'revision-'+id,
     facts:{total:400,paid:400-id*50,due:id*50}
    }}});
   });
   await p.goto('http://127.0.0.1:57526/provider-'+lang+'.html');
   const modal = p.locator('#money-record-drawer'), form = modal.locator('#money-payout-form');
   for (const id of [1,2,3]) {
    await p.locator('[data-money-review="'+id+'"]').click();
    await modal.waitFor();
    if (id===2) {
     assert(await form.isHidden(), 'Settled payout exposed');
     assert(!await form.locator('[data-current-settlement-facts],[name=request_key],[name=settlement_revision]').count(), 'Stale context');
    } else {
     await form.locator('[data-current-settlement-facts]').waitFor();
     assert(await form.locator('.finance-task-identity strong').textContent()==='TX-'+id,'Wrong transaction');
     assert(await form.locator('[data-settlement-fact=due]').textContent()===id*50+' ILS','Wrong balance');
     assert(await form.locator('[name=request_key]').inputValue()==='key-'+id,'Wrong key');
     assert(await form.locator('[name=settlement_revision]').inputValue()==='revision-'+id,'Wrong revision');
     assert(Number(await form.locator('[name=amount]').inputValue())===id*50,'Wrong payment');
    }
    await p.keyboard.press('Escape');
    await modal.waitFor({state:'hidden'});
   }
   assert(issued.join(',')==='1,3','Unexpected requests');
  } finally { await p.close(); }
 }
}
