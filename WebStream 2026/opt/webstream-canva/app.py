import os
import time
import json
import base64
import hashlib
import secrets
import sqlite3
import urllib.parse
import asyncio

import httpx
from fastapi import FastAPI, HTTPException, Query, Header
from fastapi.responses import RedirectResponse, HTMLResponse, Response

app = FastAPI(title="Canva Bridge")

CLIENT_ID = os.environ["CANVA_CLIENT_ID"]
CLIENT_SECRET = base64.b64decode(
    os.environ["CANVA_CLIENT_SECRET_B64"]
).decode("utf-8")

REDIRECT_URI = os.environ["CANVA_REDIRECT_URI"]
DESIGN_ID = os.environ["CANVA_DESIGN_ID"]
DATA_DIR = os.environ["CANVA_DATA_DIR"]
ADMIN_KEY = os.environ["CANVA_ADMIN_KEY"]
SCOPES = os.environ["CANVA_SCOPES"].split()

DB = os.path.join(DATA_DIR, "canva.sqlite3")

AUTH_URL = "https://www.canva.com/api/oauth/authorize"
TOKEN_URL = "https://api.canva.com/rest/v1/oauth/token"
API_BASE = "https://api.canva.com/rest/v1"


# ATUALIZE CANVA MULTIMODEL V3
CANVA_MODELS_FILE=os.environ.get(
    "CANVA_MODELS_FILE",
    "/etc/canva-bridge-models.json"
)


def _canva_model_design_id(value):

    try:
        model_id=int(value)

    except (TypeError,ValueError):

        raise HTTPException(
            status_code=400,
            detail="model_id invalido"
        )

    if not 1 <= model_id <= 10:

        raise HTTPException(
            status_code=400,
            detail="Modelo Canva nao permitido"
        )

    try:

        with open(
            CANVA_MODELS_FILE,
            "r",
            encoding="utf-8"
        ) as f:
            models=json.load(f)

    except Exception as exc:

        raise HTTPException(
            status_code=500,
            detail="Mapa de modelos Canva indisponivel"
        ) from exc

    if not isinstance(models,dict):

        raise HTTPException(
            status_code=500,
            detail="Mapa de modelos Canva invalido"
        )

    design_id=str(
        models.get(str(model_id))
        or ""
    ).strip()

    if not design_id.startswith("D"):

        raise HTTPException(
            status_code=400,
            detail="Design Canva nao configurado"
        )

    return model_id,design_id



def db():
    con = sqlite3.connect(DB)
    con.row_factory = sqlite3.Row
    return con


def init_db():
    with db() as con:
        con.execute("""
            CREATE TABLE IF NOT EXISTS oauth_states (
                state TEXT PRIMARY KEY,
                verifier TEXT NOT NULL,
                created_at INTEGER NOT NULL
            )
        """)
        con.execute("""
            CREATE TABLE IF NOT EXISTS token_store (
                id INTEGER PRIMARY KEY CHECK(id = 1),
                access_token TEXT NOT NULL,
                refresh_token TEXT,
                expires_at INTEGER NOT NULL,
                scope TEXT
            )
        """)


init_db()


def require_admin(key: str):
    if not key or not secrets.compare_digest(key, ADMIN_KEY):
        raise HTTPException(status_code=403, detail="Acesso administrativo negado")


def b64url(data: bytes) -> str:
    return base64.urlsafe_b64encode(data).rstrip(b"=").decode()


def save_token(payload: dict):
    access_token = payload["access_token"]
    expires_in = int(payload.get("expires_in", 14400))
    expires_at = int(time.time()) + expires_in

    with db() as con:
        old = con.execute(
            "SELECT refresh_token FROM token_store WHERE id=1"
        ).fetchone()

        old_refresh = old["refresh_token"] if old else None
        refresh_token = payload.get("refresh_token") or old_refresh

        con.execute("""
            INSERT INTO token_store
                (id, access_token, refresh_token, expires_at, scope)
            VALUES
                (1, ?, ?, ?, ?)
            ON CONFLICT(id) DO UPDATE SET
                access_token=excluded.access_token,
                refresh_token=excluded.refresh_token,
                expires_at=excluded.expires_at,
                scope=excluded.scope
        """, (
            access_token,
            refresh_token,
            expires_at,
            payload.get("scope", "")
        ))


_CANVA_TOKEN_LOCK = asyncio.Lock()


async def valid_access_token() -> str:
    async with _CANVA_TOKEN_LOCK:
        with db() as con:
            row = con.execute(
                "SELECT * FROM token_store WHERE id=1"
            ).fetchone()

        if not row:
            raise HTTPException(
                401, "Canva ainda nao autorizado"
            )

        if int(row["expires_at"]) > int(time.time()) + 300:
            return row["access_token"]

        refresh_token = row["refresh_token"]

        if not refresh_token:
            raise HTTPException(
                401, "Refresh token nao encontrado"
            )

        async with httpx.AsyncClient(timeout=30) as client:
            response = await client.post(
                TOKEN_URL,
                auth=httpx.BasicAuth(CLIENT_ID, CLIENT_SECRET),
                headers={
                    "Content-Type":
                    "application/x-www-form-urlencoded"
                },
                data={
                    "grant_type": "refresh_token",
                    "refresh_token": refresh_token,
                },
            )

        if response.status_code >= 400:
            raise HTTPException(
                status_code=502,
                detail={
                    "erro": "Falha ao renovar token Canva",
                    "status": response.status_code,
                    "resposta": response.text[:500],
                },
            )

        payload = response.json()
        save_token(payload)
        return payload["access_token"]


@app.get("/")
async def root():
    return {
        "service": "Canva Bridge",
        "status": "online",
        "model": DESIGN_ID,
    }


@app.get("/health")
async def health():
    return {
        "ok": True,
        "service": "canva-bridge",
    }


@app.get("/api/canva/login")
async def canva_login(key: str = Query(...)):
    require_admin(key)

    verifier = secrets.token_urlsafe(64)

    challenge = b64url(
        hashlib.sha256(
            verifier.encode("utf-8")
        ).digest()
    )

    state = secrets.token_urlsafe(32)

    with db() as con:
        con.execute(
            "DELETE FROM oauth_states WHERE created_at < ?",
            (int(time.time()) - 900,)
        )
        con.execute(
            "INSERT INTO oauth_states(state, verifier, created_at) "
            "VALUES (?, ?, ?)",
            (state, verifier, int(time.time()))
        )

    params = {
        "code_challenge": challenge,
        "code_challenge_method": "s256",
        "scope": " ".join(SCOPES),
        "response_type": "code",
        "client_id": CLIENT_ID,
        "state": state,
        "redirect_uri": REDIRECT_URI,
    }

    url = AUTH_URL + "?" + urllib.parse.urlencode(params)
    return RedirectResponse(url=url, status_code=302)


@app.get("/api/canva/callback")
async def canva_callback(
    code: str | None = None,
    state: str | None = None,
    error: str | None = None,
    error_description: str | None = None,
):
    if error:
        return HTMLResponse(
            f"<h2>Canva recusou a autorizacao</h2>"
            f"<p>{error}</p>"
            f"<p>{error_description or ''}</p>",
            status_code=400,
        )

    if not code or not state:
        return HTMLResponse(
            "<h2>Callback invalido</h2>"
            "<p>Codigo ou state ausente.</p>",
            status_code=400,
        )

    with db() as con:
        row = con.execute(
            "SELECT verifier, created_at "
            "FROM oauth_states WHERE state=?",
            (state,)
        ).fetchone()

    if not row:
        return HTMLResponse(
            "<h2>State invalido ou expirado.</h2>",
            status_code=400,
        )

    if int(row["created_at"]) < int(time.time()) - 900:
        with db() as con:
            con.execute(
                "DELETE FROM oauth_states WHERE state=?",
                (state,)
            )
        return HTMLResponse(
            "<h2>Autorizacao expirou.</h2>",
            status_code=400,
        )

    async with httpx.AsyncClient(timeout=30) as client:
        response = await client.post(
            TOKEN_URL,
            auth=httpx.BasicAuth(CLIENT_ID, CLIENT_SECRET),
            headers={
                "Content-Type":
                "application/x-www-form-urlencoded"
            },
            data={
                "grant_type": "authorization_code",
                "code_verifier": row["verifier"],
                "code": code,
                "redirect_uri": REDIRECT_URI,
            },
        )

    if response.status_code >= 400:
        return HTMLResponse(
            "<h2>Falha ao trocar o codigo pelo token.</h2>"
            f"<pre>{response.text[:800]}</pre>",
            status_code=502,
        )

    payload = response.json()
    save_token(payload)

    with db() as con:
        con.execute(
            "DELETE FROM oauth_states WHERE state=?",
            (state,)
        )

    return HTMLResponse("""
        <!doctype html>
        <html>
        <head>
          <meta charset="utf-8">
          <title>Canva conectado</title>
          <style>
            body {
              font-family: Arial, sans-serif;
              background:#101216;
              color:#fff;
              display:flex;
              min-height:100vh;
              align-items:center;
              justify-content:center;
            }
            .box {
              max-width:600px;
              padding:40px;
              background:#191d24;
              border-radius:20px;
              text-align:center;
            }
            .ok {
              font-size:54px;
            }
          </style>
        </head>
        <body>
          <div class="box">
            <div class="ok">✅</div>
            <h1>Canva conectado com sucesso</h1>
            <p>O token foi recebido e armazenado no servidor.</p>
            <p>Pode fechar esta janela e voltar ao terminal.</p>
          </div>
        </body>
        </html>
    """)


@app.get("/api/canva/status")
async def canva_status(key: str = Query(...)):
    require_admin(key)

    with db() as con:
        row = con.execute(
            "SELECT expires_at, scope "
            "FROM token_store WHERE id=1"
        ).fetchone()

    if not row:
        return {
            "connected": False,
            "model_id": DESIGN_ID,
        }

    return {
        "connected": True,
        "model_id": DESIGN_ID,
        "token_expires_in_seconds":
            max(0, int(row["expires_at"]) - int(time.time())),
        "scope": row["scope"],
    }


@app.get("/api/canva/model-check")
async def model_check(key: str = Query(...)):
    require_admin(key)

    token = await valid_access_token()

    url = f"{API_BASE}/designs/{DESIGN_ID}/dataset"

    async with httpx.AsyncClient(timeout=30) as client:
        response = await client.get(
            url,
            headers={
                "Authorization": f"Bearer {token}"
            },
        )

    if response.status_code >= 400:
        raise HTTPException(
            status_code=502,
            detail={
                "erro": "Falha ao consultar modelo Canva",
                "status": response.status_code,
                "resposta": response.text[:1000],
            },
        )

    payload = response.json()
    dataset = payload.get("dataset", payload)

    expected = {
        "LIGA": "text",
        "ESCUDO_CASA": "image",
        "TIME_CASA": "text",
        "ESCUDO_VISITANTE": "image",
        "TIME_VISITANTE": "text",
        "HORARIO": "text",
        "CANAIS": "text",
    }

    missing = []
    wrong_type = []

    for name, kind in expected.items():
        field = dataset.get(name)

        if not field:
            missing.append(name)
            continue

        actual = field.get("type") if isinstance(field, dict) else None

        if actual != kind:
            wrong_type.append({
                "field": name,
                "expected": kind,
                "actual": actual,
            })

    return {
        "ok": not missing and not wrong_type,
        "design_id": DESIGN_ID,
        "expected_fields": expected,
        "dataset": dataset,
        "missing": missing,
        "wrong_type": wrong_type,
    }


# ATUALIZE CANVA INTERNAL GENERATOR V1

CANVA_INTERNAL_KEY_PATH = os.environ.get("CANVA_INTERNAL_KEY_PATH", "/etc/webstream-canva-local/internal.key")
_CANVA_JOB_LOCK = asyncio.Lock()
_CANVA_LAST_EXPORT = 0.0


def _require_internal(key: str):
    try:
        esperado = open(
            CANVA_INTERNAL_KEY_PATH,
            "r",
            encoding="utf-8"
        ).read().strip()
    except Exception:
        raise HTTPException(
            status_code=503,
            detail="Chave interna indisponivel"
        )

    if (
        not key
        or
        not esperado
        or
        not secrets.compare_digest(key, esperado)
    ):
        raise HTTPException(
            status_code=403,
            detail="Acesso interno negado"
        )


async def _canva_api(
    client,
    method,
    path,
    token,
    **kwargs
):
    response = await client.request(
        method,
        API_BASE + path,
        headers={
            "Authorization": f"Bearer {token}",
            "Content-Type": "application/json",
        },
        **kwargs
    )

    if response.status_code >= 400:
        raise HTTPException(
            status_code=502,
            detail={
                "erro": "Canva API recusou a operacao",
                "status": response.status_code,
                "resposta": response.text[:600],
            },
        )

    try:
        return response.json()
    except Exception:
        raise HTTPException(
            status_code=502,
            detail="Resposta Canva invalida"
        )


async def _canva_wait_job(
    client,
    path,
    token,
    timeout=180
):
    inicio=time.monotonic()

    while True:
        payload=await _canva_api(
            client,
            "GET",
            path,
            token
        )

        job=payload.get("job") or {}
        status=job.get("status")

        if status=="success":
            return job

        if status=="failed":
            erro=job.get("error") or {}
            raise HTTPException(
                status_code=502,
                detail={
                    "erro":
                        erro.get(
                            "code",
                            "canva_job_failed"
                        ),
                    "mensagem":
                        erro.get(
                            "message",
                            "Job Canva falhou"
                        ),
                },
            )

        if (
            time.monotonic()
            -
            inicio
            >
            timeout
        ):
            raise HTTPException(
                status_code=504,
                detail="Timeout aguardando Canva"
            )

        await asyncio.sleep(1.5)


async def _canva_upload_url(
    client,
    token,
    nome,
    url
):
    payload=await _canva_api(
        client,
        "POST",
        "/url-asset-uploads",
        token,
        json={
            "name": nome[:200],
            "url": url,
        },
    )

    job_id=(
        payload.get("job")
        or {}
    ).get("id")

    if not job_id:
        raise HTTPException(
            status_code=502,
            detail="Canva nao retornou job de asset"
        )

    job=await _canva_wait_job(
        client,
        f"/url-asset-uploads/{job_id}",
        token
    )

    asset=job.get("asset") or {}
    asset_id=asset.get("id")

    if not asset_id:
        raise HTTPException(
            status_code=502,
            detail="Canva nao retornou asset"
        )

    return asset_id


@app.get("/api/internal/status")
async def internal_status(
    x_canva_internal_key: str = Header(
        default="",
        alias="X-Canva-Internal-Key"
    )
):
    _require_internal(
        x_canva_internal_key
    )

    token=await valid_access_token()

    async with httpx.AsyncClient(
        timeout=30,
        trust_env=False
    ) as client:

        response=await client.get(
            f"{API_BASE}/designs/{DESIGN_ID}/dataset",
            headers={
                "Authorization":
                    f"Bearer {token}"
            },
        )

    if response.status_code != 200:
        raise HTTPException(
            status_code=502,
            detail="Modelo Canva indisponivel"
        )

    return {
        "ok": True,
        "model_id": DESIGN_ID,
    }


@app.post("/api/internal/generate")
async def internal_generate(
    payload: dict,
    x_canva_internal_key: str = Header(
        default="",
        alias="X-Canva-Internal-Key"
    )
):
    global _CANVA_LAST_EXPORT

    _require_internal(
        x_canva_internal_key
    )

    # MULTIMODEL MODEL SELECT
    model_id,design_id=_canva_model_design_id(
        payload.get("model_id")
    )

    campos=[
        "liga",
        "time_casa",
        "time_visitante",
        "horario",
        "escudo_casa_url",
        "escudo_visitante_url",
    ]

    for campo in campos:
        if not str(
            payload.get(campo)
            or ""
        ).strip():
            raise HTTPException(
                status_code=400,
                detail=f"Campo ausente: {campo}"
            )

    escudo_casa=str(
        payload["escudo_casa_url"]
    ).strip()

    escudo_visitante=str(
        payload["escudo_visitante_url"]
    ).strip()

    for url in (
        escudo_casa,
        escudo_visitante,
    ):
        if not (
            url.startswith("https://")
            or
            url.startswith("http://")
        ):
            raise HTTPException(
                status_code=400,
                detail="URL de escudo invalida"
            )

    token=await valid_access_token()

    async with _CANVA_JOB_LOCK:

        async with httpx.AsyncClient(
            timeout=90,
            follow_redirects=True,
            trust_env=False
        ) as client:

            stamp=str(
                int(time.time()*1000)
            )

            asset_casa=await _canva_upload_url(
                client,
                token,
                f"escudo-casa-{stamp}.png",
                escudo_casa
            )

            asset_visitante=await _canva_upload_url(
                client,
                token,
                f"escudo-visitante-{stamp}.png",
                escudo_visitante
            )

            data={
                "LIGA": {
                    "type": "text",
                    "text":
                        str(
                            payload.get("liga")
                            or ""
                        )[:160],
                },
                "TIME_CASA": {
                    "type": "text",
                    "text":
                        str(
                            payload.get("time_casa")
                            or ""
                        )[:120],
                },
                "TIME_VISITANTE": {
                    "type": "text",
                    "text":
                        str(
                            payload.get(
                                "time_visitante"
                            )
                            or ""
                        )[:120],
                },
                "HORARIO": {
                    "type": "text",
                    "text":
                        str(
                            payload.get("horario")
                            or ""
                        )[:30],
                },
                "CANAIS": {
                    "type": "text",
                    "text":
                        str(
                            payload.get("canais")
                            or " "
                        )[:300],
                },
                "ESCUDO_CASA": {
                    "type": "image",
                    "asset_id": asset_casa,
                },
                "ESCUDO_VISITANTE": {
                    "type": "image",
                    "asset_id":
                        asset_visitante,
                },
            }

            titulo=(
                f'{payload.get("time_casa")} x '
                f'{payload.get("time_visitante")}'
            )[:200]

            autofill=await _canva_api(
                client,
                "POST",
                "/autofills",
                token,
                json={
                    "type":
                        "create_from_design",
                    "design_id":
                        design_id,
                    "title":
                        titulo,
                    "data":
                        data,
                },
            )

            autofill_id=(
                autofill.get("job")
                or {}
            ).get("id")

            if not autofill_id:
                raise HTTPException(
                    status_code=502,
                    detail=
                        "Canva nao retornou job Autofill"
                )

            job=await _canva_wait_job(
                client,
                f"/autofills/{autofill_id}",
                token,
                timeout=180
            )

            design=(
                job.get("result")
                or {}
            ).get("design") or {}

            design_id=design.get("id")

            if not design_id:
                raise HTTPException(
                    status_code=502,
                    detail=
                        "Canva nao retornou design"
                )

            espera=3.2-(
                time.monotonic()
                -
                _CANVA_LAST_EXPORT
            )

            if espera>0:
                await asyncio.sleep(espera)

            export=await _canva_api(
                client,
                "POST",
                "/exports",
                token,
                json={
                    "design_id":
                        design_id,
                    "format": {
                        "type": "png",
                        "width": 1080,
                        "height": 1920,
                        "lossless": True,
                        "export_quality":
                            "regular",
                    },
                },
            )

            _CANVA_LAST_EXPORT=(
                time.monotonic()
            )

            export_id=(
                export.get("job")
                or {}
            ).get("id")

            if not export_id:
                raise HTTPException(
                    status_code=502,
                    detail=
                        "Canva nao retornou job de exportacao"
                )

            export_job=await _canva_wait_job(
                client,
                f"/exports/{export_id}",
                token,
                timeout=180
            )

            urls=export_job.get("urls") or []

            if not urls:
                raise HTTPException(
                    status_code=502,
                    detail=
                        "Exportacao Canva sem arquivo"
                )

            imagem=await client.get(
                urls[0]
            )

            if imagem.status_code != 200:
                raise HTTPException(
                    status_code=502,
                    detail=
                        "Falha ao baixar PNG do Canva"
                )

            raw=imagem.content

            if (
                not raw.startswith(
                    b"\x89PNG\r\n\x1a\n"
                )
                or
                len(raw)>30*1024*1024
            ):
                raise HTTPException(
                    status_code=502,
                    detail=
                        "PNG Canva invalido"
                )

    return Response(
        content=raw,
        media_type="image/png",
        headers={
            "X-Canva-Design-ID":
                design_id
        },
    )

# WEBSTREAM MIX5 - rota independente da Rivalidade
from mix_extension import setup_mix
setup_mix(globals())


# WEBSTREAM CAPAS - ROTA INDEPENDENTE V1
import sys as _cover_sys
from cover_extension import setup_cover

setup_cover(app, _cover_sys.modules[__name__])
