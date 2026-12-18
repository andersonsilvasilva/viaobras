"""Gera os manuais do ViaObras em PDF (Chrome headless).

Uso:  python build.py configuracao        → manual-configuracao-plataforma.pdf
      python build.py uso                 → manual-de-uso.pdf

O conteúdo fica em <nome>.html (capa, abertura e capítulos). O sumário é montado aqui, a partir dos títulos, e os
números de página são conferidos no PDF gerado (duas passadas), porque o Chrome não calcula referências de página.
"""
import html
import re
import subprocess
import sys
import tempfile
from pathlib import Path

import pymupdf as fitz  # PyMuPDF

HERE = Path(__file__).parent
CHROME = next(p for p in [
    r'C:\Program Files\Google\Chrome\Application\chrome.exe',
    r'C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe',
] if Path(p).exists())

MANUAIS = {
    'configuracao': ('manual-configuracao-plataforma.pdf', 'Manual de Configuração da Plataforma'),
    'uso': ('manual-de-uso.pdf', 'Manual de Uso'),
}


def strip_tags(text: str) -> str:
    return html.unescape(re.sub(r'<[^>]+>', '', text)).strip()


def entries(body: str):
    """(nível, número, título) de cada capítulo (h1) e seção (h2)."""
    out, chapter = [], 0
    for m in re.finditer(r'<h1[^>]*>(.*?)</h1>|<h2[^>]*>(.*?)</h2>', body, re.S):
        if m.group(1) is not None:
            raw = m.group(1)
            if 'class="n"' not in raw:
                continue
            chapter += 1
            title = strip_tags(re.sub(r'<span class="n">.*?</span>', '', raw, flags=re.S))
            out.append(('cap', str(chapter), title))
        elif chapter:
            out.append(('sec', '', strip_tags(m.group(2))))
    return out


def toc_html(items, pages):
    rows = []
    for i, (kind, num, title) in enumerate(items):
        pg = pages.get(i, '')
        label = f'<span class="num">{num}</span>' if kind == 'cap' else ''
        rows.append(f'<li class="{kind}">{label}<span>{html.escape(title)}</span><span class="dots"></span><span class="pg">{pg}</span></li>')
    return '<ol class="toc" style="list-style:none">' + ''.join(rows) + '</ol><span class="tocend" style="font-size:1px;color:#fff">§§</span>'


def number_chapters(body: str) -> str:
    n = 0

    def repl(m):
        nonlocal n
        n += 1
        return f'{m.group(1)}<span class="n">Capítulo {n}</span>'
    return re.sub(r'(<section class="chapter"[^>]*>\s*<h1[^>]*>)<span class="n"></span>', repl, body)


def render(name: str, body: str, title: str, pdf: Path):
    page = f'''<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><title>{html.escape(title)}</title>
<link rel="stylesheet" href="estilo.css"><style>@page{{@bottom-left{{content:"ViaObras · {title}";}}}} @page cover{{@bottom-left{{content:none;}}}}</style></head><body>{body}</body></html>'''
    src = HERE / f'.{name}.build.html'
    src.write_text(page, encoding='utf-8')
    with tempfile.TemporaryDirectory() as profile:
        subprocess.run([CHROME, '--headless=new', '--disable-gpu', '--no-pdf-header-footer', f'--user-data-dir={profile}',
                        '--no-sandbox', f'--print-to-pdf={pdf}', '--virtual-time-budget=20000', src.as_uri()],
                       check=True, capture_output=True, timeout=240)
    src.unlink()


def find_pages(pdf: Path, items):
    doc = fitz.open(pdf)
    start = 0
    for i, page in enumerate(doc):
        if page.search_for('§§'):
            start = i + 1
            break
    pages, cursor = {}, start
    for idx, (_, _, title) in enumerate(items):
        needle = title[:48]
        for p in range(cursor, len(doc)):
            if doc[p].search_for(needle):
                pages[idx] = p + 1
                cursor = p
                break
    return pages, len(doc)


def main():
    key = sys.argv[1]
    out_name, title = MANUAIS[key]
    body = number_chapters((HERE / f'{key}.html').read_text(encoding='utf-8'))
    items = entries(body)
    pdf = HERE / out_name
    pages = {}
    for _ in range(2):
        render(key, body.replace('<!--TOC-->', toc_html(items, pages)), title, pdf)
        pages, total = find_pages(pdf, items)
    missing = [items[i][2] for i in range(len(items)) if i not in pages]
    print(f'{out_name}: {total} páginas, {len(items)} itens no sumário' + (f'; sem página: {missing}' if missing else ''))


if __name__ == '__main__':
    main()
