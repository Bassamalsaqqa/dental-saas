/* Presentation state for existing financial handlers. Never retries a mutation. */
(() => {
  'use strict';
  const config = document.getElementById('finance-task-config');
  if (!config) return;
  const labels = JSON.parse(config.textContent);
  const states = new WeakMap();
  function state(form) {
    if (!states.has(form)) states.set(form, {phase:'idle', baseline:null, opener:null, confirming:false, historyUrl:null, handoff:false, contextVersion:0});
    return states.get(form);
  }
  function snapshot(form) {
    const csrf = document.querySelector('meta[name=csrf-name]')?.content;
    return JSON.stringify(Array.from(new FormData(form))
      .filter(([name]) => ![csrf,'request_key','settlement_revision'].includes(name))
      .map(([name, value]) => [name, typeof value === 'string' ? value : value.name]));
  }
  function clearReceiptFacts(form, phase) {
    if (!form.dataset.invoiceRecord) return;
    form.dataset.receiptState = phase;
    delete form.dataset.verifiedLimit;
    for (const fact of form.querySelectorAll('[data-settlement-fact]')) fact.textContent = '';
    const confirmAmount = form.querySelector('[data-confirm-amount]');
    if (confirmAmount) confirmAmount.textContent = '';
    const preview = form.querySelector('[data-receipt-preview]');
    if (preview) {
      preview.hidden = true;
      preview.querySelector('bdi').textContent = '';
    }
  }
  function feedback(form, key, history = false) {
    if (key === 'financeUnconfirmed' && form.id === 'invoicePaymentForm' && state(form).phase === 'uncertain') {
      key = 'paymentUnconfirmed';
    }
    if (history && form.dataset.invoiceRecord) {
      clearReceiptFacts(form, 'review');
      if (['uncertain', 'conflict', 'denied'].includes(state(form).phase)) {
        const modal = form.closest('dialog');
        modal.querySelector('.finance-inline-modal-header h4').textContent = labels.financeCheckHistory;
        modal.querySelector('.finance-inline-modal-header p').hidden = true;
        modal.querySelector('button[data-finance-close]').hidden = true;
        modal.removeAttribute('aria-describedby');
      }
    }
    const box = form.querySelector('.finance-task-feedback');
    box.hidden = false;
    box.querySelector('p').textContent = labels[key];
    box.querySelector('a').hidden = !history;
    box.setAttribute('role', history ? 'alert' : 'status');
    if (history) { box.scrollIntoView({block:'nearest'}); box.querySelector('a').focus({preventScroll:true}); }
  }
  function displayDates(form) {
    for (const field of form.querySelectorAll('[data-clinic-date]')) {
      if (/^\d{4}-\d{2}-\d{2}$/.test(field.value) && window.formatClinicDateFromIso) {
        field.value = window.formatClinicDateFromIso(field.value);
      }
    }
  }
  function resetDraft(form, task) {
    form.reset();
    displayDates(form);
    for (const select of form.querySelectorAll('select')) select.dispatchEvent(new Event('change', {bubbles:true}));
    window.syncSettlementForm?.(form);
    task.baseline = snapshot(form);
    form.querySelector('.finance-task-feedback').hidden = true;
  }
  function cancelContext(form, task) {
    if (!['context_loading','context_error'].includes(task.phase)) return;
    task.contextVersion++;
    task.contextControls?.forEach(([field, disabled]) => { field.disabled = disabled; });
    task.contextControls = null;
    task.phase = 'idle';
    form.removeAttribute('aria-busy');
  }
  async function requestClose(id) {
    const modal = document.getElementById(id);
    const form = modal?.querySelector('form');
    if (!form || !modal.open) return;
    const task = state(form);
    if (['context_loading','context_error'].includes(task.phase)) {
      // Invalidate the pending read synchronously. Native close is queued after a possible reopen.
      cancelContext(form, task);
      modal.close();
      return;
    }
    if (['pending','uncertain','denied','conflict'].includes(task.phase)) {
      if (task.phase === 'conflict') {
        form.querySelector('[data-finance-reconcile]')?.focus();
        return;
      }
      const key = task.phase === 'pending' ? 'financePending' : task.phase === 'denied' ? 'financeDenied' : 'financeUnconfirmed';
      feedback(form, key, task.phase !== 'pending');
      return;
    }
    if (task.confirming) return;
    if (task.baseline !== snapshot(form)) {
      if (!window.StudioDialogs) return;
      task.confirming = true;
      const trigger = document.activeElement;
      const discard = await window.StudioDialogs.confirm(labels.financeDiscardHelp, {
        title:labels.financeDiscardTitle, confirmLabel:labels.discardChanges,
        cancelLabel:labels.keepEditing, destructive:true
      });
      task.confirming = false;
      if (!discard) {
        if (trigger?.isConnected) trigger.focus();
        return;
      }
      resetDraft(form, task);
    }
    modal.close();
  }
  async function open(id, trigger, rebase = false) {
    const modal = document.getElementById(id);
    const form = modal?.querySelector('form');
    if (!form || modal.open) return;
    const task = state(form);
    if (task.phase !== 'idle') return;
    task.opener = trigger?.closest('.workspace-action-menu')?.querySelector('[popovertarget]') || trigger || document.activeElement;
    const history = form.querySelector('[data-finance-reconcile]');
    const url = history?.getAttribute('href') ? new URL(history.href, location.href) : null;
    task.historyUrl = url && url.origin === location.origin && !url.username && !url.password && /\/finance\/[1-9]\d*\/?$/.test(url.pathname) ? url.href : null;
    document.body.append(modal);
    modal.classList.remove('hidden');
    modal.showModal();
    document.body.classList.add('overflow-hidden');
    if (task.baseline === null || rebase) task.baseline = snapshot(form);
    if (form.hidden) {
      delete form.dataset.settlementUrl;
      for (const key of ['request_key','settlement_revision']) form.elements.namedItem(key)?.remove();
      task.baseline = snapshot(form);
      return;
    }
    task.phase = 'context_loading';
    const record = form.dataset.invoiceRecord;
    clearReceiptFacts(form, 'loading');
    const contextVersion = ++task.contextVersion;
    const controls=Array.from(modal.querySelectorAll('input,select,textarea,button')).filter(field=>!field.matches('[data-close],[data-finance-close]')).map(field=>[field,field.disabled]);
    task.contextControls=controls;
    controls.forEach(([field])=>field.disabled=true);
    form.setAttribute('aria-busy','true');
    const preparing=form.querySelector('.finance-task-feedback');preparing.hidden=false;preparing.querySelector('p').textContent=window.StudioSettlement?.labels.settlementLoading||'';preparing.querySelector('a').hidden=true;
    try {
      const target=form.dataset.settlementUrl||form.dataset.url;
      if(!target||!window.StudioSettlement)throw Error('Missing settlement context');
      const targetReceiptId = form.id === 'invoiceRefundForm' ? (form.dataset.preselectReceipt || '') : '';
      const context = await window.StudioSettlement.forUrl(target, !!record,
        trigger?.dataset?.settlementReview || '', form.dataset.allocationReference, targetReceiptId);
      if (task.contextVersion !== contextVersion || !modal.open) return;
      // A stale tab may have switched clinics, invoice or accounting unit.
      const limit = form.id === 'invoiceRefundForm' ? context.facts?.refundable : context.facts?.due;
      if (record && (String(context.finance_id) !== record || context.currency !== form.dataset.bookingCurrency
          || (form.dataset.receiptVersion && context.parent_version !== form.dataset.receiptVersion)
          || !/^\d+\.\d{2}$/.test(limit))) {
        throw Error('Settlement scope changed');
      }
      const facts = form.querySelector('.finance-task-context dl');
      if (facts) facts.hidden = !!context.booking_conflict;
      if (context.booking_conflict) {
        task.phase = 'context_error';
        feedback(form, 'financeRequestFailed', true);
        preparing.querySelector('p').textContent = window.StudioSettlement.labels.bookingConflict;
        return;
      }
      window.StudioSettlement.bind(form,context);
      window.StudioSettlement.present(form,context);
      controls.forEach(([field,disabled])=>field.disabled=disabled);
      preparing.hidden=true;task.phase='idle';
      if (record) {
        delete form.dataset.receiptState;
        form.dataset.verifiedLimit = limit;
        window.syncSettlementForm?.(form, context);
        const amount = form.querySelector('[data-receipt-amount]');
        if (amount && (!modal.contains(document.activeElement) || document.activeElement === modal
            || document.activeElement.matches('[data-finance-close]'))) amount.focus();
      }
      task.baseline=snapshot(form);
    } catch {
      if (task.contextVersion !== contextVersion || !modal.open) return;
      task.phase='context_error';
      modal.dispatchEvent(new Event('finance:context-error'));
      feedback(form,'financeRequestFailed',true);
      form.querySelector('.finance-task-feedback p').textContent=window.StudioSettlement?.labels.settlementConflictHelp||labels.financeRequestFailed;
    } finally {if (task.contextVersion === contextVersion) form.removeAttribute('aria-busy');}
  }
  // Bound the entire acknowledgement, including JSON decoding. A late response
  // cannot change the UI even if the transport ignores cancellation.
  async function post(url, data, csrfToken, documentTask) {
    const controller = new AbortController();
    let timer;
    const deadline = new Promise((_, reject) => {
      timer = setTimeout(() => {
        reject(Error('Unconfirmed response'));
        controller.abort();
      }, 20000);
    });
    try {
      const header = window.csrfConfig?.header || 'X-CSRF-TOKEN';
      const request = fetch(url, {
        method:'POST', credentials:'same-origin',
        headers:{...window.StudioHeaders, 'X-Requested-With':'XMLHttpRequest', [header]:csrfToken,
          ...(documentTask ? {'X-Studio-Settlement':'document'} : {})},
        body:data, signal:controller.signal
      }).then(async response => {
        const denied = response.redirected || [401,403].includes(response.status);
        const result = denied ? null : await response.json();
        if (!denied && !result) throw Error('Missing acknowledgement');
        return {response, result};
      });
      return await Promise.race([request, deadline]);
    } finally {
      clearTimeout(timer);
    }
  }
  async function submit(form, url, prepare) {
    const task = state(form);
    if (task.phase !== 'idle') return;
    // Capture successful controls before disabling editing; retain the canonical payload.
    const data = new FormData(form);
    displayDates(form);
    prepare?.(data);
    const csrfName = document.querySelector('meta[name=csrf-name]')?.content;
    const csrfToken = document.querySelector('meta[name=csrf-token]')?.content || window.getCsrfToken?.() || '';
    if (csrfName && csrfToken) data.set(csrfName, csrfToken);
    task.phase = 'pending';
    task.disabled = Array.from(form.closest('dialog').querySelectorAll('input,select,textarea,button')).filter(field => !field.matches('[data-close],[data-finance-close]')).map(field => [field, field.disabled]);
    for (const [field] of task.disabled) field.disabled = true;
    form.setAttribute('aria-busy','true');
    const button = Array.from(form.elements).find(field => field.type === 'submit');
    button.disabled = true;
    const preview = form.querySelector('[data-receipt-preview]');
    if (preview) preview.hidden = true;
    feedback(form, 'financePending');
    try {
      const {response, result} = await post(url, data, csrfToken, !!form.dataset.invoiceRecord);
      if (!form.isConnected) return;
      if (result === null) {
        form.closest('dialog')?.dispatchEvent(new Event('finance:denied'));
        task.phase = 'denied';
        feedback(form, 'financeDenied', true);
        return;
      }
      if ([409,503].includes(response.status) && typeof result.error==='string' && result.error.startsWith('SETTLEMENT_')) {
        task.phase='conflict';feedback(form,'financeRequestFailed',true);form.querySelector('.finance-task-feedback p').textContent=result.message||window.StudioSettlement.labels.settlementConflictHelp;return;
      }
      const invalidAmount = [400,409].includes(response.status) && result.success === false && result.error === 'RECEIPT_INVALID_AMOUNT';
      if ((!response.ok && !invalidAmount) || typeof result.success !== 'boolean') throw Error('Unconfirmed response');
      if (result.csrf_token) window.refreshCsrfToken?.(result.csrf_token);
      if (result.success) {
        task.phase = 'confirmed';
        form.closest('dialog[data-finance-modal-root]').close();
        const target = form.dataset.financeSuccess;
        const destination = target ? new URL(target, location.origin) : null;
        if (destination && destination.origin === location.origin && destination.href !== location.href) location.assign(destination.href);
        else location.reload();
        return;
      }
      // A recognized application rejection permits correction, never automatic resubmission.
      task.phase = 'idle';
      for (const [field, disabled] of task.disabled) field.disabled = disabled;
      button.disabled = false;
      if (form.dataset.invoiceRecord) window.syncSettlementForm?.(form);
      feedback(form, 'financeRequestFailed');
      const feedbackText = form.querySelector('.finance-task-feedback p');
      if (typeof result.message === 'string') feedbackText.textContent = result.message;
      feedbackText.tabIndex = -1;
      feedbackText.focus();
      feedbackText.scrollIntoView({block:'nearest'});
    } catch {
      task.phase = 'uncertain';
      feedback(form, 'financeUnconfirmed', true);
    } finally {
      form.removeAttribute('aria-busy');
    }
  }
  const boundModals = new WeakSet();
  function bindModal(modal) {
    if (boundModals.has(modal)) return;
    boundModals.add(modal);
    // Showing the preview, zooming or opening a mobile keyboard can shrink the
    // editable area after the browser has already scrolled to a focused field.
    const body = modal.querySelector('[data-invoice-record] .finance-task-body');
    if (body && window.ResizeObserver) {
      const refund = modal.id === 'refundModal';
      const keepFieldVisible = () => {
        const field = document.activeElement;
        if (!modal.open || !modal.contains(field)) return;
        if (!(refund && field.matches('button')) && !(body.contains(field) && field.matches('input,select,textarea'))) return;
        const panel = body.closest('.finance-inline-modal-panel').getBoundingClientRect();
        const area = body.contains(field) ? body.getBoundingClientRect() : panel;
        const control = field.getBoundingClientRect();
        if (control.top < Math.max(panel.top, area.top) || control.bottom > Math.min(panel.bottom, area.bottom)) {
          field.scrollIntoView({block:'center', behavior:'instant'});
        }
      };
      const observer = new ResizeObserver(keepFieldVisible);
      observer.observe(body);
      observer.observe(body.closest('.finance-inline-modal-panel'));
      // WebKit can scroll a textarea back to its caret after the first
      // paint. Check the full control once that scroll has settled.
      if (refund) modal.addEventListener('focusin', event => {
        requestAnimationFrame(() => requestAnimationFrame(() => {
          if (event.target === document.activeElement) keepFieldVisible();
        }));
      });
    }
    for (const eventName of ['cancel','studio:request-close']) modal.addEventListener(eventName, event => {
      event.preventDefault();
      requestClose(modal.id);
    });
    modal.addEventListener('click', event => {
      const link = event.target.closest('[data-finance-reconcile]');
      if (link && !event.defaultPrevented && event.button === 0 && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
        event.preventDefault();
        const task = state(modal.querySelector('form'));
        // Only a genuine click on this task's pinned, same-origin record can hand off.
        // Keep the phase and submission lock intact; generic leaving remains protected.
        if (event.isTrusted && ['uncertain','denied','conflict','context_error'].includes(task.phase) && task.historyUrl && link.href === task.historyUrl) {
          task.handoff = true;
          try {
            const history = new URL(task.historyUrl);
            const sameRecord = history.origin + history.pathname + history.search === location.origin + location.pathname + location.search;
            if (sameRecord && /^#(?:payment-history|provider-allocation-[1-9]\d*)$/.test(history.hash)) {
              window.history.replaceState(window.history.state, '', history.href);
              location.reload();
            } else {
              location.assign(task.historyUrl);
            }
          }
          finally { setTimeout(() => { task.handoff = false; }, 0); }
        }
        return;
      }
      if (event.target === modal || event.target.classList.contains('finance-inline-modal-backdrop')) requestClose(modal.id);
    });
    modal.addEventListener('close', () => {
      if (modal.open) return;
      const form = modal.querySelector('form');
      const task = state(form);
      cancelContext(form, task);
      modal.classList.add('hidden');
      if (!document.querySelector('dialog[data-finance-modal-root][open]')) document.body.classList.remove('overflow-hidden');
      const opener = task.opener;
      if (opener?.isConnected) requestAnimationFrame(() => window.StudioReturnFocus(modal, opener));
    });
  }
  document.querySelectorAll('dialog[data-finance-modal-root]').forEach(bindModal);
  document.addEventListener('studio:dialog-mounted', event => {
    if (event.target.matches('dialog[data-finance-modal-root]')) bindModal(event.target);
  });
  window.addEventListener('beforeunload', event => {
    const protectedTask = Array.from(document.querySelectorAll('dialog[data-finance-modal-root] form')).some(form => {
      const task = state(form);
      return !task.handoff && (['pending','uncertain'].includes(task.phase) ||
        (task.phase === 'idle' && task.baseline !== null && task.baseline !== snapshot(form)));
    });
    if (protectedTask) { event.preventDefault(); event.returnValue = ''; }
  });
  window.addEventListener('pageshow', event => {
    if (event.persisted && Array.from(document.querySelectorAll('dialog[data-finance-modal-root] form')).some(form => state(form).phase === 'confirmed')) location.reload();
  });
  window.StudioFinanceTask = {open, requestClose, submit, post, feedback, displayDates, canSubmit:form => state(form).phase === 'idle'};
})();
