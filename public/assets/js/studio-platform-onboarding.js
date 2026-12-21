/* Review clinic, administrator and plan without reading the password. */
(() => {
    'use strict';
    const form = document.getElementById('platform-onboarding');
    if (!form) return;
    const plan = form.elements.plan_id;
    const review = form.querySelectorAll('[data-onboarding-review]');
    const summary = form.querySelector('[data-plan-summary]');
    const plans = JSON.parse(summary.dataset.planSummary);
    const account = form.querySelector(form.elements.admin_email.dataset.existingNoteTarget);
    const welcome = form.querySelector('[data-existing-welcome]');
    const manual = welcome.textContent;
    function update() {
        for (const field of review) {
            const key = field.dataset.onboardingReview;
            const value = key === 'plan_id' && plan.value
                ? plan.selectedOptions[0].textContent : form.elements[key].value;
            field.textContent = value.trim() || '—';
        }
        const limits = plans[plan.value];
        summary.hidden = !limits;
        summary.querySelectorAll('dd').forEach((node, index) => node.textContent = limits?.[index] ?? '');
    }
    function updateAccount() {
        update();
        // Keep the server-rendered instructions if the lookup script did not initialize.
        if (form.elements.reviewed_admin.disabled) return;
        const state = account.dataset.state;
        welcome.textContent = state === 'existing' ? welcome.dataset.existingWelcome : state === 'new' ? manual : '';
        welcome.hidden = !welcome.textContent;
    }
    for (const type of ['input','change']) form.addEventListener(type, update);
    form.addEventListener('studio:account-state', updateAccount);
    updateAccount();
})();
