<?php
declare(strict_types=1);
function wsMpCredentials(array $input,array $saved=[],bool $requireSecret=true): array {
    foreach(['access_token'=>'Access Token privado','webhook_secret'=>'Assinatura secreta do Webhook'] as $field=>$label) {
        $value=$input[$field]??'';
        if(!is_string($value))throw new InvalidArgumentException($label.': formato inválido.');
        $value=trim($value);
        if($value==='')$value=(string)($saved[$field]??'');
        if(($field==='access_token'||$requireSecret)&&$value==='')throw new InvalidArgumentException('Preencha '.$label.'. Consulte o passo a passo acima dos campos.');
        if(strlen($value)>4096||preg_match('/[\x00-\x20\x7f]/',$value))throw new InvalidArgumentException($label.': cole apenas a credencial, sem espaços, aspas ou o prefixo Bearer.');
        $saved[$field]=$value;
    }
    return $saved;
}
function wsMpTest(array $credentials): string {
    try { $account=wsHttp('GET','https://api.mercadopago.com/users/me',['Authorization: Bearer '.$credentials['access_token']]); }
    catch(Throwable $e) {
        if(in_array($e->getMessage(),['EXTERNAL_HTTP_401','EXTERNAL_HTTP_403'],true))throw new InvalidArgumentException('Token recusado pelo Mercado Pago. Copie o Access Token privado da aplicação e do ambiente desejado. Public Key e Client Secret não servem neste campo.');
        throw new InvalidArgumentException('Não foi possível consultar o Mercado Pago. Confira a conexão de saída HTTPS do servidor e tente novamente. Nenhuma cobrança foi criada.');
    }
    if(empty($account['id']))throw new InvalidArgumentException('Resposta sem identificação de conta. Revise a credencial da aplicação.');
    return 'Conexão autorizada para a conta Mercado Pago #'.(string)$account['id'].'. Nenhuma cobrança foi criada. Este teste não salva os dados nem valida a assinatura do webhook; clique em Salvar e confira uma cobrança real depois.';
}
