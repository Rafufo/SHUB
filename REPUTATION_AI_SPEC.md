# Add-on Reputation & AI

## Sorgenti

Ogni connector deve dichiarare:
- source;
- auth type;
- API ufficiale/import;
- rate limits;
- collected metrics;
- last sync;
- status.

No scraping non autorizzato come requisito core.

## Reputation metrics
- mentions;
- reviews;
- rating;
- sentiment;
- engagement;
- reach quando disponibile;
- follower trend;
- content frequency;
- web discoverability;
- press mentions importate/configurate.

## Reputation score
Se implementato:
- componenti visibili;
- pesi visibili;
- periodo;
- confidence;
- missing-data handling.
Mai “numero magico”.

## Ollama
Sentiment, topic extraction e sintesi in locale.
Per dataset grandi:
- preprocessing deterministico;
- batch;
- caching;
- versioned model output.

## Campaign
- objective;
- audience;
- message;
- channels;
- format;
- CTA;
- budget suggestion;
- KPI;
- content drafts;
- approval status.

Workflow:
DRAFT -> HUMAN_REVIEW -> APPROVED -> SCHEDULED -> PUBLISHED -> RESULTS -> ANALYSIS.

V1 non autopubblica senza conferma esplicita.

## Decision Support
- decision;
- alternatives;
- criteria;
- weights;
- evidence;
- score;
- sensitivity/basic scenario;
- recommendation;
- confidence.

L'AI spiega, non sostituisce i dati.

## Knowledge/RAG
Documenti approvati -> chunks -> local embeddings -> local vector index -> retrieval -> Ollama.
Risposte con riferimenti interni ai documenti.
No hallucinated organization facts.
