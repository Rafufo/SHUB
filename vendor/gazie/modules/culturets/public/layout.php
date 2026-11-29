<?php
/*
 * CulturaETS — public layout (marketing area), fully separate from the authenticated
 * GAzie admin theme. No datlib/session: these pages are public and DB-free.
 * Self-contained CSS (no external CDN) so the landing renders offline and fast.
 */
/**
 * HTML-escape helper for public templates.
 *
 * @param  string $s
 * @return string
 */
function ct_e($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

if (!defined('CT_PUBLIC_LOGIN_URL')) {
    // Real auth entry point of the underlying app (GAzie login).
    define('CT_PUBLIC_LOGIN_URL', '../../root/admin.php');
}
if (!defined('CT_PUBLIC_REGISTER_URL')) {
    // Funnel: choose a plan on the pricing section, then proceed to checkout/registration
    // (wired by the billing task). Anchors to a real section, never a dead link.
    define('CT_PUBLIC_REGISTER_URL', '#prezzi');
}

/**
 * Render the public page head + opening chrome (header/nav).
 *
 * @param string $title Page <title>
 * @return void
 */
function ct_public_head($title = 'CulturaETS')
{
    header('Content-Type: text/html; charset=utf-8');
    $t = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $login = htmlspecialchars(CT_PUBLIC_LOGIN_URL, ENT_QUOTES, 'UTF-8');
    $reg = htmlspecialchars(CT_PUBLIC_REGISTER_URL, ENT_QUOTES, 'UTF-8');
    echo <<<HTML
<!doctype html>
<html lang="it">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="description" content="CulturaETS: il gestionale SaaS italiano per Enti del Terzo Settore e organizzazioni culturali.">
<title>$t</title>
<style>
:root{--bg:#ffffff;--ink:#1c2530;--muted:#5b6675;--brand:#6a2c70;--brand2:#b83b5e;--line:#e7e9ee;--soft:#f6f4f9}
*{box-sizing:border-box}
body{margin:0;font:16px/1.55 system-ui,Segoe UI,Roboto,Arial,sans-serif;color:var(--ink);background:var(--bg)}
a{color:var(--brand)}
.container{max-width:1080px;margin:0 auto;padding:0 20px}
header.site{position:sticky;top:0;background:rgba(255,255,255,.92);backdrop-filter:saturate(1.2) blur(6px);border-bottom:1px solid var(--line);z-index:10}
.nav{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:14px 0}
.brand{font-weight:800;font-size:1.15rem;color:var(--brand);letter-spacing:.2px}
.brand span{color:var(--brand2)}
.nav nav{display:flex;align-items:center;gap:18px;flex-wrap:wrap}
.nav a{text-decoration:none;color:var(--ink)}
.btn{display:inline-block;padding:10px 18px;border-radius:8px;font-weight:600;text-decoration:none}
.btn-primary{background:var(--brand);color:#fff}
.btn-primary:hover{background:#57224f}
.btn-ghost{border:1px solid var(--line);color:var(--ink)}
.btn:focus-visible,a:focus-visible{outline:3px solid #b83b5e55;outline-offset:2px}
.hero{background:linear-gradient(160deg,var(--soft),#fff);padding:64px 0 40px}
.hero h1{font-size:2.4rem;line-height:1.15;margin:.2em 0}
.hero p.lead{font-size:1.2rem;color:var(--muted);max-width:42ch}
.hero .cta{display:flex;gap:12px;flex-wrap:wrap;margin-top:22px}
section{padding:48px 0;border-top:1px solid var(--line)}
h2{font-size:1.7rem;margin:0 0 6px}
.section-sub{color:var(--muted);margin:0 0 26px}
.grid{display:grid;gap:18px}
.g3{grid-template-columns:repeat(3,1fr)}
.g2{grid-template-columns:repeat(2,1fr)}
.card{border:1px solid var(--line);border-radius:12px;padding:20px;background:#fff}
.card h3{margin:.1em 0 .4em;font-size:1.1rem}
.card p{margin:0;color:var(--muted)}
.badge{display:inline-block;font-size:.75rem;font-weight:700;color:#fff;background:var(--brand2);border-radius:999px;padding:3px 10px;margin-bottom:8px}
.plan{display:flex;flex-direction:column}
.plan ul{margin:12px 0 18px;padding-left:18px;color:var(--muted)}
.plan .btn{margin-top:auto}
details{border:1px solid var(--line);border-radius:10px;padding:12px 16px;margin-bottom:10px}
details summary{font-weight:600;cursor:pointer}
footer.site{border-top:1px solid var(--line);padding:28px 0;color:var(--muted);font-size:.9rem}
@media(max-width:820px){.g3{grid-template-columns:1fr}.g2{grid-template-columns:1fr}.hero h1{font-size:1.9rem}}
</style>
</head>
<body>
<header class="site"><div class="container nav">
<div class="brand">Cultura<span>ETS</span></div>
<nav aria-label="Principale">
<a href="#funzioni">Funzioni</a>
<a href="#moduli">Moduli</a>
<a href="#prezzi">Prezzi</a>
<a href="#faq">FAQ</a>
<a class="btn btn-ghost" href="$login">Accedi</a>
<a class="btn btn-primary" href="$reg">Registrati</a>
</nav>
</div></header>
<main>
HTML;
}

/**
 * Render the public footer + closing chrome.
 *
 * @return void
 */
function ct_public_foot()
{
    $year = date('Y');
    echo <<<HTML
</main>
<footer class="site"><div class="container">
CulturaETS — gestionale SaaS per Enti del Terzo Settore e organizzazioni culturali.
Costruito su GAzie (GPL-2.0). &copy; $year.
</div></footer>
</body>
</html>
HTML;
}
