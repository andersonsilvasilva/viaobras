"""Mostra como anotações do GitHub os testes que falharam, lidos do relatório JUnit.

O log do job só abre com login; as anotações aparecem no resumo da execução.
"""

import os
import sys
import xml.etree.ElementTree as ET

report = sys.argv[1]
if os.path.exists(report):
    for case in ET.parse(report).iter('testcase'):
        for bad in [*case.findall('failure'), *case.findall('error')]:
            text = f"{case.get('file')} :: {case.get('name')}\n{(bad.text or '')[:900]}"
            print('::error::' + text.replace('%', '%25').replace('\r', '').replace('\n', '%0A'))
