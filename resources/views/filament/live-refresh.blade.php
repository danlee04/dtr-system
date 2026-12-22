{{--
    At the end of every page (AdminPanelProvider, BODY_END). Signed in: asks every 15 seconds
    whether a record changed anywhere (DataVersion) and, once one has, refreshes the page's
    Livewire components where they stand, so a page left open shows what others changed (HR,
    2026-12-22). It waits while someone is busy on the page, with a modal or a dropdown open
    or the cursor in a field: a refresh sends what is in the fields, and would apply filters
    not yet applied. A hidden tab does not ask; it asks again as soon as it is shown.
--}}
@auth
    <script>
        (() => {
            const url = @js(route('data-version'));
            let seen = @js(\App\Services\DataVersion::current());
            let stale = false;

            const busy = () =>
                document.querySelector('.fi-modal-open, dialog[open]') !== null
                || [...document.querySelectorAll('.fi-dropdown-panel')].some((panel) => panel.getClientRects().length > 0)
                || document.activeElement?.matches('input:not([type=checkbox], [type=radio], [type=button], [type=submit]), textarea, select, [contenteditable=true]');

            const check = async () => {
                if (document.hidden) return;

                try {
                    const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

                    // Signed out or deactivated: the page has nothing to refresh to.
                    if (! response.ok) return;

                    const { version } = await response.json();
                    stale ||= version !== seen;
                    seen = version;
                } catch {
                    return;
                }

                if (stale && ! busy() && window.Livewire) {
                    stale = false;
                    // Livewire 4 hands back the components themselves, each with its $wire.
                    window.Livewire.all().forEach((component) => component.$wire.$refresh());
                }
            };

            setInterval(check, 15000);
            document.addEventListener('visibilitychange', check);
        })();
    </script>
@endauth
