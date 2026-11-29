from io import BytesIO
from pathlib import Path

from pypdf import PdfReader, PdfWriter

from .annual_filing import euro


AMOUNT_FIELDS = {
    "A": ["Risorse umane","Costi di funzionamento","Acquisto beni e servizi","spese1","spese2","spese3",
          "Erogazione a persone fisiche","spese 4"],
    "B": ["Risorse umane","Spese di funzionamento","Acquisto beni e servizi","acquisto","Erogazione articolazioni terr",
          "Erogazione a enti terzi","Erogazione a persone fisiche","Altre spese per attività"],
}
IDENTITY_FIELDS = {
    "A": ["denom","Testo4","Testo8","Testo6","Testo5","Testo7","Testo9","Testo10","pec"],
    "B": ["Denominazione sociale","Codice fiscale Ente","Sede legale Località","Sede legale Provincia",
          "CAP","Sede legale Via","Telefono","email","pec"],
}


SIGNATURE_FIELDS = {"A": ("rapp legale", "cf"), "B": ("CF Rappresentante legale 2", "CF Rappresentante legale")}


def official_form(grant, phase, totals, identity, extra=None):
    file = Path(__file__).parent / "resources" / "five_mille" / f"mod-{phase.lower()}.pdf"
    writer = PdfWriter(clone_from=PdfReader(file))
    values = dict(zip(IDENTITY_FIELDS[phase], [identity.get(k) or "" for k in
                      ("name","tax","city","province","zip","street","phone","email","pec")]))
    values.update({field:euro(value) for field,value in zip(AMOUNT_FIELDS[phase],totals.values())})
    values["Data percepimento contributo 2016"] = str(grant.fiscal_year)
    values["Importo percepito"] = euro(grant.amount if phase=="A" else grant.reserve)
    if phase == "A":
        values.update({"Data percepimento contributo 2015":grant.received.strftime("%d/%m/%Y"),
                       "Accantonamento":euro(grant.reserve),"Totale spese":euro(sum(totals.values())+grant.reserve)})
    else:
        values["Totale"] = euro(sum(totals.values()))
    if extra:
        name, tax = SIGNATURE_FIELDS[phase]
        values.update({name: extra["representative"], tax: extra["representative_tax"],
                       "Luogo 3": extra["place"], "Data 3": extra["drafted_on"].strftime("%d/%m/%Y")})
    writer.update_page_form_field_values(None,values,auto_regenerate=False)
    buf=BytesIO()
    writer.write(buf)
    return buf.getvalue()
