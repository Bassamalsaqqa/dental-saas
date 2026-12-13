// Evaluate in a signed-in, populated synthetic Studio page after requests settle.
// Returns counts only. Never submits a form or changes a selection.
(() => {
    if (!['127.0.0.1', 'localhost'].includes(location.hostname)) throw Error('Synthetic loopback only');
    const all = selector => Array.from(document.querySelectorAll(selector));
    const failures = [];
    const check = (condition, rule) => { if (!condition) failures.push(rule); };
    check(document.querySelector('main') && !location.pathname.includes('/auth/'), 'signed-in page');
    check(document.documentElement.scrollWidth <= innerWidth + 1, 'horizontal overflow');
    check(!document.querySelector('main details'), 'no concealed workflows');
    check((document.documentElement.lang === 'ar') === (document.documentElement.dir === 'rtl'), 'direction');
    for (const select of all('#clinical-size,#directory-size,#money-length,#stock-size,#records-size')) {
        check(select.value === '100', select.id);
    }
    for (const retry of all('[id$="-retry"]')) check(!retry.getClientRects().length, retry.id);
    const rows = all('tbody tr');
    if (['/patients', '/treatments', '/finance', '/examinations'].includes(location.pathname)) {
        check(rows.length > 0 && rows.some(row => row.querySelector('button,a')), 'actionable records');
    }
    if (location.pathname === '/settings') {
        check(all('.settings-navigation [aria-current="page"]').length === 1, 'one active setting');
        check(!document.querySelector('.settings-subnavigation'), 'single navigation');
    }
    if (location.pathname === '/finance/statements' && !location.search.includes('date=')) {
        check(all('input[type=date]').every(field => !field.value), 'all history');
    }
    const luminance = color => {
        const channels = color.match(/[\d.]+/g).slice(0, 3).map(n => Number(n) / 255)
            .map(n => n <= .04045 ? n / 12.92 : ((n + .055) / 1.055) ** 2.4);
        return channels[0] * .2126 + channels[1] * .7152 + channels[2] * .0722;
    };
    function contrast(a,b) {
        const x = luminance(a), y = luminance(b);
        return (Math.max(x,y)+.05) / (Math.min(x,y)+.05);
    }
    let checked = 0;
    const visible = node => node.checkVisibility({visibilityProperty:true, opacityProperty:true});
    for (const button of all('.button,.search-trigger,.command-result,.studio-icon-action,.studio-row-menu-trigger')) {
        if (!visible(button) || button.matches(':disabled,[aria-disabled=true]')) continue;
        const style = getComputedStyle(button);
        const fill = style.backgroundColor;
        const label = button.className;
        let parent = button.parentElement;
        while (parent && getComputedStyle(parent).backgroundColor === 'rgba(0, 0, 0, 0)') parent = parent.parentElement;
        const surface = parent && getComputedStyle(parent).backgroundColor;
        if (button.matches('.secondary,.search-trigger,.command-result,.studio-icon-action,.studio-row-menu-trigger')) {
            check(style.borderTopWidth === '0px' && !style.boxShadow.includes('inset'), 'permanent stroke ' + label);
            check(fill.startsWith('rgb(') && (!surface || contrast(fill,surface) >= 1.15), 'blended fill ' + label);
        }
        const background = fill.startsWith('rgb(') ? fill : surface;
        if (!background) continue;
        if (button.textContent.trim()) check(contrast(style.color,background) >= 4.5, 'text contrast ' + label);
        const icon = button.querySelector('svg');
        if (icon) check(visible(icon) && icon.getBoundingClientRect().width > 0 && contrast(getComputedStyle(icon).color,background) >= 3, 'icon ' + label);
        checked++;
    }
    return {checked, path: location.pathname, width: innerWidth, locale: document.documentElement.lang, rows: rows.length, failures: [...new Set(failures)]};
})()
