import asyncio
from datetime import date
import httpx
from fastapi import Header, HTTPException
from fastapi.responses import Response

MODELOS_CAPAS = {}

def setup_cover(app, bridge):

    @app.post("/api/internal/generate-cover")
    async def generate_cover(
        payload: dict,
        x_canva_internal_key: str = Header(
            default="",
            alias="X-Canva-Internal-Key"
        ),
    ):
        bridge._require_internal(x_canva_internal_key)

        modelo = str(payload.get("model_id", ""))
        if modelo not in MODELOS_CAPAS:
            raise HTTPException(400, "Modelo de capa invalido")

        try:
            data = date.fromisoformat(
                str(payload.get("date", ""))
            )
        except ValueError:
            raise HTTPException(400, "Data invalida")

        data_texto = data.strftime("%d/%m/%Y")
        origem = MODELOS_CAPAS[modelo]

        async with bridge._CANVA_JOB_LOCK:
            token = await bridge.valid_access_token()

            async with httpx.AsyncClient(
                timeout=90,
                follow_redirects=True,
                trust_env=False,
            ) as client:

                resposta = await bridge._canva_api(
                    client,
                    "POST",
                    "/autofills",
                    token,
                    json={
                        "type": "create_from_design",
                        "design_id": origem,
                        "title": (
                            "WEBSTREAM CAPA "
                            + modelo + " " + data_texto
                        ),
                        "data": {
                            "DATA_CAPA": {
                                "type": "text",
                                "text": data_texto,
                            }
                        },
                    },
                )

                job_id = (
                    resposta.get("job") or {}
                ).get("id")

                if not job_id:
                    raise HTTPException(
                        502, "Autofill sem identificador"
                    )

                job = await bridge._canva_wait_job(
                    client,
                    f"/autofills/{job_id}",
                    token,
                    timeout=180,
                )

                design_id = (
                    (job.get("result") or {})
                    .get("design") or {}
                ).get("id")

                if not design_id:
                    raise HTTPException(
                        502, "Design nao gerado"
                    )

                export = await bridge._canva_api(
                    client,
                    "POST",
                    "/exports",
                    token,
                    json={
                        "design_id": design_id,
                        "format": {
                            "type": "png",
                            "width": 941,
                            "height": 1672,
                            "lossless": True,
                            "export_quality": "regular",
                        },
                    },
                )

                export_id = (
                    export.get("job") or {}
                ).get("id")

                if not export_id:
                    raise HTTPException(
                        502, "Exportacao nao iniciada"
                    )

                export_job = await bridge._canva_wait_job(
                    client,
                    f"/exports/{export_id}",
                    token,
                    timeout=180,
                )

                urls = export_job.get("urls") or []
                if not urls:
                    raise HTTPException(
                        502, "Exportacao sem arquivo"
                    )

                imagem = await client.get(urls[0])
                imagem.raise_for_status()
                raw = imagem.content

                if (
                    not raw.startswith(b"\x89PNG\r\n\x1a\n")
                    or len(raw) > 30 * 1024 * 1024
                ):
                    raise HTTPException(
                        502, "PNG invalido"
                    )

                return Response(
                    content=raw,
                    media_type="image/png",
                )
