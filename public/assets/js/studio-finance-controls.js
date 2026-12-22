/* A payment link uses the same authorized control as an explicit click. */
(() => {
  'use strict';

  const acknowledgement = () => document.querySelector('#settlement-result[autofocus], #payment-history[autofocus]');
  let reviewEntry;
  const consumeFragment = () => history.replaceState(history.state, '', location.pathname + location.search);

  // Reload can restore the old scroll offset after native autofocus.
  window.addEventListener('pageshow', event => {
    if (event.persisted) return;
    const historyTarget = /^#(?:payment-history|(?:receipt|provider-allocation)-[1-9][0-9]*)$/.test(location.hash);
    const destination = historyTarget ? document.getElementById(location.hash.slice(1))
      : !location.hash && (acknowledgement() || reviewEntry);
    if (!destination || (document.activeElement !== document.body && document.activeElement !== destination)) return;
    destination.focus({ preventScroll: true });
    // The responsive table switches to labeled rows on its first animation frame.
    requestAnimationFrame(() => {
      if (document.activeElement === destination) destination.scrollIntoView({ block: 'start' });
    });
  });

  document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('#receipt-links form').forEach(form => {
      const source = form.querySelector('select[name="from"]') || form.querySelector('select[name="target"]');
      const target = form.querySelector('select[name="from"]') ? form.querySelector('select[name="target"]') : form.querySelector('select[name="second"]');
      if (!source || !target) return;
      const sync = () => {
        if (source.value && target.value === source.value) target.value = '';
        for (const option of target.options) option.disabled = Boolean(source.value && source.value === option.value);
      };
      source.addEventListener('change', sync);
      sync();
    });
    // Keep a reload after settlement on its receipt, without reapplying the draft.
    if (location.search.includes('receipt_draft=')) {
      const clean = new URL(location.href);
      clean.searchParams.delete('receipt_draft');
      history.replaceState(history.state, '', clean.href);
    }
    const provider = location.hash.match(/^#record-provider-payment-([1-9]\d*)$/);
    if (location.hash !== '#record-payment' && !provider) return;
    // A previous response may have been lost. Let the operator see what posted first.
    if (acknowledgement()) {
      consumeFragment();
      return;
    }
    const modalId = provider ? 'providerPayoutModal' + provider[1] : 'paymentModal';
    const trigger = document.querySelector('[data-finance-open="' + modalId + '"]');
    const modal = document.getElementById(modalId);
    // A deep link or restored tab must never count as reviewing an earlier receipt.
    if (trigger?.dataset?.settlementReview) {
      consumeFragment();
      reviewEntry = trigger.closest('[data-review-entry]');
      reviewEntry?.focus({preventScroll:true});
      return;
    }
    if (trigger && !trigger.disabled && trigger.getAttribute('aria-disabled') !== 'true'
        && modal?.matches('[data-finance-modal-root]') && typeof window.openFinanceModal === 'function') {
      consumeFragment();
      window.openFinanceModal(modalId, trigger);
    }
  });

  document.addEventListener('click', event => {
    const back = event.target.closest('[data-receipt-back]');
    if (back && !back.disabled) {
      const modal = back.closest('dialog');
      const target = new URL(back.dataset.receiptBack, location.href);
      if (target.origin !== location.origin || !modal?.open || !window.StudioFinanceTask) return;
      // Respect pending writes, reconciliation and confirmation for changed fields.
      window.StudioFinanceTask.requestClose(modal.id).then(() => {
        if (!modal.open) location.replace(target.href);
      });
      return;
    }
    const open = event.target.closest('[data-finance-open]');
    if (open) {
      event.preventDefault();
      const id = open.dataset.financeOpen;
      if (document.getElementById(id)?.matches('[data-finance-modal-root]')) window.openFinanceModal?.(id, open);
      return;
    }
    const close = event.target.closest('[data-finance-close]');
    if (close) {
      event.preventDefault();
      window.closeFinanceModal?.(close.dataset.financeClose);
      return;
    }
    const self = event.target.closest('[data-finance-close-self]');
    if (self && event.target === self) window.closeFinanceModal?.(self.dataset.financeCloseSelf);
    const payment = event.target.closest('[data-finance-void-payment]');
    if (payment) {
      const id = Number(payment.dataset.financeVoidPayment);
      if (Number.isSafeInteger(id) && id > 0) {
        event.preventDefault();
        window.voidPayment?.(id);
      }
    }
  });
})();
