# Schemi per la verifica offline

- [Agenzia delle Entrate, schema fattura ordinaria 1.2.3](https://www.agenziaentrate.gov.it/portale/documents/d/guest/schema_vfpr12_v1-2-3): in `ordinary.xsd` il solo riferimento allo schema XML Signature è stato reso relativo al file locale.
- [W3C, XML Signature schema](https://www.w3.org/TR/2002/REC-xmldsig-core-20020212/xmldsig-core-schema.xsd): in `xmldsig-core-schema.xsd` è stata rimossa la dichiarazione DOCTYPE, che puntava a una DTD remota. Il namespace della firma è già dichiarato nello schema. L'avviso di licenza W3C è conservato nel file.

Le copie servono alla validazione della struttura XML senza accesso alla rete. Ogni aggiornamento richiede verifica della versione e collaudo sui documenti generati. Non vengono applicati tutti i controlli SdI.
