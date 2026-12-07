{{--
    Device-bound sessions (docs/hub/sessions.md): when this browser's hub
    session ends somewhere else (unpaired computer, "Sign out everywhere"),
    the tab reloads and EnsureHubSessionActive sends it to the landing page.
    Needs Laravel Echo on the page (window.Echo); without it, the next click
    does the same. The sid is an identifier, not a secret.
--}}
@php($sid = session(\Kukux\DigitalSignature\Hub\Sessions\HubSessions::SESSION_KEY))
@if (is_string($sid) && auth()->check())
    <script>
        (() => {
            const sid = @js($sid);
            const channel = @js(\Kukux\DigitalSignature\Hub\Sessions\HubSessionsChanged::userChannel((int) auth()->id()));
            let tries = 0;
            const listen = () => {
                if (!window.Echo) {
                    if (++tries < 20) setTimeout(listen, 500);
                    return;
                }
                window.Echo.private(channel).listen('.hub-sessions.changed', (e) => {
                    if (e && e.what === 'ended' && Array.isArray(e.sids) && e.sids.includes(sid)) window.location.reload();
                });
            };
            listen();
        })();
    </script>
@endif
