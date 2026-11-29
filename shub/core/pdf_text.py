import io
import os
import shutil
import subprocess
from pathlib import Path
from tempfile import TemporaryDirectory

from pypdf import PdfReader
from pypdf.errors import PdfReadError

from django.conf import settings

PAGE_LIMIT = 30
TEXT_LIMIT = 26000


def scan_pages(content, page_numbers):
    renderer = os.environ.get('SHUB_PDFTOPPM') or shutil.which('pdftoppm')
    if not renderer:
        raise ValueError('Per leggere un PDF scansionato serve il programma locale pdftoppm.')
    tesseract = os.environ.get('SHUB_TESSERACT') or shutil.which('tesseract')
    powershell = shutil.which('powershell') if os.name == 'nt' else None
    if not tesseract and not powershell:
        raise ValueError('Per leggere una scansione installa Tesseract con il dizionario italiano.')

    def run(command, timeout):
        try:
            flags = subprocess.CREATE_NO_WINDOW if os.name == 'nt' else 0
            return subprocess.run(command, check=True, capture_output=True, timeout=timeout, creationflags=flags).stdout
        except (OSError, subprocess.SubprocessError) as exc:
            raise ValueError('Il motore OCR locale non ha completato la lettura.') from exc

    with TemporaryDirectory(prefix='shub-pdf-') as folder:
        local = Path(folder)
        pdf = local / 'original.pdf'
        pdf.write_bytes(content)
        images = {}
        for number in page_numbers:
            prefix = local / f'page-{number}'
            run([renderer, '-f', str(number), '-l', str(number), '-singlefile', '-scale-to', '1900', '-png', str(pdf), str(prefix)], 20)
            images[number] = prefix.with_suffix('.png')
        if tesseract:
            language = os.environ.get('SHUB_OCR_LANGUAGE', 'ita')
            return {number: run([tesseract,str(image),'stdout','-l',language],25).decode('utf-8','replace')
                    for number,image in images.items()}
        script = settings.BASE_DIR.parent / 'scripts' / 'shub_ocr_windows.ps1'
        if not script.is_file():
            raise ValueError('Il motore OCR di Windows non è disponibile.')
        run([powershell,'-NoProfile','-NonInteractive','-ExecutionPolicy','Bypass','-File',str(script),str(local)],120)
        return {number: image.with_suffix('.txt').read_text(encoding='utf-8-sig') for number,image in images.items()}


def read_pdf(content):
    try:
        pdf = PdfReader(io.BytesIO(content))
        if pdf.is_encrypted:
            raise ValueError('Il PDF è protetto da password.')
        pages = []
        scan = []
        for number, page in enumerate(pdf.pages[:PAGE_LIMIT], 1):
            text = ' '.join((page.extract_text() or '').split())
            images = bool(page.images) if len(text) < 100 else False
            if len(text) < 20 or images:
                scan.append(number)
            pages.append({'page':number,'text':text,'origin':'pdf'})
        warnings = []
        if len(pdf.pages) > PAGE_LIMIT:
            warnings.append(f'Sono state lette le prime {PAGE_LIMIT} pagine.')
    except (PdfReadError, KeyError, TypeError, AttributeError, OSError, IndexError, RecursionError) as exc:
        raise ValueError('Il file non è un PDF leggibile.') from exc
    if scan:
        try:
            recognized = scan_pages(content,scan)
        except (ValueError,OSError) as exc:
            if not any(len(page['text']) >= 20 for page in pages):
                raise ValueError(str(exc)) from exc
            warnings.append(str(exc) + ' Le pagine scansionate non sono state lette.')
        else:
            for page in pages:
                if page['page'] in recognized:
                    text = ' '.join(recognized[page['page']].split())
                    if text:
                        page.update(text=text,origin='ocr')
                    elif not page['text']:
                        warnings.append(f'Nessun testo riconosciuto a pagina {page["page"]}.')
    remaining = TEXT_LIMIT
    for page in pages:
        if len(page['text']) > remaining:
            if not any('limite di testo' in message for message in warnings):
                warnings.append('Il documento supera il limite di testo per una singola lettura.')
            page['text'] = page['text'][:remaining]
        remaining -= len(page['text'])
    return [page for page in pages if page['text']], warnings
