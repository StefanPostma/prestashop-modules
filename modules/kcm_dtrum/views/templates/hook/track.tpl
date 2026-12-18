<script>
var kcmDtrumTrackUrl = {$kcm_dtrum_track_url nofilter};
</script>
<script>
{literal}
(function () {
    try {
        var m = document.cookie.match(/(?:^|; )(dtSN_[^=]+)=([^;]+)/);
        if (!m) { return; }
        var v = decodeURIComponent(m[2]);
        var sm = v.match(/_sn_([0-9a-f]+)_sq_(\d+)_/);
        if (!sm) { return; }
        var sessionId = sm[1] + '-' + sm[2];
        var body = 'session_id=' + encodeURIComponent(sessionId);
        if (navigator.sendBeacon) {
            var blob = new Blob([body], {type: 'application/x-www-form-urlencoded'});
            navigator.sendBeacon(kcmDtrumTrackUrl, blob);
        } else {
            fetch(kcmDtrumTrackUrl, {method: 'POST', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: body, keepalive: true, credentials: 'same-origin'}).catch(function () {});
        }
    } catch (e) { /* best effort, never block the page */ }
})();
{/literal}
</script>
