/* Native component behavior. No data fetching, account changes or business mutations. */
(() => {
 'use strict';
 const canPopover = typeof HTMLElement.prototype.showPopover === 'function';
 const errorLinks = new WeakSet();
 const menus = new WeakSet(), dates = new WeakSet(), decorated = new WeakSet(), panels = new WeakSet(), anchors = new WeakMap();
 const openPanels = new Set();
 let serial = 0;
 const items = panel => Array.from(panel.querySelectorAll('a[href],button:not(:disabled),input:not(:disabled),[tabindex="0"]')).filter(node => node.getClientRects().length && !node.closest('[hidden]'));
 const open = panel => canPopover && panel.matches(':popover-open');
 function place(panel, trigger) {
  if (!open(panel)) return;
  const box = trigger.getBoundingClientRect();
  if (box.bottom < 0 || box.top > innerHeight) { panel.hidePopover(); return; }
  const width = panel.offsetWidth, height = panel.offsetHeight;
  const inline = document.documentElement.dir === 'rtl' ? box.right - width : box.left;
  const above = box.top - height - 6;
  const top = box.bottom + 6 + height <= innerHeight - 12 || above < 12 ? box.bottom + 6 : above;
  panel.style.inset = 'auto';
  panel.style.left = Math.max(12, Math.min(inline, innerWidth - width - 12)) + 'px';
  panel.style.top = Math.max(12, Math.min(top, innerHeight - height - 12)) + 'px';
 }
 function bindPanel(panel, trigger) {
  if (panels.has(panel)) return;
  panels.add(panel); anchors.set(panel, trigger);
  if (canPopover) trigger.setAttribute('aria-expanded', String(open(panel)));
  panel.addEventListener('toggle', () => {
   const expanded = open(panel);
   trigger.setAttribute('aria-expanded', String(expanded));
   if (expanded && panel.isConnected) {
    openPanels.add(panel);
    place(panel,trigger);
   } else openPanels.delete(panel);
  });
  trigger.addEventListener('keydown', event => {
   if (!['ArrowDown', 'ArrowUp'].includes(event.key) || !canPopover) return;
   event.preventDefault();
   if (!open(panel)) trigger.click();
   place(panel, trigger);
   const all = items(panel); (event.key === 'ArrowUp' ? all.at(-1) : all[0])?.focus();
  });
 }
 function bindRow(menu) {
  if (menus.has(menu)) return;
  const trigger = menu.querySelector(':scope > button'), panel = menu.querySelector(':scope > nav');
  if (!trigger || !panel || !canPopover) return;
  menus.add(menu); panel.setAttribute('popover', 'auto'); panel.dataset.studioMenuPanel = '';
  panel.id ||= 'studio-row-menu-' + ++serial;
  trigger.setAttribute('aria-controls', panel.id); trigger.setAttribute('popovertarget',panel.id); trigger.setAttribute('aria-expanded', 'false');
  bindPanel(panel, trigger);
  panel.addEventListener('click', event => { if (event.target.closest('a,button') && open(panel)) panel.hidePopover(); });
 }
 const icons = document.getElementById('studio-action-icons')?.content;
 const iconSelector = '[data-studio-icon],[data-registry-print],[data-money-print],[data-records-print],[data-registry-csv],[data-records-csv],[data-money-export],button[data-dialog$="-create-dialog"]';
 function bindIcon(button) {
  if (decorated.has(button) || button.querySelector('svg')) return;
  const compact = !!button.dataset.studioIcon && !button.hasAttribute('data-studio-label');
  const key = button.dataset.studioIcon || (button.hasAttribute('data-dialog') ? 'plus'
   : button.matches('[data-registry-print],[data-money-print],[data-records-print]') ? 'print' : 'export');
  const icon = icons?.querySelector('.si-' + key)?.cloneNode(true);
  const label = button.getAttribute('aria-label') || button.textContent.trim();
  if (!icon || !label) return;
  decorated.add(button);
  if (compact) {
   button.setAttribute('aria-label',label);
   button.title=label;
   button.classList.add('studio-icon-action');
   button.replaceChildren(icon);
  } else button.prepend(icon);
 }
 function bindDate(input) {
  if (dates.has(input) || typeof input.showPicker !== 'function' || input.closest('.studio-date-field,.studio-time-field')) return;
  dates.add(input);
  const label = Array.from(input.labels || []).map(node => node.textContent.trim()).join(' ');
  const wrap = document.createElement('div'), button = document.createElement('button');
  wrap.className = 'studio-date-field'; button.className = 'studio-date-trigger'; button.type = 'button';
  button.setAttribute('aria-label', (document.getElementById('studio-control-labels')?.dataset.date || 'Choose date') + (label ? ': ' + label : ''));
  const calendar = icons?.querySelector('.si-calendar');
  if (calendar) button.append(calendar.cloneNode(true));
  else {
   const ns='http://www.w3.org/2000/svg',svg=document.createElementNS(ns,'svg'),path=document.createElementNS(ns,'path');
   svg.setAttribute('viewBox','0 0 24 24');svg.setAttribute('aria-hidden','true');
   path.setAttribute('d','M3 5h18v16H3zM3 10h18M8 2v6M16 2v6');
   path.setAttribute('fill','none');path.setAttribute('stroke','currentColor');path.setAttribute('stroke-width','2');
   svg.append(path);button.append(svg);
  }
  input.before(wrap); wrap.append(input, button); button.disabled = input.disabled || input.readOnly;
  button.addEventListener('click', () => { if (input.disabled || input.readOnly) return; try { input.showPicker(); } catch { input.focus(); } });
 }
 function bindTime(input) {
  if (dates.has(input) || typeof input.showPicker !== 'function' || input.closest('.studio-time-field')) return;
  dates.add(input);const wrap=document.createElement('div'),button=document.createElement('button');wrap.className='studio-time-field';button.type='button';button.className='studio-time-trigger';
  const field = input.getAttribute('aria-label') || Array.from(input.labels || [], e => e.textContent.trim()).join(' ');
  const label = document.getElementById('studio-control-labels')?.dataset.time || 'Choose time';
  button.title = field ? label + ': ' + field : label;
  button.setAttribute('aria-label',button.title);
  const ns='http://www.w3.org/2000/svg',svg=document.createElementNS(ns,'svg'),circle=document.createElementNS(ns,'circle'),path=document.createElementNS(ns,'path');for(const[k,v]of Object.entries({viewBox:'0 0 24 24',fill:'none',stroke:'currentColor','stroke-width':'1.7','aria-hidden':'true'}))svg.setAttribute(k,v);circle.setAttribute('cx','12');circle.setAttribute('cy','12');circle.setAttribute('r','9');path.setAttribute('d','M12 7v5l3 2');svg.append(circle,path);button.append(svg);input.before(wrap);wrap.append(input,button);button.disabled=input.disabled||input.readOnly;button.addEventListener('click',()=>{if(input.disabled||input.readOnly)return;try{input.showPicker();}catch{input.focus();}});
 }
 function bindErrorSummary(summary) {
  const owner=summary.closest('form') || summary.parentElement?.querySelector(':scope > form') || summary.closest('dialog')?.querySelector('form');
  if(!owner)return;
  summary.querySelectorAll('a[href^="#"]').forEach(link=>{
   if(errorLinks.has(link))return;
   let key;try{key=decodeURIComponent(link.getAttribute('href').slice(1));}catch{return;}
   const bracketKey=key.replace(/\.([^.]+)/g,'[$1]');
   const control=Array.from(owner.elements).find(field=>field.type!=='hidden'&&!field.disabled&&
    (field.name===key||field.id===key||field.name===bracketKey));
   if(!control)return;
   bindFieldError(link,control);
  });
 }
 function bindFieldError(link,control) {
  errorLinks.add(link);
  control.id||='studio-invalid-field-'+ ++serial;
  link.id||='studio-field-error-'+ ++serial;
  const focusTarget=()=>control.closest('.studio-combobox')?.querySelector('[role=combobox]')||control;
  const actual=focusTarget();
  const restore=[];
  for(const field of new Set([control,actual])){
   const invalid=field.getAttribute('aria-invalid');
   const ids=new Set((field.getAttribute('aria-describedby')||'').split(/\s+/).filter(Boolean));
   ids.add(link.id);
   field.setAttribute('aria-invalid','true');
   field.setAttribute('aria-describedby',Array.from(ids).join(' '));
   restore.push(()=>{
    const remaining=(field.getAttribute('aria-describedby')||'').split(/\s+/).filter(id=>id&&id!==link.id);
    if(remaining.length)field.setAttribute('aria-describedby',remaining.join(' '));
    else field.removeAttribute('aria-describedby');
    if(invalid===null)field.removeAttribute('aria-invalid');
    else field.setAttribute('aria-invalid',invalid);
   });
  }
  link.setAttribute('href','#'+encodeURIComponent(actual.id||control.id));
  link.addEventListener('click',event=>{
   event.preventDefault();
   if(control.closest('#optionalSection')){
    control.form?.querySelector('#optionalEnabled[aria-expanded="false"]')?.click();
   }
   for(let node=control.parentElement;node&&node!==control.form;node=node.parentElement)if(node.tagName==='DETAILS')node.open=true;
   const target=focusTarget();
   if(target.getClientRects().length){
    target.focus({preventScroll:true});
    (target.closest('.form-field')||target).scrollIntoView({block:'center'});
   }
  });
  return ()=>restore.forEach(reset=>reset());
 }
 window.StudioControls={...window.StudioControls,bindFieldError};
 const grid = document.getElementById('studio-grid-module');
 function enhance(root) {
  if (root.nodeType !== 1 && root !== document) return;
  if (grid?.isConnected && (root.matches?.('table') || root.querySelector('table'))) {
   if (document.querySelector('script[src*="/studio-grid.js"]')) grid.remove();
   else grid.replaceWith(document.importNode(grid.content, true));
  }
  if(root.matches?.('[data-native-errors],.form-notice--error'))bindErrorSummary(root);root.querySelectorAll?.('[data-native-errors],.form-notice--error').forEach(bindErrorSummary);
  if(root.matches?.('input[type=time]'))bindTime(root);root.querySelectorAll?.('input[type=time]').forEach(bindTime);
  if(root.matches?.(iconSelector))bindIcon(root);root.querySelectorAll?.(iconSelector).forEach(bindIcon);
  if (root.matches?.('.workspace-action-menu')) bindRow(root);
  root.querySelectorAll?.('.workspace-action-menu').forEach(bindRow);
  if (root.matches?.('input[type=date]')) bindDate(root);
  root.querySelectorAll?.('input[type=date]').forEach(bindDate);
  root.querySelectorAll?.('[popovertarget]:not([popovertargetaction=hide])').forEach(trigger => {
   const panel = document.getElementById(trigger.getAttribute('popovertarget'));
   if (panel?.matches('[data-studio-menu-panel]')) bindPanel(panel, trigger);
  });
 }
 document.addEventListener('keydown', event => {
  if (!canPopover || !['Escape', 'ArrowDown', 'ArrowUp', 'Home', 'End', 'Tab'].includes(event.key)) return;
  // Only Escape can dismiss a menu while focus is outside it.
  const panel = event.target.closest?.('[data-studio-menu-panel]') ||
   (event.key === 'Escape' && document.querySelector('[data-studio-menu-panel]:popover-open'));
  if (!panel || !open(panel)) return;
  const trigger = anchors.get(panel);
  if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); panel.hidePopover(); trigger?.focus(); return; }
  if (!panel.contains(event.target) || event.target.matches('input,textarea,select')) return;
  const all = items(panel), current = all.indexOf(document.activeElement);
  if (['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) {
   event.preventDefault(); event.stopPropagation();
   const index = event.key === 'Home' ? 0 : event.key === 'End' ? all.length - 1 : (current + (event.key === 'ArrowDown' ? 1 : -1) + all.length) % all.length;
   all[index]?.focus();
  } else if (event.key === 'Tab' && ((!event.shiftKey && current === all.length - 1) || (event.shiftKey && current === 0))) {
   panel.hidePopover(); trigger?.focus();
  }
 }, true);
 function positionOpenPanels() {
  for (const panel of openPanels) place(panel, anchors.get(panel));
 }
 window.addEventListener('resize', positionOpenPanels);
 window.addEventListener('scroll', event => { if (!event.target.matches?.('[data-studio-menu-panel]')) positionOpenPanels(); }, true);
 const theme = document.querySelector('meta[name=theme-color]');
 if (theme) theme.content = getComputedStyle(document.documentElement).getPropertyValue('--color-frame').trim();

 // Move the permitted links themselves so only one presentation can receive focus.
 const nav = document.getElementById('studio-nav');
 const toggle = document.querySelector('[data-sidebar-toggle]');
 if (nav && toggle && canPopover) {
  const wide = matchMedia('(min-width:1051px)');
  const list = nav.querySelector('.studio-nav-list');
  const more = nav.querySelector('[data-nav-open]');
  const panel = nav.querySelector('.more-menu');
  const item = more?.parentElement;
  const groups = panel ? [...panel.querySelectorAll('section')] : [];
  const key = 'studio.compactNavigation';
  let compact = false;
  try { compact = localStorage.getItem(key) === '1'; } catch {}
  const fitsSidebar = () => wide.matches && innerWidth / parseFloat(getComputedStyle(document.documentElement).fontSize) >= 60;
  function layout() {
   const sidebar = fitsSidebar();
   const active = document.activeElement;
   const restore = nav.contains(active) || active === toggle;
   if (panel && open(panel)) panel.hidePopover();
   nav.classList.toggle('sidebar', sidebar);
   nav.classList.toggle('compact', sidebar && compact);
   toggle.hidden = !sidebar;
   toggle.setAttribute('aria-expanded', String(sidebar && !compact));
   toggle.ariaLabel = toggle.nextElementSibling.textContent = compact ? toggle.dataset.show : toggle.dataset.hide;
   if (panel) {
    if (sidebar && item.isConnected) {
     item.remove();
     nav.append(...groups);
    } else if (!sidebar && !item.isConnected) {
     list.append(item);
     panel.append(...groups);
    }
   }
   if (restore) {
    const fallback = sidebar ? toggle : more || list.querySelector('a');
    (active.getClientRects().length ? active : fallback)?.focus();
   }
   if (sidebar) requestAnimationFrame(() => {
    if (!nav.classList.contains('sidebar')) return;
    const current = nav.querySelector('[aria-current]');
    if (current && current.offsetTop + current.offsetHeight > nav.clientHeight) {
     nav.scrollTop = current.offsetTop - nav.clientHeight / 2;
    }
   });
  }
  toggle.addEventListener('click', () => {
   compact = !compact;
   try { localStorage.setItem(key, compact ? '1' : '0'); } catch {}
   layout();
  });
  nav.addEventListener('click', event => {
   const link = event.target.closest('a[aria-current=page]');
   if (!link || event.defaultPrevented || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey
       || link.origin !== location.origin || link.pathname !== location.pathname || link.search || link.hash) return;
   // A current list shortcut must not clear an existing query reference or draft.
   event.preventDefault();
   if (panel && open(panel)) { panel.hidePopover(); more.focus(); }
  });
  wide.addEventListener('change', layout);
  // A text-size change can leave too little room for the rail at the same viewport width.
  const watch = new ResizeObserver(() => {
   if (nav.classList.contains('sidebar') !== fitsSidebar()) requestAnimationFrame(() => {
    if (nav.classList.contains('sidebar') !== fitsSidebar()) layout();
   });
  });
  watch.observe(document.documentElement);
  watch.observe(toggle.closest('.brand-row'));
  layout();
 }

 enhance(document);
 const pending = new Set(); let scheduled = false;
 new MutationObserver(records => {
  // Removing an open row can skip the native toggle event.
  for (const panel of openPanels) if (!panel.isConnected) openPanels.delete(panel);
  for (const record of records) {
   if (record.type === 'attributes') {
    const input = record.target;
    if (input.matches('input[type=date],input[type=time]')) { const button = input.closest('.studio-date-field,.studio-time-field')?.querySelector('button'); if (button) button.disabled = input.disabled || input.readOnly; }
   } else for (const node of record.addedNodes) if (node.nodeType === 1) pending.add(node);
  }
  if (!scheduled && pending.size) { scheduled = true; requestAnimationFrame(() => { scheduled = false; for (const node of pending) if (node.isConnected) enhance(node); pending.clear(); }); }
 }).observe(document.body, {childList:true,subtree:true,attributes:true,attributeFilter:['disabled','readonly']});
})();
