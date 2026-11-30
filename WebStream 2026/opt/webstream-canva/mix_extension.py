import asyncio
import re
import time
from datetime import datetime

import httpx
from fastapi import Header, HTTPException
from fastapi.responses import Response

MIX_DESIGNS = {1: "DAHbLq-NQZE"}

def validar_payload(payload):
    try:
        numero = int(payload.get("model_id"))
    except (ValueError, TypeError):
        raise HTTPException(400, "Modelo MIX invalido")

    if numero not in MIX_DESIGNS:
        raise HTTPException(400, "Modelo MIX nao cadastrado")

    jogos = payload.get("games")
    if not isinstance(jogos, list) or not 1 <= len(jogos) <= 5:
        raise HTTPException(
            400, "O modelo MIX precisa receber cinco jogos"
        )

    data = str(payload.get("date") or "")
    try:
        datetime.strptime(data, "%Y-%m-%d")
    except ValueError:
        raise HTTPException(400, "Data invalida")

    campos = {
        "DATA_JOGOS": {
            "type": "text",
            "text": datetime.strptime(
                data, "%Y-%m-%d"
            ).strftime("%d/%m/%Y"),
        }
    }

    uploads = []

    for i, jogo in enumerate(jogos, 1):
        if not isinstance(jogo, dict):
            raise HTTPException(400, "Jogo invalido")

        for origem, campo in (
            ("liga", "LIGA"),
            ("time_casa", "TIME_CASA"),
            ("time_visitante", "TIME_VISITANTE"),
            ("horario", "HORARIO"),
            ("canais", "CANAIS"),
        ):
            valor = str(jogo.get(origem) or "").strip()

            if origem == "canais" and not valor:
                valor = "TRANSMISSÃO NÃO CONFIRMADA"

            if not valor:
                raise HTTPException(
                    400, f"Campo obrigatorio: {campo}_{i}"
                )

            campos[f"{campo}_{i}"] = {
                "type": "text",
                "text": valor[:120],
            }

        for origem, lado in (
            ("escudo_casa_url", "CASA"),
            ("escudo_visitante_url", "VISITANTE"),
        ):
            url = str(jogo.get(origem) or "").strip()

            if not re.fullmatch(
                r"https://media\.api-sports\.io/"
                r"football/teams/[0-9]+\.png",
                url,
            ):
                raise HTTPException(
                    400,
                    f"URL de escudo invalida: {lado}_{i}",
                )

            uploads.append(
                (f"ESCUDO_{lado}_{i}", url)
            )

    for i in range(len(jogos) + 1, 6):
        for nome in (
            "LIGA", "TIME_CASA", "TIME_VISITANTE",
            "HORARIO", "CANAIS"
        ):
            campos[f"{nome}_{i}"] = {
                "type": "text",
                "text": " ",
            }

        for lado in ("CASA", "VISITANTE"):
            uploads.append(
                (f"ESCUDO_{lado}_{i}", None)
            )

    return MIX_DESIGNS[numero], campos, uploads



def _mix_png_transparente():
    import struct
    import zlib

    largura = altura = 64
    zeros = bytes(largura * 4)
    linha = bytes(1) + zeros

    def chunk(tipo, conteudo):
        return (
            struct.pack(">I", len(conteudo))
            + tipo
            + conteudo
            + struct.pack(
                ">I",
                zlib.crc32(tipo + conteudo) & 0xffffffff
            )
        )

    assinatura = bytes.fromhex("89504e470d0a1a0a")

    return (
        assinatura
        + chunk(
            b"IHDR",
            struct.pack(
                ">IIBBBBB",
                largura, altura, 8, 6, 0, 0, 0
            )
        )
        + chunk(
            b"IDAT",
            zlib.compress(linha * altura)
        )
        + chunk(b"IEND", b"")
    )


async def _mix_upload_transparente(
    client, token, aguardar_job
):
    import base64
    import json

    nome = base64.b64encode(
        b"webstream-mix-vazio.png"
    ).decode("ascii")

    resposta = await client.post(
        "https://api.canva.com/rest/v1/asset-uploads",
        headers={
            "Authorization": f"Bearer {token}",
            "Content-Type": "application/octet-stream",
            "Asset-Upload-Metadata": json.dumps({
                "name_base64": nome
            }),
        },
        content=_mix_png_transparente(),
    )

    if resposta.status_code != 200:
        raise HTTPException(
            502,
            "Upload transparente recusado pelo Canva: "
            + str(resposta.status_code)
            + " "
            + resposta.text[:300]
        )

    job_id = (
        resposta.json().get("job") or {}
    ).get("id")

    if not job_id:
        raise HTTPException(
            502, "Upload sem identificador"
        )

    job = await aguardar_job(
        client,
        f"/asset-uploads/{job_id}",
        token,
        timeout=180,
    )

    asset_id = (
        job.get("asset") or {}
    ).get("id")

    if not asset_id:
        raise HTTPException(
            502, "Upload sem asset"
        )

    return asset_id


def setup_mix(contexto):
    app = contexto["app"]
    requerer_chave = contexto["_require_internal"]
    obter_token = contexto["valid_access_token"]
    subir_imagem = contexto["_canva_upload_url"]
    canva_api = contexto["_canva_api"]
    aguardar_job = contexto["_canva_wait_job"]
    bloqueio = contexto["_CANVA_JOB_LOCK"]

    @app.post("/api/internal/generate-mix")
    async def generate_mix(
        payload: dict,
        x_canva_internal_key: str = Header(
            default="",
            alias="X-Canva-Internal-Key",
        ),
    ):
        requerer_chave(x_canva_internal_key)

        design_id, campos, uploads = validar_payload(payload)
        token = await obter_token()

        async with bloqueio:
            async with httpx.AsyncClient(
                timeout=90,
                follow_redirects=True,
                trust_env=False,
            ) as client:

                limite = asyncio.Semaphore(3)

                async def upload(item):
                    nome, url = item
                    async with limite:
                        asset = await subir_imagem(
                            client,
                            token,
                            f"mix-{nome}-{time.time_ns()}.png",
                            url,
                        )
                        return nome, asset

                vazios = [
                    nome for nome, url in uploads
                    if url is None
                ]

                transparente = None

                if vazios:
                    transparente = await _mix_upload_transparente(
                        client,
                        token,
                        aguardar_job,
                    )

                resultados = await asyncio.gather(
                    *(
                        upload(item)
                        for item in uploads
                        if item[1] is not None
                    )
                )

                resultados.extend(
                    (nome, transparente)
                    for nome in vazios
                )

                for nome, asset in resultados:
                    campos[nome] = {
                        "type": "image",
                        "asset_id": asset,
                    }

                assert len(campos) == 36, (
                    "Quantidade de campos MIX incorreta"
                )

                autofill = await canva_api(
                    client,
                    "POST",
                    "/autofills",
                    token,
                    json={
                        "type": "create_from_design",
                        "design_id": design_id,
                        "title": (
                            "WEBSTREAM MIX "
                            + str(payload["date"])
                        ),
                        "data": campos,
                    },
                )

                job_id = (
                    autofill.get("job") or {}
                ).get("id")

                if not job_id:
                    raise HTTPException(
                        502, "Canva nao iniciou Autofill MIX"
                    )

                resultado = await aguardar_job(
                    client,
                    f"/autofills/{job_id}",
                    token,
                    timeout=180,
                )

                novo_design = (
                    (resultado.get("result") or {})
                    .get("design") or {}
                ).get("id")

                if not novo_design:
                    raise HTTPException(
                        502, "Canva nao retornou design MIX"
                    )

                exportacao = await canva_api(
                    client,
                    "POST",
                    "/exports",
                    token,
                    json={
                        "design_id": novo_design,
                        "format": {
                            "type": "png",
                            "width": 1080,
                            "height": 1920,
                            "lossless": True,
                            "export_quality": "regular",
                        },
                    },
                )

                export_id = (
                    exportacao.get("job") or {}
                ).get("id")

                if not export_id:
                    raise HTTPException(
                        502, "Canva nao iniciou exportacao MIX"
                    )

                export_job = await aguardar_job(
                    client,
                    f"/exports/{export_id}",
                    token,
                    timeout=180,
                )

                urls = export_job.get("urls") or []

                if not urls:
                    raise HTTPException(
                        502, "Exportacao MIX sem URL"
                    )

                imagem = await client.get(urls[0])

                if imagem.status_code != 200:
                    raise HTTPException(
                        502, "Falha ao baixar MIX"
                    )

                raw = imagem.content

                if (
                    not raw.startswith(b"\x89PNG\r\n\x1a\n")
                    or len(raw) > 30 * 1024 * 1024
                ):
                    raise HTTPException(
                        502, "PNG MIX invalido"
                    )

                return Response(
                    content=raw,
                    media_type="image/png",
                )
