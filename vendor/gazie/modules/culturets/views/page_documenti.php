<?php /* CulturaETS — Documenti & AI. Vars: $orgId. */ ?>
<div class="page-head">
  <div><h1 class="page-title">Documenti &amp; AI</h1><div class="page-sub">Estrazione locale (OCR + Ollama) e revisione umana. Nessun documento esce verso il cloud.</div></div>
</div>
<div class="two-col">
  <div class="card card-pad">
    <div class="section-title" style="margin-top:0">Pipeline documentale</div>
    <ul style="margin:0;padding-left:18px;color:var(--muted);line-height:1.9">
      <li>PDF con testo → estrazione diretta</li>
      <li>Scansione/immagine → OCR locale (PaddleOCR)</li>
      <li>Testo → estrazione strutturata JSON (Ollama, locale)</li>
      <li>Validazione deterministica → <strong>revisione utente</strong> → salvataggio come fatto versionato</li>
    </ul>
    <div style="margin-top:16px;display:flex;gap:10px">
      <a class="btn btn-primary" href="document_review.php"><?php echo ic('file'); ?> Apri revisione documenti</a>
    </div>
  </div>
  <div class="note">
    <h3>Privacy by design</h3>
    <p>OCR e AI sono interamente locali: Ollama è il runtime ufficiale, nessun fallback cloud. I valori mancanti restano vuoti — non vengono mai inventati.</p>
  </div>
</div>
