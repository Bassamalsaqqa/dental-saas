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
