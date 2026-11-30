#!/usr/bin/env python3
import argparse,hashlib,re,subprocess,tempfile
from pathlib import Path
pkg=Path(__file__).resolve().parents[1]
p=argparse.ArgumentParser();p.add_argument('--raiz',required=True,type=Path);p.add_argument('--require-sqlite',action='store_true');a=p.parse_args()
for line in (pkg/'BASE-R71.sha256').read_text().splitlines():
    h,name=line.split('  ',1)
    if hashlib.sha256((a.raiz/name).read_bytes()).hexdigest()!=h:raise SystemExit('Base incompatível: '+name)
print('Base R7.1 conferida',flush=True)
subprocess.run(['php','-n','-l',str(pkg/'lab.php')],check=True)
with tempfile.TemporaryDirectory() as d:
    dest=Path(d);(dest/'includes').mkdir()
    for name,functions in [('xuione_api.php',['xuioneHttpGet','xuioneHttpPost','xuioneServerEndpoint','xuioneServerApiKey','xuioneAtualizaServer']),('ws_renew_xui.php',[]),('ws_renew_intent.php',['wsRenewQuery']),('ws_renew_r7.php',[]),('ws_r7_lab.php',[])]:
        s=(a.raiz/'includes'/name).read_text()
        for f in functions:
            s,n=re.subn(r'\bfunction '+f+r'\s*\(', 'function unused_'+f+'(',s);assert n==1
        (dest/'includes'/name).write_text(s)
    for name in ['panel_db.php','settings.php','finance.php','ws_r71_transport.php']:(dest/'includes'/name).write_text('<?php // fixture only')
    subprocess.run(['php',str(pkg/'tests/cenarios.php'),str(dest)],check=True)

if a.require_sqlite:
    subprocess.run(['php',str(pkg/'tests/diario.php'),str(a.raiz)],check=True)
