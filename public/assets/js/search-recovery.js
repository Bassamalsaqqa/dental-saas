/* Keep error state local to each picker and leave the unfinished form open. */
window.searchRecovery = function (status) {
    const ar = document.documentElement.lang === 'ar';
    if (status === 401) return ar
        ? 'انتهت الجلسة. اترك النموذج مفتوحًا وسجّل الدخول في علامة تبويب أخرى، ثم أعد البحث.'
        : 'Session expired. Keep this form open, sign in on another tab, then search again.';
    if (status === 403) return ar
        ? 'لا تملك صلاحية البحث. راجع مسؤول العيادة.'
        : 'Search access denied. Ask your clinic administrator for access.';
    return ar ? 'تعذر البحث الآن. حاول مجددًا.' : 'Search unavailable. Try again.';
};

window.searchTransport = function (options) {
    let status;
    options.language.errorLoading = () => window.searchRecovery(status);
    return (params, success, failure) => {
        if (params.data?.__skip) {
            success({ results: [], total: 0, pagination: { more: false } });
            return { abort() {} };
        }
        const request = window.jQuery.ajax(params);
        request.done(success).fail((xhr, reason, error) => {
            if (reason === 'abort') return;
            status = xhr.status;
            failure(xhr, reason, error);
        });
        return request;
    };
};
