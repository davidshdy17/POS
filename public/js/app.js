'use strict';
const toggle = document.querySelector('#menu-toggle');
const sidebar = document.querySelector('#sidebar');
const mobile = window.matchMedia('(max-width: 760px)');
function setMenu(open) {
    document.body.classList.toggle('menu-open', open);
    toggle?.setAttribute('aria-expanded', String(open));
    if (sidebar) sidebar.inert = mobile.matches && !open;
}
mobile.addEventListener('change', () => setMenu(false));
setMenu(false);
toggle?.addEventListener('click', () => setMenu(!document.body.classList.contains('menu-open')));
document.querySelector('#sidebar-overlay')?.addEventListener('click', () => setMenu(false));
document.addEventListener('keydown', e => { if (e.key === 'Escape') setMenu(false); });
document.querySelector('#print-button')?.addEventListener('click', () => window.print());
document.querySelectorAll('form[data-confirm]').forEach(form => {
    form.addEventListener('submit', e => { if (!window.confirm(form.dataset.confirm)) e.preventDefault(); });
});
