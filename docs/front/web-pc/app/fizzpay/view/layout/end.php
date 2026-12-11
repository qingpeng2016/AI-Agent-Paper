</main></div>
<script>
(function () {
    if (window.top !== window.self) return;
    if (!document.body.classList.contains('platform-team')) return;
    var path = location.pathname || '';
    if (path.indexOf('/fizzpay/') !== 0 || path.indexOf('/fizzpay/console/') === 0) return;
    if ((location.search || '').indexOf('panel=1') < 0) return;
    location.replace('/fizzpay/console/index.html#' + path + (location.search || ''));
})();
</script>
<script src="/static/team.js?v=platform-team-7"></script></body></html>
