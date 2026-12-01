{{--
    The sign-in page's welcome panel, right of the form (HR's reference, 2026-12-01): the
    seal, the app's name, what it is for, and a card for the two who use it. Words only, no
    figures, so the page gives nothing away before sign-in. Hidden under 1024px wide.
--}}
<aside class="dtr-login-aside">
    <div class="dtr-login-aside-mark">
        <img src="{{ asset('images/trc-caraga-logo.png') }}" alt="" width="132" height="132">
    </div>

    <div class="dtr-login-aside-copy">
        <p class="dtr-login-aside-kicker">DTRC Caraga</p>
        <h2 class="dtr-login-aside-heading">Welcome to {{ filament()->getBrandName() }}</h2>
        <p class="dtr-login-aside-text">The daily time records, leave and leave credits of DTRC Caraga.</p>
    </div>

    <div class="dtr-login-aside-card">
        <h3 class="dtr-login-aside-card-heading">Your DTR and leave, in one place</h3>
        <p class="dtr-login-aside-card-text">Employees see their own DTR, leave balance and history. HR checks each month's DTRs and leave.</p>
    </div>
</aside>
