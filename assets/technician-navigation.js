/* Keep local navigation responsive while portal data is loading. */
(() => {
    function showView() {
        const requested = location.hash.slice(1);
        const view = ['jobs', 'logs', 'profile'].includes(requested) ? requested : 'jobs';
        document.querySelectorAll('.content > .view').forEach(section => {
            section.classList.toggle('active', section.id === 'view-' + view);
        });
        document.querySelectorAll('[data-tech-view]').forEach(link => {
            const active = link.dataset.techView === view;
            link.classList.toggle('active', active);
            if (active) link.setAttribute('aria-current', 'page');
            else link.removeAttribute('aria-current');
        });
    }
    document.querySelectorAll('[data-tech-view]').forEach(link => {
        link.addEventListener('click', event => {
            if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            history.replaceState(null, '', link.getAttribute('href'));
            showView();
        });
    });
    window.addEventListener('hashchange', showView);
    showView();
})();
