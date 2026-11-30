#!/usr/bin/env python3
"""Upgrade isolado da renovação WebStream. Requer Linux, Python 3.9+ e GNU patch."""
import argparse
import base64
import contextlib
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import sqlite3
import stat
import subprocess
import sys
import tempfile
import uuid

PKG = Path(__file__).resolve().parent


class Refusal(RuntimeError):
    pass


def require(condition, message):
    if not condition:
        raise Refusal(message)


def sha(data):
    return hashlib.sha256(data).hexdigest()


def clean_path(path):
    """Refuse symlinks, including intermediate components and broken symlinks."""
    path = Path(os.path.abspath(path))
    for part in (path, *path.parents):
        require(not part.is_symlink(), f'Link simbólico recusado em {part}.')
    return path


def regular(path):
    return path.is_file() and not path.is_symlink() and path.stat().st_nlink == 1


def current(path):
    clean_path(path)
    if not path.exists():
        return None
    require(regular(path), f'Arquivo comum de um único vínculo exigido: {path}.')
    return sha(path.read_bytes())


def sync_dir(path):
    fd = os.open(path, os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def put_private(path, data):
    # Directory containing this temporary file must already be private.
    fd, tmp = tempfile.mkstemp(prefix='.gravando-', dir=path.parent)
    try:
        with os.fdopen(fd, 'wb') as out:
            out.write(data)
            out.flush()
            os.fsync(out.fileno())
        os.replace(tmp, path)
        sync_dir(path.parent)
    finally:
        Path(tmp).unlink(missing_ok=True)


def manifest(root):
    doc = json.loads((PKG / 'manifesto.json').read_bytes())
    require(doc['format'] == 1 and doc['files'], 'Manifesto inválido.')
    for dep, expected_hash in doc['dependencies'].items():
        require(dep in ('clientes_api.php', 'includes/xuione_api.php', 'includes/finance.php',
                        'includes/panel_db.php', 'includes/ws_automation.php', 'tools/ws-worker.php',
                        'includes/ws_renew_xui.php', 'includes/ws_r71_transport.php', 'includes/ws_r7_review.php') and current(root / dep) == expected_hash,
                f'Dependência incompatível: {dep}.')
    entries = {}
    for e in doc['files']:
        name = e['path']
        require(re.fullmatch(r'(?:includes/|assets/js/|tools/)?[A-Za-z0-9_-]+\.(?:php|js)', name)
                and name not in entries, 'Caminho inválido no manifesto.')
        for h in [e['new'], e['sha256']] + ([] if e['old'] is None else [e['old']]):
            require(re.fullmatch('[a-f0-9]{64}', h), 'Hash inválido no manifesto.')
        expected = 'alteracoes/' + name + ('.novo' if e['old'] is None else '.patch')
        require(e['artifact'] == expected and current(PKG / expected) == e['sha256'],
                f'Artefato inválido para {name}.')
        dest = clean_path(root / name)
        require(dest.parent.is_dir() and dest.parent.stat().st_dev == root.stat().st_dev,
                f'Diretório incompatível para troca atômica de {name}.')
        entries[name] = e
    return entries


def postimage(e, source):
    artifact = PKG / e['artifact']
    if e['old'] is None:
        data = artifact.read_bytes()
    else:
        require(current(source) == e['old'], f'Base divergente em {e["path"]}.')
        # Patch works only on a private, disposable copy, never on the application.
        with tempfile.TemporaryDirectory() as tmp:
            src = Path(tmp) / 'orig'
            src.write_bytes(source.read_bytes())
            run = subprocess.run(['patch', '--binary', '--batch', '--forward', '--fuzz=0',
                                  '-o', 'novo', 'orig', '-i', str(artifact)],
                                 cwd=tmp, capture_output=True)
            require(run.returncode == 0, f'Falha no patch de {e["path"]}.')
            data = (Path(tmp) / 'novo').read_bytes()
    require(sha(data) == e['new'], f'Resultado inesperado em {e["path"]}.')
    if e['path'].endswith('.php'):
        lint = subprocess.run(['php', '-n', '-l'], input=data, capture_output=True)
        require(lint.returncode == 0, f'Erro de sintaxe em {e["path"]}.')
    return data


def metadata(path):
    info = path.stat()
    return dict(uid=info.st_uid, gid=info.st_gid, mode=stat.S_IMODE(info.st_mode),
                attrs={k: base64.b64encode(os.getxattr(path, k)).decode('ascii')
                       for k in os.listxattr(path)})


def restore_meta(path, attrs):
    info = path.stat()
    if (info.st_uid, info.st_gid) != (attrs['uid'], attrs['gid']):
        os.chown(path, attrs['uid'], attrs['gid'])
    os.chmod(path, attrs['mode'])
    for key in set(os.listxattr(path)) - set(attrs['attrs']):
        os.removexattr(path, key)
    for key, encoded in attrs['attrs'].items():
        data = base64.b64decode(encoded)
        if key not in os.listxattr(path) or os.getxattr(path, key) != data:
            os.setxattr(path, key, data)
    require(metadata(path) == attrs, 'Falha ao preservar permissões ou atributos.')


def open_db(path):
    require(path.is_file() and not path.is_symlink(), 'Banco efetivo ausente.')
    db = sqlite3.connect(path.as_uri() + '?mode=ro', uri=True, timeout=5)
    cols = {r[1] for r in db.execute('PRAGMA table_info(clients)')}
    if not {'id', 'tenant_id', 'server_id', 'remote_line_id', 'expires_at'} <= cols:
        db.close()
        raise Refusal('Banco sem o cadastro WebStream esperado.')
    try:
        names = {r[0] for r in db.execute("SELECT name FROM sqlite_master WHERE type='table'")}
        require({'servers', 'plans', 'client_renewal_log', 'ws_renew_intents', 'ws_renew_targets'} <= names,
                'Esquema de renovação incompatível com a base do upgrade.')
        idx = next((r for r in db.execute("PRAGMA index_list('ws_renew_intents')")
                    if r[1] == 'ws_renew_open'), None)
        columns = [r[2] for r in db.execute("PRAGMA index_info('ws_renew_open')")]
        definition = db.execute("SELECT sql FROM sqlite_master WHERE type='index' AND name='ws_renew_open'").fetchone()
        require(idx and idx[2] == 1 and idx[4] == 1 and columns == ['client'] and definition
                and ''.join(definition[0].lower().split()).endswith('wheredone=0'),
                'Índice único das intenções de renovação incompatível.')
    except BaseException:
        db.close()
        raise
    return db


def snapshot(path, dest):
    with contextlib.closing(open_db(path)) as db, contextlib.closing(sqlite3.connect(dest)) as copy:
        db.backup(copy)
        copy.execute('PRAGMA journal_mode=DELETE')
        require(copy.execute('PRAGMA integrity_check').fetchall() == [('ok',)],
                'Falha de integridade na cópia do banco.')
    with dest.open('rb') as copied:
        os.fsync(copied.fileno())
    sync_dir(dest.parent)


def can_revert(dbpath):
    with contextlib.closing(open_db(dbpath)) as db:
        present = {r[0] for r in db.execute("SELECT name FROM sqlite_master WHERE type='table'")}
        if 'ws_r7_sends' in present:
            require(not db.execute('SELECT 1 FROM ws_r7_sends s JOIN ws_renew_intents i ON i.token=s.token WHERE i.done=0 LIMIT 1').fetchone(),
                    'Envio R7 aberto. Concilie antes de reverter.')
        if 'ws_r7_evidence' in present:
            require(not db.execute('SELECT 1 FROM ws_r7_evidence e JOIN ws_renew_intents i ON i.token=e.token WHERE i.done=0 LIMIT 1').fetchone(),
                    'Comprovação R7 pendente de baixa.')
        if 'ws_renew_targets' in present and 'ws_renew_intents' in present:
            rows = db.execute('SELECT t.target FROM ws_renew_intents i LEFT JOIN ws_renew_targets t '
                              'ON t.token=i.token WHERE i.done=0')
            for (target,) in rows:
                if target is not None:
                    document = json.loads(target)
                    require(isinstance(document, dict), 'Formato desconhecido de intenção pendente.')
                    require(document.get('journal_version') != 2 and 'r7' not in document,
                            'Renovação nova pendente. Concilie antes de reverter o código.')


def baseline(root, entries):
    for name, e in entries.items():
        require(current(root / name) == e['old'], f'Base incompatível em {name}.')
        postimage(e, root / name)


def prepare(root, backup, dbpath, entries, package_id):
    if json.loads((PKG / 'manifesto.json').read_bytes()).get('r7_code_only'):
        needed = 2**20 + sum((root / n).stat().st_size for n,e in entries.items() if e['old'])
        require(min(shutil.disk_usage(root).free, shutil.disk_usage(backup.parent).free) > 2 * needed,
                'Espaço insuficiente para o diário e a troca dos arquivos.')
    # No application writes occur until the backup and journal are durable.
    backup.mkdir(mode=0o700)
    sync_dir(backup.parent)
    originals = backup / 'originais'
    originals.mkdir(mode=0o700)
    files = {}
    for name, e in entries.items():
        dest = root / name
        if e['old'] is not None:
            data = dest.read_bytes()
            require(sha(data) == e['old'], f'Base mudou em {name}.')
            put_private(originals / e['old'], data)
            ref = dest
        else:
            # New modules take file permissions and owner from an application sibling.
            related = [root / path for path, entry in entries.items()
                       if entry['old'] and (root / path).parent == dest.parent
                       and (root / path).suffix == dest.suffix]
            if dest.parent == root / 'tools' and 'tools/ws-worker.php' in json.loads((PKG / 'manifesto.json').read_bytes())['dependencies']:
                related.append(root / 'tools/ws-worker.php')
            ref = next((p for p in related if regular(p)), None)
            require(ref is not None, f'Sem referência de permissões para {name}.')
        files[name] = metadata(ref)
    checksum = None
    if not json.loads((PKG / 'manifesto.json').read_bytes()).get('r7_code_only'):
        snapshot(dbpath, backup / 'panel.sqlite')
        digest = hashlib.sha256()
        with (backup / 'panel.sqlite').open('rb') as stream:
            for chunk in iter(lambda: stream.read(1024 * 1024), b''):
                digest.update(chunk)
        checksum = digest.hexdigest()
    state = dict(root=str(root), database=str(dbpath), db_identity=list(identity(dbpath)),
                 package=package_id, sqlite_sha256=checksum, stage='.ws-upgrade-' + uuid.uuid4().hex,
                 phase='preparado', metadata=files)
    save(backup, state)
    return state


def identity(path):
    st = path.stat()
    return st.st_dev, st.st_ino


def save(backup, state):
    put_private(backup / 'estado.json', json.dumps(state, sort_keys=True).encode())


def publish(root, backup, state, entries, reverse):
    # Validate all artifacts/backups/targets before changing the first file.
    todo = []
    for name, e in entries.items():
        now = current(root / name)
        require(now in {e['old'], e['new']}, f'Divergência em {name}. Revisão manual necessária.')
        if now is not None:
            require(metadata(root / name) == state['metadata'][name],
                    f'Permissões ou atributos mudaram em {name}.')
        wanted = e['old'] if reverse else e['new']
        if e['old'] is not None:
            src = backup / 'originais' / e['old']
            require(current(src) == e['old'], f'Backup inválido para {name}.')
        else:
            src = None
        if now != wanted:
            data = (src.read_bytes() if src else None) if reverse else postimage(e, src)
            todo.append((name, now, data))

    stage = clean_path(root / state['stage'])
    if not stage.exists():
        stage.mkdir(mode=0o700)
        sync_dir(root)
    require(stage.is_dir() and stage.stat().st_uid == os.geteuid()
            and stat.S_IMODE(stage.stat().st_mode) == 0o700, 'Área temporária insegura.')
    tmp = clean_path(stage / 'arquivo')
    for name, expected, data in todo:
        dest = root / name
        require(current(dest) == expected, f'{name} mudou durante a operação.')
        if data is None:
            dest.unlink()
        else:
            tmp.unlink(missing_ok=True)  # May remain after an interruption.
            with tmp.open('xb') as out:
                out.write(data)
                out.flush()
                restore_meta(tmp, state['metadata'][name])
                os.fsync(out.fileno())
            os.replace(tmp, dest)
        sync_dir(dest.parent)
        sync_dir(stage)
    tmp.unlink(missing_ok=True)
    stage.rmdir()
    sync_dir(root)
    for name, e in entries.items():
        require(current(root / name) == (e['old'] if reverse else e['new']),
                f'Verificação final falhou em {name}.')
    state['phase'] = 'revertido' if reverse else 'instalado'
    save(backup, state)


def run(args):
    os.umask(0o077)
    root = clean_path(args.raiz)
    require(root.is_dir() and (root / 'includes/panel_db.php').is_file()
            and (root / 'config.php').is_file(), 'Raiz WebStream inválida.')
    require(not PKG.is_relative_to(root), 'Extraia o pacote fora do site.')
    entries = manifest(root)
    dbpath = clean_path(args.banco)
    package_id = sha((PKG / 'manifesto.json').read_bytes())
    if args.acao == 'check':
        baseline(root, entries)
        with contextlib.closing(open_db(dbpath)):
            pass
        print('Base, banco e patches compatíveis.')
        return
    require(args.manutencao and args.backup, 'Indique --backup e confirme --manutencao.')
    backup = clean_path(args.backup)
    require(backup.parent.is_dir() and not backup.is_relative_to(root)
            and not backup.is_relative_to(PKG) and not root.is_relative_to(backup),
            'Escolha uma pasta dedicada fora do site e do pacote.')
    lock = os.open(root, os.O_DIRECTORY)
    try:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        if not backup.exists():
            require(args.acao == 'aplicar', 'Backup inexistente.')
            baseline(root, entries)
            with contextlib.closing(open_db(dbpath)):
                pass
            state = prepare(root, backup, dbpath, entries, package_id)
        else:
            require(backup.is_dir() and backup.stat().st_uid == os.geteuid() and
                    stat.S_IMODE(backup.stat().st_mode) == 0o700, 'Backup exige dono atual e modo 0700.')
            journal = clean_path(backup / 'estado.json')
            require(regular(journal), 'Backup sem diário concluído. Use um destino novo para aplicar.')
            state = json.loads(journal.read_bytes())
            require((state['package'], state['root'], state['database'], state['db_identity'])
                    == (package_id, str(root), str(dbpath), list(identity(dbpath)))
                    and re.fullmatch(r'\.ws-upgrade-[a-f0-9]{32}', state['stage']),
                    'Backup incompatível com pacote, raiz ou banco.')
        reverse = args.acao == 'reverter'
        if state['phase'] == ('revertido' if reverse else 'instalado'):
            require(all(current(root / n) == e['old' if reverse else 'new'] for n, e in entries.items()),
                    'Arquivos divergiram do estado registrado.')
            print('Operação já concluída.')
            return
        require(reverse or state['phase'] not in {'revertido', 'revertendo'},
                'Para reinstalar após reversão, use um novo backup.')
        if reverse:
            can_revert(dbpath)
        state['phase'] = 'revertendo' if reverse else 'aplicando'
        save(backup, state)
        try:
            publish(root, backup, state, entries, reverse)
        except Exception:
            if not reverse:
                can_revert(dbpath)
                publish(root, backup, state, entries, True)
            raise
        print('Reversão de código concluída.' if reverse else 'Aplicação concluída.')
    finally:
        os.close(lock)


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('acao', choices=('check', 'aplicar', 'reverter'))
    p.add_argument('--raiz', required=True, type=Path)
    p.add_argument('--banco', required=True, type=Path)
    p.add_argument('--backup', type=Path)
    p.add_argument('--manutencao', action='store_true')
    try:
        run(p.parse_args())
    except (Refusal, OSError, sqlite3.Error, ValueError, KeyError, TypeError) as exc:
        print(f'Operação interrompida: {exc}', file=sys.stderr)
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
