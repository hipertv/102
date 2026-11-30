# R7.2 — origem Trial sem pacote informado

Incremento sobre a R7.1 instalada, reconstruída a partir dos fontes enviados e dos hashes do manifesto R7.1. Quatro arquivos modificados. O instalador R7 foi reaproveitado e a lista de dependências foi ampliada. Nenhum SQL de migração novo. Nenhum segredo, banco ou configuração real incluído.

## Escopo e limites

- `get_line` com Trial e pacote ausente, vazio, nulo ou zero passa a ser candidato **somente** à conversão para um plano pago com pacote destino positivo. Isso não comprova que o XUI não tenha um pacote interno; apenas que a leitura não o informou. Valores malformados e divergências com pacote conhecido continuam bloqueados.
- O cadastro local de origem ainda precisa pertencer ao cliente/tenant/servidor, ter tipo Trial e coincidir com as demais provas. O caminho de produção continua exigindo contrato homologado para a assinatura da origem, destino e escopo. Não ativa o servidor nem certifica nenhum contrato.
- Identidade, proprietário, credenciais, restrições, bouquets, saídas, destino, reserva de envio e comprovação financeira permanecem obrigatórios. O destino não pode ficar sem pacote nesta revisão. Não habilita pacotes, não presume flags de conversão, não altera a rotina de recuperação histórica. A sincronização e a renovação paga sem pacote continuam bloqueadas. Não é um adaptador de edição personalizada sem pacote destino.
- `preflight-ensaio` usa a mesma validação do ensaio, mas retorna antes da reserva e do POST. Não consome a semente. O CLI mantém inicialização das tabelas/lock já existentes. Custo exibido é candidato informado pelo operador, não prova do custo remoto.
- O transporte da R7.1 não foi modificado. Suas limitações de onboarding HTTPS autoassinado e HTTP sem criptografia permanecem. Nenhum comando no XUI é necessário para aplicar esta revisão.

## Validar sem instalar

Na VPS WebStream, extrair em pasta privada fora do webroot, conferir SHA256SUMS, executar:

```
python3 -B instalar.py check --raiz /var/www/webstream --banco /var/www/webstream/data/panel.sqlite
python3 -B tests/testar.py --raiz /var/www/webstream
cd /var/www/webstream
runuser -u webstream -- php < /CAMINHO/DO/PACOTE/consulta-126.php
```

O terceiro comando é específico do piloto 0/1, linha 126, plano 30, semente existente. Consulta API em HTTP já autorizado e usa SQLite em query_only após abertura existente. Não executa edit_line. Se a semente venceu, não force: gerar novo desafio e criar descartável nova. Se faltarem bouquets no destino (nas imagens a linha tinha 1–8 e o pacote não tinha 7), não altere o pacote real. Para o ensaio apenas, alinhar os bouquets da descartável ao pacote depois de comprovar via GET, ou escolher outro destino legítimo. Para produção, bloqueio de perda de acesso permanece obrigatório. Flags de pacote e custo anunciados não provam o custo de edit_line. Se o pacote não servir como destino, será necessário homologar um adaptador próprio para edição sem pacote destino, não inventar campos ou forçar a operação.

## Aplicação (somente após validação e janela autorizada)

Drenar PHP-FPM dedicado e worker WebStream, pausar exclusivamente o cron WebStream, confirmar ausência de processos em voo. Não parar Nginx ou outros projetos. Reutiliza instalador de código, sem restauração SQLite:

```
python3 -B instalar.py aplicar --raiz /var/www/webstream --banco /var/www/webstream/data/panel.sqlite --backup /var/backups/webstream-r72-codigo --manutencao
```

Conferir hashes dos arquivos novos, reabrir PHP dedicado, aguardar socket e HTTP 200, restabelecer cron. Em interrupção, preservar diário e verificar estado; não reexecutar cegamente. Rollback de código via `reverter` com os mesmos argumentos e janela, sujeito às proteções R7 de intenções/evidências. Não desfaz POST remoto.

## Homologação posterior

Preencher candidato no formato R7, com linha descartável, proprietário, plano, build/papel real, custo em centésimos de crédito e controles observados. A R7 não tem valor padrão comprovado para Trial. Não copiar controles fictícios dos testes. Manter arquivos privados 0600, diretório 0700. Para o servidor piloto 0/1:

```
runuser -u webstream -- php /var/www/webstream/tools/ws-renew-r7.php preflight-ensaio webstream.com.br 0 1 /CAMINHO/candidato.json /CAMINHO/semente.json
```

Somente após prévia aprovada, autorização de custo, saldo e extrato verificados e controle candidato justificado, usar `ensaiar` conforme HOMOLOGACAO.md da R7. Um resultado parcial não autoriza repetir. Certificar com prova independente do débito; testar também renovação paga, outras combinações e outro servidor. Não executar `ativar` ou `reparar` para os 14 casos por ora.

## Testes executados

Quatro patches reconstruídos com hashes e lint PHP. 29 verificações locais em fixture com parser, funções de acesso/assinatura/laboratório reais, API e diário simulados. Nenhuma requisição ao XUI real. Não representa nova execução dos 33 testes R7 nem dos testes de rede R7.1; não comprova a conversão real, a tarifa ou a aplicação na VPS. A verificação do instalador depende dos arquivos e do SQLite reais. A suíte pode ser repetida na VPS.
