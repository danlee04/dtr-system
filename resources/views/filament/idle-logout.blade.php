{{--
    At the end of every page (AdminPanelProvider, BODY_END). Signed in: signs out after
    30 minutes without a click, key, scroll or touch (HR, 2026-12-02), everyone, Remember me
    or not, after a minute's warning with Stay signed in. The last activity is kept in
    localStorage, so every open tab shares it, and a browser closed and opened again after
    the 30 minutes (which Remember me signs straight in) is signed out at once. The sign-in
    page clears it, so a new session starts its clock afresh.
--}}
@auth
    <dialog id="dtr-idle" class="dtr-idle" aria-labelledby="dtr-idle-heading" aria-describedby="dtr-idle-text">
        <h2 id="dtr-idle-heading" class="dtr-idle-heading">Still there?</h2>
        <p id="dtr-idle-text" class="dtr-idle-text">
            You will be signed out in <strong data-dtr-idle-seconds>60</strong> seconds, as the system has had no activity.
        </p>
        <div class="dtr-idle-actions">
            <x-filament::button type="button" data-dtr-idle-stay>Stay signed in</x-filament::button>
        </div>
    </dialog>

    <script>
        (() => {
            const key = 'dtr-last-activity';
            const idleMs = {{ \App\Filament\Pages\Auth\Login::IDLE_MINUTES }} * 60 * 1000;
            const warnMs = 60 * 1000;
            const logoutUrl = @js(filament()->getLogoutUrl());
            const signedOutUrl = @js(filament()->getLoginUrl(['idle' => 1]));
            const dialog = document.getElementById('dtr-idle');
            const seconds = dialog.querySelector('[data-dtr-idle-seconds]');

            const read = () => { try { return Number(localStorage.getItem(key)) || 0; } catch { return 0; } };
            const write = (time) => { try { localStorage.setItem(key, String(time)); } catch {} };

            let last = read() || Date.now();
            let signingOut = false;
            write(last);

            const signOut = async () => {
                if (signingOut) return;
                signingOut = true;

                // Another tab may have signed out first; its session is gone either way.
                try {
                    await fetch(logoutUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                    });
                } catch {}

                location.assign(signedOutUrl);
            };

            const active = () => {
                if (signingOut) return;

                const now = Date.now();

                // Written at most every 5 seconds, so mouse moves do not hammer the storage.
                if (dialog.open || now - last > 5000) {
                    last = now;
                    write(now);
                }

                if (dialog.open) dialog.close();
            };

            const tick = () => {
                last = Math.max(last, read());
                const idle = Date.now() - last;

                if (idle >= idleMs) {
                    signOut();
                } else if (idle >= idleMs - warnMs) {
                    seconds.textContent = Math.ceil((idleMs - idle) / 1000);
                    if (! dialog.open) dialog.showModal();
                } else if (dialog.open) {
                    dialog.close();
                }
            };

            ['mousedown', 'mousemove', 'keydown', 'wheel', 'touchstart', 'scroll'].forEach((type) => {
                document.addEventListener(type, active, { capture: true, passive: true });
            });
            dialog.querySelector('[data-dtr-idle-stay]').addEventListener('click', active);
            document.addEventListener('visibilitychange', tick);
            setInterval(tick, 1000);
            tick();
        })();
    </script>
@else
    <script>
        try { localStorage.removeItem('dtr-last-activity'); } catch {}
    </script>
@endauth
