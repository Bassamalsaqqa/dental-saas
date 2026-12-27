/* A payment link uses the same authorized control as an explicit click. */
(() => {
  'use strict';

  const acknowledgement = () => document.querySelector('#settlement-result[autofocus], #payment-history[autofocus]');
  let reviewEntry;
  const consumeFragment = () => history.replaceState(history.state, '', location.pathname + location.search);

  const parseCents = raw => {
    const cleaned = normalizeDecimal(raw);
    if (!/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/.test(cleaned)) return null;
    const [whole, frac = ''] = cleaned.split('.');
    const cents = Number(whole) * 100 + Number(frac.padEnd(2, '0'));
    return Number.isSafeInteger(cents) && cents > 0 ? cents : null;
  };
  const formatCents = (cents, unit) => {
    const safe = Math.max(0, Math.round(cents));
    const whole = Math.floor(safe / 100);
    const frac = String(safe % 100).padStart(2, '0');
    return `${whole}.${frac}${unit ? ' ' + unit : ''}`;
  };
  const normalizeDecimal = value => {
    if (typeof value !== 'string') return '';
    if (window.StudioDigits) return window.StudioDigits(value).replace(/٫/g, '.').trim();
    const map = { '٠':'0','١':'1','٢':'2','٣':'3','٤':'4','٥':'5','٦':'6','٧':'7','٨':'8','٩':'9',
      '۰':'0','۱':'1','۲':'2','۳':'3','۴':'4','۵':'5','۶':'6','۷':'7','۸':'8','۹':'9','٫':'.' };
    return value.replace(/[٠-٩۰-۹٫]/g, ch => map[ch] ?? ch).trim();
  };

  let receiptLeaving = false;
  const resetReceiptSubmitState = form => {
    delete form.dataset.rlSubmitting;
    form.removeAttribute('aria-busy');
    const btn = form.querySelector('[data-rl-submit]');
    if (btn) btn.disabled = false;
  };

  // Reload can restore the old scroll offset after native autofocus; bfcache restore resets submit locks.
  window.addEventListener('pageshow', event => {
    if (event.persisted) {
      receiptLeaving = false;
      document.querySelectorAll('#receipt-links form[data-rl-form], #receipt-links form[data-rl-confirm-form]')
        .forEach(resetReceiptSubmitState);
      return;
    }
    const { hash } = location;
    const historyTarget = /^#(?:payment-history|(?:receipt|provider-allocation)-[1-9][0-9]*)$/.test(hash);
    const choices = hash === '#receipt-links' && document.getElementById('receipt-correction-heading');
    const target = historyTarget || choices ? document.getElementById(hash.slice(1)) : null;
    const params = new URLSearchParams(location.search);
    const selected = params.get('correct_receipt');
    const selectedPanel = selected && hash === '#receipt-' + selected
      ? document.getElementById('selected-receipt-actions')
      : null;
    // A success reload retains the original receipt fragment. Show what posted before offering another correction.
    const notice = acknowledgement();
    const result = selectedPanel && notice?.id === 'settlement-result' ? notice : null;
    const action = params.get('receipt_action');
    const requested = action === 'refund' ? selectedPanel?.querySelector('[data-preselect-receipt]')
      : action === 'void' ? selectedPanel?.querySelector('[data-finance-void-payment]') : null;
    const destination = result || requested || selectedPanel || choices || target || (!hash && (notice || reviewEntry));
    if (!destination) return;
    // Native fragment focus can land on the row before the grid stacks. Respect any user focus change.
    requestAnimationFrame(() => {
      if (location.hash !== hash || ![document.body, target, destination].includes(document.activeElement)) return;
      destination.focus({ preventScroll: true });
      destination.scrollIntoView({ block: 'start', behavior: 'instant' });
    });
  });

  function initReceiptLinks() {
    const root = document.getElementById('receipt-links');
    if (!root) return;

    const configEl = document.getElementById('receipt-link-config');
    let config = null;
    if (configEl) {
      try { config = JSON.parse(configEl.textContent); } catch { config = null; }
    }
    const labels = config?.labels || {};
    const unit = config?.unit || '';
    const maxReasonLen = Number(config?.maxReasonLen) || 240;

    const confirmDiscard = async message => {
      if (window.StudioDialogs?.confirm) {
        return await window.StudioDialogs.confirm(message, {
          title: labels.discardDraftTitle || '',
          confirmLabel: labels.discardAndContinue || '',
          cancelLabel: labels.keepEditing || '',
          destructive: true,
        });
      }
      if (typeof window.confirm === 'function') {
        return window.confirm(message);
      }
      return true;
    };

    // Initialize confirmation retry protection independently of edit forms.
    const confirmForm = root.querySelector('[data-rl-confirm-form]');
    confirmForm?.addEventListener('submit', event => {
      if (confirmForm.dataset.rlSubmitting === '1') {
        event.preventDefault();
        return;
      }
      receiptLeaving = true;
      confirmForm.dataset.rlSubmitting = '1';
      confirmForm.setAttribute('aria-busy', 'true');
      const btn = confirmForm.querySelector('[data-rl-submit]');
      if (btn) btn.disabled = true;
    });

    // Preserve invoice pagination on Back to correction choices when coming from the same receipt.
    const backToActions = root.querySelector('[data-rl-back-to-actions]');
    if (backToActions && document.referrer) {
      try {
        const ref = new URL(document.referrer);
        const pageParam = ref.searchParams.get('page');
        if (ref.origin === location.origin && ref.pathname === location.pathname
            && ref.searchParams.get('correct') === '1' && pageParam && /^[1-9][0-9]*$/.test(pageParam)) {
          const target = new URL(backToActions.href, location.origin);
          target.searchParams.set('page', pageParam);
          backToActions.href = target.href;
        }
      } catch {}
    }

    if (backToActions && backToActions.dataset.rlPreservesDraft !== '1') {
      backToActions.addEventListener('click', async event => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        if (confirmForm?.dataset.rlSubmitting === '1') return;
        event.preventDefault();
        if (await confirmDiscard(labels.discardPreviewMessage || labels.discardDraftMessage || '')) {
          receiptLeaving = true;
          location.assign(backToActions.href);
        }
      });
    }

    const forms = Array.from(root.querySelectorAll('form[data-rl-form]'));
    if (!forms.length) return;

    forms.forEach(form => {
      const op = form.dataset.rlForm;
      const fromSelect = form.querySelector('select[name="from"]');
      const targetSelect = form.querySelector('select[name="target"]');
      const secondSelect = form.querySelector('select[name="second"]');
      const amountInput = form.querySelector('input[name="amount"], input[name="new_amount"]');
      const splitInput = form.querySelector('input[name="split"]');
      const feedback = form.querySelector('[data-rl-feedback]');
      const submitBtn = form.querySelector('[data-rl-submit]');
      const freeCents = form.dataset.rlFreeCents ? Number(form.dataset.rlFreeCents) : null;
      const refundableCents = form.dataset.rlRefundableCents ? Number(form.dataset.rlRefundableCents) : null;
      const refundableWithReleaseCents = form.dataset.rlRefundableWithReleaseCents
        ? Number(form.dataset.rlRefundableWithReleaseCents) : refundableCents;
      const refundHelp = form.querySelector('[data-rl-refund-help]');

      const openContainingDetails = field => {
        let parentDetails = field?.closest?.('details');
        while (parentDetails) {
          parentDetails.open = true;
          parentDetails = parentDetails.parentElement?.closest?.('details');
        }
      };

      // Open collapsed ancestor <details> synchronously during native constraint validation before focus.
      form.addEventListener('invalid', event => {
        openContainingDetails(event.target);
      }, true);

      const renderRefundHelp = (template, capCents) => {
        if (capCents === null || capCents === undefined || Number.isNaN(capCents)) {
          refundHelp.replaceChildren(template);
          return;
        }
        const bdi = document.createElement('bdi');
        bdi.dir = 'ltr';
        bdi.textContent = formatCents(capCents, unit);
        const marker = '{amount}';
        const idx = template.indexOf(marker);
        if (idx === -1) {
          refundHelp.replaceChildren(template + ' (', bdi, ')');
          return;
        }
        refundHelp.replaceChildren(template.slice(0, idx), bdi, template.slice(idx + marker.length));
      };

      const syncRefundHelp = () => {
        if (op !== 'refund' || !refundHelp) return;
        const fromLinked = fromSelect?.value ? fromSelect.selectedOptions?.[0]?.dataset?.linkedCents : null;
        const linkedCount = fromSelect
          ? Array.from(fromSelect.options).filter(option => option.value !== '').length
          : 0;
        const hasMultipleSources = linkedCount > 1 || (linkedCount >= 1 && (refundableCents ?? 0) > 0);

        if (fromSelect?.value && fromLinked !== null && fromLinked !== undefined) {
          const text = hasMultipleSources
            ? (labels.refundSelectedInvoiceLimitHelp || labels.refundAmountHelp || '')
            : (labels.refundAmountHelp || '');
          renderRefundHelp(text, Number(fromLinked));
          return;
        }
        if (fromSelect?.required) {
          if (hasMultipleSources) {
            renderRefundHelp(labels.refundChooseSourceHelp || labels.refundFromRequired || '', null);
          } else {
            renderRefundHelp(labels.refundFromRequired || labels.refundAmountHelp || '', refundableWithReleaseCents);
          }
          return;
        }
        if (hasMultipleSources) {
          renderRefundHelp(labels.refundUnassignedLimitHelp || labels.refundAmountHelp || '', refundableCents);
          return;
        }
        renderRefundHelp(labels.refundAmountHelp || '', refundableCents);
      };

      const prefillReleaseAmount = () => {
        if (op === 'release' && amountInput && !amountInput.value && fromSelect?.value) {
          const linked = fromSelect.selectedOptions?.[0]?.dataset?.linkedCents;
          if (linked) amountInput.value = (Number(linked) / 100).toFixed(2);
        }
      };

      // Sync move/split exclusions.
      const primary = fromSelect && targetSelect ? fromSelect : (targetSelect && secondSelect ? targetSelect : null);
      const secondary = fromSelect && targetSelect ? targetSelect : (targetSelect && secondSelect ? secondSelect : null);
      if (primary && secondary) {
        const syncChoices = () => {
          if (primary.value && secondary.value === primary.value) {
            secondary.value = '';
            if (splitInput && form.dataset.rlHasDraft !== '1' && splitInput.value === splitInput.defaultValue) splitInput.value = '';
          }
          for (const option of secondary.options) {
            const serverIneligible = option.dataset?.rlIneligible === '1';
            option.disabled = serverIneligible || Boolean(primary.value && primary.value === option.value);
          }
        };
        primary.addEventListener('change', syncChoices);
        syncChoices();
      }

      // Refund method -> compatible liquidity account filtering.
      const refundMethod = form.querySelector('[data-rl-refund-method]');
      const refundAccount = form.querySelector('[data-rl-refund-account]');
      if (refundMethod && refundAccount) {
        const syncRefundAccounts = () => {
          const allowed = (refundMethod.selectedOptions[0]?.dataset.accounts || '').split(' ').filter(Boolean);
          for (const option of refundAccount.options) {
            option.hidden = option.disabled = Boolean(option.value && !allowed.includes(option.value));
          }
          if (allowed.length === 1) refundAccount.value = allowed[0];
          else if (refundAccount.value && !allowed.includes(refundAccount.value)) refundAccount.value = '';
        };
        refundMethod.addEventListener('change', syncRefundAccounts);
        syncRefundAccounts();
      }

      // Progressive enhancement: single canonical reason contract (max 240 chars, zero truncation or duplication).
      const reasonContainer = form.querySelector('[data-rl-reason-container]');
      const reasonInput = form.querySelector('[data-rl-reason-input]');
      const reasonChoices = config?.reasonOptions?.[op] || [];
      let reasonSelect = null;
      let reasonCustom = null;
      let detailInput = null;
      let reasonErrorField = null;

      if (reasonContainer && reasonInput && reasonChoices.length) {
        const rawField = reasonInput.closest('.rl-field');
        const reasonSelectField = document.createElement('div');
        reasonSelectField.className = 'rl-field';
        const reasonSelectId = `rl-${op}-reason-select`;
        const reasonSelectLabel = document.createElement('label');
        reasonSelectLabel.htmlFor = reasonSelectId;
        reasonSelectLabel.textContent = labels.reasonLabel || reasonContainer.querySelector('label')?.textContent || '';
        reasonSelect = document.createElement('select');
        reasonSelect.id = reasonSelectId;
        reasonSelect.required = true;
        reasonSelect.dataset.rlReasonSelect = '1';
        reasonSelect.add(new Option(labels.chooseReason || '—', ''));
        for (const text of reasonChoices) {
          reasonSelect.add(new Option(text, text));
        }
        reasonSelectField.append(reasonSelectLabel, reasonSelect);

        const customField = document.createElement('div');
        customField.className = 'rl-field';
        customField.hidden = true;
        const customId = `rl-${op}-reason-custom`;
        const customLabel = document.createElement('label');
        customLabel.htmlFor = customId;
        customLabel.textContent = labels.reasonOther || '';
        reasonCustom = document.createElement('input');
        reasonCustom.id = customId;
        reasonCustom.type = 'text';
        reasonCustom.maxLength = maxReasonLen;
        reasonCustom.dir = 'auto';
        reasonCustom.dataset.rlReasonCustom = '1';
        customField.append(customLabel, reasonCustom);

        const detailField = document.createElement('div');
        detailField.className = 'rl-field';
        const detailId = `rl-${op}-detail`;
        const detailLabel = document.createElement('label');
        detailLabel.htmlFor = detailId;
        detailLabel.textContent = labels.noteOptional || '';
        detailInput = document.createElement('input');
        detailInput.id = detailId;
        detailInput.type = 'text';
        detailInput.maxLength = maxReasonLen;
        detailInput.dir = 'auto';
        detailInput.dataset.rlDetailInput = '1';
        detailField.append(detailLabel, detailInput);

        const previewLine = document.createElement('small');
        previewLine.className = 'rl-meta rl-reason-preview';
        previewLine.setAttribute('aria-live', 'polite');

        const counterLine = document.createElement('small');
        counterLine.className = 'rl-meta rl-reason-counter';
        counterLine.dir = 'ltr';

        reasonInput.type = 'hidden';
        reasonInput.removeAttribute('list');
        if (rawField) rawField.hidden = true;

        reasonContainer.prepend(reasonSelectField, customField, detailField, previewLine, counterLine);

        const separator = ' — ';
        const validateReason = () => {
          const picked = reasonSelect.value;
          const isOther = picked === labels.reasonOther;
          customField.hidden = !isOther;
          reasonCustom.required = isOther;
          detailField.hidden = isOther;
          if (isOther) detailInput.value = '';

          const baseReason = isOther ? reasonCustom.value.trim() : picked.trim();
          const detailText = isOther ? '' : detailInput.value.trim();
          const combined = baseReason
            ? (detailText ? `${baseReason}${separator}${detailText}` : baseReason)
            : '';

          const remainingBudget = isOther
            ? maxReasonLen
            : Math.max(0, maxReasonLen - (baseReason ? baseReason.length + separator.length : 0));
          detailInput.maxLength = remainingBudget;

          reasonInput.value = combined;
          const length = combined.length;
          counterLine.textContent = (labels.reasonCounter || '{used} / {max}')
            .replace('{used}', String(length))
            .replace('{max}', String(maxReasonLen));
          previewLine.textContent = combined
            ? (labels.savedReasonPreview || '{text}').replace('{text}', combined)
            : '';

          reasonSelect.setCustomValidity('');
          reasonCustom.setCustomValidity('');
          detailInput.setCustomValidity('');
          reasonErrorField = null;

          if (length > maxReasonLen) {
            const msg = (labels.reasonTooLong || '').replace('{max}', String(maxReasonLen));
            reasonErrorField = isOther ? reasonCustom : detailInput;
            reasonErrorField.setCustomValidity(msg);
            return false;
          }
          if (!combined) {
            reasonErrorField = isOther ? reasonCustom : reasonSelect;
            return false;
          }
          return true;
        };

        reasonSelect.addEventListener('change', validateReason);
        reasonCustom.addEventListener('input', validateReason);
        detailInput.addEventListener('input', validateReason);
        form.addEventListener('submit', validateReason, true);

        const initialReason = reasonInput.value.trim();
        if (initialReason) {
          const matchedChoice = reasonChoices.find(choice =>
            choice !== labels.reasonOther && (initialReason === choice || initialReason.startsWith(choice + separator))
          );
          if (matchedChoice) {
            reasonSelect.value = matchedChoice;
            detailInput.value = initialReason.slice(matchedChoice.length + separator.length).trim();
          } else {
            reasonSelect.value = labels.reasonOther || reasonChoices[reasonChoices.length - 1];
            reasonCustom.value = initialReason;
          }
        }
        validateReason();
      }

      // Live decimal normalization, complete two-leg validation, and remaining-balance preview.
      const validateAmounts = () => {
        if (!feedback) return { ok: true, field: null };
        const clearFieldErrors = () => {
          amountInput?.setCustomValidity('');
          splitInput?.setCustomValidity('');
          targetSelect?.setCustomValidity('');
          secondSelect?.setCustomValidity('');
          fromSelect?.setCustomValidity('');
        };
        clearFieldErrors();

        let error = '';
        let errorField = null;
        let status = '';

        const normalizeField = field => {
          if (!field || field.value === '') return '';
          const norm = normalizeDecimal(field.value);
          if (norm !== field.value) {
            const caret = field.selectionStart;
            field.value = norm;
            try { field.setSelectionRange(caret, caret); } catch {}
          }
          return norm;
        };

        const amountVal = normalizeField(amountInput);
        const splitVal = normalizeField(splitInput);
        const secondId = secondSelect?.value || '';
        const amountCents = amountVal ? parseCents(amountVal) : null;
        const splitCents = splitVal ? parseCents(splitVal) : null;

        const fail = (field, message) => {
          if (error) return;
          error = message;
          errorField = field;
          field?.setCustomValidity(message);
        };

        if (amountInput && amountVal && amountCents === null) {
          fail(amountInput, labels.invalidAmount || '');
        }
        if (op === 'apply') {
          const targetOption = targetSelect?.selectedOptions?.[0];
          const secondOption = secondSelect?.selectedOptions?.[0];
          const targetDue = targetOption?.dataset?.dueCents;
          const secondDue = secondOption?.dataset?.dueCents;
          const hasSplitIntent = Boolean(secondId || splitVal);

          if (targetOption?.dataset?.rlIneligible === '1') {
            fail(targetSelect, targetOption.dataset.rlIneligibleReason || labels.destRestricted || '');
          }
          if (amountCents !== null && targetDue && amountCents > Number(targetDue)) {
            fail(amountInput, labels.amountExceedsDue || '');
          }
          if (hasSplitIntent) {
            if (!secondId) fail(secondSelect, labels.splitInvoiceRequired || '');
            else if (secondOption?.dataset?.rlIneligible === '1') fail(secondSelect, secondOption.dataset.rlIneligibleReason || labels.destRestricted || '');
            else if (targetSelect?.value && secondId === targetSelect.value) fail(secondSelect, labels.sameInvoiceError || '');

            if (!splitVal) fail(splitInput, labels.splitAmountRequired || '');
            else if (splitCents === null) fail(splitInput, labels.invalidAmount || '');
            else if (secondDue && splitCents > Number(secondDue)) fail(splitInput, labels.splitExceedsDue || '');
          }
          if (!error && amountCents !== null && freeCents !== null) {
            const totalApply = amountCents + (splitCents || 0);
            if (totalApply > freeCents) {
              fail(splitCents ? splitInput : amountInput, labels.amountExceedsFree || '');
            } else {
              const left = formatCents(freeCents - totalApply, unit);
              status = (labels.applyNextStep || '{amount}').replace('{amount}', `\u2066${left}\u2069`);
            }
          }
        } else if (op === 'move') {
          const targetOption = targetSelect?.selectedOptions?.[0];
          const linkedCents = fromSelect?.selectedOptions?.[0]?.dataset?.linkedCents;
          const targetDue = targetOption?.dataset?.dueCents;
          if (targetOption?.dataset?.rlIneligible === '1') {
            fail(targetSelect, targetOption.dataset.rlIneligibleReason || labels.destRestricted || '');
          } else if (fromSelect?.value && targetSelect?.value && fromSelect.value === targetSelect.value) {
            fail(targetSelect, labels.sameInvoiceError || '');
          } else if (amountCents !== null && linkedCents && amountCents > Number(linkedCents)) {
            fail(amountInput, labels.amountExceedsLinked || '');
          } else if (amountCents !== null && targetDue && amountCents > Number(targetDue)) {
            fail(amountInput, labels.amountExceedsDue || '');
          }
        } else if (op === 'release' && amountCents !== null) {
          const linkedCents = fromSelect?.selectedOptions?.[0]?.dataset?.linkedCents;
          if (linkedCents && amountCents > Number(linkedCents)) {
            fail(amountInput, labels.amountExceedsLinked || '');
          }
        } else if (op === 'refund') {
          if (fromSelect?.required && !fromSelect.value) {
            fail(fromSelect, labels.refundFromRequired || '');
          } else if (amountCents !== null) {
            const fromLinkedCents = fromSelect?.value ? fromSelect.selectedOptions?.[0]?.dataset?.linkedCents : null;
            if (fromSelect?.value && fromLinkedCents !== null && fromLinkedCents !== undefined) {
              if (amountCents > Number(fromLinkedCents)) {
                fail(amountInput, labels.amountExceedsLinked || '');
              }
            } else if (refundableCents !== null && amountCents > refundableCents) {
              fail(amountInput, labels.amountExceedsRefundable || '');
            }
          }
        }

        if (error) {
          feedback.textContent = error;
          feedback.dataset.error = 'true';
          feedback.hidden = false;
          return { ok: false, field: errorField };
        }
        if (status) {
          feedback.textContent = status;
          feedback.dataset.error = 'false';
          feedback.hidden = false;
        } else {
          feedback.textContent = '';
          feedback.hidden = true;
        }
        return { ok: true, field: null };
      };

      amountInput?.addEventListener('input', validateAmounts);
      splitInput?.addEventListener('input', validateAmounts);
      fromSelect?.addEventListener('change', () => {
        prefillReleaseAmount();
        syncRefundHelp();
        validateAmounts();
      });
      targetSelect?.addEventListener('change', validateAmounts);
      secondSelect?.addEventListener('change', validateAmounts);
      prefillReleaseAmount();
      syncRefundHelp();
      validateAmounts();

      const classificationInputs = Array.from(form.querySelectorAll('input[name="classification"]'));
      const classificationValue = () => {
        const picked = classificationInputs.find(el => el.checked);
        return picked ? picked.value : '';
      };
      const replacementFields = Array.from(form.querySelectorAll('[name="new_date"], [name="new_method"], [name="destination_patient"]'));
      const formSnapshot = () => JSON.stringify([
        ...replacementFields.map(field => field.value),
        fromSelect?.value || '',
        targetSelect?.value || '',
        secondSelect?.value || '',
        amountInput?.value.trim() || '',
        splitInput?.value.trim() || '',
        refundMethod?.value || '',
        refundAccount?.value || '',
        classificationValue(),
        reasonSelect ? reasonSelect.value : (reasonInput?.value.trim() || ''),
        reasonCustom?.value.trim() || '',
        detailInput?.value.trim() || '',
      ]);
      const baseline = formSnapshot();
      form.__rlIsDirty = () => form.dataset.rlSubmitting !== '1'
        && (form.dataset.rlHasDraft === '1' || formSnapshot() !== baseline);

      form.addEventListener('submit', event => {
        if (form.dataset.rlSubmitting === '1') {
          event.preventDefault();
          return;
        }
        const validation = validateAmounts();
        if (!validation.ok) {
          event.preventDefault();
          openContainingDetails(validation.field);
          validation.field?.reportValidity();
          return;
        }
        if (reasonSelect && (!reasonInput?.value.trim() || reasonInput.value.length > maxReasonLen)) {
          event.preventDefault();
          const target = reasonErrorField || reasonSelect;
          if (reasonInput && !reasonInput.value.trim()) {
            target.setCustomValidity(labels.reasonRequired || '');
          }
          openContainingDetails(target);
          target.reportValidity();
          return;
        }
        if (!form.reportValidity()) {
          event.preventDefault();
          return;
        }
        receiptLeaving = true;
        form.dataset.rlSubmitting = '1';
        form.setAttribute('aria-busy', 'true');
        if (submitBtn) submitBtn.disabled = true;
      });
    });

    const hasDirtyEdit = () => forms.some(form => Boolean(form.__rlIsDirty?.()));
    root.querySelectorAll('nav.rl-pager a, [data-rl-pager-link], [data-rl-cancel="edit"]').forEach(link => {
      link.addEventListener('click', async event => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        if (!hasDirtyEdit()) return;
        event.preventDefault();
        if (await confirmDiscard(labels.discardDraftMessage || '')) {
          receiptLeaving = true;
          location.assign(link.href);
        }
      });
    });
    window.addEventListener('beforeunload', event => {
      if (!receiptLeaving && hasDirtyEdit()) {
        event.preventDefault();
        event.returnValue = '';
      }
    });
  }

  document.addEventListener('DOMContentLoaded', () => {
    initReceiptLinks();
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
    const credit = !provider && trigger?.parentElement?.querySelector('a[data-credit-offer][href]');
    if (credit && !trigger.disabled && trigger.getAttribute('aria-disabled') !== 'true') {
      consumeFragment();
      credit.focus();
      return;
    }
    if (trigger && !trigger.disabled && trigger.getAttribute('aria-disabled') !== 'true'
        && modal?.matches('[data-finance-modal-root]') && typeof window.openFinanceModal === 'function') {
      consumeFragment();
      window.openFinanceModal(modalId, trigger);
    }
  });

  document.addEventListener('click', event => {
    const back = event.target.closest('[data-receipt-back], [data-credit-review]');
    if (back && !back.disabled) {
      const modal = back.closest('dialog');
      const target = new URL(back.dataset.creditReview || back.dataset.receiptBack, location.href);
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
      const modal = document.getElementById(id);
      if (id === 'refundModal' && modal) {
        const refundForm = modal.querySelector('#invoiceRefundForm');
        if (refundForm) {
          const preselect = open.dataset.preselectReceipt && /^[1-9][0-9]*$/.test(open.dataset.preselectReceipt)
            ? open.dataset.preselectReceipt
            : '';
          if (preselect) refundForm.dataset.preselectReceipt = preselect;
          else delete refundForm.dataset.preselectReceipt;
          const expectedInput = refundForm.querySelector('[data-expected-receipt-id]');
          if (expectedInput) expectedInput.value = preselect;
        }
      }
      if (modal?.matches('[data-finance-modal-root]')) window.openFinanceModal?.(id, open);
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
