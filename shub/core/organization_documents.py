"""Read the labelled fields of RUNTS extracts and tax-code certificates."""
import re


TAX_CERTIFICATE = re.compile(r'certificato\s+di\s+attribuzione\s+del\s+codice\s+fiscale', re.I)
RUNTS_DETAIL = re.compile(r'\brepertorio\s*:|\biscritt[oa]\s+(?:nella\s+sezione|tramite\s+trasmigrazione)', re.I)
DATE = r'\d{1,2}[/.-]\d{1,2}[/.-]\d{4}'
TAX = r'[0-9]{11}(?!\d)'
SECTION = (r'associazioni\s+di\s+promozione\s+sociale|organizzazioni\s+di\s+volontariato|'
           r'enti\s+filantropici|imprese\s+sociali|reti\s+associative|società\s+di\s+mutuo\s+soccorso|'
           r'altri\s+enti\s+del\s+terzo\s+settore|APS|ODV')


def collect(source, page, patterns):
    for key, pattern in patterns.items():
        for match in re.finditer(pattern, source, re.I | re.M):
            yield key, {'value': match[1].strip(), 'quote': match[0].strip(), 'page': page}


def registry_fields(profile, pages):
    """Return candidates with evidence, or None for a different document type."""
    result = []
    if profile == 'organization_ets' and any(RUNTS_DETAIL.search(page['text']) for page in pages):
        for page in pages:
            source = re.split(r'\b(?:persona\s+\d+|numero\s+dipendenti|enti\s+associati)\b',
                              page.get('layout', page['text']), maxsplit=1, flags=re.I)[0]
            result.extend(collect(source, page['page'], {
                'registration': r'\b(?:n(?:umero)?\.?\s+(?:di\s+)?)?repertorio\s*[:\-]?\s*(\d{1,12})(?!\d)',
                'registered_on': rf'\b(?:iscritt[oa]\s+nella\s+sezione\s+in\s+data|data\s+(?:di\s+)?iscrizione\s+(?:al\s+)?RUNTS)\s*:?\s*({DATE})',
                'runts_status': r'\b(iscritt[oa])\s+(?:tramite\s+trasmigrazione|nella\s+sezione)',
                'section': rf'(?:^|\bdati\s+ente\s+)\s*sezione[ \t:]*\s*({SECTION})\b',
            }))
        return result

    if profile == 'organization' and any(TAX_CERTIFICATE.search(page['text']) for page in pages):
        for page in pages:
            source = page.get('layout', '')
            if not TAX_CERTIFICATE.search(page['text']):
                continue
            source = re.split(r'\bdati\s+relativi\s+al\s+rappresentante\b|\bcognome\s+e\s+nome\s+ovvero\s+denominazione\b',
                              source, maxsplit=1, flags=re.I)[0]
            result.extend(collect(source, page['page'], {
                'name': r'^\s*denominazione[ \t:]*\s*([^\n]+?)(?=\s+tipo\s+attivit[àa]|[ \t]*$)',
                'tax': rf'^[^\w\n]*codice\s+fiscale\b[^\n]*\n[ \t]*({TAX})',
                'indspe': r'^\s*domicilio\s+fiscale[ \t:]*indirizzo[ \t:]*\s*([^\n]*\d[^\n]*)',
                'capspe': r'^\s*(?:C\.?\s*A\.?\s*P\.?)[ \t]+COMUNE[^\n]*\n\s*([0-9]{5})\b',
                'citspe': r'^\s*(?:C\.?\s*A\.?\s*P\.?)[ \t]+COMUNE[^\n]*\n\s*[0-9]{5}\s+([^\n]+?)\s+[A-Z]{2}[ \t]*$',
                'prospe': r'^\s*(?:C\.?\s*A\.?\s*P\.?)[ \t]+COMUNE[^\n]*\n\s*[0-9]{5}\s+[^\n]+?\s+([A-Z]{2})[ \t]*$',
            }))
        return result
    return None


def valid_organization_name(value):
    label = re.sub(r'[.\s:]+', '', value).casefold()
    return any(char.isalpha() for char in value) and label not in {
        'cap', 'comune', 'prov', 'provincia', 'denominazione', 'codicefiscale', 'naturagiuridica',
        'tipoattività', 'ufficio', 'agenziadelleentrate',
    }
