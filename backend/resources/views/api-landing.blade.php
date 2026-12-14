<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="An overview of the Cansi House 3 restaurant ordering API.">
    <title>Cansi House 3 | API overview</title>
    <style>
        :root {
            color-scheme: light;
            --burgundy: #8f1018;
            --deep-red: #5b0b10;
            --gold: #f2b91b;
            --cream: #fff4d8;
            --ivory: #fffdf5;
            --brown: #321a12;
            --muted: #674b3e;
            --border: #e7d8b7;
            --green: #176b36;
        }
        * { box-sizing: border-box; }
        html { scroll-behavior: smooth; }
        body { margin: 0; background: var(--cream); color: var(--brown); font-family: system-ui, -apple-system, "Segoe UI", sans-serif; line-height: 1.6; }
        a { color: inherit; }
        a:focus-visible { outline: 3px solid var(--gold); outline-offset: 4px; }
        .shell { width: min(1120px, calc(100% - 40px)); margin: 0 auto; }
        .header { background: var(--ivory); border-bottom: 1px solid var(--border); }
        .header-inner { min-height: 76px; display: flex; align-items: center; justify-content: space-between; gap: 20px; }
        .brand { display: flex; align-items: center; gap: 12px; text-decoration: none; line-height: 1.2; }
        .brand-mark { width: 42px; height: 42px; display: grid; place-items: center; border-radius: 12px; background: var(--burgundy); color: white; font-weight: 800; letter-spacing: -.05em; }
        .brand-name { font-weight: 800; }
        .brand-subtitle { display: block; color: var(--muted); font-size: .75rem; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; }
        nav { display: flex; flex-wrap: wrap; gap: 24px; font-size: .9rem; font-weight: 650; }
        nav a { text-decoration: none; }
        nav a:hover { color: var(--burgundy); text-decoration: underline; }
        .hero { background: var(--deep-red); color: var(--ivory); }
        .hero-inner { display: grid; grid-template-columns: 1.3fr 1fr; gap: 70px; align-items: center; padding: 78px 0 84px; }
        .eyebrow { color: var(--gold); font-size: .76rem; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; }
        h1, h2, h3, p { margin-top: 0; }
        h1 { max-width: 650px; margin: 14px 0 18px; font-size: clamp(2.6rem, 5vw, 4.4rem); line-height: 1.06; letter-spacing: -.045em; }
        .hero-copy { max-width: 570px; color: #f7e4dc; font-size: 1.08rem; }
        .actions { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 28px; }
        .button { display: inline-flex; min-height: 46px; align-items: center; justify-content: center; padding: 10px 20px; border: 1px solid transparent; border-radius: 8px; background: var(--gold); color: var(--brown); font-size: .9rem; font-weight: 750; text-decoration: none; }
        .button.secondary { border-color: #b98c82; background: transparent; color: var(--ivory); }
        .button:hover { filter: brightness(.95); }
        .hero-panel { padding: 25px; border: 1px solid #aa7473; border-radius: 16px; background: #6d171b; }
        .hero-panel-title { margin: 0 0 18px; font-size: .8rem; font-weight: 750; letter-spacing: .08em; text-transform: uppercase; }
        .panel-row { display: flex; justify-content: space-between; gap: 20px; padding: 13px 0; border-top: 1px solid #a76767; font-size: .9rem; }
        .panel-row span { color: #f1d8d1; }
        code, pre { font-family: ui-monospace, SFMono-Regular, Consolas, monospace; }
        .hero-panel code { color: white; font-size: .86rem; overflow-wrap: anywhere; }
        main section { padding: 74px 0; scroll-margin-top: 20px; }
        main section + section { border-top: 1px solid var(--border); }
        .section-heading { max-width: 680px; margin-bottom: 30px; }
        .section-label { color: var(--burgundy); font-size: .75rem; font-weight: 800; letter-spacing: .13em; text-transform: uppercase; }
        h2 { margin: 8px 0 10px; font-size: clamp(1.8rem, 3vw, 2.45rem); line-height: 1.15; letter-spacing: -.03em; }
        .section-heading p, .card p, .note { color: var(--muted); }
        .grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 16px; }
        .card { padding: 25px; border: 1px solid var(--border); border-radius: 12px; background: var(--ivory); }
        .card h3 { margin: 14px 0 8px; font-size: 1.05rem; }
        .card p { margin-bottom: 0; font-size: .92rem; }
        .number { display: grid; width: 34px; height: 34px; place-items: center; border-radius: 9px; background: #f8e6bf; color: var(--deep-red); font-weight: 800; }
        .reference { display: grid; grid-template-columns: 1fr 1fr; gap: 28px; align-items: start; }
        .endpoint-list { overflow: hidden; border: 1px solid var(--border); border-radius: 12px; background: var(--ivory); }
        .endpoint { display: flex; align-items: flex-start; gap: 12px; padding: 17px 19px; }
        .endpoint + .endpoint { border-top: 1px solid var(--border); }
        .method { flex: 0 0 54px; padding: 3px 6px; border-radius: 5px; background: #e1efe4; color: #14562c; font-size: .72rem; font-weight: 800; text-align: center; }
        .method.post { background: #f8e5c4; color: #774600; }
        .endpoint code { display: block; font-size: .84rem; font-weight: 700; overflow-wrap: anywhere; }
        .endpoint p { margin: 3px 0 0; color: var(--muted); font-size: .84rem; }
        .example { padding: 24px; border-radius: 12px; background: #321a12; color: #fff6e8; }
        .example h3 { margin-bottom: 8px; font-size: 1rem; }
        .example p { color: #e8d8c8; font-size: .88rem; }
        pre { margin: 16px 0; padding: 16px; overflow-x: auto; border: 1px solid #6c4a39; border-radius: 8px; background: #23110c; font-size: .85rem; line-height: 1.65; }
        .example .example-note { margin: 0; font-size: .8rem; }
        .notice { margin-top: 22px; padding: 17px 20px; border-left: 4px solid var(--green); border-radius: 0 8px 8px 0; background: var(--ivory); }
        .notice p { margin: 4px 0 0; font-size: .9rem; }
        footer { padding: 24px 0; border-top: 1px solid var(--border); background: var(--ivory); color: var(--muted); font-size: .85rem; }
        .footer-inner { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 8px; }
        @media (max-width: 760px) {
            .header-inner { padding: 16px 0; flex-wrap: wrap; }
            nav { gap: 16px; }
            .hero-inner, .reference { grid-template-columns: 1fr; gap: 26px; }
            .hero-inner { padding: 55px 0; }
            main section { padding: 54px 0; }
            .grid { grid-template-columns: 1fr; }
        }
        @media (prefers-reduced-motion: reduce) { html { scroll-behavior: auto; } }
    </style>
</head>
<body>
    <header class="header">
        <div class="shell header-inner">
            <a class="brand" href="#top" aria-label="Cansi House 3 API overview">
                <span class="brand-mark" aria-hidden="true">CH</span>
                <span><span class="brand-name">Cansi House 3</span><span class="brand-subtitle">Developer overview</span></span>
            </a>
            <nav aria-label="Page navigation">
                <a href="#getting-started">Getting started</a>
                <a href="#endpoints">Endpoints</a>
                <a href="#security">Security</a>
            </nav>
        </div>
    </header>

    <main id="top">
        <div class="hero">
            <div class="shell hero-inner">
                <div>
                    <span class="eyebrow">Restaurant ordering · API v1</span>
                    <h1>From table to<br>order, connected.</h1>
                    <p class="hero-copy">A quick introduction to the API behind Cansi House 3's table ordering and restaurant operations.</p>
                    <div class="actions">
                        <a class="button" href="#getting-started">Get started</a>
                        <a class="button secondary" href="#endpoints">Explore endpoints</a>
                    </div>
                </div>
                <aside class="hero-panel" aria-label="API at a glance">
                    <p class="hero-panel-title">At a glance</p>
                    <div class="panel-row"><span>API prefix</span><code>/api/v1</code></div>
                    <div class="panel-row"><span>Data format</span><strong>JSON</strong></div>
                    <div class="panel-row"><span>Staff access</span><strong>Session cookies</strong></div>
                    <div class="panel-row"><span>Customer access</span><strong>Table QR session</strong></div>
                </aside>
            </div>
        </div>

        <section id="getting-started">
            <div class="shell">
                <div class="section-heading">
                    <span class="section-label">Getting started</span>
                    <h2>Built around the restaurant.</h2>
                    <p>The API supports customer ordering and staff workflows. Access depends on the type of session and the permissions assigned to the user.</p>
                </div>
                <div class="grid">
                    <article class="card"><span class="number">01</span><h3>Start a session</h3><p>Staff sign in with their credentials. Customers scan a table QR to start or join that table's dining session.</p></article>
                    <article class="card"><span class="number">02</span><h3>Browse the menu</h3><p>Customers with a valid table session can retrieve the current menu, including available items and modifiers.</p></article>
                    <article class="card"><span class="number">03</span><h3>Place an order</h3><p>Orders are checked and priced by the server, then sent to staff for verification. Ordering must be enabled by the restaurant.</p></article>
                </div>
            </div>
        </section>

        <section id="endpoints">
            <div class="shell">
                <div class="section-heading">
                    <span class="section-label">Selected endpoints</span>
                    <h2>A small API reference.</h2>
                    <p>These are selected implemented routes, not the complete internal reference. Paths are relative to the configured API origin.</p>
                </div>
                <div class="reference">
                    <div class="endpoint-list" aria-label="Selected API endpoints">
                        <div class="endpoint"><span class="method post">POST</span><div><code>/api/v1/auth/login</code><p>Sign in a staff user with a first-party session.</p></div></div>
                        <div class="endpoint"><span class="method">GET</span><div><code>/api/v1/auth/me</code><p>Get the current authenticated staff user.</p></div></div>
                        <div class="endpoint"><span class="method post">POST</span><div><code>/api/v1/customer/table-sessions</code><p>Exchange a valid table QR token for customer access.</p></div></div>
                        <div class="endpoint"><span class="method">GET</span><div><code>/api/v1/customer/menu</code><p>Get the menu for the current customer session.</p></div></div>
                        <div class="endpoint"><span class="method post">POST</span><div><code>/api/v1/customer/orders</code><p>Submit an order for the current table session.</p></div></div>
                    </div>
                    <div>
                        <div class="example">
                            <h3>Example: table QR exchange</h3>
                            <p>With a first-party session and CSRF protection initialized, send the QR token in the request body:</p>
                            <pre><code>POST /api/v1/customer/table-sessions
Content-Type: application/json
X-XSRF-TOKEN: &lt;decoded CSRF cookie&gt;

{
  "token": "&lt;table QR token&gt;"
}</code></pre>
                            <p class="example-note">Keep QR tokens private. The response sets an HTTP-only customer access cookie; include cookies on subsequent requests.</p>
                        </div>
                        <p class="note">The customer order endpoint also requires an <code>Idempotency-Key</code> header. Availability and prices are validated by the server.</p>
                    </div>
                </div>
            </div>
        </section>

        <section id="security">
            <div class="shell">
                <div class="section-heading">
                    <span class="section-label">Access &amp; security</span>
                    <h2>Sessions, not API keys.</h2>
                    <p>The browser integration uses Laravel's first-party session authentication rather than bearer tokens.</p>
                </div>
                <div class="grid">
                    <article class="card"><h3>CSRF protection</h3><p>First request <code>GET /sanctum/csrf-cookie</code>. Send the URL-decoded <code>XSRF-TOKEN</code> cookie as <code>X-XSRF-TOKEN</code> on state-changing requests, and include cookies.</p></article>
                    <article class="card"><h3>Permission checks</h3><p>Staff endpoints require an active account and appropriate server-side permissions. A customer session only grants access to its table's shared order.</p></article>
                    <article class="card"><h3>Secure connections</h3><p>Use HTTPS in production. First-party origins, secure cookies and proxy routing must be configured for the deployment.</p></article>
                </div>
                <div class="notice"><strong>Health check</strong><p><code>GET /up</code> checks whether the application can boot. It does not check database connectivity.</p></div>
            </div>
        </section>
    </main>
    <footer><div class="shell footer-inner"><span><strong>Cansi House 3</strong> · API overview</span><span>For integration details, contact the system administrator.</span></div></footer>
</body>
</html>
