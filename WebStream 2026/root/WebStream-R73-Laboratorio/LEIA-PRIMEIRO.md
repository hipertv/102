# WebStream R7.3 — laboratório sem pacote de destino

Prévia e ensaio experimental de conversão Trial → pago na R7.1 já instalada. Não instalar R7.2 separadamente; o comportamento de origem sem pacote foi incorporado ao adaptador experimental, sem mexer nos arquivos em produção. A R7.2 de produção continua separada e será incorporada à revisão definitiva depois de observar o resultado real.

## Candidato técnico

O único POST experimental usa a função existente `wsRenewPostFields` e o adaptador HTTP da R7.1. Envia `id`, `exp_date`, `max_connections`, `bouquets_selected` (JSON no formato atual do WebStream), `access_output`, `username`, `password` e `is_trial=0`. Omite `package` e `package_id`. A referência comunitária para XUI.ONE 1.5.13+ descreve esses campos como editáveis e não exige pacote no `edit_line`: https://raw.githubusercontent.com/worldofiptvcom/xui-one-api-docs/main/docs/categories/03-line-api.md (seção Edit Existing Line). Não é prova do contrato do XUI instalado nem da representação de todos os campos. O candidato é um ensaio, não fallback de produção. A tarifa anunciada pelo pacote VODS não prova a tarifa do POST.

A duração vem do plano local. Os bouquets e formatos de saída vêm da linha, não do pacote VODS. Não se altera o pacote ou qualquer regra global. A ferramenta exige origem sintética HMAC válida e não utilizada, credenciais de laboratório, servidor isolado, plano pago do mesmo escopo, estado habilitado, proprietário confirmado, data válida, ausência de cliente ou teste vinculado e histórico de renovação. A prévia não reserva envio. A autorização é vinculada à prévia, incluindo transporte e estado observado. Um diário SQLite reserva a tentativa antes de enviar; respostas parciais, perda de resposta e falha de leitura não autorizam reenvio. Resultado experimental nunca entra na certificação R7 existente. Nenhuma baixa financeira ou liberação automática.

## Executar na VPS WebStream

Coloque o ZIP em /root, extraia e verifique o SHA-256 fornecido na conversa. Execute `bash executar-126.sh` no diretório do pacote. O script confere a base R7.1, roda testes com dados sintéticos, faz consulta real de prévia e pergunta se autoriza o único POST. Pressione Enter para encerrar sem editar. Antes de autorizar, abra o extrato no XUI e registre saldo e transações. Digite TESTAR-126 somente se aceitar que o custo real pode ser diferente do esperado. O teste é exclusivo da descartável 126 e exige semente ainda válida. Se expirou, não contorne; crie outro desafio/linha conforme R7.

O saldo via `user_info`, quando disponível, é apenas saldo agregado; não comprova a operação individual. Se a resposta for inconclusiva, não execute novamente nem restaure banco. Verifique o get_line e o extrato; envie somente saída sanitizada. O estado local `r73-reserved`, `r73-observed` ou `r73-inconclusive` não permite outro ensaio nessa linha. Não execute `certificar`, `ativar`, `reparar` nem `finalizar` com esta evidência experimental.

## Limites

A produção permanece R7.1. Não implementa ainda o caminho comercial personalizado nem a renovação de conta já paga sem pacote; a prova real precede essas mudanças. Não requer acesso ao XUI por SSH, configuração de DNS, certificado ou reinício do Nginx. Os 14 casos reais permanecem protegidos. HTTP aprovado transmite credenciais sem criptografia. A homologação é individual por servidor/build/papel; não extrapolar resultado para terceiros.

Os testes locais usam o parser, gerador de campos, encoder e comparação da R7.1 reais com API e diário simulados. Testes adicionais de SQLite em memória rodam na VPS; não havia PDO SQLite no ambiente de desenvolvimento. Nenhum POST real foi executado pelo desenvolvimento.
