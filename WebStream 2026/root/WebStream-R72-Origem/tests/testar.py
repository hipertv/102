#!/usr/bin/env python3
"""Reconstruct exact artifacts, exercise actual lab/parser with synthetic transport and journal."""
import argparse,json,sys,tempfile,subprocess,re
from pathlib import Path
PKG=Path(__file__).resolve().parents[1]; sys.path.insert(0,str(PKG)); import instalar
p=argparse.ArgumentParser(); p.add_argument('--raiz',required=True,type=Path); a=p.parse_args()
m=json.loads((PKG/'manifesto.json').read_text())
with tempfile.TemporaryDirectory() as d:
 dest=Path(d); (dest/'includes').mkdir(); (dest/'tools').mkdir()
 for e in m['files']:
  (dest/e['path']).write_bytes(instalar.postimage(e,a.raiz/e['path']))
 print('Artefatos e sintaxe: 4/4',flush=True)
 for name,functions in [('xuione_api.php',['xuioneHttpGet','xuioneHttpPost','xuioneServerEndpoint','xuioneServerApiKey','xuioneAtualizaServer']),('ws_renew_xui.php',[])]:
  s=(a.raiz/'includes'/name).read_text()
  assert instalar.sha(s.encode())==m['dependencies']['includes/'+name]
  for f in functions:
   s,n=re.subn(r'\bfunction '+f+r'\s*\(', 'function unused_'+f+'(',s); assert n==1
  (dest/'includes'/name).write_text(s)
 for name in ['panel_db.php','settings.php','finance.php','ws_r71_transport.php']:
  (dest/'includes'/name).write_text('<?php // isolated fixture; no real configuration')
 path=dest/'includes/ws_renew_intent.php'; s=path.read_text().replace('function wsRenewQuery(', 'function unused_wsRenewQuery('); path.write_text(s)
 subprocess.run(['php',str(PKG/'tests/cenarios.php'),str(dest)],check=True)
