<?php
/*
 * CulturaETS — public landing page (route: /modules/culturets/public/landing.php).
 * Public, no authentication, separate from the GAzie authenticated admin area.
 * Content is real (no lorem/placeholder). Prices are packaging-based; monetary amounts
 * are configured by the billing task (Stripe), not invented here.
 */
require(__DIR__ . '/layout.php');
require(__DIR__ . '/../classes/CtCatalog.php');

$login = htmlspecialchars(CT_PUBLIC_LOGIN_URL, ENT_QUOTES, 'UTF-8');
$reg = htmlspecialchars(CT_PUBLIC_REGISTER_URL, ENT_QUOTES, 'UTF-8');

ct_public_head('CulturaETS — gestionale per ETS e organizzazioni culturali');
?>
<section class="hero" style="border-top:none">
  <div class="container">
    <h1>Il gestionale degli Enti del Terzo Settore<br>e delle organizzazioni culturali</h1>
    <p class="lead">Amministrazione, contabilità, adempimenti ETS, progetti, eventi, museo e biblioteca — in un'unica piattaforma SaaS italiana, semplice e guidata.</p>
    <div class="cta">
      <a class="btn btn-primary" href="<?php echo $reg; ?>">Registrati</a>
      <a class="btn btn-ghost" href="#prezzi">Vedi i prezzi</a>
      <a class="btn btn-ghost" href="<?php echo $login; ?>">Accedi</a>
    </div>
  </div>
</section>

<section id="funzioni">
  <div class="container">
    <h2>Funzioni principali</h2>
    <p class="section-sub">Tutto il necessario per gestire l'ente, con contabilità e fatturazione già pronte.</p>
    <div class="grid g3">
      <div class="card"><h3>Amministrazione e contabilità</h3><p>Prima nota, piano dei conti, registri IVA, libro giornale e mastro, bilancio, banche e cassa, cespiti.</p></div>
      <div class="card"><h3>Ciclo documentale</h3><p>Preventivi, ordini, DDT, fatture elettroniche attive e passive, note di credito, acquisti.</p></div>
      <div class="card"><h3>Anagrafiche e team</h3><p>Persone e organizzazioni, clienti e fornitori, ruoli preset e inviti fino agli slot del piano.</p></div>
      <div class="card"><h3>Progetti ed eventi</h3><p>Attività, budget, indicatori e valutazione d'impatto; eventi, prenotazioni e partecipanti.</p></div>
      <div class="card"><h3>Document Intelligence locale</h3><p>Caricamento documenti, OCR e AI eseguiti in locale: nessun documento inviato a servizi cloud.</p></div>
      <div class="card"><h3>Dashboard con dati reali</h3><p>Disponibilità, entrate/uscite, scadenze, documenti da incassare/pagare, progetti ed eventi.</p></div>
    </div>
  </div>
</section>

<section id="moduli">
  <div class="container">
    <h2>Moduli</h2>
    <p class="section-sub">Parti dal Gestionale Base e attiva solo gli add-on che ti servono.</p>
    <div class="grid g3">
      <?php
      $base = CtCatalog::base();
      echo '<div class="card"><span class="badge">Incluso</span><h3>' . ct_e($base['name']) . '</h3><p>' . ct_e($base['tagline']) . '</p></div>';
      foreach (CtCatalog::addons() as $addon) {
          echo '<div class="card"><h3>' . ct_e($addon['name']) . '</h3><p>' . ct_e($addon['tagline']) . '</p></div>';
      }
      ?>
    </div>
  </div>
</section>

<section id="prezzi" style="background:var(--soft)">
  <div class="container">
    <h2>Prezzi e pacchetti</h2>
    <p class="section-sub">Un abbonamento per organizzazione: base obbligatorio, add-on e slot utente extra opzionali.</p>
    <div class="grid g3">
      <?php
      $base = CtCatalog::base();
      echo '<div class="card plan"><span class="badge">Obbligatorio</span><h3>' . ct_e($base['name']) . '</h3><ul>';
      foreach ($base['features'] as $f) {
          echo '<li>' . ct_e($f) . '</li>';
      }
      echo '</ul><a class="btn btn-primary" href="' . $login . '">Inizia</a></div>';

      echo '<div class="card plan"><h3>Add-on</h3><ul>';
      foreach (CtCatalog::addons() as $addon) {
          echo '<li>' . ct_e($addon['name']) . '</li>';
      }
      echo '</ul><a class="btn btn-ghost" href="#moduli">Scopri gli add-on</a></div>';

      foreach (CtCatalog::slots() as $slot) {
          echo '<div class="card plan"><h3>' . ct_e($slot['name']) . '</h3><ul>';
          foreach ($slot['features'] as $f) {
              echo '<li>' . ct_e($f) . '</li>';
          }
          echo '</ul><a class="btn btn-ghost" href="' . $login . '">Gestisci dal profilo</a></div>';
      }
      ?>
    </div>
    <p class="section-sub" style="margin-top:16px">Il pagamento è gestito in modo sicuro tramite Stripe in fase di attivazione dell'abbonamento.</p>
  </div>
</section>

<section id="faq">
  <div class="container">
    <h2>Domande frequenti</h2>
    <div class="grid g2">
      <div>
        <details><summary>Per chi è CulturaETS?</summary><p>Per ETS, associazioni, cooperative, fondazioni, musei, biblioteche, istituti e organizzazioni culturali che vogliono un unico gestionale.</p></details>
        <details><summary>I miei dati e documenti restano privati?</summary><p>Sì. OCR e AI sono eseguiti in locale: nessun documento viene inviato a provider AI cloud.</p></details>
        <details><summary>Quanti utenti sono inclusi?</summary><p>Il Gestionale Base include 5 slot utente totali, Owner compreso. Puoi acquistare slot extra.</p></details>
      </div>
      <div>
        <details><summary>Posso attivare solo alcuni moduli?</summary><p>Sì. Parti dal Base e attivi solo gli add-on che ti servono, quando ti servono.</p></details>
        <details><summary>La contabilità è a norma?</summary><p>Il nucleo fiscale/contabile è basato su GAzie (fatture elettroniche, registri IVA, libro giornale) e viene preservato.</p></details>
        <details><summary>Gestisce gli adempimenti ETS?</summary><p>Con l'add-on ETS: RUNTS, rendiconto/bilancio ETS, relazione di missione, 5×1000, governance e trasparenza.</p></details>
      </div>
    </div>
  </div>
</section>
<?php
ct_public_foot();
